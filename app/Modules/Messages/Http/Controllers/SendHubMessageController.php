<?php

declare(strict_types=1);

namespace App\Modules\Messages\Http\Controllers;

use App\Modules\Api\Support\ApiError;
use App\Modules\Audit\Services\KeyedHash;
use App\Modules\Identity\Contracts\SsoDirectory;
use App\Modules\Identity\Exceptions\SsoDirectoryUnavailable;
use App\Modules\Identity\Models\ApiKey;
use App\Modules\Sending\Actions\SendMessage;
use App\Modules\Sending\Enums\Channel;
use App\Modules\Sending\Gate\GateReason;
use App\Modules\Sending\Gate\Gates\DomainVerifiedGate;
use App\Modules\Sending\Models\Message;
use App\Modules\StoredTemplates\Models\StoredTemplate;
use App\Modules\StoredTemplates\Models\StoredTemplateVersion;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

/**
 * `POST /v1/hub/messages` — a ventHub személyes értesítő levele EGY ventSSO alanynak.
 *
 * A ventHub címet soha nem küld és nem tárol (az ő szerződése: `docs/integrations/
 * ventmail-notifications-api.md` a ventHub repóban). Ez a végpont egy ADAPTER a meglévő
 * küldési út elé: feloldja az alanyt (szervezeti tagság + megerősített cím + nyelv) a ventSSO
 * címtárból, kiválasztja a tárolt `venthub-notification-<nyelv>` sablont, a kérés `data`-ját
 * `t:variables`-be teszi (titkosítva vár, a küldés után törlődik, eseménybe/webhookba nem kerül),
 * és a `SendMessage` actionnek adja — a PreSendGate (domain, suppression, kvóta, rate-limit,
 * címkockázat) és az idempotencia ugyanaz, mint a `/v1/messages`-en.
 *
 * Válaszok a ventHub újrapróbálási szabálya szerint: 202 = elfogadva; 429/5xx = újrapróbálható
 * (címtár nem elérhető, sablon nincs importálva, átmeneti kapu-döntés); minden más 4xx végleges
 * (ismeretlen alany, tiltott cím, rossz kérés) — a ventHub eldobja és tartalom nélkül naplózza.
 *
 * Biztonság (1.8.1): a végpont BÁRKINEK ír, akit a ventSSO felold, ezért
 * - csak a `HUB_MESSAGES_WORKSPACES` workspace-ek kulcsai hívhatják (üres = senki), és a
 *   `messages:send:sso` scope-ot csak az ops CLI adja ki;
 * - a feladó-domain hitelesítését a címtár-hívás ELŐTT nézzük: egy elutasított sorba se kerüljön
 *   feloldott cím;
 * - a feloldás eredménye nem szivároghat (tagság-orákulum): az idempotencia-ütközést/visszajátszást
 *   és a személyenkénti keretet a feloldás ELŐTT döntjük el, a címzett-függő végleges kapu-okok
 *   pedig ugyanazt a 422 RECIPIENT_UNRESOLVABLE választ adják, mint az ismeretlen alany.
 */
final class SendHubMessageController
{
    /** ventSSO id-k: az URL útvonalába kerülnek a ventSSO felé — csak biztonságos karakterek. */
    private const ID = 'regex:/^[A-Za-z0-9_-]{1,64}$/';

