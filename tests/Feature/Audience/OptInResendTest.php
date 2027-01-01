<?php

declare(strict_types=1);

use App\Modules\Audience\Actions\SubmitForm;
use App\Modules\Audience\Data\FormSubmission;
use App\Modules\Audience\Enums\OptInMailResult;
use App\Modules\Audience\Models\Contact;
use App\Modules\Audience\Models\ContactList;
use App\Modules\Audience\Models\Form;
use App\Modules\Audience\Services\OptInResender;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\KeyedHash;
use App\Modules\Consent\Models\Consent;
use App\Modules\Consent\Services\ConsentRecorder;
use App\Modules\Domains\Models\Domain;
use App\Modules\Sending\Drivers\FakeDriver;
use App\Modules\Sending\Models\Message;
use App\Modules\Suppression\Models\Suppression;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Services\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\StudioFixtures;

uses(RefreshDatabase::class);

/*
 | v1.12 · 3. csomag — a MEGERŐSÍTŐ LEVÉL újraküldése a plafon miatt levél nélkül maradt függő
 | kontaktoknak, UGYANAZZAL a plafonnal (D117, D123).
 */

beforeEach(function () {
    FakeDriver::reset();
    Cache::flush();
    $this->withoutVite();

    $this->workspace = Workspace::factory()->create();
    app(WorkspaceContext::class)->set($this->workspace);
    Domain::create(['name' => 'pelda.hu', 'status' => 'verified', 'verified_at' => now()]);
    $this->list = ContactList::create(['name' => 'Hírlevél', 'from_email' => 'hirlevel@pelda.hu']);
    $this->user = StudioFixtures::user($this->workspace);
});

function resendAs($test, ?string $role = null)
{
    return $test->actingAs($role === null ? $test->user : StudioFixtures::user($test->workspace, $role))
        ->withSession(['workspace_uuid' => $test->workspace->uuid]);
}

function signup(string $email): Contact
{
    $form = Form::create(['name' => 'Űrlap', 'contact_list_id' => test()->list->getKey(), 'consent_text' => 'Hozzájárulok.']);
    app(SubmitForm::class)($form, new FormSubmission(email: $email, elapsedSeconds: 10));

    return Contact::query()->where('email', $email)->sole();
}

/** A (workspace, cím) napi kerete betelt. */
function fillCap(string $email): void
{
    foreach (['doi-mail:ws:'.test()->workspace->getKey().':', 'doi-mail:'] as $prefix) {
        RateLimiter::increment($prefix.KeyedHash::of('email', $email), 86400, 3);
    }
}

function missedAt(string $email): mixed
{
    return Consent::query()->where('email', $email)->sole()->confirmation_missed_at;
}

it('a plafonon kimaradt levél jelölve van; a keret megújulása után egy kattintással kimegy, és a link működik', function () {
    fillCap('anna@pelda.hu');
    $contact = signup('anna@pelda.hu');

    expect(missedAt('anna@pelda.hu'))->not->toBeNull()->and(Message::query()->count())->toBe(0);

    resendAs($this)->get('/audience')->assertInertia(fn ($page) => $page->where('missedConfirmations', 1));

    // Ugyanaznap a plafon az újraküldést is megfogja.
    resendAs($this)->post("/audience/contacts/{$contact->uuid}/resend-confirmation")->assertSessionHas('error');
    expect(Message::query()->count())->toBe(0);

    $this->travel(25)->hours();
    resendAs($this)->post("/audience/contacts/{$contact->uuid}/resend-confirmation")->assertSessionHas('success');

    $message = Message::query()->sole();
    preg_match('~/c/([^\s"]+)~', (string) FakeDriver::$sent[0]['bodies']['anna@pelda.hu']['text'], $match);

    expect($message->channel->value ?? $message->channel)->toBe('transactional')
        ->and(missedAt('anna@pelda.hu'))->toBeNull();

    $this->post('/c/'.$match[1])->assertOk();
    app(WorkspaceContext::class)->set($this->workspace);

    expect(Consent::query()->where('email', 'anna@pelda.hu')->sole()->isConfirmed())->toBeTrue()
        ->and($contact->fresh()->lists()->first()->pivot->status)->toBe('subscribed');
});

it('az újraküldés ugyanazt a keretet fogyasztja: napi 3 után nincs több levél', function () {
    $contact = signup('bea@pelda.hu'); // az 1. levél
    $results = [];

    foreach (range(1, 4) as $i) {
        $this->travel(2)->minutes();
        $results[] = app(OptInResender::class)->resend($contact);
    }

    expect($results)->toBe([OptInMailResult::Sent, OptInMailResult::Sent, OptInMailResult::Capped, OptInMailResult::Capped])
        ->and(Message::query()->count())->toBe(3);
});

