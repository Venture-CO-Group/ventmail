<?php

declare(strict_types=1);

use App\Modules\Domains\Models\Domain;
use App\Modules\Identity\Contracts\SsoDirectory;
use App\Modules\Identity\Models\ApiKey;
use App\Modules\Identity\Testing\FakeSsoDirectory;
use App\Modules\Sending\Drivers\FakeDriver;
use App\Modules\Sending\Models\Message;
use App\Modules\StoredTemplates\Models\StoredTemplate;
use App\Modules\StoredTemplates\Models\StoredTemplateVersion;
use App\Modules\Suppression\Models\Suppression;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Services\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
 | `POST /v1/hub/messages` — a ventHub személyes értesítő levele egy ventSSO alanynak.
 |
 | A ventHub címet SOHA nem küld: a ventMail oldja fel (szervezeti tagság + cím + nyelv) a
 | ventSSO-ból, és a tárolt `venthub-notification-<locale>` sablonnal, a PreSendGate-en át,
 | tranzakciós csatornán küld. Szerződés: ventHub `docs/integrations/ventmail-notifications-api.md`.
 */

beforeEach(function (): void {
    FakeDriver::reset();

    app(WorkspaceContext::class)->set($this->workspace = Workspace::factory()->create());
    Domain::create(['name' => 'ventureco.app', 'status' => 'verified', 'verified_at' => now()]);

    foreach (['hu', 'en'] as $locale) {
        $template = StoredTemplate::create(['name' => "venthub-notification-{$locale}"]);
        $base = resource_path("mail-templates/venthub/venthub-notification-{$locale}");
        StoredTemplateVersion::create([
            'stored_template_id' => $template->getKey(), 'version' => 1, 'is_active' => true,
            'body' => (string) file_get_contents("{$base}.html"),
            'body_text' => (string) file_get_contents("{$base}.txt"),
            'subject' => trim((string) file_get_contents("{$base}.subject")),
        ]);
    }

    ['plain' => $this->plain] = ApiKey::issue('ventHub', ['messages:send:sso']);

    $this->directory = (new FakeSsoDirectory)
        ->add('org-7', 'sub-42', 'person@example.test', 'hu')
        ->add('org-7', 'sub-43', 'other@example.test', 'de');
    app()->instance(SsoDirectory::class, $this->directory);
});

/** @param array<string, mixed> $override */
function hubPayload(array $override = []): array
{
    return array_replace_recursive([
        'organization' => 'org-7',
        'to' => ['sso_subject' => 'sub-42'],
        'template' => 'venthub.notification',
        'data' => [
            'app' => 'ventpay', 'category' => 'billing',
            'title' => 'Invoice ready', 'body' => 'Your December invoice is ready.',
            'action_url' => 'https://pay.ventureco.app/invoices/123', 'action_label' => 'View invoice',
            'inbox_url' => 'https://ventureco.app/notifications',
        ],
    ], $override);
}

/** @param array<string, mixed> $payload */
function hubSend(array $payload, ?string $key = 'venthub-notification-k1', ?string $token = null): TestResponse
{
    $headers = ['Authorization' => 'Bearer '.($token ?? test()->plain), 'Accept' => 'application/json'];

    if ($key !== null) {
        $headers['Idempotency-Key'] = $key;
    }

    return test()->withHeaders($headers)->postJson('/v1/hub/messages', $payload);
}

/** @return array{html: string, text: string, subject: string} */
function hubSent(string $to = 'person@example.test'): array
{
    $body = FakeDriver::$sent[0]['bodies'][$to] ?? [];

    return ['html' => (string) ($body['html'] ?? ''), 'text' => (string) ($body['text'] ?? ''), 'subject' => (string) ($body['subject'] ?? '')];
}

it('sends the notification to the address ventSSO resolves, in the person\'s language, on the transactional channel', function (): void {
    $response = hubSend(hubPayload())->assertStatus(202);

    // the address never goes back to the caller
    expect($response->getContent())->not->toContain('person@example.test')
        ->and($response->json('id'))->toBeString();

    $message = Message::query()->sole();
    expect($message->channel)->toBe('transactional')
        ->and($message->recipients)->toBe(['person@example.test'])
        ->and($message->from_email)->toBe('notifications@ventureco.app')
        ->and($this->directory->lookups)->toBe([['org-7', 'sub-42']]);

    $sent = hubSent();
    expect($sent['subject'])->toBe('ventPay: Invoice ready')
        ->and($sent['html'])->toContain('<html lang="hu"')->toContain('Invoice ready')->toContain('Your December invoice is ready.')
        ->toContain('href="https://pay.ventureco.app/invoices/123"')->toContain('>View invoice</a>')
        ->toContain('href="https://ventureco.app/notifications"')->not->toContain('<!--vm:')->not->toContain('{{')
        ->and($sent['text'])->toContain('View invoice: https://pay.ventureco.app/invoices/123')
        ->toContain('https://ventureco.app/notifications');
});

