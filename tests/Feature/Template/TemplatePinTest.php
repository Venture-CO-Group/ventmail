<?php

declare(strict_types=1);

use App\Modules\Analytics\Services\HeatmapRenderer;
use App\Modules\Audience\Models\Contact;
use App\Modules\Audience\Models\ContactList;
use App\Modules\Campaign\Actions\StartCampaign;
use App\Modules\Campaign\Models\Campaign;
use App\Modules\Campaign\Models\CampaignVariant;
use App\Modules\Campaign\Services\CampaignLifecycle;
use App\Modules\Consent\Services\ConsentRecorder;
use App\Modules\Domains\Models\Domain;
use App\Modules\Journey\Enums\TriggerType;
use App\Modules\Journey\Models\Journey;
use App\Modules\Journey\Models\JourneyRun;
use App\Modules\Journey\Models\JourneyStep;
use App\Modules\Journey\Services\JourneyEngine;
use App\Modules\Journey\Services\JourneyPublisher;
use App\Modules\Journey\Services\JourneyTrigger;
use App\Modules\Sending\Drivers\FakeDriver;
use App\Modules\Sending\Models\Message;
use App\Modules\Template\Models\Template;
use App\Modules\Template\Models\TemplateVersion;
use App\Modules\Template\Services\TemplateEditorSaver;
use App\Modules\Template\Services\TemplatePins;
use App\Modules\Template\Services\TemplateVersions;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Services\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\StudioFixtures;

uses(RefreshDatabase::class);

/*
 | v1.12 · 4. csomag — VERZIÓ-PIN: a kampány az ütemezéskori, a journey a közzétételkori
 | sablonverziót küldi, nem az élő `template->html`-t.
 */

beforeEach(function () {
    FakeDriver::reset();
    Cache::flush();
    $this->withoutVite();
    $this->workspace = Workspace::factory()->create();
    app(WorkspaceContext::class)->set($this->workspace);
    $this->user = StudioFixtures::user($this->workspace);
    $this->actingAs($this->user);
    Domain::create(['name' => 'pelda.hu', 'status' => 'verified', 'verified_at' => now()]);
    $this->list = ContactList::create(['name' => 'Hírlevél']);
    $this->template = Template::create(['name' => 'Rendes', 'marketing' => true, 'subject' => 'Eredeti tárgy', 'blocks' => pinBlocks('EREDETI')]);
    app(TemplateVersions::class)->snapshot($this->template, 'create');
});

function pinBlocks(string $text, string $address = 'Nádor utca 1., 1051 Budapest'): array
{
    return [
        ['type' => 'section', 'children' => [['type' => 'column', 'children' => [['type' => 'text', 'attrs' => ['content' => $text]]]]]],
        ['type' => 'section', 'children' => [['type' => 'column', 'children' => [
            ['type' => 'footer', 'attrs' => ['company' => 'Kft', 'address' => $address, 'content' => 'x', 'unsubscribe_label' => 'Le', 'preferences_label' => 'Beá']],
        ]]]],
    ];
}

function pinEdit(string $text, ?Template $template = null): void
{
    app(TemplateEditorSaver::class)->save(($template ?? test()->template)->fresh(), ['blocks' => pinBlocks($text)], 'save');
}

function pinMember(string $email): Contact
{
    $recorder = app(ConsentRecorder::class);
    $recorder->confirm($recorder->request($email));
    $contact = Contact::create(['email' => $email, 'status' => 'subscribed']);
    $contact->lists()->attach(test()->list, ['status' => 'subscribed', 'subscribed_at' => now()]);

    return $contact;
}

function pinCampaign(array $extra = []): Campaign
{
    return Campaign::create(array_merge([
        'name' => 'Ősz '.uniqid(), 'subject' => 'Őszi hírek', 'from_email' => 'hirlevel@pelda.hu',
        'template_id' => test()->template->getKey(), 'target_lists' => [(string) test()->list->uuid], 'timezone' => 'Europe/Budapest',
    ], $extra));
}

function pinSchedule(Campaign $campaign): Campaign
{
    return app(CampaignLifecycle::class)->schedule($campaign->fresh(), now('Europe/Budapest')->addDay()->format('Y-m-d H:i'), 'Europe/Budapest');
}

