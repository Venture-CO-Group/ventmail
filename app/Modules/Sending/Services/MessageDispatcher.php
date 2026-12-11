<?php

declare(strict_types=1);

namespace App\Modules\Sending\Services;

use App\Modules\Audit\Services\KeyedHash;
use App\Modules\Domains\Models\Domain;
use App\Modules\Events\Models\MessageEvent;
use App\Modules\Events\Services\TrackingBaseUrl;
use App\Modules\Events\Services\TrackingRewriter;
use App\Modules\Events\Services\TrackingTokens;
use App\Modules\IpPools\Models\IpPool;
use App\Modules\IpPools\Services\IpPoolSelector;
use App\Modules\Sending\Actions\RecordDeliveryOutcome;
use App\Modules\Sending\Contracts\SendingDriver;
use App\Modules\Sending\Data\DispatchResult;
use App\Modules\Sending\Data\DriverHealth;
use App\Modules\Sending\Enums\Channel;
use App\Modules\Sending\Gate\GateReason;
use App\Modules\Sending\Models\Message;
use App\Modules\Sending\Models\RawMimeMessage;
use App\Modules\StoredTemplates\Services\TemplateRenderer;
use App\Modules\Tenancy\Services\WorkspaceContext;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * A `SendingDriver::send()` EGYETLEN hívója (golden rule 2).
 *
 * Garanciák:
 * 1. Csak `accepted` — tehát a PreSendGate kapuin átment — üzenetet küld.
 * 2. IDEMPOTENS: az `accepted → sending` átmenet feltételes UPDATE, amit az adatbázis
 *    egyszer enged. Kétszeri dispatch egy küldés, versenyhelyzetben is.
 * 3. NEM VESZÍT EL ÜZENETET: a `sending` állapot LÍZINGELT. Ha a driver kivételre fut vagy
 *    a process meghal, a lízing lejárta után az üzenet újraigényelhető — enélkül a levél
 *    csendben eltűnt volna, esemény és riasztás nélkül.
 */
final class MessageDispatcher
{
    /** Az az állapot, ahonnan a küldés indulhat: a PreSendGate kapuin átment üzenet. */
    private const DISPATCHABLE = 'accepted';

    /** Ezekbe az állapotokba a küldés MÁR eljutott — az ismételt hívás no-op. */
    private const TERMINAL = ['delivered', 'sent', 'bounced'];

    /** Hibára futott, de újrapróbálható állapotok. */
    private const RETRYABLE = ['deferred'];

    public function __construct(
        private readonly SendingDriver $driver,
        private readonly WorkspaceContext $context,
        private readonly IpPoolSelector $pools,
        private readonly OutboundMimeBuilder $mime,
        private readonly DkimSigner $dkim,
        private readonly RawMimeDkimSigner $rawDkim,
        private readonly DomainThrottle $throttle,
        private readonly RecordDeliveryOutcome $outcome,
        private readonly RetryPolicy $retry,
        private readonly TemplateRenderer $renderer = new TemplateRenderer,
        private readonly TrackingRewriter $tracking = new TrackingRewriter(new TrackingTokens),
        private readonly TrackingBaseUrl $trackingBase = new TrackingBaseUrl,
        private readonly SendingMode $mode = new SendingMode,
    ) {}

    /**
     * A KÜLDŐ DRIVER ÁLLAPOTA — a C2 cluster-health riportnak (86. kritérium).
     *
     * ## Miért ITT, és nem egy külön probe-osztályban
     *
     * Mert a `GateBypassGuardTest` invariánsa az, hogy a `SendingDriver`-t KIZÁRÓLAG a
     * `MessageDispatcher` kaphatja meg — és ez az invariáns szigorúbb, mint amilyennek
     * először látszik: bárki, aki a drivert BIRTOKOLJA, küldeni is tud vele, a
     * PreSendGate megkerülésével. Egy külön „csak health" osztály is birtokolná, tehát a
     * szabályt egy új osztállyal nem lehet betartani, csak megkerülni.
     *
     * Ezért a health-kérdés IDE jön: a dispatcher az egyetlen legitim birtokos, és ez a
     * metódus SEMMIT nem küld — egy `bool` + szöveg jön vissza.
     */
    public function driverHealth(): DriverHealth
    {
        return $this->driver->health();
    }