    public function __invoke(Request $request, SendMessage $send, SsoDirectory $directory): JsonResponse
    {
        /** @var ApiKey $apiKey */
        $apiKey = $request->attributes->get('api_key');

        // Csak a listázott (belső) workspace-ek kulcsai: fail-closed, MINDEN más ellenőrzés és a
        // címtár ELŐTT. Egy ügyfél-workspace saját `venthub-notification-*` sablonnal sem jut tovább.
        if (! $this->workspaceAllowed($apiKey)) {
            return ApiError::response('WORKSPACE_NOT_ALLOWED', 'Ennek a workspace-nek a kulcsai nem küldhetnek ventHub értesítő levelet (HUB_MESSAGES_WORKSPACES).', 403);
        }

        // A levél MINDIG tranzakciós. Az `api.channel` a kérés `o:channel`-jét nézi — egy csak
        // marketingre kiadott kulcs `o:channel=marketing`-gel átjutna rajta, ezért itt a kulcsnak
        // a TÉNYLEGES csatornára kell jogot adnia (a middleware-rel azonos hibakód).
        if (! $apiKey->mayUseChannel(Channel::Transactional->value)) {
            return ApiError::response('CHANNEL_NOT_ALLOWED', 'Ez a kulcs nem küldhet a transactional csatornán; a ventHub értesítő levele mindig tranzakciós.', 403);
        }

        $validator = Validator::make($request->all(), [
            'organization' => ['required', 'string', self::ID],
            'to' => ['required', 'array:sso_subject'],
            'to.sso_subject' => ['required', 'string', self::ID],
            'template' => ['required', 'string', 'max:64'],
            'data' => ['required', 'array'],
            'data.app' => ['required', 'string', 'regex:/^[a-z0-9_-]{1,32}$/'],
            'data.category' => ['nullable', 'string', 'regex:/^[a-z0-9_-]{1,32}$/'],
            'data.title' => ['required', 'string', 'max:200'],
            'data.body' => ['nullable', 'string', 'max:2000'],
            'data.action_url' => ['nullable', 'string', 'max:2048'],
            'data.action_label' => ['nullable', 'string', 'max:80'],
            'data.inbox_url' => ['required', 'string', 'max:2048'],
        ]);

        if ($validator->fails()) {
            // Csak a mező NEVE megy vissza, az értéke nem (a cím, ha valaki azt küldené, nem visszhangzik).
            return ApiError::badRequest('VALIDATION_ERROR', 'Érvénytelen mező(k): '.implode(', ', array_keys($validator->errors()->toArray())));
        }

        $input = $validator->validated();
        $data = $input['data'];

        // A kérés sablon-NEVE a ventHub szerződése; a tárolt sablon nevét mi választjuk (allowlist).
        $prefix = ((array) config('hub_messages.templates'))[$input['template']] ?? null;

        if (! is_string($prefix)) {
            return ApiError::badRequest('UNKNOWN_TEMPLATE', "Ezen a végponton nem küldhető sablon: {$input['template']}");
        }

        $inboxUrl = $this->allowedLink((string) $data['inbox_url']);

        if ($inboxUrl === null) {
            return ApiError::rejected('LINK_NOT_ALLOWED', 'Az `inbox_url` csak https lehet, engedélyezett hoszton (HUB_MESSAGES_LINK_HOSTS).');
        }

        // A sablon a kulcs SAJÁT workspace-éből (global scope): előbb, hogy egy be nem kötött
        // workspace a ventSSO-t se terhelje. Hiánya a mi beállításunk hibája → újrapróbálható.
        if ($this->template($prefix, (string) config('hub_messages.fallback_locale', 'en')) === null) {
            Log::warning('hub_messages.template_missing', ['template' => $prefix, 'workspace_id' => $apiKey->workspace_id]);

            return ApiError::response('UNKNOWN_TEMPLATE', "A(z) {$prefix} sablonkészlet nincs importálva ebben a workspace-ben (ventmail:templates:import <workspace> venthub).", 503)
                ->header('Retry-After', '300');
        }

        // A feladó-domain a kulcs workspace-ében VERIFIKÁLT-e — a kapu SAJÁT ellenőrzésével, a címtár
        // ELŐTT. Különben a feloldott cím egy DOMAIN_UNVERIFIED-del elutasított `Message` sorba
        // kerülne (napló UI/API). Ez a mi beállításunk hibája → újrapróbálható 503.
        if (! (new DomainVerifiedGate)->check((new Message)->forceFill(['from_email' => (string) config('hub_messages.from_email')]))->passed) {
            Log::warning('hub_messages.sender_domain_unverified', ['workspace_id' => $apiKey->workspace_id]);

            return ApiError::response('SENDER_DOMAIN_UNVERIFIED', 'A feladó (HUB_MESSAGES_FROM) domainje ebben a workspace-ben nincs hitelesítve.', 503)
                ->header('Retry-After', '300');
        }

        $idempotencyKey = (string) $request->attributes->get('idempotency_key');
        $requestHash = KeyedHash::of('hub_request', self::canonical($input, $apiKey));

        // Idempotencia a feloldás ELŐTT: a visszajátszás és a 409 nem függhet attól, hogy az alany
        // feloldható-e (különben a 409 vs 422 elárulná a tagságot), és a címtárat sem terheli.
        $existing = Message::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing !== null) {
            $stored = $existing->options['hub_request'] ?? null;

            // Más kérés (más alany/szöveg) vagy egy NEM e végponton létrejött levél kulcsa: 409.
            // (Az 1.8.0-s, lenyomat nélküli sorok kulcsa is ide esik — a levél már kiment.)
            if (! is_string($stored) || ! KeyedHash::matches('hub_request', self::canonical($input, $apiKey), $stored)) {
                return ApiError::response(GateReason::IdempotencyKeyReused->value, 'Ezt az Idempotency-Key-t már MÁS értesítéshez használtad.', 409);
            }

            return $this->respond($existing, $existing->status === 'queued'
                ? GateReason::InProgress->value
                : ($existing->status === 'rejected' ? (string) $existing->reason : null));
        }

