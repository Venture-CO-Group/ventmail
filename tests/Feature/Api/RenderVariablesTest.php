<?php

declare(strict_types=1);

use App\Modules\Audit\Services\KeyedHash;
use App\Modules\Domains\Models\Domain;
use App\Modules\Events\Models\MessageEvent;
use App\Modules\Identity\Models\ApiKey;
use App\Modules\Sending\Drivers\FakeDriver;
use App\Modules\Sending\Models\Message;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Services\WorkspaceContext;
use App\Modules\Webhooks\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
 | NEM VISSZHANGZÓ SABLONVÁLTOZÓK — `t:variables` (deploy-ovh, security-review B1).
 |
 | A `v:*` változók Mailgun-paritás szerint VISSZAJÖNNEK: az üzenet során, minden
 | eseményben, a webhookban és a `/v1/events`-ben. Egy jelszó-visszaállító link, magic link
 | vagy OTP-kód ott fiók-átvételi eszköz lenne bárkinek, aki eseményt olvashat. A
 | `t:variables` CSAK a rendereléshez kell: titkosítva várja a küldést, a küldés után
 | törlődik, és semmilyen naplóba, eseménybe vagy válaszba nem kerül.
 */

const SECRET_LINK = 'https://sso.example.test/reset?token=TITKOS-TOKEN-123';

beforeEach(function () {
    FakeDriver::reset();

    $this->workspace = Workspace::factory()->create();
    app(WorkspaceContext::class)->set($this->workspace);
    Domain::create(['name' => 'pelda.hu', 'status' => 'verified', 'verified_at' => now()]);
    ['plain' => $this->plain] = ApiKey::issue('sso', ['messages:send', 'templates:write', 'events:read']);

    $this->withHeaders(rvHeaders())->postJson('/v1/templates', [
        'name' => 'sso-password_reset-hu', 'template' => '<p>Új jelszó: <a href="{{ url }}">link</a> · {{ app }}</p>',
    ])->assertCreated();
});

function rvHeaders(): array
{
    return [
        'Authorization' => 'Bearer '.test()->plain,
        'Idempotency-Key' => 'k-'.bin2hex(random_bytes(5)),
        'Accept' => 'application/json',
    ];
}

function rvSend(array $extra = []): TestResponse
{
    return test()->withHeaders(rvHeaders())->postJson('/v1/messages', array_merge([
        'from' => 'noreply@pelda.hu',
        'to' => 'cimzett@example.test',
        'subject' => 'Jelszó visszaállítása',
        'template' => 'sso-password_reset-hu',
        'v:app' => 'ventSSO',
        't:variables' => json_encode(['url' => SECRET_LINK]),
    ], $extra));
}

it('a t:variables behelyettesítődik a kiküldött levélbe', function () {
    rvSend()->assertAccepted();

    $html = FakeDriver::$sent[0]['bodies']['cimzett@example.test']['html'];

    expect($html)->toContain(htmlspecialchars(SECRET_LINK, ENT_QUOTES))->toContain('ventSSO');
});

it('a t:variables SEHOL nem marad meg olvashatóan: üzenet, esemény, napló, API', function () {
    $response = rvSend()->assertAccepted();

    expect($response->getContent())->not->toContain('TITKOS-TOKEN');

    $message = Message::query()->firstOrFail();
    expect(json_encode($message->variables))->not->toContain('TITKOS-TOKEN')
        ->and($message->toArray())->not->toHaveKey('render_variables');

    // Küldés után a titkosított másolat is törlődik.
    expect(DB::table('messages')->where('id', $message->id)->value('render_variables'))->toBeNull();

    foreach (MessageEvent::query()->get() as $event) {
        expect(json_encode($event->toArray()))->not->toContain('TITKOS-TOKEN');
    }

    $this->withHeaders(rvHeaders())->getJson('/v1/events')->assertOk()
        ->assertDontSee('TITKOS-TOKEN');
});

it('várakozás közben (ütemezett levél) csak titkosítva tárolódik', function () {
    rvSend(['o:deliverytime' => now()->addHour()->toRfc2822String()])->assertAccepted();

    $raw = (string) DB::table('messages')->value('render_variables');

    expect($raw)->not->toBe('')
        ->and($raw)->not->toContain('TITKOS-TOKEN')
        ->and(Message::query()->firstOrFail()->render_variables)->toBe(['url' => SECRET_LINK]);
});

it('a t:variables a v:*-gal azonos kulcsot felülírja (a rendereléshez)', function () {
    rvSend(['v:url' => 'https://nem-ez.test'])->assertAccepted();

    expect(FakeDriver::$sent[0]['bodies']['cimzett@example.test']['html'])->toContain('TITKOS-TOKEN-123')
        ->not->toContain('nem-ez.test');
});

it('érvénytelen t:variables strukturált 400', function (mixed $value) {
    rvSend(['t:variables' => $value])
        ->assertStatus(400)
        ->assertJsonPath('error.code', 'INVALID_TEMPLATE_VARIABLES');
})->with([
    'nem JSON' => ['{nem json'],
    'nem objektum' => ['[1,2]'],
    'nem skalár érték' => [json_encode(['url' => ['beágyazott']])],
]);

