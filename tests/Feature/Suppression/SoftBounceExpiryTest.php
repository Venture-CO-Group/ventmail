<?php

declare(strict_types=1);

use App\Modules\Domains\Models\Domain;
use App\Modules\Identity\Models\ApiKey;
use App\Modules\Sending\Actions\RecordDeliveryOutcome;
use App\Modules\Sending\Actions\SendMessage;
use App\Modules\Sending\Data\SendResult;
use App\Modules\Sending\Gate\GateReason;
use App\Modules\Sending\Models\DeliveryAttempt;
use App\Modules\Sending\Models\Message;
use App\Modules\Suppression\Models\Suppression;
use App\Modules\Suppression\Services\SuppressionStore;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Services\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 | A soft bounce-ból lett tiltás LEJÁR (`sending.soft_bounce.suppression_days`, alap 7 nap).
 |
 | Előtte a `recordBounce` soft ágon is `expires_at = null`-t írt: egy fogadói rate-limit (451)
 | öt próbálkozás után a címet VÉGLEGESEN letiltotta — pedig a soft bounce épp az, ami elmúlik.
 | A hard bounce, a panasz, a policy és a blocked tiltás továbbra is lejárat nélküli.
 */

beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    app(WorkspaceContext::class)->set($this->workspace);
    Domain::create(['name' => 'pelda.hu', 'status' => 'verified', 'verified_at' => now()]);
});

function softSend(string $to): SendResult
{
    return app(SendMessage::class)([
        'channel' => 'transactional',
        'from_email' => 'no-reply@pelda.hu',
        'to' => $to,
        'subject' => 'Teszt',
    ]);
}

function softMessage(string $to): Message
{
    return Message::create([
        'channel' => 'transactional',
        'from_email' => 'no-reply@pelda.hu',
        'recipients' => [$to],
        'tags' => [],
        'status' => 'sending',
    ]);
}

it('a soft bounce-tiltás a beállított napok múlva lejár, a hard nem', function () {
    $this->freezeSecond();

    $soft = app(SuppressionStore::class)->recordBounce('soft@example.test', false);
    $hard = app(SuppressionStore::class)->recordBounce('hard@example.test', true);

    expect($soft->expires_at?->equalTo(now()->addDays(7)))->toBeTrue()
        ->and($hard->expires_at)->toBeNull();
});

it('a lejárat napjai a konfigurációból jönnek', function () {
    $this->freezeSecond();
    config(['sending.soft_bounce.suppression_days' => 3]);

    $soft = app(SuppressionStore::class)->recordBounce('soft@example.test', false);

    expect($soft->expires_at?->equalTo(now()->addDays(3)))->toBeTrue();
});

it('a kapu a lejárat előtt tilt, utána enged', function () {
    app(SuppressionStore::class)->recordBounce('soft@example.test', false);

    expect(softSend('soft@example.test')->decision->reason)->toBe(GateReason::Suppressed->value);

    $this->travel(7)->days();
    $this->travel(1)->minutes();

    expect(softSend('soft@example.test')->decision->reason)->not->toBe(GateReason::Suppressed->value);
});

it('a lejárt soft tiltásra érkező új soft bounce újra tilt, friss lejárattal', function () {
    app(SuppressionStore::class)->recordBounce('soft@example.test', false);
    $this->travel(8)->days();
    $this->freezeSecond();

    $row = app(SuppressionStore::class)->recordBounce('soft@example.test', false);

    expect($row->isActive())->toBeTrue()
        ->and($row->expires_at?->equalTo(now()->addDays(7)))->toBeTrue()
        ->and(Suppression::query()->count())->toBe(1);
});

it('az élő soft tiltást egy újabb soft bounce meghosszabbítja, nem rövidíti', function () {
    app(SuppressionStore::class)->recordBounce('soft@example.test', false);
    $this->travel(2)->days();
    $this->freezeSecond();

    $row = app(SuppressionStore::class)->recordBounce('soft@example.test', false);

    expect($row->expires_at?->equalTo(now()->addDays(7)))->toBeTrue();
});

it('a soft tiltásra érkező hard bounce véglegessé teszi', function () {
    app(SuppressionStore::class)->recordBounce('pattan@example.test', false);

    $row = app(SuppressionStore::class)->recordBounce('pattan@example.test', true);

    expect($row->detail)->toBe('hard')->and($row->expires_at)->toBeNull();
});

it('a lejárt soft tiltásra érkező hard bounce is végleges', function () {
    app(SuppressionStore::class)->recordBounce('pattan@example.test', false);
    $this->travel(8)->days();

    $row = app(SuppressionStore::class)->recordBounce('pattan@example.test', true);

    expect($row->detail)->toBe('hard')->and($row->expires_at)->toBeNull()->and($row->isActive())->toBeTrue();
});

it('a hard tiltás egy későbbi soft bounce-tól sem kap lejáratot', function () {
    app(SuppressionStore::class)->recordBounce('pattan@example.test', true);

    $row = app(SuppressionStore::class)->recordBounce('pattan@example.test', false);

    expect($row->detail)->toBe('hard')->and($row->expires_at)->toBeNull();
});

it('a lejárat nélküli kézi tiltás nem örökli a soft bounce lejáratát', function () {
    ['model' => $key] = ApiKey::issue('CI', ['suppressions:read', 'suppressions:write']);
    app(SuppressionStore::class)->recordBounce('soft@example.test', false);

    $row = app(SuppressionStore::class)->add($key, 'soft@example.test', 'blocked');

    expect($row->expires_at)->toBeNull();
});

