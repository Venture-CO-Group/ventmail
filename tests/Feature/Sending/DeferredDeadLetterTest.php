<?php

declare(strict_types=1);

use App\Modules\Domains\Models\Domain;
use App\Modules\Events\Models\MessageEvent;
use App\Modules\IpPools\Models\IpAddress;
use App\Modules\IpPools\Models\IpPool;
use App\Modules\Sending\Models\Message;
use App\Modules\Sending\Services\RetryPolicy;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Services\WorkspaceContext;
use App\Modules\Webhooks\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 | B2 · a halasztott levél NEM ragadhat örökre `deferred`-ben (2026-12-11 incidens).
 |
 | A `NO_SENDING_IP` (és a `DOMAIN_THROTTLED`) halasztás nem nézte a `RetryPolicy` plafonját:
 | a nyolcadik próba után az ütemező már nem vette elő a sort, a dispatcher pedig sosem
 | írt rá végleges állapotot. Élesben 200+ levél állt így, a küldő app pedig egyetlen
 | `failed` eseményt sem kapott — a hívó szemében a levél „még úton volt".
 */

beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    app(WorkspaceContext::class)->set($this->workspace);
    Domain::create(['name' => 'pelda.hu', 'status' => 'verified', 'verified_at' => now()]);

    // Elfogyott napi keret: minden próba `NO_SENDING_IP`.
    $pool = IpPool::create(['name' => 'kimerult', 'type' => 'shared']);
    IpAddress::create([
        'ip_pool_id' => $pool->getKey(),
        'address' => '203.0.113.90',
        'daily_limit' => 1,
        'sent_today' => 1,
        'sent_on' => now()->toDateString(),
        'status' => 'active',
    ]);
});

function deferredMessage(int $attempts, array $attributes = []): Message
{
    $message = Message::create(array_merge([
        'channel' => 'transactional',
        'from_email' => 'no-reply@pelda.hu',
        'recipients' => ['cimzett@example.test', 'masik@example.test'],
        'status' => 'deferred',
        'reason' => 'NO_SENDING_IP',
        'attempts' => $attempts,
        'next_attempt_at' => now()->subMinute(),
        'gate_decided_at' => now(),
        'options' => [],
    ], $attributes));

    return $message;
}

it('az utolsó engedett próba után a NO_SENDING_IP halasztás VÉGLEGES failed lesz, eseménnyel', function () {
    $max = app(RetryPolicy::class)->maxAttempts();
    $message = deferredMessage($max);

    test()->artisan('messages:dispatch-scheduled')->assertSuccessful();

    $fresh = $message->fresh();

    expect($fresh->status)->toBe('failed');
    expect($fresh->reason)->toBe('NO_SENDING_IP');
    expect($fresh->next_attempt_at)->toBeNull();

    // A küldő app (webhookon) MINDEN címzettről megtudja, hogy a levél nem ment ki.
    $failed = MessageEvent::query()->where('message_uuid', $message->uuid)->where('type', 'failed')->get();

    expect($failed->pluck('recipient')->sort()->values()->all())->toBe(['cimzett@example.test', 'masik@example.test']);
    expect($failed->first()->reason)->toBe('NO_SENDING_IP');
});

it('a plafon alatt a levél tovább vár — nem adjuk fel korán', function () {
    $message = deferredMessage(2);

    test()->artisan('messages:dispatch-scheduled')->assertSuccessful();

    $fresh = $message->fresh();

    expect($fresh->status)->toBe('deferred');
    expect($fresh->next_attempt_at)->not->toBeNull();
    expect(MessageEvent::query()->where('message_uuid', $message->uuid)->where('type', 'failed')->exists())->toBeFalse();
});

/*
 | Az egyszeri lezáró parancs: a MÁR beragadt sorok (a javítás előtti állapot).
 */

it('a lezáró parancs alapból DRY-RUN: számol, de nem ír', function () {
    $stuck = deferredMessage(9, ['next_attempt_at' => now()->subDays(3)]);
    $stuck->forceFill(['created_at' => now()->subDays(3)])->save();

    test()->artisan('messages:finalize-stuck-deferred')
        ->expectsOutputToContain('dry-run')
        ->assertSuccessful();

    expect($stuck->fresh()->status)->toBe('deferred');
    expect(MessageEvent::query()->where('type', 'failed')->exists())->toBeFalse();
});

it('--apply: a régi, beragadt sorok failed-re állnak eseménnyel; a friss és az élő újrapróba érintetlen', function () {
    $stuckOverCap = deferredMessage(9, ['next_attempt_at' => now()->subDays(3)]);
    $stuckNoNext = deferredMessage(3, ['next_attempt_at' => null]);
    $stillRetrying = deferredMessage(3, ['next_attempt_at' => now()->addMinutes(10)]);
    $recentStuck = deferredMessage(9);

    foreach ([$stuckOverCap, $stuckNoNext, $stillRetrying] as $message) {
        $message->forceFill(['created_at' => now()->subDays(3)])->save();
    }

    // Egy MÁSIK tenant beragadt sora is (a parancs tenantonként halad).
    $other = Workspace::factory()->create();
    app(WorkspaceContext::class)->set($other);
    $foreign = deferredMessage(9);
    $foreign->forceFill(['created_at' => now()->subDays(3)])->save();
    app(WorkspaceContext::class)->set($this->workspace);

    test()->artisan('messages:finalize-stuck-deferred', ['--apply' => true, '--older-than' => 24])->assertSuccessful();

    expect($stuckOverCap->fresh()->status)->toBe('failed');
    expect($stuckNoNext->fresh()->status)->toBe('failed');
    expect($stillRetrying->fresh()->status)->toBe('deferred');
    expect($recentStuck->fresh()->status)->toBe('deferred');

    app(WorkspaceContext::class)->set($other);
    expect($foreign->fresh()->status)->toBe('failed');
    app(WorkspaceContext::class)->set($this->workspace);

    $events = MessageEvent::query()->where('message_uuid', $stuckOverCap->uuid)->where('type', 'failed')->count();
    expect($events)->toBe(2);

    // A régi ok megmarad (miért nem ment ki), a végleges állapot mellé.
    expect($stuckOverCap->fresh()->reason)->toBe('NO_SENDING_IP');
});

