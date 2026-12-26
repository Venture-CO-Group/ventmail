<?php

declare(strict_types=1);

use App\Modules\Domains\Models\Domain;
use App\Modules\Identity\Contracts\SsoDirectory;
use App\Modules\Identity\Http\Controllers\ApiKeyController;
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
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\RateLimiter;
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
    // A végpont csak a listázott workspace-ek kulcsainak szól (HUB_MESSAGES_WORKSPACES).
    config(['hub_messages.workspaces' => [$this->workspace->slug]]);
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

    // A címzett-függő végleges kapu-ok NEM árulja el, hogy az alany feloldható volt.
    hubSend(hubPayload())->assertStatus(422)->assertJsonPath('error.code', 'RECIPIENT_UNRESOLVABLE');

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
    config(['hub_messages.workspaces' => [$this->workspace->slug, $other->slug]]);

    // the other workspace has no ventureco.app domain and no templates
    hubSend(hubPayload(), token: $foreign)->assertStatus(503)->assertJsonPath('error.code', 'UNKNOWN_TEMPLATE');
    expect(FakeDriver::$sent)->toBe([]);
});

/*
 | Biztonsági keményítés (1.8.1): workspace-allowlist, feladó-domain előellenőrzés, nem-orákulum
 | válaszok, csatorna-kényszer, atomi személyenkénti keret.
 */

it('refuses a key of a workspace that is not listed, before any directory call', function (): void {
    config(['hub_messages.workspaces' => ['venture']]);

    hubSend(hubPayload())->assertStatus(403)->assertJsonPath('error.code', 'WORKSPACE_NOT_ALLOWED');

    expect($this->directory->lookups)->toBe([])
        ->and(Message::query()->count())->toBe(0);
});

it('fails closed when no workspace is listed', function (): void {
    config(['hub_messages.workspaces' => []]);

    hubSend(hubPayload())->assertStatus(403)->assertJsonPath('error.code', 'WORKSPACE_NOT_ALLOWED');

    expect($this->directory->lookups)->toBe([]);
});

it('reads the workspace list from a comma-separated env value', function (): void {
    putenv('HUB_MESSAGES_WORKSPACES= Venture , other-ws ,');

    try {
        $config = require config_path('hub_messages.php');
    } finally {
        putenv('HUB_MESSAGES_WORKSPACES');
    }

    expect($config['workspaces'])->toBe(['venture', 'other-ws']);

    expect((require config_path('hub_messages.php'))['workspaces'])->toBe([]);
});

it('answers a 503 configuration error before resolving when the sender domain is not verified in the workspace', function (?string $status): void {
    $status === null
        ? Domain::query()->delete()
        : Domain::query()->update(['status' => $status, 'verified_at' => null]);

    hubSend(hubPayload())->assertStatus(503)->assertJsonPath('error.code', 'SENDER_DOMAIN_UNVERIFIED')->assertHeader('Retry-After');

    expect($this->directory->lookups)->toBe([])
        ->and(Message::query()->count())->toBe(0)
        ->and(FakeDriver::$sent)->toBe([]);
})->with([
    'no such domain' => [null],
    'pending domain' => ['pending'],
]);

it('does not let a customer workspace with its own templates learn an address', function (): void {
    // a foreign workspace: its own venthub templates, no verified sender domain, not listed
    $other = Workspace::factory()->create();
    app(WorkspaceContext::class)->set($other);

    foreach (['hu', 'en'] as $locale) {
        $template = StoredTemplate::create(['name' => "venthub-notification-{$locale}"]);
        StoredTemplateVersion::create(['stored_template_id' => $template->getKey(), 'version' => 1, 'is_active' => true, 'body' => 'x', 'body_text' => 'x', 'subject' => 'x']);
    }

    ['plain' => $foreign] = ApiKey::issue('attacker', ['messages:send:sso']);

    hubSend(hubPayload(), token: $foreign)->assertStatus(403);

    // allowed by mistake, the unverified domain still stops it before the directory
    config(['hub_messages.workspaces' => [$this->workspace->slug, $other->slug]]);
    hubSend(hubPayload(), token: $foreign)->assertStatus(503)->assertJsonPath('error.code', 'SENDER_DOMAIN_UNVERIFIED');

    expect($this->directory->lookups)->toBe([])
        ->and(Message::query()->count())->toBe(0);
});

it('does not offer the messages:send:sso scope on the self-service key page', function (): void {
    expect(ApiKeyController::SCOPES)->not->toContain('messages:send:sso');
});

