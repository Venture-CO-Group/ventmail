<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Contracts\SsoDirectory;
use App\Modules\Identity\Data\SsoRecipient;
use App\Modules\Identity\Exceptions\SsoDirectoryUnavailable;
use App\Modules\VentSec\Support\SecureUrl;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A ventSSO Admin API mint címtár (`HUB_MESSAGES_DIRECTORY=ventsso`).
 *
 * Két olvasás, mindkettő a ventSSO auditjába kerül (a user-olvasás a user id-jével):
 * 1. `GET /organizations/{org}` (`admin:orgs:read`) — az alany a szervezet AKTÍV tagja-e;
 * 2. `GET /users/{sub}` (`admin:users:read`) — a cím, a megerősítettség, a tiltás és a nyelv.
 * A második csak akkor megy ki, ha az első rendben van. Semmit nem tárolunk: a cím a levél
 * címzettje lesz, máshová nem kerül. A token client_credentials, titkosítva cache-elve,
 * 60 másodperccel a lejárat előtt eldobva; 401-nél azonnal.
 */
final class VentSsoDirectory implements SsoDirectory
{
    private const SAFETY_MARGIN = 60;

    /** ventSSO id: számjegyek (a `sub` a user id-je), de a szerződés stringet ad — csak biztonságos karakterek. */
    private const ID = '/^[A-Za-z0-9_-]{1,64}$/';

