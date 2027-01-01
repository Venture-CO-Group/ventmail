<?php

declare(strict_types=1);

namespace App\Modules\Audience\Services;

use App\Modules\Audience\Enums\OptInMailResult;
use App\Modules\Audience\Models\Contact;
use App\Modules\Audience\Models\ContactList;
use App\Modules\Audit\Services\KeyedHash;
use App\Modules\Consent\Models\Consent;
use App\Modules\Consent\Services\ConfirmationTokens;
use App\Modules\Sending\Actions\SendMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A double opt-in MEGERŐSÍTŐ LEVELE — az egyetlen hely, ahonnan kimegy: az űrlap-beküldés
 * (`SubmitForm`) és a kézi újraküldés (`OptInResender`) is ezt hívja, tehát a címenkénti plafon
 * (D117, D123) mindkettőre ugyanaz.
 */
final class OptInMailer
{
    /** Egy címre EGY workspace-ből naponta legfeljebb ennyi megerősítő levél megy (minden űrlapján át). */
    public const DOI_PER_WORKSPACE_ADDRESS_PER_DAY = 3;

    /** Egy címre naponta legfeljebb ennyi megerősítő levél megy ÖSSZESEN (minden tenanton át). */
    public const DOI_PER_ADDRESS_PER_DAY = 10;

    public function __construct(private readonly ConfirmationTokens $tokens) {}

    /**
     * A MEGERŐSÍTŐ LEVÉL — TRANZAKCIÓS csatornán.
     *
     * Nem lehet marketing: a 3. kapu épp azt kérdezné, van-e consent — és ha lenne, nem
     * kellene megerősítő levél. Ez a levél a consent MEGSZERZÉSÉRŐL szól, tehát a
     * szolgáltatás működéséhez tartozik.
     */
    public function send(Contact $contact, ?ContactList $list, Consent $consent, string $idempotencySeed): OptInMailResult
    {
        $result = $this->attempt($contact, $list, $idempotencySeed);

        $this->mark($consent, $result);

        return $result;
    }