it('still lets the operator CLI issue a messages:send:sso key', function (): void {
    Artisan::call('ventmail:api-key:issue', [
        'workspace' => $this->workspace->slug, 'name' => 'ventHub ops', '--scope' => ['messages:send:sso'],
    ]);

    $plain = trim(Artisan::output());

    expect(ApiKey::query()->where('name', 'ventHub ops')->sole()->scopes)->toBe(['messages:send:sso']);

    hubSend(hubPayload(), token: $plain)->assertStatus(202);
});

it('refuses a key that may not send on the transactional channel, even when the request names another', function (): void {
    ['plain' => $plain] = ApiKey::issue('marketing only', ['messages:send:sso', 'messages:send:marketing'], channels: ['marketing']);

    hubSend(hubPayload(['o:channel' => 'marketing']), token: $plain)
        ->assertStatus(403)->assertJsonPath('error.code', 'CHANNEL_NOT_ALLOWED');

    expect($this->directory->lookups)->toBe([])
        ->and(Message::query()->count())->toBe(0);
});

it('answers a replay and a reused key without asking the directory again', function (): void {
    $first = hubSend(hubPayload())->assertStatus(202);
    expect($this->directory->lookups)->toHaveCount(1);

    hubSend(hubPayload())->assertStatus(202)->assertJsonPath('id', $first->json('id'));
    expect($this->directory->lookups)->toHaveCount(1);

    // another notification under the same key: 409, and no lookup either — also for an unknown subject
    hubSend(hubPayload(['to' => ['sso_subject' => 'sub-999']]))->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
    hubSend(hubPayload(['data' => ['title' => 'Something else']]))->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
    expect($this->directory->lookups)->toHaveCount(1)
        ->and(FakeDriver::$sent)->toHaveCount(1);
});

it('answers 409 for a key already used by a plain /v1/messages send, without a lookup', function (): void {
    ['plain' => $mailer] = ApiKey::issue('Mailer', ['messages:send']);

    test()->withHeaders(['Authorization' => 'Bearer '.$mailer, 'Idempotency-Key' => 'shared-key', 'Accept' => 'application/json'])
        ->postJson('/v1/messages', ['from' => 'a@ventureco.app', 'to' => 'x@example.test', 'subject' => 's', 'text' => 't'])
        ->assertStatus(202);

    hubSend(hubPayload(), key: 'shared-key')->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
    expect($this->directory->lookups)->toBe([]);
});

it('answers the same body for a recipient-specific gate refusal as for an unknown subject', function (): void {
    Suppression::create(['email' => 'person@example.test', 'reason' => 'complaint']);

    $suppressed = hubSend(hubPayload(), key: 'k-1')->assertStatus(422);
    $unknown = hubSend(hubPayload(['to' => ['sso_subject' => 'sub-999']]), key: 'k-2')->assertStatus(422);

    expect($suppressed->json())->toBe($unknown->json());

    // the replay of the refused key answers the same, again without a lookup
    $lookups = count($this->directory->lookups);
    expect(hubSend(hubPayload(), key: 'k-1')->assertStatus(422)->json())->toBe($unknown->json())
        ->and($this->directory->lookups)->toHaveCount($lookups);
});

it('counts every attempt for a subject before resolving, so an unknown subject is limited the same way', function (): void {
    config(['hub_messages.per_recipient_per_hour' => 2]);

    hubSend(hubPayload(['to' => ['sso_subject' => 'sub-999']]), key: 'u-1')->assertStatus(422);
    hubSend(hubPayload(['to' => ['sso_subject' => 'sub-999']]), key: 'u-2')->assertStatus(422);
    hubSend(hubPayload(['to' => ['sso_subject' => 'sub-999']]), key: 'u-3')->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED');

    // the limited request did not reach the directory
    expect($this->directory->lookups)->toHaveCount(2);
});

it('gives the attempt back when the directory is unavailable, so the retries do not use up the limit', function (): void {
    config(['hub_messages.per_recipient_per_hour' => 1]);
    $this->directory->unavailable = true;

    hubSend(hubPayload(), key: 'k-1')->assertStatus(503);
    hubSend(hubPayload(), key: 'k-1')->assertStatus(503);

    $this->directory->unavailable = false;
    hubSend(hubPayload(), key: 'k-1')->assertStatus(202);
});

it('reserves the limit atomically: a counter already at the limit refuses without sending', function (): void {
    config(['hub_messages.per_recipient_per_hour' => 3]);

    // another request reserved the last slot between the check and the send
    $limiter = 'hub-messages:'.$this->workspace->getKey().':'.hash('sha256', 'sub-42');
    foreach (range(1, 3) as $ignored) {
        RateLimiter::increment($limiter, 3600);
    }

    hubSend(hubPayload(), key: 'k-9')->assertStatus(429);

    expect(FakeDriver::$sent)->toBe([])
        ->and(RateLimiter::attempts($limiter))->toBe(3);
});