    public function dispatch(Message $message): void
    {
        // A gate MEGKERÜLÉSE hiba; az ISMÉTELT küldés viszont csak no-op.
        if (in_array($message->status, self::TERMINAL, true)) {
            return;
        }

        if ($message->status === 'sending' && ! $this->leaseExpired($message)) {
            return; // egy másik futás épp küldi
        }

        if (! in_array($message->status, [self::DISPATCHABLE, 'sending', ...self::RETRYABLE], true)) {
            throw new RuntimeException(sprintf(
                'A(z) %s üzenet állapota „%s" — csak a PreSendGate-en átment, `accepted` '
                .'üzenet küldhető (golden rule 2).',
                $message->uuid,
                $message->status
            ));
        }

        // A tenant-kontextus itt is kötelező: enélkül a scope 0 sort adna, és a küldés
        // NÉMÁN elmaradna. Jobban járunk hangos hibával.
        if (! $this->context->hasWorkspace()) {
            throw new RuntimeException(
                'A küldéshez workspace-kontextus kell — állítsd be a jobban a WorkspaceContextet.'
            );
        }

        // A gate-döntés SZAVATOSSÁGI IDEJE: ütemezett küldésnél a közben érkezett
        // leiratkozás vagy domain-deverifikáció különben nem számítana.
        if ($this->decisionStale($message)) {
            throw new RuntimeException(sprintf(
                'A(z) %s üzenet gate-döntése elavult (%s) — újraértékelés szükséges küldés előtt.',
                $message->uuid,
                (string) $message->gate_decided_at
            ));
        }

        // A KÜLDÉSI MÓD a küldés pillanatában is számít: ha a tulajdonos a gate-döntés óta
        // visszazárta (seed-mód, marketing ki), a sorban álló levél sem mehet ki.
        if (($restriction = $this->mode->restriction($message)) !== null) {
            $message->forceFill([
                'status' => 'rejected',
                'reason' => $restriction->value,
                'render_variables' => null,
                // Az ütemezett levél küldéskori ÁTMENETI elutasítása is felszabadítja a kulcsot (B2).
                'idempotency_key' => GateReason::tryFrom($restriction->value)?->isTransient() === true ? null : $message->idempotency_key,
            ])->save();
            $this->events($message, 'rejected', [], ['reason' => $restriction->value]);

            return;
        }

        if (! $this->claim($message)) {
            return; // más futás nyerte meg
        }

        // A `claim()` az ADATBÁZISBAN növelte a számlálót: a memóriabeli példány különben
        // eggyel kevesebbet mutatna, és a visszalépés meg a feladás-plafon MÁS eredményre
        // jutna, mint a job oldali számítás.
        $message->attempts = (int) $message->attempts + 1;

        // A FOGADÓ-DOMAIN sebességkorlátja. A nagy fogadók előbb lassítanak (4xx), aztán
        // blokkolnak: jobb nekünk visszafogni, mint tőlük 4xx-et gyűjteni.
        if (! $this->withinDomainThrottle($message)) {
            return;
        }

        // A KÜLDŐ IP lefoglalása. A warmup napi kerete nem tanács: egy friss IP-ről
        // kiengedett tízezer levél azonnali blocklist. Ha nincs szabad keret, az üzenet
        // NEM megy ki — SORBAN MARAD (`deferred`), és a következő futás újrapróbálja.
        $rendered = [];

        try {
            if (! $this->assignIp($message)) {
                return;
            }

            // A személyre szabott törzs EGYSZER készül el, és ugyanaz megy a drivernek és
            // az esemény-lenyomatnak. Korábban kétszer-háromszor renderelt ugyanaz a küldés.
            //
            // A RENDERELÉS ÉS AZ ALÁÍRÁS IS A TRY-BAN VAN: hibás címzett-szintaxis vagy
            // hiányzó DKIM-kulcs esetén a kivétel korábban a `dispatch()`-ból szállt ki,
            // az üzenet `sending` állapotban ragadt (esemény és ok nélkül, tehát a trace
            // vakon maradt) — a napi IP-keret viszont már elfogyott.
            $rendered = $this->renderAll($message);

            // A driver a SZEMÉLYRE SZABOTT törzset kapja címzettenként — a batch lényege,
            // hogy mindenki a sajátját kapja. (A címzettenkénti ÚJRAPRÓBÁLÁS granularitása
            // az A2 sorkezelőjének a feladata; itt üzenet-szintű a claim.)
            $result = $this->driver->send($message->withRenderedBodies($rendered));
        } catch (Throwable $e) {
            // A hiba RÖGZÜL: állapot + esemény, hogy az újrapróbálás elindulhasson és a
            // trace megmutassa, mi történt. A kivétel SZÖVEGE nem kerül a sorba
            // (titok-szivárgás ellen) — az a szerver-logba megy.
            $this->markDeferred($message, $e, $rendered);

            throw $e;
        }

        $this->recordOutcome($message, $result, $rendered);
    }