    public function resolve(string $organizationId, string $subject): ?SsoRecipient
    {
        // Az id az URL ÚTVONALÁBA kerül: `../`, `?`, `#` egy másik Admin API végpontot érne el.
        if (preg_match(self::ID, $organizationId) !== 1 || preg_match(self::ID, $subject) !== 1) {
            return null;
        }

        $base = rtrim((string) config('hub_messages.ventsso.admin_api_url'), '/');

        if ($base === '' || ! SecureUrl::ok($base)) {
            throw new SsoDirectoryUnavailable('A ventSSO Admin API URL-je hiányzik vagy nem https.');
        }

        $organization = $this->get($base.'/organizations/'.rawurlencode($organizationId));

        if ($organization === null || ! $this->isActiveMember($organization, $subject)) {
            return null;
        }

        $user = $this->get($base.'/users/'.rawurlencode($subject));

        if ($user === null || ($user['disabled'] ?? true) !== false || ($user['email_verified'] ?? false) !== true) {
            return null;
        }

        $email = $user['email'] ?? null;

        if (! is_string($email) || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $locale = $user['locale'] ?? null;

        return new SsoRecipient($email, is_string($locale) && preg_match('/^[a-z]{2}$/', $locale) === 1 ? $locale : null);
    }

    /** @param array<string, mixed> $organization */
    private function isActiveMember(array $organization, string $subject): bool
    {
        foreach ((array) ($organization['members'] ?? []) as $member) {
            if (is_array($member) && (string) ($member['user_id'] ?? '') === $subject) {
                return ($member['status'] ?? null) === 'active';
            }
        }

        return false;
    }

    /**
     * A `data` objektum, `null` a ventSSO saját 404-ére (nincs ilyen / törölt), kivétel minden másra.
     *
     * @return array<string, mixed>|null
     */
    private function get(string $url): ?array
    {
        $token = $this->token();

        try {
            $response = Http::withToken($token)->acceptJson()
                ->timeout((int) config('hub_messages.ventsso.timeout', 5))->connectTimeout(3)
                ->withOptions(['allow_redirects' => false])
                ->get($url);
        } catch (Throwable $e) {
            Log::warning('hub_messages.directory.request_failed', ['error' => $e::class]);

            throw new SsoDirectoryUnavailable('A ventSSO nem válaszolt.', previous: $e);
        }

        if ($response->status() === 401) {
            $this->forget();
        }

        if ($response->status() === 404) {
            if ($this->isAdminApiNotFound($response, $url)) {
                return null;
            }

            // Bármely más 404 (rossz `VENTSSO_ADMIN_API_URL`, proxy/edge, ismeretlen útvonal) a MI
            // konfigurációnk vagy az út hibája, nem „nincs ilyen ember": átmeneti, a ventHub újrapróbál.
            Log::warning('hub_messages.directory.unexpected_not_found');

            throw new SsoDirectoryUnavailable('A ventSSO 404-e nem az Admin API „nincs ilyen" válasza.');
        }

        $data = $response->successful() ? $response->json('data') : null;

        if (! is_array($data)) {
            Log::warning('hub_messages.directory.rejected', ['status' => $response->status()]);

            throw new SsoDirectoryUnavailable("A ventSSO {$response->status()}-t adott.");
        }

        return $data;
    }

    /**
     * A ventSSO Admin API SAJÁT „nincs ilyen" válasza (`docs/integration/admin-api.yaml`):
     * - `{"error":"not_found"}` — `GET /users/{id}` és a szolgáltatás-végpontok;
     * - `GET /organizations/{organization}` route-model bindinggal dolgozik, a hiánya a Laravel
     *   JSON 404-e: `{"message":"No query results for model [App\\Models\\Organization] …"}`.
     */
    private function isAdminApiNotFound(Response $response, string $url): bool
    {
        $body = $response->json();

        if (! is_array($body)) {
            return false;
        }

        if (($body['error'] ?? null) === 'not_found') {
            return true;
        }

        $message = $body['message'] ?? null;

        return str_contains($url, '/organizations/')
            && is_string($message)
            && str_starts_with($message, 'No query results for model [App\\Models\\Organization]');
    }

    private function token(): string
    {
        $clientId = (string) config('hub_messages.ventsso.client_id');
        $secret = (string) config('hub_messages.ventsso.client_secret');

        if ($clientId === '' || $secret === '') {
            throw new SsoDirectoryUnavailable('A ventSSO címtár-kulcs nincs beállítva.');
        }

        $cached = $this->cached();

        if ($cached !== null) {
            return $cached;
        }

        $url = $this->tokenUrl();

        if ($url === null || ! SecureUrl::ok($url)) {
            throw new SsoDirectoryUnavailable('A ventSSO token-végpont nem használható.');
        }

        try {
            $response = Http::asForm()->withBasicAuth($clientId, $secret)->acceptJson()
                ->timeout(10)->connectTimeout(5)
                ->withOptions(['allow_redirects' => false])
                ->post($url, array_filter([
                    'grant_type' => 'client_credentials',
                    'scope' => (string) config('hub_messages.ventsso.scope'),
                    'resource' => (string) config('hub_messages.ventsso.admin_api_url'),
                ], fn (string $value) => $value !== ''));
        } catch (Throwable $e) {
            Log::warning('hub_messages.directory.token_failed', ['error' => $e::class]);

            throw new SsoDirectoryUnavailable('A ventSSO token-kérés nem sikerült.', previous: $e);
        }

        $token = $this->accessToken($response);

        if ($token === null) {
            Log::warning('hub_messages.directory.token_rejected', ['status' => $response->status()]);

            throw new SsoDirectoryUnavailable('A ventSSO nem adott tokent.');
        }

        $ttl = (is_numeric($response->json('expires_in')) ? (int) $response->json('expires_in') : 0) - self::SAFETY_MARGIN;

        if ($ttl > 0) {
            Cache::put($this->cacheKey(), Crypt::encryptString($token), $ttl);
        }

        return $token;
    }

    private function accessToken(Response $response): ?string
    {
        $token = $response->successful() ? $response->json('access_token') : null;

        return is_string($token) && $token !== '' ? $token : null;
    }

    private function tokenUrl(): ?string
    {
        $configured = (string) config('hub_messages.ventsso.token_url');

        if ($configured !== '') {
            return $configured;
        }

        try {
            return (string) (app(OidcDiscovery::class)->document()['token_endpoint'] ?? '') ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    private function cached(): ?string
    {
        $sealed = Cache::get($this->cacheKey());

        if (! is_string($sealed)) {
            return null;
        }

        try {
            return Crypt::decryptString($sealed);
        } catch (DecryptException) {
            return null;
        }
    }

    private function forget(): void
    {
        Cache::forget($this->cacheKey());
    }

    private function cacheKey(): string
    {
        // A kliens és a scope a kulcsban: másik kulcs (vagy szűkebb scope) sosem kapja meg ezt a tokent.
        return 'hub-messages:directory-token:'.hash('sha256', config('hub_messages.ventsso.client_id').'|'.config('hub_messages.ventsso.scope').'|'.config('hub_messages.ventsso.admin_api_url'));
    }
}
