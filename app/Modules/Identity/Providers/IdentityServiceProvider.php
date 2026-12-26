<?php

declare(strict_types=1);

namespace App\Modules\Identity\Providers;

use App\Modules\Identity\Contracts\SsoDirectory;
use App\Modules\Identity\Services\NullSsoDirectory;
use App\Modules\Identity\Services\VentSsoDirectory;
use App\Modules\Support\ModuleServiceProvider;
use InvalidArgumentException;
use RuntimeException;

/**
 * Identity modul — ventSSO OIDC kliens: login-callback, token-verifikáció, szerep-leképezés.
 * Jelszót SOHA nem kezel (golden rule 1).
 */
final class IdentityServiceProvider extends ModuleServiceProvider
{
    /**
     * A `/auth/*` útvonalak természetüknél fogva hitelesítés ELŐTTIEK: itt még nincs user
     * és nincs workspace-kontextus. Ez az EGYETLEN modul, amely ezt a kivételt kapja.
     */
    protected bool $routesPrecedeAuthentication = true;

    /** Hitelesítetlen végpont: IP-alapú limit a session- és IdP-terhelés ellen. */
    protected array $webMiddleware = ['throttle:oidc'];

    public function register(): void
    {
        // A ventHub értesítő leveleinek címzett-feloldója (HUB_MESSAGES_DIRECTORY = none | ventsso).
        $this->app->bind(SsoDirectory::class, fn ($app) => match (self::directoryDriver()) {
            'ventsso' => $app->make(VentSsoDirectory::class),
            default => $app->make(NullSsoDirectory::class),
        });
    }

    protected function bootModule(): void
    {
        self::directoryDriver();
    }

    /**
     * FAIL-CLOSED kapcsoló: ismeretlen érték hiba; élesben/stagingen a hiányos `ventsso`
     * konfiguráció boot-hiba (különben minden értesítő levél némán 503-at kapna).
     */
    public static function directoryDriver(): string
    {
        $driver = (string) config('hub_messages.directory');

        if (! in_array($driver, ['none', 'ventsso'], true)) {
            throw new InvalidArgumentException("Ismeretlen HUB_MESSAGES_DIRECTORY: „{$driver}\" (none | ventsso).");
        }

        if ($driver === 'ventsso' && app()->environment('production', 'staging')) {
            $missing = array_keys(array_filter([
                'VENTSSO_ADMIN_API_URL' => config('hub_messages.ventsso.admin_api_url'),
                'VENTSSO_DIRECTORY_CLIENT_ID' => config('hub_messages.ventsso.client_id'),
                'VENTSSO_DIRECTORY_CLIENT_SECRET' => config('hub_messages.ventsso.client_secret'),
            ], fn ($value) => (string) $value === ''));

            if ($missing !== []) {
                throw new RuntimeException('HUB_MESSAGES_DIRECTORY=ventsso, de hiányzik: '.implode(', ', $missing));
            }
        }

        return $driver;
    }
}