it('falls back to English for a language there is no template for', function (): void {
    hubSend(hubPayload(['to' => ['sso_subject' => 'sub-43']]))->assertStatus(202);

    expect(hubSent('other@example.test')['html'])->toContain('<html lang="en"')->toContain('See all your notifications in ventHub');
});

it('keeps the notification text out of the stored message variables (render-only, wiped after send)', function (): void {
    hubSend(hubPayload())->assertStatus(202);

    $message = Message::query()->sole();

    expect(json_encode($message->variables))->not->toContain('Invoice ready')->not->toContain('pay.ventureco.app')
        ->and(json_encode($message->options))->not->toContain('Invoice ready');
});

it('escapes the caller text: no HTML injection in the body or the subject', function (): void {
    hubSend(hubPayload(['data' => [
        'title' => '<img src=x onerror=alert(1)> & co',
        'body' => '<a href="https://evil.example">click</a>{{ inbox_url }}',
        'action_label' => '"><script>x</script>',
    ]]))->assertStatus(202);

    $sent = hubSent();

    expect($sent['html'])->not->toContain('<img src=x')->not->toContain('<script>')->not->toContain('href="https://evil.example"')
        ->toContain('&lt;img src=x onerror=alert(1)&gt; &amp; co')
        // a placeholder in a value is not evaluated a second time
        ->toContain('{{ inbox_url }}</p>')
        ->and($sent['subject'])->toBe('ventPay: <img src=x onerror=alert(1)> & co')->not->toContain("\n");
});

it('leaves the button out when the action link is not https on an allowed host, and still sends', function (string $url): void {
    hubSend(hubPayload(['data' => ['action_url' => $url]]))->assertStatus(202);

    $sent = hubSent();

    expect($sent['html'])->not->toContain('View invoice')->not->toContain('evil')
        ->and($sent['text'])->not->toContain('View invoice')
        ->and($sent['html'])->toContain('href="https://ventureco.app/notifications"');
})->with([
    'other host' => ['https://evil.example/x'],
    'look-alike host' => ['https://ventureco.app.evil.example/x'],
    'suffix trick' => ['https://evilventureco.app/x'],
    'http' => ['http://pay.ventureco.app/x'],
    'userinfo' => ['https://ventureco.app@evil.example/x'],
    'backslash' => ['https://evil.example\\@ventureco.app/x'],
    'javascript' => ['javascript:alert(1)'],
    'protocol-relative' => ['//evil.example/x'],
    'other ventmail host' => ['https://api.ventmail.app/x'],
]);

it('keeps the button for the apps on their own domains by default', function (string $url): void {
    hubSend(hubPayload(['data' => ['action_url' => $url]]))->assertStatus(202);

    expect(hubSent()['html'])->toContain('View invoice')->toContain('href="'.$url.'"');
})->with([
    'ventsign' => ['https://ventsign.app/envelopes/1'],
    'venturl' => ['https://venturl.app/links/1'],
    'ventdocs' => ['https://ventdocs.app/d/1'],
    'ventmail app' => ['https://app.ventmail.app/inbox'],
]);

it('sends without a button when there is no action link', function (): void {
    hubSend(hubPayload(['data' => ['action_url' => null, 'action_label' => null, 'body' => null]]))->assertStatus(202);

    expect(hubSent()['html'])->not->toContain('#3D5AE6;border-radius:12px;"><a')->not->toContain('href=""');
});

it('refuses an inbox link off the allowed hosts', function (string $url): void {
    hubSend(hubPayload(['data' => ['inbox_url' => $url]]))
        ->assertStatus(422)->assertJsonPath('error.code', 'LINK_NOT_ALLOWED');

    expect(Message::query()->count())->toBe(0)->and(FakeDriver::$sent)->toBe([]);
})->with([
    'other host' => ['https://evil.example/notifications'],
    'http' => ['http://ventureco.app/notifications'],
    'javascript' => ['javascript:alert(1)'],
]);

it('answers one opaque 422 when the subject cannot be resolved, and sends nothing', function (string $org, string $sub): void {
    $response = hubSend(hubPayload(['organization' => $org, 'to' => ['sso_subject' => $sub]]))
        ->assertStatus(422)->assertJsonPath('error.code', 'RECIPIENT_UNRESOLVABLE');

    expect($response->json('error.details'))->toBeNull()
        ->and(Message::query()->count())->toBe(0);
})->with([
    'unknown subject' => ['org-7', 'sub-999'],
    'other organization' => ['org-8', 'sub-42'],
]);

it('answers a retryable 503 while the directory is unavailable', function (): void {
    $this->directory->unavailable = true;

    hubSend(hubPayload())->assertStatus(503)->assertJsonPath('error.code', 'DIRECTORY_UNAVAILABLE')->assertHeader('Retry-After');

    expect(Message::query()->count())->toBe(0);
});