/** @return list<string> a kiment levelek törzse (html + text) */
function pinSent(): array
{
    return collect(FakeDriver::$sent)->flatMap(fn (array $sent) => $sent['bodies'])->map(fn (array $body) => $body['html'].$body['text'])->values()->all();
}

it('az ütemezett kampány az ütemezéskori tartalmat küldi, html-ben és szövegben is', function () {
    pinMember('anna@pelda.hu');
    $campaign = pinSchedule(pinCampaign());
    pinEdit('ATIRT');

    app(StartCampaign::class)($campaign->fresh());

    expect(pinSent())->toHaveCount(1)
        ->and(substr_count(pinSent()[0], 'EREDETI'))->toBe(2)
        ->and(pinSent()[0])->not->toContain('ATIRT');
});

it('a kampány saját preheadere a rögzített tartalomra kerül', function () {
    pinMember('anna@pelda.hu');
    $campaign = pinSchedule(pinCampaign(['preheader' => 'Kampány-előnézet']));
    pinEdit('ATIRT');

    app(StartCampaign::class)($campaign->fresh());

    expect(pinSent()[0])->toContain('EREDETI')->toContain('Kampány-előnézet')->not->toContain('ATIRT');
});

it('a vázlatból indított kampány az indításkorit küldi, a szüneteltetés utáni folytatás is', function () {
    pinMember('anna@pelda.hu');
    $lifecycle = app(CampaignLifecycle::class);
    $campaign = $lifecycle->pause($lifecycle->start(pinCampaign()->fresh()));
    pinEdit('ATIRT');

    $lifecycle->resume($campaign);

    expect(pinSent())->toHaveCount(1)->and(pinSent()[0])->toContain('EREDETI')->not->toContain('ATIRT');
});

it('a visszavétel elengedi, az újraütemezés az akkori tartalmat rögzíti', function () {
    pinMember('anna@pelda.hu');
    $campaign = pinSchedule(pinCampaign());
    pinEdit('ATIRT');

    $draft = app(CampaignLifecycle::class)->unschedule($campaign->fresh());
    expect($draft->template_version_id)->toBeNull();

    app(StartCampaign::class)(pinSchedule($draft));
    expect(pinSent()[0])->toContain('ATIRT')->not->toContain('EREDETI');
});

it('az A/B változatok a saját sablonjuk rögzített verzióját küldik', function () {
    foreach (['a@pelda.hu', 'b@pelda.hu'] as $email) {
        pinMember($email);
    }
    $second = Template::create(['name' => 'Másik', 'marketing' => true, 'blocks' => pinBlocks('BETA-EREDETI')]);
    $campaign = pinCampaign();
    foreach (['A' => null, 'B' => $second->getKey()] as $label => $template) {
        CampaignVariant::create(['campaign_id' => $campaign->getKey(), 'label' => $label, 'weight' => 50, 'template_id' => $template]);
    }

    $campaign = pinSchedule($campaign);
    pinEdit('ATIRT');
    pinEdit('BETA-ATIRT', $second);
    app(StartCampaign::class)($campaign->fresh());

    $all = implode('|', pinSent());
    expect(pinSent())->toHaveCount(2)->and($all)->toContain('BETA-EREDETI')->not->toContain('ATIRT');
});

it('a deploy előtt ütemezett (rögzítetlen) kampány az indításkor rögzül; a már futó az élő sablont küldi', function () {
    pinMember('anna@pelda.hu');
    $scheduled = pinSchedule(pinCampaign());
    Campaign::query()->whereKey($scheduled->getKey())->update(['template_version_id' => null]);
    pinEdit('ATIRT');

    expect(app(CampaignLifecycle::class)->start($scheduled->fresh())->template_version_id)->not->toBeNull();

    Campaign::query()->whereKey($scheduled->getKey())->update(['template_version_id' => null]);
    app(StartCampaign::class)->materialize($scheduled->fresh());
    expect(pinSent()[0])->toContain('ATIRT');
});

it('a helyőrző cím ellenőrzése a kiküldendő, rögzített tartalomra szól', function () {
    pinMember('anna@pelda.hu');
    $campaign = pinSchedule(pinCampaign());
    DB::table('templates')->where('id', $this->template->getKey())->update(['blocks' => json_encode(pinBlocks('x', 'Példa utca 1., 1011 Budapest'))]);

    app(StartCampaign::class)($campaign->fresh());

    expect(pinSent()[0])->toContain('EREDETI');
});