it('az idempotencia-lenyomat a t:variables tartalmát is figyelembe veszi', function () {
    $headers = rvHeaders();

    $this->withHeaders($headers)->postJson('/v1/messages', [
        'from' => 'noreply@pelda.hu', 'to' => 'cimzett@example.test', 'subject' => 'x',
        'template' => 'sso-password_reset-hu', 't:variables' => json_encode(['url' => 'https://a.test']),
    ])->assertAccepted();

    $this->withHeaders($headers)->postJson('/v1/messages', [
        'from' => 'noreply@pelda.hu', 'to' => 'cimzett@example.test', 'subject' => 'x',
        'template' => 'sso-password_reset-hu', 't:variables' => json_encode(['url' => 'https://b.test']),
    ])->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
});

it('a lenyomatokból (kérés, törzs) egy rövid kód sem fejthető vissza kulcs nélkül', function () {
    $this->withHeaders(rvHeaders())->postJson('/v1/templates', [
        'name' => 'sso-email_otp-hu', 'template' => '<p>Kódod: {{ code }}</p>',
    ])->assertCreated();

    rvSend(['template' => 'sso-email_otp-hu', 't:variables' => json_encode(['code' => '483920'])])->assertAccepted();

    $message = Message::query()->latest('id')->firstOrFail();
    $bodyHash = MessageEvent::query()->where('message_uuid', $message->uuid)->whereNotNull('payload->body_sha256')->value('payload')['body_sha256'] ?? null;

    // A támadó ismeri a (publikus) sablont és a többi mezőt: kulcs nélküli SHA-256 esetén
    // egy 10^6-os próbálkozás visszaadná a kódot. Kulcsolt lenyomattal egyik jelölt sem egyezik.
    $candidate = '<p>Kódod: 483920</p>';
    expect($bodyHash)->not->toBeNull()
        ->and($bodyHash)->not->toBe(hash('sha256', $candidate))
        ->and($message->request_fingerprint)->not->toContain('483920');

    $plain = hash('sha256', (string) json_encode(collect([
        'channel' => 'transactional', 'from_email' => 'noreply@pelda.hu', 'subject' => 'Jelszó visszaállítása',
        'render_variables' => ['code' => '483920'],
    ])->sortKeys()->all()));
    expect($message->request_fingerprint)->not->toBe($plain);
});

/*
 | TITKOS sablonváltozó, ha mégis `v:`-ként érkezik (security review, ventMail #84).
 |
 | A ventPay `card_update_url`-je egyszer használható, hitelesítő link: a szerződés szerint
 | `t:variables`-ben jön. Ha egy (régebbi) küldő `v:`-ként adja, a ventMail a fogadáskor
 | áthelyezi a `t:`-be (`sending.secret_variables`): titkosítva vár, a küldés után törlődik,
 | és sem az üzenet sorában, sem eseményben, naplóban, webhookban nem jelenik meg. Kompatibilis:
 | a levél ugyanúgy kirenderelődik, elutasítás nincs.
 */

const CARD_LINK = 'https://pay.example.test/p/card/tok_placeholder_card_0001';
const DOCUMENT_LINK = 'https://pay.example.test/p/invoice/tok_placeholder_doc_0001';

function cardTemplate(): void
{
    linkTemplate('card_update_url');
}

/** A template with one secret link placeholder (`card_update_url` or `document_url`). */
function linkTemplate(string $variable): void
{
    test()->withHeaders(rvHeaders())->postJson('/v1/templates', [
        'name' => 'card-update', 'template' => '<p><a href="{{ '.$variable.' }}">Link</a> {{ ref }}</p>',
    ])->assertCreated();
}

/** @return array<string, array{0: string, 1: string, 2: string}> [variable, link, token fragment] */
function secretLinkCases(): array
{
    return [
        'card_update_url' => ['card_update_url', CARD_LINK, 'tok_placeholder_card'],
        'document_url' => ['document_url', DOCUMENT_LINK, 'tok_placeholder_doc'],
    ];
}

/** Minden hely, ahol egy `v:` változó visszhangzana: sor, események, webhook-payload, napló-API. */
function expectCardLinkNowhere(string $token = 'tok_placeholder_card'): void
{
    $message = Message::query()->latest('id')->firstOrFail();

    expect(json_encode($message->variables))->not->toContain($token)
        ->and(json_encode($message->echoedVariables()))->not->toContain($token)
        ->and(DB::table('messages')->where('id', $message->id)->value('render_variables'))->toBeNull();

    $events = MessageEvent::query()->get();
    expect($events)->not->toBeEmpty();

    foreach ($events as $event) {
        expect(json_encode($event->toArray()))->not->toContain($token)
            ->and(json_encode(WebhookDispatcher::payload($event)))->not->toContain($token);
    }

    test()->withHeaders(rvHeaders())->getJson('/v1/events')->assertOk()->assertDontSee($token);
}