it('a soft bounce-ok csak az ablakon belül számítanak a tiltáshoz', function () {
    $outcome = app(RecordDeliveryOutcome::class);
    $message = softMessage('lassu@example.test');

    for ($i = 0; $i < 4; $i++) {
        $outcome($message, 'lassu@example.test', 451, '4.7.1 Too many messages, try again later', '4.7.1');
    }
    // A régi próbák az ablakon kívül: egy újabb soft bounce nem tölti ki a limitet.
    $this->travel(8)->days();
    $outcome($message, 'lassu@example.test', 451, '4.7.1 Too many messages, try again later', '4.7.1');

    expect(Suppression::query()->where('email', 'lassu@example.test')->exists())->toBeFalse()
        ->and(DeliveryAttempt::query()->count())->toBe(5);

    for ($i = 0; $i < 4; $i++) {
        $outcome($message, 'lassu@example.test', 451, '4.7.1 Too many messages, try again later', '4.7.1');
    }

    $row = Suppression::query()->where('email', 'lassu@example.test')->first();

    expect($row)->not->toBeNull()
        ->and($row->detail)->toBe('soft')
        ->and($row->expires_at)->not->toBeNull();
});

/*
 | Review #82 (BLOKKOLÓ): egy LEJÁRT sor már nem tilt — a rá érkező új tiltás friss sorként írja
 | felül (ok, hatókör, detail, lejárat), nem örökli a lejárt sor `all` hatókörét és okát.
 */
it('a lejárt soft sorra érkező leiratkozás csak a marketinget tiltja, a tranzakciós levél megy', function () {
    app(SuppressionStore::class)->recordBounce('soft@example.test', false);
    $this->travel(8)->days();

    $row = app(SuppressionStore::class)->recordUnsubscribe('soft@example.test');

    expect($row->reason)->toBe('unsubscribe')
        ->and($row->applies_to)->toBe('marketing')
        ->and($row->detail)->toBeNull()
        ->and($row->expires_at)->toBeNull()
        ->and(softSend('soft@example.test')->decision->reason)->not->toBe(GateReason::Suppressed->value);
});

it('a lejárt soft sorra érkező rövid kézi marketing-tiltás a saját okát, hatókörét és lejáratát kapja', function () {
    ['model' => $key] = ApiKey::issue('CI', ['suppressions:read', 'suppressions:write']);
    app(SuppressionStore::class)->recordBounce('soft@example.test', false);
    $this->travel(8)->days();
    $this->freezeSecond();

    $row = app(SuppressionStore::class)->add($key, 'soft@example.test', 'manual', 'marketing', now()->addDay());

    expect($row->reason)->toBe('manual')->and($row->applies_to)->toBe('marketing')
        ->and($row->detail)->toBeNull()->and($row->expires_at?->equalTo(now()->addDay()))->toBeTrue();
});

it('az élő soft sorra érkező leiratkozás lejárat nélküli', function () {
    app(SuppressionStore::class)->recordBounce('soft@example.test', false);

    $row = app(SuppressionStore::class)->recordUnsubscribe('soft@example.test');

    expect($row->reason)->toBe('unsubscribe')->and($row->expires_at)->toBeNull()->and($row->isActive())->toBeTrue();
});

it('az élő soft sorra érkező lejárat nélküli kézi tiltás lejárat nélküli', function () {
    ['model' => $key] = ApiKey::issue('CI', ['suppressions:read', 'suppressions:write']);
    app(SuppressionStore::class)->recordBounce('soft@example.test', false);

    $row = app(SuppressionStore::class)->add($key, 'soft@example.test', 'manual');

    expect($row->expires_at)->toBeNull();
});

it('az élő soft tiltást egy rövidebb lejáratú kézi tiltás nem rövidíti', function () {
    ['model' => $key] = ApiKey::issue('CI', ['suppressions:read', 'suppressions:write']);
    $this->freezeSecond();
    app(SuppressionStore::class)->recordBounce('soft@example.test', false);

    $row = app(SuppressionStore::class)->add($key, 'soft@example.test', 'manual', 'all', now()->addDay());

    expect($row->expires_at?->equalTo(now()->addDays(7)))->toBeTrue();
});

it('a soft bounce limit a konfigurációból jön', function () {
    config(['sending.soft_bounce.limit' => 2]);
    $outcome = app(RecordDeliveryOutcome::class);
    $message = softMessage('lassu@example.test');

    $outcome($message, 'lassu@example.test', 451, '4.7.1 Too many messages, try again later', '4.7.1');
    expect(Suppression::query()->where('email', 'lassu@example.test')->exists())->toBeFalse();

    $outcome($message, 'lassu@example.test', 451, '4.7.1 Too many messages, try again later', '4.7.1');
    expect(Suppression::query()->where('email', 'lassu@example.test')->exists())->toBeTrue();
});

it('egy (hibásan) lejárattal tárolt leiratkozást az új tiltás nem ír felül törölhető okra (mélységi védelem)', function () {
    Suppression::query()->create(['email' => 'leiratkozott@example.test', 'reason' => 'unsubscribe', 'applies_to' => 'marketing',
        'expires_at' => now()->subDay(), 'source' => 'one_click']);

    $row = app(SuppressionStore::class)->recordBounce('leiratkozott@example.test', false);

    expect($row->reason)->toBe('unsubscribe')->and($row->expires_at)->toBeNull();
});