it('változatlan tartalom nem szül új verziót; a mentetlen verziójú (autosave) tartalom igen', function () {
    pinMember('anna@pelda.hu');
    pinSchedule(pinCampaign());
    expect(TemplateVersion::query()->count())->toBe(1);

    app(TemplateEditorSaver::class)->save($this->template->fresh(), ['blocks' => pinBlocks('FELIG')], 'autosave');
    expect(TemplateVersion::query()->count())->toBe(1); // 10 percen belüli autosave: nincs verzió

    $campaign = pinSchedule(pinCampaign());
    expect(TemplateVersion::query()->orderByDesc('number')->first())
        ->reason->toBe('pin')->id->toBe($campaign->template_version_id);
});

it('a rögzített verziót a 100-as felső korlát nem törli', function () {
    pinMember('anna@pelda.hu');
    $campaign = pinSchedule(pinCampaign());
    $pinned = $campaign->template_version_id;
    $row = (array) DB::table('template_versions')->find($pinned);
    unset($row['id']);
    foreach (range(2, TemplateVersions::MAX_VERSIONS + 2) as $n) {
        DB::table('template_versions')->insert(['number' => $n, 'uuid' => (string) Str::uuid(), 'content_hash' => "h{$n}"] + $row);
    }

    pinEdit('UJABB');

    expect(TemplateVersion::query()->whereKey($pinned)->exists())->toBeTrue()
        ->and(TemplateVersion::query()->where('number', 2)->exists())->toBeFalse();
});

it('a kampányoldal jelzi, ha a sablont az ütemezés óta átírták', function () {
    pinMember('anna@pelda.hu');
    $campaign = pinSchedule(pinCampaign());
    $page = fn () => $this->withSession(['workspace_uuid' => $this->workspace->uuid])->get("/campaigns/{$campaign->uuid}");

    $page()->assertInertia(fn ($p) => $p->where('campaign.templateChanged', false));
    app(WorkspaceContext::class)->set($this->workspace);
    pinEdit('ATIRT');
    $page()->assertInertia(fn ($p) => $p->where('campaign.templateChanged', true));
});

/* ---------------------------------------------------------------- journey */

function pinJourney(): Journey
{
    $journey = Journey::create(['name' => 'Üdvözlő', 'trigger_type' => TriggerType::FormSignup->value, 'trigger_config' => []]);
    $node = fn (string $id, string $type, array $config, int $y) => ['id' => $id, 'type' => $type, 'position' => ['x' => 0, 'y' => $y], 'label' => '', 'config' => $config];
    $journey->forceFill(['graph' => [
        'nodes' => [
            $node('t', 'api_event', ['event' => 'signup'], 0),
            $node('send', 'send_email', ['template' => (string) test()->template->uuid, 'from_email' => 'hirlevel@pelda.hu'], 100),
            $node('end', 'exit', [], 200),
        ],
        'edges' => [
            ['id' => 'e1', 'source' => 't', 'sourceHandle' => 'out', 'target' => 'send'],
            ['id' => 'e2', 'source' => 'send', 'sourceHandle' => 'out', 'target' => 'end'],
        ],
    ]])->save();

    return $journey->fresh();
}

it('a közzétett journey a közzétételkori tartalmat és tárgyat küldi', function () {
    pinMember('anna@pelda.hu');
    $journey = pinJourney();
    app(JourneyPublisher::class)->publish($journey);
    app(TemplateEditorSaver::class)->save($this->template->fresh(), ['blocks' => pinBlocks('ATIRT'), 'subject' => 'Átírt tárgy'], 'save');

    app(JourneyTrigger::class)->fire(TriggerType::ApiEvent, 'anna@pelda.hu', ['event' => 'signup']);
    JourneyRun::query()->get()->each(fn (JourneyRun $run) => app(JourneyEngine::class)->tick($run));

    expect(pinSent())->toHaveCount(1)->and(pinSent()[0])->toContain('EREDETI')->not->toContain('ATIRT')
        ->and(Message::query()->sole()->subject)->toBe('Eredeti tárgy');
});