    /**
     * Beleférünk-e a fogadó domain percenkénti keretébe?
     *
     * Ha nem, az üzenet VÁR — a `next_attempt_at`-ot a `RetryPolicy` adja, tehát az
     * újrapróbálás nem azonnal jön (az csak tovább terhelné ugyanazt a fogadót).
     */
    private function withinDomainThrottle(Message $message): bool
    {
        // DOMAINENKÉNT egy token, nem címzettenként: egy vegyes batch különben a saját maga
        // elé húzta volna a limitet, és az újrapróbálás mindet ÚJRA elhasználta volna.
        $domains = collect($message->recipients)
            ->map(fn ($recipient) => DomainNormalizer::ofEmail((string) $recipient))
            ->filter()
            ->unique();

        foreach ($domains as $domain) {
            if (! $this->throttle->allow($domain)) {
                $this->deferOrGiveUp($message, 'DOMAIN_THROTTLED', now()->addSeconds($this->retry->delaySeconds((int) $message->attempts + 1)));

                return false;
            }
        }

        return true;
    }

    /**
     * Küldő IP lefoglalása a warmup keretéből.
     *
     * Ha nincs szabad IP (napi limit elfogyott, vagy minden IP karanténban), akkor a levél
     * VÁR — nem megy ki „valamivel". A karanténba tett IP-t hajtani pont a legrosszabb:
     * azzal a domain reputációját is elvinné.
     */
    private function assignIp(Message $message): bool
    {
        // Ha a poolokat még nem konfigurálták (fejlesztés, fake driver), a küldés megy —
        // a warmup akkor kezd számítani, amikor valódi IP-k vannak.
        if (IpPool::query()->count() === 0) {
            return true;
        }

        $address = $this->pools->claim($message);

        if ($address === null) {
            $this->deferOrGiveUp($message, 'NO_SENDING_IP', now()->addMinutes(15));

            return false;
        }

        $message->forceFill([
            'ip_address_id' => $address->getKey(),
            'ip_pool_id' => $message->ip_pool_id ?? $address->ip_pool_id,
        ])->save();

        return true;
    }

    /**
     * Halasztás — vagy, ha a `RetryPolicy` plafonja elfogyott, VÉGLEGES `failed` (B2).
     *
     * A küldés ELŐTTI halasztások (`NO_SENDING_IP`, `DOMAIN_THROTTLED`) korábban nem nézték
     * a plafont: a `claim()` minden próbánál növelte az `attempts`-et, a nyolcadik után az
     * ütemező már nem vette elő a sort, és végleges állapot sem született. Élesben 200+
     * levél állt így `deferred`-ben, a küldő app pedig egyetlen `failed` eseményt sem kapott
     * (2026-12-11). Most a feladás ugyanaz, mint a driver-hibánál: `failed` + az ok megmarad
     * + `failed` esemény a még ki nem ment címzettekre (webhook a küldőnek).
     */
    private function deferOrGiveUp(Message $message, string $reason, \DateTimeInterface $nextAttemptAt): void
    {
        if ($this->retry->shouldGiveUp((int) $message->attempts)) {
            $message->forceFill([
                'status' => 'failed',
                'reason' => $reason,
                'next_attempt_at' => null,
                // A titkos render-változók csak addig élnek, amíg újrapróbálás jöhet.
                'render_variables' => null,
            ])->save();

            $pending = array_values(array_diff($message->recipients, (array) ($message->options['delivered_recipients'] ?? [])));

            if ($pending !== []) {
                $this->events($message, 'failed', [], ['reason' => $reason, 'attempt' => $message->attempts], $pending);
            }

            return;
        }

        $message->forceFill([
            'status' => 'deferred',
            'reason' => $reason,
            'next_attempt_at' => $nextAttemptAt,
        ])->save();

        $this->events($message, 'deferred', [], ['reason' => $reason]);
    }

    private function claim(Message $message): bool
    {
        // Atomikus állapotátmenet ELOQUENTEN, tehát a tenant global scope-pal együtt.
        // (Nyers DB::table itt megkerülné az izolációt — golden rule 6.)
        $claimed = Message::query()
            ->whereKey($message->getKey())
            ->where(function ($query) {
                $query->where('status', self::DISPATCHABLE)
                    ->orWhereIn('status', self::RETRYABLE)
                    ->orWhere(fn ($stale) => $stale->where('status', 'sending')
                        ->where('sending_started_at', '<=', now()->subSeconds($this->leaseSeconds())));
            })
            ->update([
                'status' => 'sending',
                'sending_started_at' => $startedAt = now(),
                'attempts' => $message->attempts + 1,
                'updated_at' => now(),
            ]);

        // A memóriabeli példány is `sending` — ÉS ez az eredeti állapota. Enélkül egy
        // `deferred` levél újrapróbálásánál a végén beírt `deferred` NEM volt „dirty" (a
        // példány szerint nem változott), tehát nem íródott ki: a sor `sending`-ben ragadt,
        // amit az ütemező nem vesz elő — a levél soha nem jutott `failed`-ig, és a
        // csatolmánya a lejáratig megmaradt.
        if ($claimed > 0) {
            $message->forceFill(['status' => 'sending', 'sending_started_at' => $startedAt])
                ->syncOriginalAttributes(['status', 'sending_started_at']);
        }

        return $claimed > 0;
    }