    private function attempt(Contact $contact, ?ContactList $list, string $idempotencySeed): OptInMailResult
    {
        $email = (string) $contact->email;
        $token = $this->tokens->issue(
            (int) $contact->workspace_id,
            $email,
            'marketing',
            $list?->uuid,
        );

        $url = rtrim((string) config('app.url'), '/').'/c/'.$token;

        $from = $list?->from_email ?? config('mail.from.address');

        if (! is_string($from) || $from === '') {
            // Feladó nélkül nem tudunk küldeni. HANGOSAN naplózunk: a beiratkozás
            // ilyenkor „elveszik", és ezt a tenantnak látnia kell a naplóban.
            Log::warning('Nincs feladó a megerősítő levélhez.', ['contact' => $contact->uuid]);

            return OptInMailResult::NoSender;
        }

        // CÍMENKÉNTI PLAFON a megerősítő LEVÉLRE (review S1 → SN1 → r3 S1/N2).
        //
        // CSAK A LEVÉL marad ki, a beiratkozás nem: a kontakt és a `pending` consent fent már
        // létrejött. Korábban a plafon az egész beküldést eldobta — egy idegen cím napi három
        // beküldésével bárki blokkolhatta az áldozat valódi feliratkozását MINDEN tenantnál.
        //
        // Két kulcs (a cím kulcsolt hash-ével, a cím maga nem kerül a kulcsba):
        //  - (workspace, cím) — napi 3: egy tenant űrlapjai ennyit küldhetnek egy címre;
        //  - cím — napi 10, minden tenanton át: a sok tenanton át szervezett bombázás plafonja.
        //
        // ATOMIKUS FOGLALÁS: előbb NÖVELÜNK, és a visszaadott értéket nézzük. A korábbi
        // „ellenőrzés, küldés, növelés" sorrendben a párhuzamos beküldések (több IP-ről) mind
        // ugyanazt a régi értéket látták, és együtt túlléphették a plafont. Ha nem ment ki levél
        // (plafon, kapu-elutasítás, idempotens visszajátszás, kivétel), a foglalás visszacsökken.
        //
        // N3 (dokumentálva): a globális kulcs tenantokon átívelő, ezért a plafonon „elnyelt" levél
        // gyenge időzítési / viselkedési jelet ad arról, hogy a címet máshol is beíratták. A
        // kulcs HMAC (nincs benne cím). Az űrlap válasza mindig ugyanaz; az újraküldésé (v1.12) annyit
        // mond, hogy most nem küldhető, és nem mondja meg, melyik plafon fogta meg (D325).
        $hash = KeyedHash::of('email', $email);
        $workspaceKey = 'doi-mail:ws:'.(int) $contact->workspace_id.':'.$hash;
        $globalKey = 'doi-mail:'.$hash;

        $workspaceHits = RateLimiter::increment($workspaceKey, 86400);
        $globalHits = RateLimiter::increment($globalKey, 86400);
        // A FELSZABADÍTÁS csak élő (pozitív) számlálón csökkent (review N-b): a közben lejárt kulcs
        // a `decrement`-tel -1-ről indulna újra, és a következő napi keretet csendben megnövelné.
        $release = static function () use ($workspaceKey, $globalKey): void {
            foreach ([$workspaceKey, $globalKey] as $key) {
                if (RateLimiter::attempts($key) > 0) {
                    RateLimiter::decrement($key, 86400);
                }
            }
        };

        if ($workspaceHits > self::DOI_PER_WORKSPACE_ADDRESS_PER_DAY || $globalHits > self::DOI_PER_ADDRESS_PER_DAY) {
            $release();
            Log::info('Megerősítő levél címenkénti plafonon — a beiratkozás pending, levél nélkül.', ['contact' => $contact->uuid]);

            return OptInMailResult::Capped;
        }

        try {
            $result = app(SendMessage::class)([
                'channel' => 'transactional',
                'from_email' => $from,
                'from_name' => $list?->from_name,
                'to' => [$email],
                'subject' => (string) config('consent.confirmation.subject'),
                'text' => "Kérjük, erősítsd meg a feliratkozásod ezen a linken:\n\n".$url
                    ."\n\nHa nem te kérted, egyszerűen hagyd figyelmen kívül ezt a levelet — "
                    .'megerősítés nélkül nem küldünk semmit.',
                'html' => '<p>Kérjük, erősítsd meg a feliratkozásod:</p>'
                    .'<p><a href="'.e($url).'">Feliratkozás megerősítése</a></p>'
                    .'<p>Ha nem te kérted, egyszerűen hagyd figyelmen kívül ezt a levelet — '
                    .'megerősítés nélkül nem küldünk semmit.</p>',
                'idempotency_key' => 'optin:'.hash('sha256', $idempotencySeed),
            ]);
        } catch (\Throwable $e) {
            // Kivételnél sem ment ki levél: a foglalás felszabadul.
            $release();

            throw $e;
        }

        // A KAPU ÁLTAL ELUTASÍTOTT levél (pl. hitelesítetlen feladó-domain) és az idempotens
        // VISSZAJÁTSZÁS (review N2: új levél nem keletkezett) nem fogyasztja a keretet.
        if (! $result->decision->allowed || $result->replayed) {
            $release();
        }

        // Visszajátszásnál az EREDETI üzenet sorsa dönt, nem a mostani döntés: a link tokenje minden
        // hívásnál más, ezért az ismételt kulcs „más tartalom" elutasításként jön vissza — pedig a
        // levél kiment, a kérés nem maradt levél nélkül.
        if ($result->replayed) {
            return in_array($result->message->status, ['rejected', 'failed'], true) ? OptInMailResult::Rejected : OptInMailResult::AlreadySent;
        }

        return $result->decision->allowed ? OptInMailResult::Sent : OptInMailResult::Rejected;
    }

    /**
     * A LEVÉL NÉLKÜL maradt kérés jelölése (v1.12): csak függő consenten, csak egyszer (a plafont
     * ostromló beküldések nem írnak soronként új audit-sort), és csak akkor, ha az érintettnél NINCS
     * élő linkű levél. Különben egy idegen címmel bombázott áldozat — akinek három levél kiment, a
     * negyedik a plafonon elakadt — „levél nélkül maradtként" másnap újabbat kapna. Kiment levélnél a
     * jelölő törlődik.
     */
    private function mark(Consent $consent, OptInMailResult $result): void
    {
        if ($result->delivered()) {
            $consent->confirmation_missed_at = null;

            if ($result === OptInMailResult::Sent) {
                $consent->confirmation_sent_at = now();
            }
        } elseif (($consent->confirmation_missed_at === null || $consent->confirmation_missed_at->lt(now()->subDays(OptInResender::MAX_REQUEST_AGE_DAYS)))
            && $consent->status === 'pending'
            && $consent->revoked_at === null
            && ! $this->hasLiveMail($consent)) {
            $consent->confirmation_missed_at = now();
        }

        if ($consent->isDirty()) {
            $consent->save();
        }
    }

    /** Ment-e ki megerősítő levél, amelynek a linkje még él. */
    private function hasLiveMail(Consent $consent): bool
    {
        return $consent->confirmation_sent_at !== null
            && $consent->confirmation_sent_at->gt(now()->subHours($this->tokens->ttlHours()));
    }
}
