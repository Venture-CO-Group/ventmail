<?php

declare(strict_types=1);

use App\Modules\IpPools\Models\IpAddress;
use App\Modules\IpPools\Models\IpPool;
use App\Modules\IpPools\Services\IpPoolSelector;
use App\Modules\Sending\Models\Message;
use App\Modules\Sending\Services\SendPriority;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Services\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 | B1 · a PRIORITÁSOS tranzakciós levél nem éhezhet ki (2026-12-11 incidens).
 |
 | Élesben egy IP volt 50/nap kerettel; egy másik tenant riasztás-áradata (100–190/nap,
 | szintén `transactional` csatornán) reggelre elfogyasztotta a keretet, és a ventSSO
 | belépő-levelei `NO_SENDING_IP`-vel álltak. A csatorna itt NEM választ el (mindhárom
 | app `o:channel=transactional`-lal küld), ezért a különbség a WORKSPACE: a
 | `sending.priority.workspaces` listán lévő tenant tranzakciós levele az IP napi
 | keretének egy fenntartott szeletét (`reserve_percent`) is megkaphatja, a többi nem.
 */

beforeEach(function () {
    config(['sending.priority.workspaces' => ['venture'], 'sending.priority.reserve_percent' => 30]);

    $this->priority = Workspace::factory()->create(['slug' => 'venture']);
    $this->bulk = Workspace::factory()->create(['slug' => 'riaszto']);

    $this->pool = IpPool::onPlatform(fn () => IpPool::create(['name' => 'tx', 'type' => 'shared', 'channel' => 'transactional']));
    $this->ip = IpAddress::create([
        'ip_pool_id' => $this->pool->getKey(),
        'address' => '203.0.113.77',
        'daily_limit' => 10,
        'status' => 'active',
        'warmup_state' => 'warm',
    ]);
});

function reserveMessage(Workspace $workspace, string $channel = 'transactional'): Message
{
    app(WorkspaceContext::class)->set($workspace);

    return Message::create([
        'channel' => $channel,
        'from_email' => 'no-reply@pelda.hu',
        'recipients' => ['cimzett@example.test'],
        'status' => 'accepted',
        'gate_decided_at' => now(),
        'options' => [],
    ]);
}

it('a prioritás a workspace-listából és a tranzakciós csatornából jön', function () {
    $priority = app(SendPriority::class);

    expect($priority->isPriority(reserveMessage($this->priority)))->toBeTrue();
    expect($priority->isPriority(reserveMessage($this->bulk)))->toBeFalse();
    // A marketing-osztály soha nem prioritásos — akkor sem, ha a tenant az.
    expect($priority->isPriority(reserveMessage($this->priority, 'campaign')))->toBeFalse();
});

it('a nem prioritásos forgalom a keret 70%-ánál megáll, a fenntartott 30% a prioritásosé', function () {
    $selector = app(IpPoolSelector::class);

    // 10-es keret, 30% fenntartva → a riasztó tenant 7 levelet kap.
    foreach (range(1, 7) as $i) {
        expect($selector->claim(reserveMessage($this->bulk)))->not->toBeNull();
    }

    expect($selector->claim(reserveMessage($this->bulk)))->toBeNull();

    // A ventSSO belépő-levele ugyanekkor még kimegy — a teljes keretig.
    foreach (range(1, 3) as $i) {
        expect($selector->claim(reserveMessage($this->priority)))->not->toBeNull();
    }

    expect($selector->claim(reserveMessage($this->priority)))->toBeNull();
    expect($this->ip->fresh()->sent_today)->toBe(10);
});

it('a fenntartott szelet nem PLAFON a prioritásosnak: a teljes keretet használhatja', function () {
    $selector = app(IpPoolSelector::class);

    foreach (range(1, 10) as $i) {
        expect($selector->claim(reserveMessage($this->priority)))->not->toBeNull();
    }

    expect($selector->claim(reserveMessage($this->priority)))->toBeNull();
});

it('kis keretnél a fenntartás lefelé kerekít — a nem prioritásos forgalom nem áll le teljesen', function () {
    $this->ip->forceFill(['daily_limit' => 2])->save();

    $selector = app(IpPoolSelector::class);

    expect($selector->claim(reserveMessage($this->bulk)))->not->toBeNull();
    expect($selector->claim(reserveMessage($this->bulk)))->not->toBeNull();
    expect($selector->claim(reserveMessage($this->bulk)))->toBeNull();
});

it('a select() is a fenntartást tükrözi — nem ígér IP-t, amit a claim() megtagadna', function () {
    $this->ip->forceFill(['sent_today' => 7, 'sent_on' => now()->toDateString()])->save();

    expect(app(IpPoolSelector::class)->select(reserveMessage($this->bulk)))->toBeNull();
    expect(app(IpPoolSelector::class)->select(reserveMessage($this->priority)))->not->toBeNull();
});
