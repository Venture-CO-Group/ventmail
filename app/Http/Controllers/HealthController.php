<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Modules\SuperAdmin\Services\ClusterHealth;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * `/health` — a függőségek ítélete a Venture-család közös health-formátumában
 * (`application/health+json`, a ventHub olvassa): `status` `pass`/`warn`/`fail`, a kiadás
 * címkéje `version`-ként, és komponensenként egy bejegyzés a `checks` alatt. `fail` → 503.
 *
 * A FORRÁS a SuperAdmin `ClusterHealth`-e (86. kritérium) — ugyanaz a mérés, de CSAK az
 * állapot-szó megy ki: se késleltetés, se sor-mélység, se host, se kivétel. Megfeleltetés:
 * `healthy` → `pass`; `degraded` és `unknown` → `warn` (a nem tudás nem kiesés); `down` →
 * `fail`; `disabled` → a komponens kimarad. KIVÉTEL az adatbázis és a Redis: az ő próbájuk
 * csak akkor dob, ha nem érhetők el, tehát ott az `unknown` is `fail`.
 *
 * Ami NEM megy ki: az IP-pool (a karanténos IP-k aránya üzemeltetési topológia, a riport
 * kapuja épp ezt védi), és a nem beállított kereső (nem függősége ennek a telepítésnek).
 *
 * Az ítélet 10 másodpercig gyorsítótárazott: egy kérés-áradat nem ér el függőséget (a
 * Postal-próba hálózati hívás). Ha épp a gyorsítótár áll, minden hívás újraszámol.
 */
final class HealthController
{
    public const CACHE_KEY = 'ventmail:health';

    private const TTL_SECONDS = 10;

    /** ClusterHealth-név => [kimenő név, componentType] */
    private const COMPONENTS = [
        'database' => ['database', 'datastore'],
        'redis' => ['cache', 'datastore'],
        'queue' => ['queue', 'component'],
        'sending_driver' => ['sending', 'component'],
        'search' => ['search', 'datastore'],
        'inbound_mx' => ['inbound', 'component'],
    ];

    /** Ezek próbája csak elérhetetlenségnél dob: az `unknown` itt kiesés. */
    private const UNREACHABLE_IS_DOWN = ['database', 'redis'];

    public function __invoke(ClusterHealth $health, CacheFactory $cache): JsonResponse
    {
        $verdict = null;

        try {
            $cached = $cache->store()->get(self::CACHE_KEY);
            $verdict = is_array($cached) ? $cached : null;
        } catch (Throwable) {
            // A gyorsítótár maga is komponens: az ítélete lent jön.
        }

        if ($verdict === null) {
            $verdict = $this->verdict($health->statuses());

            try {
                $cache->store()->put(self::CACHE_KEY, $verdict, self::TTL_SECONDS);
            } catch (Throwable) {
                // Már benne van a `cache` komponens `fail`-jében.
            }
        }

        // `dev`: címke nélkül épített kép — nincs kiadás.
        $version = (string) config('app.version', 'dev');

        return new JsonResponse([
            'status' => $verdict['status'],
            'version' => $version === '' || $version === 'dev' ? null : $version,
            'checks' => $verdict['checks'],
        ], $verdict['status'] === 'fail' ? 503 : 200, [
            'Content-Type' => 'application/health+json',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @param  array<string, string>  $statuses
     * @return array{status: string, checks: array<string, list<array{status: string, componentType: string}>>}
     */
    private function verdict(array $statuses): array
    {
        $checks = [];

        foreach (self::COMPONENTS as $source => [$name, $type]) {
            $status = $statuses[$source] ?? ClusterHealth::UNKNOWN;

            if ($status === ClusterHealth::DISABLED || ($source === 'search' && ! $this->searchConfigured())) {
                continue;
            }

            $checks[$name] = [[
                'status' => match ($status) {
                    ClusterHealth::HEALTHY => 'pass',
                    ClusterHealth::DOWN => 'fail',
                    ClusterHealth::UNKNOWN => in_array($source, self::UNREACHABLE_IS_DOWN, true) ? 'fail' : 'warn',
                    default => 'warn',
                },
                'componentType' => $type,
            ]];
        }

        $all = array_map(static fn (array $entries): string => $entries[0]['status'], $checks);

        return [
            'status' => match (true) {
                in_array('fail', $all, true) => 'fail',
                in_array('warn', $all, true) => 'warn',
                default => 'pass',
            },
            'checks' => $checks,
        ];
    }

    private function searchConfigured(): bool
    {
        return config('scout.driver') === 'meilisearch' && (string) config('scout.meilisearch.host') !== '';
    }
}