it('dupla kattintás egy levelet küld', function () {
    $this->freezeTime();
    $contact = signup('cili@pelda.hu');

    expect(app(OptInResender::class)->resend($contact))->toBe(OptInMailResult::Sent)
        ->and(app(OptInResender::class)->resend($contact))->toBe(OptInMailResult::AlreadySent)
        ->and(Message::query()->count())->toBe(2);
});

it('akinek nem jár: nem megy levél', function (Closure $arrange) {
    $contact = signup('dora@pelda.hu');
    $arrange($contact);
    $before = Message::query()->count();

    expect(app(OptInResender::class)->resend($contact->fresh()))->toBe(OptInMailResult::NotEligible)
        ->and(Message::query()->count())->toBe($before);
})->with([
    'megerősített' => [fn (Contact $c) => app(ConsentRecorder::class)->confirm(Consent::query()->where('email', $c->email)->sole())],
    'visszavont' => [fn (Contact $c) => app(ConsentRecorder::class)->revoke(Consent::query()->where('email', $c->email)->sole())],
    'tiltólistás' => [fn (Contact $c) => Suppression::create(['email' => $c->email, 'reason' => 'unsubscribe'])],
    'leiratkozott kontakt' => [fn (Contact $c) => $c->forceFill(['status' => 'unsubscribed'])->save()],
    '30 napnál régebbi kérés' => [fn () => test()->travel(31)->days()],
]);

it('az importált kontakt nem kap megerősítő levelet: nincs saját kérése', function () {
    $contact = Contact::create(['email' => 'import@pelda.hu', 'status' => 'pending']);
    app(ConsentRecorder::class)->imported('import@pelda.hu', 'marketing', 'régi rendszer');

    expect(app(OptInResender::class)->resend($contact))->toBe(OptInMailResult::NotEligible);
    resendAs($this)->get("/audience/contacts/{$contact->uuid}")->assertInertia(fn ($page) => $page->where('canResendConfirmation', false));
});

it('kötegben: a plafonon lévő marad, a többi kimegy, és az audit nem hordoz címet', function () {
    foreach (['e1@pelda.hu', 'e2@pelda.hu', 'e3@pelda.hu'] as $email) {
        fillCap($email);
        signup($email);
    }
    $this->travel(25)->hours();
    fillCap('e1@pelda.hu');

    resendAs($this)->post('/audience/contacts/resend-confirmations')->assertSessionHas('success');
    app(WorkspaceContext::class)->set($this->workspace);

    $audit = AuditLog::query()->where('action', 'audience.confirmations_resent')->sole();

    expect(Message::query()->count())->toBe(2)
        ->and($audit->context)->toEqual(['sent' => 2, 'failed' => 1, 'remaining' => 1])
        ->and(json_encode(AuditLog::query()->get()->toArray()))->not->toContain('e1@pelda.hu');
});

it('a kapu által elutasított levél is jelölt marad, és a domain hitelesítése után kimegy', function () {
    Domain::query()->update(['status' => 'pending']);
    $contact = signup('fanni@pelda.hu');
    expect(missedAt('fanni@pelda.hu'))->not->toBeNull();

    Domain::query()->update(['status' => 'verified']);
    $this->travel(2)->minutes();

    expect(app(OptInResender::class)->resend($contact))->toBe(OptInMailResult::Sent);
});

it('a plafont ostromló beküldés nem ír soronként új jelölést', function () {
    fillCap('gabi@pelda.hu');
    signup('gabi@pelda.hu');
    $first = missedAt('gabi@pelda.hu');
    $this->travel(10)->minutes();
    signup('gabi@pelda.hu');

    expect(missedAt('gabi@pelda.hu')->equalTo($first))->toBeTrue();
});

it('az ismételt beküldés ugyanabban az órában nem számít levél nélkül maradtnak', function () {
    $form = Form::create(['name' => 'Űrlap', 'contact_list_id' => $this->list->getKey(), 'consent_text' => 'Hozzájárulok.']);

    foreach (range(1, 2) as $i) {
        app(SubmitForm::class)($form, new FormSubmission(email: 'ivan@pelda.hu', elapsedSeconds: 10));
    }

    expect(Message::query()->count())->toBe(1)->and(missedAt('ivan@pelda.hu'))->toBeNull();
});

it('jogosultság és tenant-izoláció', function () {
    $contact = signup('hanna@pelda.hu');

    foreach (['analyst', 'developer'] as $role) {
        resendAs($this, $role)->post("/audience/contacts/{$contact->uuid}/resend-confirmation")->assertForbidden();
        resendAs($this, $role)->post('/audience/contacts/resend-confirmations')->assertForbidden();
    }

    $other = Workspace::factory()->create();
    $foreign = app(WorkspaceContext::class)->runFor($other, fn () => Contact::create(['email' => 'x@pelda.hu', 'status' => 'pending']));
    resendAs($this)->post("/audience/contacts/{$foreign->uuid}/resend-confirmation")->assertNotFound();
});
