<?php

declare(strict_types=1);

use App\Modules\Domains\Models\Domain;
use App\Modules\Identity\Models\ApiKey;
use App\Modules\Sending\Drivers\FakeDriver;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Services\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

/*
 | v1.12 · 2. csomag — a ventTask-meghívó `recipient` változója A VALÓDI ÚTON: importált sablon,
 | `POST /v1/messages` `template=` hívás, a drivernek átadott törzs. A cím sora a levél valódi
 | To-címe: a `recipient` nélküli (régi) és a `recipient`-et küldő (M8.0) hívó is látja, és eltérő
 | `recipient` sem írhatja át.
 */

beforeEach(function () {
    FakeDriver::reset();
    $workspace = Workspace::factory()->create(['slug' => 'venture']);
    expect(Artisan::call('ventmail:templates:import', ['workspace' => 'venture', 'set' => 'venttask']))->toBe(0);

    app(WorkspaceContext::class)->set($workspace);
    Domain::create(['name' => 'pelda.hu', 'status' => 'verified', 'verified_at' => now()]);
    ['plain' => $this->plain] = ApiKey::issue('ventTask', ['messages:send']);
});

/** @return array{html: string, text: string} a drivernek átadott törzs */
function sendInvitation(array $variables, string $to = 'bea@example.test'): array
{
    test()->withHeaders([
        'Authorization' => 'Bearer '.test()->plain,
        'Idempotency-Key' => 'invitation:'.bin2hex(random_bytes(5)),
        'Accept' => 'application/json',
    ])->postJson('/v1/messages', [
        'from' => 'notify@pelda.hu', 'to' => $to, 'template' => 'venttask_invitation', 'o:channel' => 'transactional',
        't:variables' => json_encode($variables + [
            'subject' => 'Anna invited you', 'heading' => 'Join Acme', 'intro' => 'Anna invited you to Acme.', 'note' => null,
            'cta_label' => 'Accept', 'cta_url' => 'https://task.ventureco.app/invite/abc', 'expires' => 'Expires in 7 days.',
            'footer' => 'Ignore it if unexpected.', 'locale' => 'en',
        ]),
    ])->assertAccepted();

    return FakeDriver::$sent[0]['bodies'][$to];
}

it('a meghívott címe a gomb fölött áll, html-ben és szövegben is', function (array $variables) {
    $body = sendInvitation($variables);

    expect($body['html'])->toMatch('/>bea@example\.test<\/p>\s*<table role="presentation"/')->not->toContain('{{')
        ->and($body['text'])->toContain("\nbea@example.test\n")->not->toContain('{{');
})->with([
    'régi küldő, `recipient` nélkül' => [[]],
    'M8.0 küldő, `recipient`-tel' => [['recipient' => 'bea@example.test']],
    'üres `recipient`' => [['recipient' => '']],
]);

it('eltérő `recipient` vagy `recipient_email` nem írja át a kiírt címet', function (string $key) {
    $body = sendInvitation([$key => 'mas@tamado.test']);

    expect($body['html'])->toContain('>bea@example.test</p>')->not->toContain('mas@tamado.test')
        ->and($body['text'])->toContain("\nbea@example.test\n")->not->toContain('mas@tamado.test');
})->with(['recipient', 'recipient_email']);
