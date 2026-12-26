<?php

declare(strict_types=1);

use App\Http\Controllers\HealthController;
use App\Modules\Sending\Contracts\SendingDriver;
use App\Modules\Sending\Data\DriverHealth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

/*
 | A Venture-család közös health-formátuma (a ventHub olvassa, application/health+json).
 |
 | `/up`: CSAK életjel (az edge blue/green próbája és a konténer-healthcheck) — függőséget
 | nem kérdez. `/health`: a függőségek ítélete komponensenként, `pass`/`warn`/`fail`; a
 | `fail` 503. A törzsben se hibaüzenet, se host, se verzió-részlet; az ítélet ~10 s-ig
 | gyorsítótárazott; hitelesítés, munkamenet, süti nincs.
 */

beforeEach(function (): void {
    Cache::forget(HealthController::CACHE_KEY);
    // A tesztkörnyezet alapja: a sor Horizonnal fut, a küldő driver él.
    config(['queue.default' => 'redis']);
    $this->app->instance(MasterSupervisorRepository::class, Mockery::mock(MasterSupervisorRepository::class, [
        'all' => [(object) ['name' => 'master', 'status' => 'running']],
    ]));
});

it('a /up a közös formátumban felel, függőség nélkül', function (): void {
    DB::listen(fn () => throw new RuntimeException('a /up nem kérdezhet adatbázist'));

    $response = $this->get('http://app.ventmail.app/up');

    $response->assertOk()->assertExactJson(['status' => 'pass']);
    expect($response->headers->get('Content-Type'))->toStartWith('application/health+json');
});

it('a /health a közös formátumot adja', function (): void {
    $response = $this->get('http://app.ventmail.app/health');

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toStartWith('application/health+json')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->json('status'))->toBeIn(['pass', 'warn'])
        ->and(array_keys($response->json()))->toBe(['status', 'version', 'checks'])
        ->and($response->json('version'))->toBeNull()
        ->and($response->json('checks.database.0'))->toBe(['status' => 'pass', 'componentType' => 'datastore'])
        ->and($response->json('checks.cache.0.componentType'))->toBe('datastore')
        ->and($response->json('checks.queue.0'))->toBe(['status' => 'pass', 'componentType' => 'component'])
        ->and($response->json('checks.sending.0'))->toBe(['status' => 'pass', 'componentType' => 'component']);

    foreach ($response->json('checks') as $name => $entries) {
        expect($entries)->toHaveCount(1)
            ->and(array_keys($entries[0]))->toBe(['status', 'componentType'])
            ->and($entries[0]['status'])->toBeIn(['pass', 'warn', 'fail']);
    }
});

it('a /health a kiadás címkéjét mondja verziónak', function (): void {
    config(['app.version' => 'v1.9.0']);

    $this->get('http://app.ventmail.app/health')->assertJsonPath('version', 'v1.9.0');
});

it('a /health és a /up nem nyit munkamenetet, sütit nem tesz', function (string $path): void {
    $response = $this->get('http://app.ventmail.app'.$path);

    expect($response->headers->getCookies())->toBe([]);
})->with(['/health', '/up']);

it('a /health hitelesítés nélkül, az api hoston is felel', function (): void {
    $this->get('http://api.ventmail.app/health')->assertOk();
});

it('a nem használt komponens nem jelenik meg: kikapcsolt MX-fogadó, nem beállított kereső, IP-pool soha', function (): void {
    config(['inbound.enabled' => false, 'scout.driver' => 'null', 'scout.meilisearch.host' => '']);

    $checks = $this->get('http://app.ventmail.app/health')->json('checks');

    expect($checks)->not->toHaveKey('inbound')
        ->and($checks)->not->toHaveKey('search')
        // A karanténos IP-k száma üzemeltetési topológia (a SuperAdmin-riport kapuzza).
        ->and($checks)->not->toHaveKey('ip_pool');
});

it('adatbázis nélkül 503, fail ítélettel, hibaüzenet nélkül', function (): void {
    config(['database.connections.pgsql.host' => '127.0.0.1', 'database.connections.pgsql.port' => 1]);
    DB::purge('pgsql');

    $response = $this->get('http://app.ventmail.app/health');

    $response->assertStatus(503)
        ->assertJsonPath('status', 'fail')
        ->assertJsonPath('checks.database.0.status', 'fail');
    expect($response->headers->get('Content-Type'))->toStartWith('application/health+json')
        ->and((string) $response->getContent())->not->toContain('SQLSTATE')->not->toContain('Exception')->not->toContain('127.0.0.1');
});

it('futó Horizon nélkül a sor fail, és a válasz 503 — a levél nem megy ki', function (): void {
    $this->app->instance(MasterSupervisorRepository::class, Mockery::mock(MasterSupervisorRepository::class, ['all' => []]));

    $this->get('http://app.ventmail.app/health')
        ->assertStatus(503)
        ->assertJsonPath('status', 'fail')
        ->assertJsonPath('checks.queue.0.status', 'fail');
});

it('a nem elérhető küldő driver fail, a részlet nem megy ki', function (): void {
    $this->app->instance(SendingDriver::class, Mockery::mock(SendingDriver::class, [
        'health' => new DriverHealth(healthy: false, detail: 'Postal nem válaszol: http://postal-tx-web:5000'),
    ]));

    $response = $this->get('http://app.ventmail.app/health');

    $response->assertStatus(503)->assertJsonPath('checks.sending.0.status', 'fail');
    expect((string) $response->getContent())->not->toContain('postal')->not->toContain('Postal');
});

it('a NEM megkérdezhető komponens warn, nem pass és nem fail', function (): void {
    $this->app->bind(SendingDriver::class, function (): never {
        throw new RuntimeException('a driver nem elérhető');
    });

    $response = $this->get('http://app.ventmail.app/health');

    $response->assertOk()->assertJsonPath('status', 'warn')->assertJsonPath('checks.sending.0.status', 'warn');
    expect((string) $response->getContent())->not->toContain('RuntimeException');
});

it('a beállított, de nem elérhető kereső warn (a küldést nem érinti)', function (): void {
    config(['scout.driver' => 'meilisearch', 'scout.meilisearch.host' => 'http://meili.internal:7700']);
    Cache::forget('cluster-health:search');
    Http::fake(['meili.internal:7700/*' => Http::response('', 503)]);

    $response = $this->get('http://app.ventmail.app/health');

    $response->assertOk()
        ->assertJsonPath('status', 'warn')
        ->assertJsonPath('checks.search.0', ['status' => 'warn', 'componentType' => 'datastore']);
    expect((string) $response->getContent())->not->toContain('meili.internal');
});

it('az ítéletet ~10 másodpercig gyorsítótárazza, nem kérdez újra', function (): void {
    $this->get('http://app.ventmail.app/health')->assertOk();

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $this->get('http://app.ventmail.app/health')->assertOk();
    $this->get('http://app.ventmail.app/health')->assertOk();

    expect($queries)->toBe(0);
});