    /** @param array<string, array{html: ?string, text: ?string}> $rendered */
    private function recordOutcome(Message $message, DispatchResult $result, array $rendered): void
    {
        // A driver „elfogadta" NEM azonos a „kézbesítve"-vel: egy valódi MTA 2xx-e csak
        // annyit jelent, hogy sorba állt. A `delivered` a driver visszaigazolásából jön
        // (a FakeDriver szimulálja az MTA visszajelzését is).
        $status = match (true) {
            ! $result->accepted => 'deferred',
            $result->delivered => 'delivered',
            default => 'sent',
        };

        // A RÉSZBEN kiment batch: akiket az MTA már átvett, azokat megjegyezzük, hogy az
        // újrapróbálás NE kézbesítsen nekik másodszor, és a trace se írjon rájuk
        // `deferred`-et. (A teljes címzettenkénti állapotgép az A2 sorkezelőjéé.)
        $alreadyDelivered = (array) ($message->options['delivered_recipients'] ?? []);

        $delivered = array_values(array_unique(array_merge(
            $alreadyDelivered,
            $result->accepted ? $message->recipients : $result->acceptedRecipients
        )));

        // ÁTMENETI elutasítás (kód nélkül vagy 4xx — pl. a Postal HTTP nem-2xx-e): eddig a sor
        // `deferred` maradt `next_attempt_at` NÉLKÜL, tehát az ütemező sosem vette elő újra, és
        // végleges állapot sem született. Most a `RetryPolicy` ütemez; a kimerült keret `failed`.
        // (Az 5xx-es elutasítás viselkedése változatlan: azt a bounce-ág kezeli.)
        $transient = $status === 'deferred' && ($result->code === null || $result->code < 500);
        $final = $transient && $this->retry->shouldGiveUp((int) $message->attempts);

        if ($final) {
            $status = 'failed';
        }

        $message->forceFill([
            'status' => $status,
            'reason' => $result->accepted ? null : 'DRIVER_REJECTED',
            'sent_at' => now(),
            'options' => [...$message->options, 'delivered_recipients' => $delivered],
            ...($transient && ! $final ? ['next_attempt_at' => now()->addSeconds($this->retry->delaySeconds((int) $message->attempts))] : []),
            ...($final ? ['next_attempt_at' => null] : []),
            // A titkos render-változók csak addig élnek, amíg újrapróbálás jöhet.
            ...($status === 'deferred' ? [] : ['render_variables' => null]),
        ])->save();

        // A fogadó VÁLASZA feldolgozva: hard bounce → azonnali suppression, soft → N próba
        // után. Enélkül a bounce-osztályozó egy sosem hívott, tiszta függvény lenne.
        if (! $result->accepted && $result->code !== null) {
            foreach (array_diff($message->recipients, $delivered) as $recipient) {
                ($this->outcome)(
                    $message,
                    (string) $recipient,
                    $result->code,
                    (string) $result->response,
                    $result->enhancedCode,
                    // CÍMZETTENKÉNT: a közös átirat idegen címzett címét vinné a naplóba.
                    (array) ($result->transcript[$recipient] ?? []),
                );
            }
        }

        $successful = $status === 'delivered' ? 'delivered' : 'accepted';

        if ($result->accepted) {
            $this->events($message, $successful, $rendered, ['provider_message_id' => $result->providerMessageId]);

            return;
        }

        // Kevert kimenet: akik megkapták, azokra sikeres esemény megy, a többire halasztás.
        $newlyAccepted = array_values(array_diff($result->acceptedRecipients, $alreadyDelivered));

        if ($newlyAccepted !== []) {
            $this->events($message, 'accepted', $rendered, ['provider_message_id' => $result->providerMessageId], $newlyAccepted);
        }

        $this->events(
            $message,
            'deferred',
            $rendered,
            ['provider_message_id' => $result->providerMessageId],
            array_values(array_diff($message->recipients, $delivered))
        );

        if ($final) {
            $pending = array_values(array_diff($message->recipients, $delivered));

            if ($pending !== []) {
                $this->events($message, 'failed', $rendered, ['provider_message_id' => $result->providerMessageId, 'code' => $result->code], $pending);
            }
        }
    }