it('--apply IDEMPOTENS: a második futás semmit nem ír, eseményt sem duplikál', function () {
    $stuck = deferredMessage(9);
    $stuck->forceFill(['created_at' => now()->subDays(3)])->save();

    test()->artisan('messages:finalize-stuck-deferred', ['--apply' => true])->assertSuccessful();
    test()->artisan('messages:finalize-stuck-deferred', ['--apply' => true])->assertSuccessful();

    expect(MessageEvent::query()->where('message_uuid', $stuck->uuid)->where('type', 'failed')->count())->toBe(2);
});

it('a lezáró parancs SOHA nem küld újra', function () {
    $stuck = deferredMessage(9);
    $stuck->forceFill(['created_at' => now()->subDays(3)])->save();
    $ip = IpAddress::query()->firstOrFail();

    test()->artisan('messages:finalize-stuck-deferred', ['--apply' => true])->assertSuccessful();

    expect($ip->fresh()->sent_today)->toBe(1);
    expect(MessageEvent::query()->where('message_uuid', $stuck->uuid)->whereIn('type', ['accepted', 'delivered'])->exists())->toBeFalse();
});

/*
 | Review (#76): a kimerült napi keret miatti halasztás a KERET ÚJRAINDULÁSÁIG vár.
 |
 | 15 perces ütemmel a nyolc próba két óra alatt elfogyott, és a levél `failed` lett órákkal
 | azelőtt, hogy éjfélkor (UTC) a keret újraindult volna.
 */

it('kimerült napi keretnél a következő próba a következő UTC nap elején (kis szórással) jön', function () {
    $this->travelTo(now()->utc()->setTime(14, 30));
    $message = deferredMessage(1);

    test()->artisan('messages:dispatch-scheduled')->assertSuccessful();

    $fresh = $message->fresh();
    $midnight = now()->utc()->addDay()->startOfDay();

    expect($fresh->status)->toBe('deferred');
    expect($fresh->reason)->toBe('NO_SENDING_IP');
    expect($fresh->next_attempt_at->gte($midnight))->toBeTrue();
    expect($fresh->next_attempt_at->lte($midnight->copy()->addMinutes(10)))->toBeTrue();
});

it('karanténos (nem keret-kimerült) IP-nél marad a rövid várakozás', function () {
    IpAddress::query()->update(['status' => 'quarantined', 'sent_today' => 0]);
    $message = deferredMessage(1);

    test()->artisan('messages:dispatch-scheduled')->assertSuccessful();

    $fresh = $message->fresh();

    expect($fresh->status)->toBe('deferred');
    expect($fresh->next_attempt_at->lte(now()->addMinutes(16)))->toBeTrue();
});

/*
 | Review (#76): a lezáró parancs `failed` eseménye UGYANAZ az alak, mint a dispatcheré —
 | a küldő app webhook-feldolgozója nem kaphat két különböző `failed` formát.
 */

function deadLetterPayloadKeys(array $data, string $prefix = ''): array
{
    $keys = [];

    foreach ($data as $key => $value) {
        $keys[] = $prefix.$key;

        if (is_array($value) && ! array_is_list($value)) {
            $keys = [...$keys, ...deadLetterPayloadKeys($value, $prefix.$key.'.')];
        }
    }

    sort($keys);

    return $keys;
}

it('a lezáró parancs failed eseménye és webhook-payloadja a dispatcherével azonos kulcsokat hordoz', function () {
    $viaDispatcher = deferredMessage(app(RetryPolicy::class)->maxAttempts());
    test()->artisan('messages:dispatch-scheduled')->assertSuccessful();

    $viaCommand = deferredMessage(9);
    $viaCommand->forceFill(['created_at' => now()->subDays(3)])->save();
    test()->artisan('messages:finalize-stuck-deferred', ['--apply' => true])->assertSuccessful();

    $a = MessageEvent::query()->where('message_uuid', $viaDispatcher->uuid)->where('type', 'failed')->firstOrFail();
    $b = MessageEvent::query()->where('message_uuid', $viaCommand->uuid)->where('type', 'failed')->firstOrFail();

    expect(deadLetterPayloadKeys((array) $b->payload))->toBe(deadLetterPayloadKeys((array) $a->payload));
    expect($b->payload)->toHaveKey('body_sha256');
    expect($b->payload['body_sha256'])->toBeNull();
    expect(deadLetterPayloadKeys(WebhookDispatcher::payload($b)))->toBe(deadLetterPayloadKeys(WebhookDispatcher::payload($a)));
    expect($b->reason)->toBe($a->reason);
});

it('a napi halasztás sem húzza a levelet a spec 72 órás plafonja fölé', function () {
    // A következő-napos ütem mellett a 8 próba 8 nap lenne; a spec 7. a halasztást 72 órában
    // maximálja. Ennél régebbi levél a következő sikertelen próbánál `failed`.
    $message = deferredMessage(3);
    $message->forceFill(['created_at' => now()->subHours(73)])->save();

    test()->artisan('messages:dispatch-scheduled')->assertSuccessful();

    expect($message->fresh()->status)->toBe('failed');
    expect(MessageEvent::query()->where('message_uuid', $message->uuid)->where('type', 'failed')->count())->toBe(2);
});