it('a titkos link (card_update_url, document_url) t:variables-ben kirenderelődik, és sehol nem visszhangzik', function (string $variable, string $link, string $token) {
    linkTemplate($variable);

    rvSend(['template' => 'card-update', 'v:ref' => 'doc-1', 't:variables' => json_encode([$variable => $link])])->assertAccepted();

    expect(FakeDriver::$sent[0]['bodies']['cimzett@example.test']['html'])->toContain($link);
    expectCardLinkNowhere($token);
})->with(secretLinkCases());

it('a v:-ként érkező titkos link (card_update_url, document_url) a fogadáskor t:-be kerül: kirenderelődik, de sehol nem visszhangzik', function (string $variable, string $link, string $token) {
    linkTemplate($variable);

    $response = rvSend(['template' => 'card-update', 'v:ref' => 'doc-1', 'v:'.$variable => $link, 't:variables' => null])->assertAccepted();

    expect($response->getContent())->not->toContain($token)
        ->and(FakeDriver::$sent[0]['bodies']['cimzett@example.test']['html'])->toContain($link)
        // A nem titkos `v:` változó változatlanul visszhangzik (Mailgun-paritás).
        ->and(Message::query()->firstOrFail()->variables)->toMatchArray(['ref' => 'doc-1']);

    expectCardLinkNowhere($token);
})->with(secretLinkCases());

it('ütemezett levélnél a v:-ként érkező titkos változó is csak titkosítva vár', function () {
    cardTemplate();

    rvSend(['template' => 'card-update', 'v:card_update_url' => CARD_LINK, 't:variables' => null, 'o:deliverytime' => now()->addHour()->toRfc2822String()])->assertAccepted();

    expect((string) DB::table('messages')->value('variables'))->not->toContain('tok_placeholder_card')
        ->and((string) DB::table('messages')->value('render_variables'))->not->toContain('tok_placeholder_card')
        ->and(Message::query()->firstOrFail()->render_variables)->toMatchArray(['card_update_url' => CARD_LINK]);
});

it('a t:-ben küldött érték nyer az azonos nevű v: fölött, és a v: érték sem marad meg', function () {
    cardTemplate();

    rvSend(['template' => 'card-update', 'v:card_update_url' => 'https://pay.example.test/p/card/tok_placeholder_card_OLD', 't:variables' => json_encode(['card_update_url' => CARD_LINK])])->assertAccepted();

    expect(FakeDriver::$sent[0]['bodies']['cimzett@example.test']['html'])->toContain(CARD_LINK)->not->toContain('_OLD');
    expectCardLinkNowhere();
});

it('egy korábban (v:-ként) tárolt titkos változót az echoedVariables akkor sem ad ki', function () {
    $message = new Message(['variables' => ['card_update_url' => CARD_LINK, 'ref' => 'doc-1', 'recipient-variables' => []]]);

    expect($message->echoedVariables())->toBe(['ref' => 'doc-1']);
});

/*
 | Az idempotencia-lenyomat VISSZAFELÉ kompatibilis (v1.7.0 `stored_template` opció): az 1.6.5
 | által egy sablonos kérésre kiszámolt lenyomatot a fixture RÖGZÍTI (kanonikus JSON, a
 | kulcsolt hash a teszt pepperjével). Ugyanazzal a kulccsal és kéréssel a replay 200, nem 409.
 */
// Az 1.6.5 (origin/main 1fe43e3) `fingerprint()` kanonikus bemenete erre a kérésre, változtatás nélkül rögzítve.
const V165_TEMPLATED_CANONICAL = '{"channel":"transactional","deliverytime":null,"from_email":"noreply@pelda.hu","from_name":null,"headers":[],"ip_pool_id":null,"options":[],"render_variables":[],"subject":"Jelsz\u00f3 vissza\u00e1ll\u00edt\u00e1sa","tags":[],"template":"sso-password_reset-hu","testmode":false,"to":["cimzett@example.test"],"variables":{"app":"ventSSO"}}';

it('az 1.6.5 előtt kiadott sablonos Idempotency-Key replay-e nem kap 409-et', function () {
    $key = 'legacy-v165-templated-0001';

    $message = Message::create([
        'channel' => 'transactional', 'from_email' => 'noreply@pelda.hu', 'subject' => 'Jelszó visszaállítása',
        'recipients' => ['cimzett@example.test'], 'status' => 'sent', 'idempotency_key' => $key,
        'request_fingerprint' => KeyedHash::of('request_fingerprint', V165_TEMPLATED_CANONICAL),
    ]);

    test()->withHeaders(['Idempotency-Key' => $key] + rvHeaders())->postJson('/v1/messages', [
        'from' => 'noreply@pelda.hu',
        'to' => 'cimzett@example.test',
        'subject' => 'Jelszó visszaállítása',
        'template' => 'sso-password_reset-hu',
        'v:app' => 'ventSSO',
    ])->assertAccepted();

    expect(Message::query()->count())->toBe(1);
});