    /** @param array<string, array{html: ?string, text: ?string}> $rendered */
    private function markDeferred(Message $message, Throwable $e, array $rendered): void
    {
        Log::error('A küldés meghiúsult a drivernél', [
            'message_uuid' => $message->uuid,
            'driver' => $this->driver->capabilities()->name,
            'exception' => $e::class,
            'error' => $e->getMessage(),
        ]);

        $attempt = (int) $message->attempts;
        $final = $this->retry->shouldGiveUp($attempt);

        $message->forceFill([
            ...($final ? ['render_variables' => null] : []),
            // A `failed` VÉGLEGES: a korlátlan újrapróbálás a sort sosem ürítené ki, és a
            // fogadó felé is agresszió lenne.
            'status' => $this->retry->shouldGiveUp($attempt) ? 'failed' : 'deferred',
            'reason' => 'DRIVER_ERROR',
            'next_attempt_at' => $this->retry->shouldGiveUp($attempt)
                ? null
                : now()->addSeconds($this->retry->delaySeconds($attempt)),
        ])->save();

        $this->events($message, 'deferred', $rendered, ['attempt' => $message->attempts]);

        // VÉGLEGES kudarc: a hívó app (webhookon) csak ebből tudja meg, hogy a levél NEM ért
        // célba, és nem is fog — a `deferred` önmagában „még próbálkozunk"-ot jelent. Csak
        // azokra a címzettekre, akiket az MTA még nem vett át.
        if ($final) {
            $pending = array_values(array_diff($message->recipients, (array) ($message->options['delivered_recipients'] ?? [])));

            if ($pending !== []) {
                $this->events($message, 'failed', $rendered, ['attempt' => $message->attempts], $pending);
            }
        }
    }

    /**
     * A címzettenkénti esemény-írás.
     *
     * A naplóba SOHA nem kerül kirenderelt levéltörzs — csak a LENYOMATA. Egy 90 napig élő
     * eseménytáblában a törzs jelszó-visszaállító linket és magic-link tokent hordozna, és
     * ugyanezt a payloadot küldi ki az A3 webhook harmadik félnek is. A reprodukcióhoz a
     * lenyomat + a kanonikus törzs (a `messages` soron) elég.
     *
     * @param  array<string, array{html: ?string, text: ?string}>  $rendered
     * @param  array<string, mixed>  $payload
     * @param  list<string>|null  $recipients  csak ezekre — `null` esetén mindenkire
     */
    private function events(Message $message, string $type, array $rendered, array $payload = [], ?array $recipients = null): void
    {
        $shared = $message->echoedVariables();

        // MINDEN címzett kap eseményt: egyetlen sor batch esetén 999 címzettről nem tudna
        // semmit az A3 trace és a kézbesítési statisztika.
        foreach ($recipients ?? $message->recipients as $recipient) {
            $body = $rendered[(string) $recipient]['html'] ?? null;

            MessageEvent::create([
                'message_uuid' => $message->uuid,
                'type' => $type,
                'recipient' => $recipient,
                'channel' => $message->channel,
                'reason' => $message->reason,
                'tags' => $message->tags,
                // A `v:*` változók VISSZAJÖNNEK az eseményben és a webhookban (Mailgun-paritás):
                // az integrációk ebből azonosítják a saját rekordjaikat.
                'variables' => $shared,
                'payload' => [
                    ...$payload,
                    // Tartalom helyett LENYOMAT: bizonyítja, hogy melyik törzs ment ki,
                    // de nem őrzi meg a titkokat.
                    // Kulcsolt: a renderelt törzsben `t:variables` (rövid kód) is lehet.
                    'body_sha256' => $body === null ? null : KeyedHash::of('body', $body),
                ],
            ]);
        }
    }