it('a sablon módosítása közzéteendő változás: az újbóli közzététel új verziót hoz, a régi lépés a régit tartja', function () {
    $publisher = app(JourneyPublisher::class);
    $journey = pinJourney();
    $first = $publisher->publish($journey);
    expect($publisher->templatesChanged($journey->fresh()))->toBeFalse()
        ->and($publisher->publish($journey->fresh())->getKey())->toBe($first->getKey());

    pinEdit('ATIRT');
    expect($publisher->templatesChanged($journey->fresh()))->toBeTrue();
    $second = $publisher->publish($journey->fresh());

    $pins = JourneyStep::query()->where('type', 'send_email')->orderBy('id')->pluck('template_version_id', 'journey_version_id');
    expect((int) $second->number)->toBe(2)
        ->and($pins[$first->getKey()])->not->toBe($pins[$second->getKey()])
        ->and($publisher->templatesChanged($journey->fresh()))->toBeFalse();
});

it('más sablonra írt lépésnél a régi rögzítés megszűnik', function () {
    $journey = Journey::create(['name' => 'Lánc', 'trigger_type' => TriggerType::FormSignup->value, 'trigger_config' => []]);
    $step = JourneyStep::create(['journey_id' => $journey->getKey(), 'type' => 'send_email', 'config' => ['template' => (string) $this->template->uuid]]);
    app(JourneyPublisher::class)->pinSteps($journey, null);
    expect($step->fresh()->template_version_id)->not->toBeNull();

    $other = Template::create(['name' => 'Másik', 'marketing' => true, 'blocks' => pinBlocks('MASIK')]);
    $step = $step->fresh();
    $step->update(['config' => ['template' => (string) $other->uuid]]);

    expect($step->fresh()->template_version_id)->toBeNull();
});

it('feloldhatatlan (idegen) verziónál NEM küld mást: az élő sablonra sem esik vissza', function () {
    $other = Template::create(['name' => 'Másik', 'marketing' => true, 'blocks' => pinBlocks('MASIK')]);
    $foreign = app(TemplatePins::class)->pin((int) $other->getKey());

    expect(app(TemplatePins::class)->resolve($foreign, $this->template->fresh()))->toBeNull();

    pinMember('anna@pelda.hu');
    $campaign = pinSchedule(pinCampaign());
    Campaign::query()->whereKey($campaign->getKey())->update(['template_version_id' => $foreign]);

    expect(fn () => app(StartCampaign::class)($campaign->fresh()))->toThrow(InvalidArgumentException::class)
        ->and(pinSent())->toBe([]);
});

/* ---------------------------------------------------------------- review-javítások */

it('ütemezett kampányhoz nem vehető fel és nem törölhető változat — se szerzőnek, se publikálónak', function (string $role) {
    pinMember('anna@pelda.hu');
    $campaign = pinSchedule(pinCampaign());
    $variant = CampaignVariant::create(['campaign_id' => $campaign->getKey(), 'label' => 'A', 'subject' => 'X', 'weight' => 50]);
    $as = fn () => $this->actingAs(StudioFixtures::user($this->workspace, $role))->withSession(['workspace_uuid' => $this->workspace->uuid]);

    $as()->post("/campaigns/{$campaign->uuid}/variants", ['label' => 'B', 'templateUuid' => (string) $this->template->uuid, 'weight' => 50])->assertSessionHas('error');
    $as()->delete("/campaigns/{$campaign->uuid}/variants/{$variant->uuid}")->assertSessionHas('error');

    app(WorkspaceContext::class)->set($this->workspace);
    expect($campaign->variants()->pluck('label')->all())->toBe(['A'])
        ->and($campaign->fresh()->status)->toBe('scheduled');
})->with(['author', 'editor']);

it('az ütemező a RÖGZÍTETT tartalmat ellenőrzi és küldi, nem az élő sablont', function () {
    pinMember('anna@pelda.hu');
    $campaign = pinSchedule(pinCampaign());
    DB::table('templates')->where('id', $this->template->getKey())->update(['blocks' => json_encode(pinBlocks('ATIRT', 'Példa utca 1., 1011 Budapest'))]);
    $this->travel(2)->days();

    $this->artisan('campaigns:dispatch-scheduled')->assertSuccessful();

    app(WorkspaceContext::class)->set($this->workspace);
    expect($campaign->fresh()->status)->toBe('sent')
        ->and(pinSent())->toHaveCount(1)
        ->and(pinSent()[0])->toContain('EREDETI')->not->toContain('ATIRT');
});