it('needs the explicit messages:send:sso scope', function (): void {
    ['plain' => $plain] = ApiKey::issue('Mailer', ['messages:send', 'templates:read']);

    hubSend(hubPayload(), token: $plain)->assertStatus(403)->assertJsonPath('error.code', 'INSUFFICIENT_SCOPE');
    expect($this->directory->lookups)->toBe([]);
});

it('needs an API key', function (): void {
    $this->withHeaders(['Accept' => 'application/json', 'Idempotency-Key' => 'k'])
        ->postJson('/v1/hub/messages', hubPayload())->assertStatus(401);
});

it('needs an Idempotency-Key', function (): void {
    hubSend(hubPayload(), key: null)->assertStatus(400)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REQUIRED');
});

it('applies each Idempotency-Key once', function (): void {
    $first = hubSend(hubPayload())->assertStatus(202);
    $second = hubSend(hubPayload())->assertStatus(202);

    expect($second->json('id'))->toBe($first->json('id'))
        ->and(Message::query()->count())->toBe(1)
        ->and(FakeDriver::$sent)->toHaveCount(1);
});

it('refuses another notification under a used key', function (): void {
    hubSend(hubPayload())->assertStatus(202);

    hubSend(hubPayload(['data' => ['title' => 'Something else']]))->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
    expect(FakeDriver::$sent)->toHaveCount(1);
});

it('validates the request shape and caps the sizes', function (array $override): void {
    hubSend(array_replace_recursive(hubPayload(), $override))
        ->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');

    expect($this->directory->lookups)->toBe([]);
})->with([
    'no organization' => [['organization' => '']],
    'no subject' => [['to' => ['sso_subject' => '']]],
    'subject as array' => [['to' => ['sso_subject' => ['x']]]],
    'subject with a path' => [['to' => ['sso_subject' => '../users/1']]],
    'address instead of subject' => [['to' => ['sso_subject' => 'a@b.test']]],
    'no title' => [['data' => ['title' => '']]],
    'title too long' => [['data' => ['title' => str_repeat('a', 201)]]],
    'body too long' => [['data' => ['body' => str_repeat('a', 2001)]]],
    'label too long' => [['data' => ['action_label' => str_repeat('a', 81)]]],
    'url too long' => [['data' => ['action_url' => 'https://ventureco.app/'.str_repeat('a', 2050)]]],
    'no inbox url' => [['data' => ['inbox_url' => null]]],
    'bad app key' => [['data' => ['app' => 'Vent Pay!']]],
]);

it('refuses a template it does not offer', function (): void {
    hubSend(hubPayload(['template' => 'ventpay.operator_alert']))
        ->assertStatus(400)->assertJsonPath('error.code', 'UNKNOWN_TEMPLATE');

    expect($this->directory->lookups)->toBe([]);
});

it('answers a retryable 503 when the template set is not imported', function (): void {
    StoredTemplate::query()->delete();

    hubSend(hubPayload())->assertStatus(503)->assertJsonPath('error.code', 'UNKNOWN_TEMPLATE');
});

it('goes through the PreSendGate: a suppressed address is not mailed', function (): void {
    Suppression::create(['email' => 'person@example.test', 'reason' => 'complaint']);

    hubSend(hubPayload())->assertStatus(422)->assertJsonPath('error.code', 'SUPPRESSED');

    expect(FakeDriver::$sent)->toBe([]);
});

it('limits the mails per person per hour', function (): void {
    config(['hub_messages.per_recipient_per_hour' => 2]);

    hubSend(hubPayload(), key: 'k-1')->assertStatus(202);
    hubSend(hubPayload(), key: 'k-2')->assertStatus(202);
    hubSend(hubPayload(), key: 'k-3')->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED')->assertHeader('Retry-After');

    // another person is not affected
    hubSend(hubPayload(['to' => ['sso_subject' => 'sub-43']]), key: 'k-4')->assertStatus(202);
});

it('does not count a replayed key against the person\'s limit', function (): void {
    config(['hub_messages.per_recipient_per_hour' => 1]);

    hubSend(hubPayload(), key: 'k-1')->assertStatus(202);
    hubSend(hubPayload(), key: 'k-1')->assertStatus(202);
});

it('sends from the key\'s own workspace only', function (): void {
    // another workspace with its own templates: the key's workspace decides
    $other = Workspace::factory()->create();
    app(WorkspaceContext::class)->set($other);
    ['plain' => $foreign] = ApiKey::issue('ventHub elsewhere', ['messages:send:sso']);

    // the other workspace has no ventureco.app domain and no templates
    hubSend(hubPayload(), token: $foreign)->assertStatus(503)->assertJsonPath('error.code', 'UNKNOWN_TEMPLATE');
    expect(FakeDriver::$sent)->toBe([]);
});