    /**
     * A címzettre személyre szabott törzsek — a KÜLDÉSI úton, nem a naplóban.
     *
     * Determinisztikusan újrarenderelhető a kanonikus törzsből, ezért nem kell perzisztálni.
     * A SZÖVEGES rész is renderelődik: enélkül a text/plain változatban a `%recipient.x%`
     * NYERSEN ment volna ki a címzettnek.
     *
     * @return array<string, array{html: ?string, text: ?string}>
     */
    private function renderAll(Message $message): array
    {
        $html = (string) ($message->options['body_html'] ?? '');
        $text = (string) ($message->options['body_text'] ?? '');
        $recipientVariables = (array) ($message->variables['recipient-variables'] ?? []);
        // A `t:variables` CSAK itt, a renderelésben él (és felülírja az azonos nevű `v:*`-t).
        $shared = [...collect($message->variables)->except('recipient-variables')->all(), ...(array) $message->render_variables];

        // A nyomkövetés a TENANT SAJÁT hosztján fut (`email.<domain>`), nem a miénken —
        // különben minden ügyfél link-reputációja egy közös hosztra folyna össze, és a
        // klikk-átirányító a saját session-originünkön ülne. Ha nincs verifikált
        // nyomkövetési domain, nincs nyomkövetés.
        $trackingBase = $this->trackingBase->for($this->domainOf($message));

        $rendered = [];
        // A FELTÉTELES BLOKK csak Studio-eredetű (kampány, journey, sablon-teszt) törzsön
        // értékelődik ki; máshol a feltételes rész eltűnik (fail-closed).
        $studio = $message->isStudioOrigin();

        foreach ($message->recipients as $recipient) {
            $recipient = (string) $recipient;

            // A LEIRATKOZÓ ÉS BEÁLLÍTÁS-LINK CÍMZETTENKÉNT áll elő, és a hívó nem írhatja
            // felül. A block editor `unsubscribe` blokkja `{{ unsubscribe_url }}`-t ír a
            // törzsbe; enélkül a kimenet `<a href="">Leiratkozás</a>` volt — halott link.
            $reserved = $message->bodyLinkVariables($recipient);

            $recipientHtml = $html === ''
                ? null
                : $this->renderer->renderForRecipient($html, $recipient, $recipientVariables, $shared, reserved: $reserved, conditions: $studio);

            /*
             | ÜRES RENDERELT TÖRZS SOHA nem megy ki (SB1). Ha a kanonikus törzs nem üres, a
             | renderelt viszont igen, a renderelés hibázott (pl. egy regex-motor korlát) —
             | kimenne egy üres levél, a lábléc és a leiratkozó link nélkül. Kivétel: a
             | `dispatch()` `deferred`-re teszi, a trace megmutatja, és nem küld.
             */
            if ($recipientHtml !== null && trim($recipientHtml) === '') {
                throw new RuntimeException(sprintf('A(z) %s üzenet renderelt HTML-törzse üres — a küldés leállt.', $message->uuid));
            }

            // A NYOMKÖVETÉS a személyre szabás UTÁN és az ALÁÍRÁS ELŐTT kerül be: a pixel és
            // a becsomagolt link címzettenként más (különben nem lehetne megmondani, KI
            // nyitotta meg), a DKIM viszont a VÉGLEGES törzsre készül — fordított sorrendben
            // minden aláírásunk érvénytelen lenne.
            if ($recipientHtml !== null) {
                $recipientHtml = $this->tracking->rewrite(
                    $recipientHtml,
                    (int) $message->workspace_id,
                    (string) $message->uuid,
                    $recipient,
                    $trackingBase,
                    opens: $this->tracks($message, 'tracking_opens'),
                    clicks: $this->tracks($message, 'tracking_clicks'),
                );
            }

            $rendered[$recipient] = [
                // FO1: a sablonverzió tárgya — sima szöveg (nincs HTML-escape), egy sor. A
                // kulcs csak sablon-tárgynál létezik; a hívó saját tárgyát nem renderelzük.
                ...(($message->options['subject_from_template'] ?? false) === true && $message->subject !== null
                    ? ['subject' => $this->renderSubject((string) $message->subject, $recipient, $recipientVariables, $shared, $reserved)]
                    : []),
                'html' => $recipientHtml,
                'text' => $text === '' ? null : $this->renderer->renderForRecipient($text, $recipient, $recipientVariables, $shared, escape: false, reserved: $reserved, conditions: $studio),
                'mime' => null,
            ];
        }

        return $this->sign($message, $rendered);
    }

    /**
     * A sablon-tárgy renderelése: ugyanaz a változó-szemantika és egyetlen pass, mint a
     * törzsnél, de SIMA SZÖVEGKÉNT — a HTML-escape a tárgyban `&amp;`-ként látszana. A
     * CR/LF-et kiszűrjük: a változó a hívótól jön, és egy sortörés fejléc-injekció lenne.
     *
     * @param  array<string, mixed>  $recipientVariables
     * @param  array<string, mixed>  $shared
     * @param  array<string, string>  $reserved
     */
    private function renderSubject(string $subject, string $recipient, array $recipientVariables, array $shared, array $reserved): string
    {
        $rendered = $this->renderer->renderForRecipient($subject, $recipient, $recipientVariables, $shared, escape: false, reserved: $reserved);

        return SubjectSanitizer::clean($rendered);
    }

