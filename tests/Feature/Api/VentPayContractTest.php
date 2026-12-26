<?php

declare(strict_types=1);

use App\Modules\Domains\Models\Domain;
use App\Modules\Events\Models\MessageEvent;
use App\Modules\Identity\Models\ApiKey;
use App\Modules\Sending\Drivers\FakeDriver;
use App\Modules\Sending\Models\Message;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Services\WorkspaceContext;
use App\Modules\Webhooks\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
 | CROSS-CONTRACT: a POST /v1/messages kérés PONTOSAN a ventPay alakjában (form mezők:
 | `template`, `v:*`, és a `_url` változók a `t:variables` JSON objektumban; tárgy nélkül),
 | a TÉNYLEGESEN importált ventPay-sablonokra. A link a törzsbe (html + text) renderelődik,
 | és sehol nem visszhangzik.
 */

beforeEach(function () {
    FakeDriver::reset();

    $this->workspace = Workspace::factory()->create(['slug' => 'venture']);
    Artisan::call('ventmail:templates:import', ['workspace' => 'venture', 'set' => 'ventpay']);

    app(WorkspaceContext::class)->set($this->workspace);
    Domain::create(['name' => 'pelda.hu', 'status' => 'verified', 'verified_at' => now()]);
    ['plain' => $this->plain] = ApiKey::issue('ventpay', ['messages:send', 'events:read']);
});

/** @param array<string, string> $fields the form fields exactly as ventPay sends them */
function ventPayPost(array $fields): TestResponse
{
    return test()->withHeaders([
        'Authorization' => 'Bearer '.test()->plain,
        'Idempotency-Key' => 'k-'.bin2hex(random_bytes(5)),
        'Accept' => 'application/json',
    ])->post('/v1/messages', ['from' => 'noreply@pelda.hu', 'to' => 'ugyfel@example.test'] + $fields);
}

function expectVentPayLinkNowhere(string $token): void
{
    $message = Message::query()->latest('id')->firstOrFail();

    expect(json_encode($message->variables))->not->toContain($token)
        ->and(json_encode($message->echoedVariables()))->not->toContain($token)
        ->and(DB::table('messages')->where('id', $message->id)->value('render_variables'))->toBeNull();

    foreach (MessageEvent::query()->get() as $event) {
        expect(json_encode($event->toArray()))->not->toContain($token)
            ->and(json_encode(WebhookDispatcher::payload($event)))->not->toContain($token);
    }

    test()->withHeaders(['Authorization' => 'Bearer '.test()->plain, 'Accept' => 'application/json'])
        ->getJson('/v1/events')->assertOk()->assertDontSee($token);
}

it('ventpay.invoice.document_ready: a t:variables-ben érkező document_url a törzsbe kerül (html + text), és sehol nem visszhangzik', function () {
    $link = 'https://pay.example.test/p/invoice/tok_placeholder_doc_0042';

    ventPayPost([
        'template' => 'ventpay.invoice.document_ready',
        'v:billing_document_id' => 'doc-42',
        'v:document_number' => 'VEM-2026-42',
        't:variables' => json_encode(['document_url' => $link]),
    ])->assertAccepted();

    $bodies = FakeDriver::$sent[0]['bodies']['ugyfel@example.test'];

    expect($bodies['html'])->toContain('<a href="'.$link.'" target="_blank"')->toContain('doc-42')->toContain('VEM-2026-42')
        ->and($bodies['text'])->toContain($link)->toContain('doc-42');

    expectVentPayLinkNowhere('tok_placeholder_doc_0042');
});

it('ventpay.dunning.customer_action_required: a t:variables-ben érkező card_update_url a törzsbe kerül (html + text), és sehol nem visszhangzik', function () {
    $link = 'https://pay.example.test/p/card/tok_placeholder_card_0042';

    ventPayPost([
        'template' => 'ventpay.dunning.customer_action_required',
        'v:billing_document_id' => 'doc-42',
        'v:failure_code' => 'card_declined',
        't:variables' => json_encode(['card_update_url' => $link]),
    ])->assertAccepted();

    $bodies = FakeDriver::$sent[0]['bodies']['ugyfel@example.test'];

    expect($bodies['html'])->toContain('<a href="'.$link.'" target="_blank"')->toContain('card_declined')
        ->and($bodies['text'])->toContain($link);

    expectVentPayLinkNowhere('tok_placeholder_card_0042');
});