it('a verzió kötegenként egyszer töltődik be, a címzettek számától függetlenül — változatlan sablonnál is', function (bool $edit) {
    foreach (range(1, 5) as $n) {
        pinMember("c{$n}@pelda.hu");
    }
    $campaign = app(CampaignLifecycle::class)->start(pinSchedule(pinCampaign()));
    if ($edit) {
        pinEdit('ATIRT');
    }
    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += (int) str_starts_with($query->sql, 'select * from "template_versions"');
    });

    app(StartCampaign::class)->materialize($campaign);

    expect(pinSent())->toHaveCount(5)->and($reads)->toBe(1);
})->with([false, true]);

it('a régi lánc újraaktiválása a mostani tartalmat rögzíti', function () {
    $journey = Journey::create(['name' => 'Lánc', 'trigger_type' => TriggerType::FormSignup->value, 'trigger_config' => []]);
    $step = JourneyStep::create(['journey_id' => $journey->getKey(), 'type' => 'send_email', 'config' => ['template' => (string) $this->template->uuid, 'from_email' => 'hirlevel@pelda.hu']]);
    $journey->forceFill(['first_step_id' => $step->getKey()])->save();
    $activate = fn () => $this->withSession(['workspace_uuid' => $this->workspace->uuid])->post("/journeys/{$journey->uuid}/activate")->assertSessionHas('success');

    $activate();
    app(WorkspaceContext::class)->set($this->workspace);
    $first = $step->fresh()->template_version_id;
    Journey::query()->whereKey($journey->getKey())->update(['status' => 'paused']);
    pinEdit('ATIRT');
    $activate();

    app(WorkspaceContext::class)->set($this->workspace);
    expect($first)->not->toBeNull()->and($step->fresh()->template_version_id)->not->toBe($first);
});

it('a hőtérkép a kiküldött, rögzített verziót mutatja', function () {
    pinMember('anna@pelda.hu');
    $campaign = pinSchedule(pinCampaign());
    $this->travel(1)->hours();
    pinEdit('ATIRT');
    app(StartCampaign::class)($campaign->fresh());

    $map = app(HeatmapRenderer::class)->render($campaign->fresh());

    expect($map['html'])->toContain('EREDETI')->not->toContain('ATIRT')
        ->and($map['versionNumber'])->toBe(1)->and($map['templateChanged'])->toBeTrue();
});

it('ütemezett kampány sablonváltásánál a zár a mentés ELŐTT jön, és az új sablon rögzül', function () {
    pinMember('anna@pelda.hu');
    $campaign = pinCampaign();
    $at = now('Europe/Budapest')->addDays(2)->format('Y-m-d H:i');
    $campaign->forceFill(['send_mode' => 'later', 'scheduled_local' => $at])->save();
    $campaign = app(CampaignLifecycle::class)->schedule($campaign->fresh(), $at, 'Europe/Budapest');
    $other = Template::create(['name' => 'Másik', 'marketing' => true, 'blocks' => pinBlocks('MASIK')]);

    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    $this->actingAs(StudioFixtures::user($this->workspace, 'editor'))->withSession(['workspace_uuid' => $this->workspace->uuid])
        ->put("/campaigns/{$campaign->uuid}", [
            'name' => $campaign->name, 'subject' => $campaign->subject, 'fromEmail' => $campaign->from_email,
            'templateUuid' => (string) $other->uuid, 'targetLists' => [(string) $this->list->uuid],
            'sendMode' => 'later', 'scheduledLocal' => $at, 'timezone' => 'Europe/Budapest',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

    app(WorkspaceContext::class)->set($this->workspace);
    $lock = collect($sql)->search(fn (string $q) => str_contains($q, 'from "templates"') && str_contains($q, 'for update'));
    $save = collect($sql)->search(fn (string $q) => str_starts_with($q, 'update "campaigns"'));
    $pinned = TemplateVersion::query()->findOrFail($campaign->fresh()->template_version_id);

    expect($lock)->toBeInt()->toBeLessThan($save)
        ->and((int) $pinned->template_id)->toBe((int) $other->getKey());
});