    /**
     * Követjük-e ezt a levelet?
     *
     * Az `o:tracking` a fő kapcsoló, az `o:tracking-opens` / `-clicks` finomít rajta
     * (Mailgun-paritás). A `htmlonly` a mi esetünkben ugyanaz, mint az `igen`: a
     * nyomkövetést amúgy is csak a HTML törzsbe írjuk — a sima szöveges változatba
     * pixelt tenni nem lehet, linket becsomagolni pedig ott látható csúfítás lenne.
     *
     * Az ALAPÉRTELMEZÉS CSATORNÁNKÉNT MÁS, és ez tudatos eltérés a Mailgun-paritástól:
     *
     *  - `marketing`: BE. Ott a nyitási/kattintási arány maga a termék, és a címzett
     *    kifejezett, dupla opt-inos hozzájárulásával került a listára.
     *  - `transactional`: KI. Egy jelszó-visszaállító vagy számla-levél olvasásának ténye
     *    nem üzleti metrika, hanem a címzett magánügye — és a hozzájárulása ehhez nincs meg.
     *    Aki mégis akarja, egyetlen `o:tracking=yes`-szel bekapcsolja.
     *
     * A hívó mindkét irányban felülírhat (`o:tracking`, `o:tracking-opens`, `-clicks`).
     */
    private function tracks(Message $message, string $key): bool
    {
        $default = $message->channel !== 'transactional';

        $master = $message->options['tracking'] ?? $default;

        if ($master === false) {
            return false;
        }

        return ($message->options[$key] ?? $master) !== false;
    }

    /**
     * DKIM-aláírás a küldés előtt (21. kritérium).
     *
     * A levél a MI nevünkben megy ki: aláírás nélkül a fogadó nem tudja megkülönböztetni a
     * hamisítványtól, és a DMARC-politika elutasítja. A kulcsot a `signingSelector()` (M0-4)
     * választja — rotáció alatt szándékosan a RÉGIT, mert az újnak a DNS-rekordja még nem
     * propagált.
     *
     * @param  array<string, array{html: ?string, text: ?string, mime: ?string}>  $rendered
     * @return array<string, array{html: ?string, text: ?string, mime: ?string}>
     */
    private function sign(Message $message, array $rendered): array
    {
        $domain = $this->domainOf($message);

        // NYERS MIME: a LEIRATKOZÓ FEJLÉC beírása FÜGGETLEN az aláírástól.
        //
        // Ha a fejléc-beírás az aláíró ágon belül maradna, akkor DKIM-kulcs nélkül (rotáció
        // közben, hiányzó kulcsnál) a levél leiratkozó fejléc NÉLKÜL menne ki — miközben az
        // `UnsubscribeHeaderGate` zöldet ad, mert a tárolt `headers`-ben ott van. Épp az a
        // hibaosztály, amit ez a packet háromszor javított: a kapu engedi, a levélbe nem
        // jut ki. Az aláírás hiánya kézbesíthetőségi hiba; a leiratkozó fejléc hiánya
        // ELUTASÍTÁS a Gmailnél.
        if (($message->options['raw_mime'] ?? false) === true) {
            $raw = RawMimeMessage::query()->where('message_uuid', $message->uuid)->first();

            if ($raw !== null) {
                $withHeaders = $this->withUnsubscribeHeaders($message, $raw->raw);

                foreach ($rendered as $recipient => $bodies) {
                    $rendered[$recipient]['mime'] = $withHeaders;
                }

                if ($domain !== null && $domain->signingSelector() !== null) {
                    try {
                        $signed = $this->rawDkim->sign($withHeaders, $domain);

                        foreach ($rendered as $recipient => $bodies) {
                            $rendered[$recipient]['mime'] = $signed;
                        }
                    } catch (Throwable $e) {
                        // Ugyanaz a szabály, mint a strukturált ágon: nem állítjuk meg a
                        // küldést, de NYOMOT hagyunk. A fejléc ilyenkor is bent van.
                        $this->recordUnsigned($message, $domain->name, 'signing_failed', $e->getMessage());
                    }
                }
            }

            if ($domain !== null && $domain->signingSelector() === null) {
                $this->recordUnsigned($message, $domain->name, 'no_signing_key');
            }

            return $rendered;
        }

        if ($domain === null || $domain->signingSelector() === null) {
            // Aszimmetria elkerülve: a nyers ág korábban KIVÉTELT dobott, a strukturált
            // némán aláíratlanul küldött. Egységesen: a levél kimegy (a domain hitelesített,
            // a kézbesítés fontosabb), de HANGOSAN naplózzuk — a DKIM hiánya
            // kézbesíthetőségi hiba, amit az A6 suite jelez majd a felületen is.
            if ($domain !== null) {
                $this->recordUnsigned($message, $domain->name, 'no_signing_key');
            }

            return $rendered;
        }

        foreach ($rendered as $recipient => $bodies) {
            // CSAK az adott címzett törzsét adjuk át. A teljes tömb átadása minden
            // iterációban másolatot csinált egy egyre nagyobb tömbről (ami már tartalmazta
            // a korábban aláírt MIME-okat is) — ezer címzettnél gigabájtos, fölösleges
            // memóriamozgatás küldésenként.
            $rendered[$recipient]['mime'] = $this->dkim->sign(
                $this->mime->build($message->withRenderedBodies([$recipient => $bodies]), (string) $recipient),
                $domain
            );
        }

        return $rendered;
    }