        // Személyenkénti keret: ATOMI foglalás a feloldás ELŐTT (increment, majd ellenőrzés — nincs
        // check-then-hit verseny), és MINDEN alanyra ugyanúgy: az ismeretlen alany is fogy, így a
        // 429 sem árul el tagságot. A visszajátszás fent már válaszolt, nem fogyaszt.
        $limiter = 'hub-messages:'.$apiKey->workspace_id.':'.hash('sha256', (string) $input['to']['sso_subject']);
        $perHour = max(1, (int) config('hub_messages.per_recipient_per_hour', 60));

        if (RateLimiter::increment($limiter, 3600) > $perHour) {
            RateLimiter::decrement($limiter, 3600);

            return ApiError::response(GateReason::RateLimited->value, 'Ennek a címzettnek ebben az órában már elég értesítő levél ment.', 429)
                ->header('Retry-After', (string) max(1, RateLimiter::availableIn($limiter)));
        }

        try {
            $recipient = $directory->resolve((string) $input['organization'], (string) $input['to']['sso_subject']);
        } catch (SsoDirectoryUnavailable) {
            // A kiesés nem a hívó hibája: a foglalás visszajár, az újrapróbálás ne fogyassza a keretet.
            RateLimiter::decrement($limiter, 3600);

            return ApiError::response('DIRECTORY_UNAVAILABLE', 'A címzettet most nem tudjuk feloldani (ventSSO). Próbáld újra ugyanazzal az Idempotency-Key-jel.', 503)
                ->header('Retry-After', '30');
        }

        if ($recipient === null) {
            return self::unresolvable();
        }

        $locale = in_array($recipient->locale, (array) config('hub_messages.locales'), true)
            ? (string) $recipient->locale
            : (string) config('hub_messages.fallback_locale', 'en');
        $version = $this->template($prefix, $locale) ?? $this->template($prefix, (string) config('hub_messages.fallback_locale', 'en'));

        $actionUrl = isset($data['action_url']) ? $this->allowedLink((string) $data['action_url']) : null;

        $result = $send([
            'channel' => Channel::Transactional->value,
            'from_email' => (string) config('hub_messages.from_email'),
            'from_name' => (string) config('hub_messages.from_name'),
            'subject' => $version->subject,
            'to' => [$recipient->email],
            // Az idempotencia-ujjlenyomat a KÉRÉST fedi (sablon-név + t:variables), nem a feloldott törzset.
            'template' => $prefix.'-'.$locale,
            'html' => $version->body,
            'text' => $version->body_text,
            'tags' => [],
            // Csak azonosító jellegű, nem személyes adat: visszajön az eseményben (trace-hez).
            'variables' => array_filter(['hub_app' => $data['app'], 'hub_category' => $data['category'] ?? null], fn ($v) => $v !== null),
            'render_variables' => [
                'app_name' => (string) (config('hub_messages.app_names')[$data['app']] ?? $data['app']),
                'title' => self::line((string) $data['title']),
                'body' => isset($data['body']) ? self::text((string) $data['body']) : null,
                'action_url' => $actionUrl,
                'action_label' => $actionUrl !== null && isset($data['action_label']) ? self::line((string) $data['action_label']) : null,
                'inbox_url' => $inboxUrl,
            ],
            'headers' => [],
            'options' => [
                'stored_template' => true,
                'subject_from_template' => $version->subject !== null,
                'tracking' => false,
                // A KÉRÉS kulcsolt lenyomata (alany, szervezet, sablon, data): a következő hívás
                // ugyanazzal a kulccsal ebből dönt replay/409 között — feloldás nélkül.
                'hub_request' => $requestHash,
            ],
            'deliverytime' => null,
            'testmode' => $apiKey->testmode === true,
            'ip_pool_id' => null,
            'idempotency_key' => $idempotencyKey,
            'attachments' => [],
        ]);

        $reason = $result->decision->allowed ? null : (string) $result->decision->reason;

        // A foglalás csak akkor marad, ha új levél született és nem átmeneti okból állt meg: a
        // versenyt vesztett hívás (replay) és az újrapróbálandó elutasítás nem fogyaszt.
        if ($result->replayed || ($reason !== null && self::isTransient($reason))) {
            RateLimiter::decrement($limiter, 3600);
        }