    /**
     * Aláíratlanul kiment levél — NYOMMAL.
     *
     * A néma `Log::warning` kevés: az aláíratlan levél DMARC-bukást és IP-pool
     * reputációromlást okoz, tehát az üzenet-trace-ben (A3) és a kézbesíthetőségi
     * suite-ban (A6) is látszania kell. A nyom az ÜZENETEN van, nem külön eseményben:
     * új esemény-TÍPUST nem vezetünk be (az esemény-lánc a kézbesítés állapotait írja le,
     * és a webhookok arra épülnek), a `dkim_unsigned` viszont lekérdezhető és riasztható.
     */
    /**
     * A leiratkozó fejléc BEÍRÁSA a nyers MIME-ba (RFC 8058).
     *
     * A nyers levelet nem építjük újra — de a consent-köteles csatornán a fejléc nem
     * OPCIONÁLIS: nélküle a Gmail és a Yahoo elutasítja a levelet, és a `UnsubscribeHeaderGate`
     * zöldje HAMIS lenne. Mérve: a `created` hook beírta a fejlécet a `messages.headers`-be, a
     * kapu elégedett volt, a kimenő BÁJTOKBAN viszont nem volt `List-Unsubscribe` — vagyis
     * minden nyers MIME-os marketing küldés megfelelés nélkül ment ki, mind a tíz kapu zöldje
     * mellett. Ugyanaz a „a kapu engedte, a levélbe nem jutott ki" hibaosztály, amit ez a
     * packet a strukturált úton kétszer javított.
     *
     * A fejlécet ELÉ írjuk, az aláírás ELŐTT: így a DKIM is fedi. A `SendMimeController`
     * gondoskodik arról, hogy ezen az úton egyetlen címzett legyen — egy közös bájtsorba csak
     * egy token fér, és a rossz emberhez tartozó token rosszabb, mint a hiányzó fejléc.
     */
    private function withUnsubscribeHeaders(Message $message, string $raw): string
    {
        if (Channel::tryFrom((string) $message->channel)?->requiresConsent() !== true) {
            return $raw;
        }

        $recipient = (string) (((array) $message->recipients)[0] ?? '');

        if ($recipient === '' || ! str_starts_with($message->unsubscribeUrlPrefix(), 'http')) {
            return $raw;
        }

        $lines = '';

        foreach ($message->unsubscribeHeaders($recipient) as $name => $value) {
            if (str_starts_with(strtolower((string) $name), 'list-unsubscribe')) {
                $lines .= $name.': '.$value."\r\n";
            }
        }

        return $lines.$raw;
    }

    private function recordUnsigned(Message $message, string $domain, string $reason, ?string $detail = null): void
    {
        Log::warning('Aláíratlan levél ment ki', [
            'domain' => $domain,
            'message_uuid' => $message->uuid,
            'reason' => $reason,
            'error' => $detail,
        ]);

        $message->forceFill([
            'options' => [...$message->options, 'dkim_unsigned' => $reason],
        ])->save();
    }

    /** A feladó domainje — a DKIM-kulcs gazdája. */
    private function domainOf(Message $message): ?Domain
    {
        $name = DomainNormalizer::ofEmail((string) $message->from_email);

        return $name === '' ? null : Domain::query()->where('name', $name)->first();
    }

    private function decisionStale(Message $message): bool
    {
        $maxAge = (int) config('sending.decision_max_age_seconds');

        return $message->gate_decided_at !== null
            && $message->gate_decided_at->lt(now()->subSeconds($maxAge));
    }

    private function leaseExpired(Message $message): bool
    {
        return $message->sending_started_at === null
            || $message->sending_started_at->lte(now()->subSeconds($this->leaseSeconds()));
    }

    private function leaseSeconds(): int
    {
        return (int) config('sending.lease_seconds');
    }
}