        return $this->respond($result->message, $reason);
    }

    /** A válasz egy (új vagy visszajátszott) levél döntéséből; `null` ok = elfogadva. */
    private function respond(Message $message, ?string $reason): JsonResponse
    {
        if ($reason === null) {
            return response()->json(['id' => $message->uuid, 'status' => $message->status], 202);
        }

        if ($reason === GateReason::IdempotencyKeyReused->value) {
            return ApiError::response($reason, 'Ezt az Idempotency-Key-t már MÁS értesítéshez használtad.', 409);
        }

        // Átmeneti ok (a párhuzamos hívás döntése még nincs meg, kvóta, éles küldési mód, kapu-hiba):
        // a ventHub csak a 429-et és az 5xx-et próbálja újra — ezért nem 409/422. Ezek megmaradnak
        // akkor is, ha a feloldás után születtek: a ventHubnak újra kell próbálnia őket, és a
        // végpontot csak a `HUB_MESSAGES_WORKSPACES` (belső) kulcsai érik el. (A SENDING_RESTRICTED
        // a feloldott címtől függ — allowlist-módban egy belső hívó ebből látja, hogy van cím;
        // ezt a kockázatot a workspace-allowlist szűkíti.)
        if (self::isTransient($reason)) {
            $status = in_array($reason, [GateReason::RateLimited->value, GateReason::QuotaExceeded->value], true) ? 429 : 503;

            return ApiError::response($reason, $this->explain($reason), $status, ['id' => $message->uuid])
                ->header('Retry-After', $reason === GateReason::InProgress->value ? '1' : '60');
        }

        // Minden VÉGLEGES kapu-ok itt a feloldott CÍMZETTRŐL szól (SUPPRESSED, VALIDATION_RISK,
        // INVALID_REQUEST — a feladó, a sablon és a csatorna a miénk, a domaint fent ellenőriztük):
        // pontosan ugyanaz a törzs, mint az ismeretlen alanyé, `id` nélkül. A pontos ok a naplóban.
        return self::unresolvable();
    }

    private static function unresolvable(): JsonResponse
    {
        // EGY válasz minden okra (nincs ilyen ember, nem tag, tiltott fiók, nem megerősített cím,
        // letiltott/kockázatos cím): a végpont nem mondja meg, létezik-e valaki. Nincs `details`.
        return ApiError::rejected('RECIPIENT_UNRESOLVABLE', 'Ennek a címzettnek nem küldhető értesítő levél.');
    }

    private static function isTransient(string $reason): bool
    {
        return $reason === GateReason::InProgress->value || GateReason::tryFrom($reason)?->isTransient() === true;
    }

    private function workspaceAllowed(ApiKey $apiKey): bool
    {
        $allowed = (array) config('hub_messages.workspaces', []);

        if ($allowed === []) {
            return false;
        }

        $slug = Workspace::query()->whereKey($apiKey->workspace_id)->value('slug');

        return is_string($slug) && in_array(strtolower($slug), $allowed, true);
    }

    /**
     * A kérés kanonikus alakja a lenyomathoz: ami a levelet meghatározza (szervezet, alany, sablon,
     * data, testmode) — a kulcsok sorrendje nem számít.
     *
     * @param  array<string, mixed>  $input
     */
    private static function canonical(array $input, ApiKey $apiKey): string
    {
        $data = (array) $input['data'];
        ksort($data);

        return (string) json_encode([
            'organization' => (string) $input['organization'],
            'subject' => (string) $input['to']['sso_subject'],
            'template' => (string) $input['template'],
            'data' => $data,
            'testmode' => $apiKey->testmode === true,
        ], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function template(string $prefix, string $locale): ?StoredTemplateVersion
    {
        return StoredTemplate::query()->where('name', $prefix.'-'.$locale)->first()?->activeVersion();
    }

    /**
     * A link csak akkor marad, ha egyértelmű alakú https URL egy engedélyezett hoszton (vagy
     * aldomainjén). Szigorúbb, mint a `parse_url`: a böngésző (WHATWG) és a PHP mást ért a `\`,
     * a `@` és a %-escape-elt hoszt alatt — ezeket egyszerűen nem fogadjuk el.
     */
    private function allowedLink(string $url): ?string
    {
        if (preg_match('~^https://([a-z0-9-]+(?:\.[a-z0-9-]+)+)(?::443)?(?:[/?#][^\s\\\\]*)?$~', $url, $m) !== 1
            || str_contains($url, '@') || stripos($url, '%5c') !== false || preg_match('/[\x00-\x1f\x7f]/', $url) === 1) {
            return null;
        }

        foreach ((array) config('hub_messages.link_hosts') as $host) {
            $host = strtolower((string) $host);

            if ($host !== '' && ($m[1] === $host || str_ends_with($m[1], '.'.$host))) {
                return $url;
            }
        }

        return null;
    }

    /** Egysoros sima szöveg: a vezérlőkarakter (sortörés is) szóköz — a tárgyba is kerülhet. */
    private static function line(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F\x{2028}\x{2029}]+/u', ' ', $value));
    }

    /** Többsoros sima szöveg: a sortörés marad, minden más vezérlőkarakter szóköz. */
    private static function text(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);

        return trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $value));
    }

    private function explain(string $reason): string
    {
        $key = 'ventmail.gate.'.strtolower($reason);

        return (string) (Lang::has($key) ? __($key) : __('ventmail.gate.rejected'));
    }
}
