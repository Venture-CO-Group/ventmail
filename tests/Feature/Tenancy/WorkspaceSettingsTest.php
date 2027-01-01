<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Campaign\Models\Campaign;
use App\Modules\Campaign\Services\CampaignChecklist;
use App\Modules\StoredTemplates\Models\StoredTemplate;
use App\Modules\StoredTemplates\Models\StoredTemplateVersion;
use App\Modules\Template\Data\EditorCatalog;
use App\Modules\Template\Models\SavedBlock;
use App\Modules\Template\Models\Template;
use App\Modules\Template\Models\TemplateVersion;
use App\Modules\Template\Services\PlaceholderAddresses;
use App\Modules\Template\Services\TemplateCompliance;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Services\WorkspaceContext;
use App\Support\WorkspaceTimezone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\StudioFixtures;

uses(RefreshDatabase::class);

/*
 | v1.12 · 1. csomag — WORKSPACE-BEÁLLÍTÁSOK: időzóna és postai cím felületről.
 |
 | A postai cím nélkül a kampány nem indítható (D64, helyőrző cím): ez az oldal oldja fel.
 */

const WS_ADDRESS = "Nádor utca 1.\n1051 Budapest";

beforeEach(function () {
    $this->workspace = Workspace::factory()->create(['name' => 'Alfa', 'settings' => ['locale' => 'hu']]);
    app(WorkspaceContext::class)->set($this->workspace);
    $this->user = StudioFixtures::user($this->workspace);
    $this->withoutVite();
});

function wsAs($test, string $role = 'owner')
{
    $user = $role === 'owner' ? $test->user : StudioFixtures::user($test->workspace, $role);

    return $test->actingAs($user)->withSession(['workspace_uuid' => $test->workspace->uuid]);
}

function wsTemplate(string $name, string $address): Template
{
    return Template::create([
        'name' => $name,
        'marketing' => true,
        'blocks' => [['type' => 'section', 'children' => [['type' => 'column', 'children' => [
            ['type' => 'text', 'attrs' => ['content' => 'Szia!']],
            ['type' => 'footer', 'attrs' => ['company' => 'Kft', 'address' => $address]],
        ]]]]],
    ]);
}

it('az oldal a jelenlegi beállításokat és a zónákat adja', function () {
    $this->workspace->update(['settings' => ['timezone' => 'Europe/Budapest', 'postal_address' => WS_ADDRESS]]);

    wsAs($this)->get('/settings/workspace')->assertOk()->assertInertia(fn ($page) => $page
        ->component('Tenancy/Settings')
        ->where('settings.timezone', 'Europe/Budapest')
        ->where('settings.postalAddress', WS_ADDRESS)
        ->where('placeholderTemplates', 0)
        ->has('timezones'));
});

it('a mentés mindkét értéket írja, a többi kulcsot nem bántja, és a fogyasztók látják', function () {
    wsAs($this)->put('/settings/workspace', ['timezone' => 'America/New_York', 'postal_address' => "  Nádor utca 1. \r\n\r\n 1051 Budapest  "])
        ->assertRedirect()->assertSessionHasNoErrors();

    $fresh = $this->workspace->fresh();

    expect($fresh->settings)->toEqual(['locale' => 'hu', 'timezone' => 'America/New_York', 'postal_address' => WS_ADDRESS])
        ->and(WorkspaceTimezone::for($fresh))->toBe('America/New_York')
        ->and(EditorCatalog::footerDefaults($fresh)['address'])->toBe(WS_ADDRESS);
});

it('üres érték: a kulcs kikerül, nem üres szöveg marad', function () {
    $this->workspace->update(['settings' => ['locale' => 'hu', 'timezone' => 'Europe/Budapest', 'postal_address' => WS_ADDRESS]]);

    wsAs($this)->put('/settings/workspace', ['timezone' => '', 'postal_address' => ''])->assertSessionHasNoErrors();

    expect($this->workspace->fresh()->settings)->toEqual(['locale' => 'hu']);
});

it('hiányos kérés nem töröl csendben', function () {
    $this->workspace->update(['settings' => ['postal_address' => WS_ADDRESS]]);

    wsAs($this)->put('/settings/workspace', ['timezone' => 'Europe/Budapest'])->assertSessionHasErrors('postal_address');

    expect($this->workspace->fresh()->settings)->toEqual(['postal_address' => WS_ADDRESS]);
});

it('érvénytelen érték elutasítva, semmi nem íródik', function (array $input, string $field) {
    wsAs($this)->put('/settings/workspace', $input + ['timezone' => 'Europe/Budapest', 'postal_address' => WS_ADDRESS])
        ->assertSessionHasErrors($field);

    expect($this->workspace->fresh()->settings)->toEqual(['locale' => 'hu']);
})->with([
    'elgépelt zóna' => [['timezone' => 'Europe/Budapesst'], 'timezone'],
    'tömb zónaként' => [['timezone' => ['Europe/Budapest']], 'timezone'],
    'túl rövid cím' => [['postal_address' => 'Bp. 1.'], 'postal_address'],
    'túl hosszú cím' => [['postal_address' => str_repeat('Nádor utca ', 40)], 'postal_address'],
    'túl sok sor' => [['postal_address' => "Alfa Kft.\nA\nB\nC\nD\n1051 Budapest"], 'postal_address'],
    'magyar helyőrző' => [['postal_address' => '1000 Példaváros, Minta utca 1.'], 'postal_address'],
    'angol helyőrző, más írásmóddal' => [['postal_address' => '1  EXAMPLE street, 1000 Example City'], 'postal_address'],
    'merge-tag' => [['postal_address' => 'Nádor utca {{ contact.email }}'], 'postal_address'],
    'iránykarakter' => [['postal_address' => "Nádor utca \u{202E}1., Budapest"], 'postal_address'],
    'nullbájt' => [['postal_address' => "Nádor utca\x00 1., Budapest"], 'postal_address'],
    'tömb címként' => [['postal_address' => ['Nádor utca 1.']], 'postal_address'],
    'kódolt merge-tag' => [['postal_address' => 'Nádor utca %7B%7b contact.email %7D%7D'], 'postal_address'],
    'címzett-változó' => [['postal_address' => 'Nádor utca %recipient_email%'], 'postal_address'],
    'XML-ben tiltott kódpont' => [['postal_address' => "Nádor utca \u{FFFE}1., Budapest"], 'postal_address'],
    'C1 vezérlő' => [['postal_address' => "Nádor utca \u{0085}1., Budapest"], 'postal_address'],
    'betű nélkül' => [['postal_address' => '1234567890 11'], 'postal_address'],
]);

it('csak workspace.manage: más szerep se nem látja, se nem írja', function (string $role) {
    wsAs($this, $role)->get('/settings/workspace')->assertForbidden();
    wsAs($this, $role)->put('/settings/workspace', ['timezone' => 'Europe/Paris', 'postal_address' => WS_ADDRESS])->assertForbidden();
    wsAs($this, $role)->post('/settings/workspace/apply-address')->assertForbidden();

    expect($this->workspace->fresh()->settings)->toEqual(['locale' => 'hu']);
})->with(['developer', 'editor', 'author', 'analyst']);

it('admin írhatja', function () {
    wsAs($this, 'admin')->put('/settings/workspace', ['timezone' => 'Europe/Paris', 'postal_address' => WS_ADDRESS])->assertSessionHasNoErrors();

    expect($this->workspace->fresh()->settings['timezone'])->toBe('Europe/Paris');
});

it('AUDIT: a változás ténye és az időzóna — a postai cím értéke nélkül', function () {
    wsAs($this)->put('/settings/workspace', ['timezone' => 'Europe/Paris', 'postal_address' => WS_ADDRESS]);

    $row = AuditLog::query()->where('action', 'workspace.settings_updated')->sole();

    expect($row->workspace_id)->toBe($this->workspace->id)
        ->and($row->user_id)->toBe($this->user->id)
        ->and($row->context['changed'])->toEqualCanonicalizing(['timezone', 'postal_address'])
        ->and($row->after)->toEqual(['timezone' => 'Europe/Paris'])
        ->and(json_encode($row->getAttributes(), JSON_UNESCAPED_UNICODE))->not->toContain('Nádor');
});

it('változatlan mentés nem ír audit-sort', function () {
    $this->workspace->update(['settings' => ['timezone' => 'Europe/Paris', 'postal_address' => WS_ADDRESS]]);

    wsAs($this)->put('/settings/workspace', ['timezone' => 'Europe/Paris', 'postal_address' => WS_ADDRESS])->assertSessionHasNoErrors();

    expect(AuditLog::query()->where('action', 'workspace.settings_updated')->count())->toBe(0);
});

it('a HELYŐRZŐ cím cseréje a meglévő sablonokban feloldja a kampány-ellenőrzést', function () {
    $placeholder = wsTemplate('Helyőrző', (string) __('editor.defaults.footerAddress', [], 'en'));
    $own = wsTemplate('Saját', 'Fő tér 2., 9021 Győr');
    $ownHtml = (string) $own->fresh()->html;
    $campaign = Campaign::create(['name' => 'K', 'subject' => 'S', 'template_id' => $placeholder->getKey()]);
    $compliance = fn () => collect(app(CampaignChecklist::class)->evaluate($campaign->fresh())['checks'])->firstWhere('key', 'compliance')['ok'];

    expect($compliance())->toBeFalse();

    wsAs($this)->put('/settings/workspace', ['timezone' => '', 'postal_address' => WS_ADDRESS]);
    wsAs($this)->get('/settings/workspace')->assertInertia(fn ($page) => $page->where('placeholderTemplates', 1));
    wsAs($this)->post('/settings/workspace/apply-address')->assertRedirect()->assertSessionHas('success');

    app(WorkspaceContext::class)->set($this->workspace->fresh());

    expect($compliance())->toBeTrue()
        ->and((string) $placeholder->fresh()->html)->toContain('Nádor utca 1.')
        ->and((string) $own->fresh()->html)->toBe($ownHtml)
        ->and(TemplateVersion::query()->where('template_id', $placeholder->getKey())->count())->toBe(1)
        ->and(app(TemplateCompliance::class)->hasPlaceholderAddress((array) $placeholder->fresh()->blocks))->toBeFalse();
});

it('a csere a MÁSIK workspace sablonjához nem nyúl', function () {
    $other = Workspace::factory()->create();
    $foreign = app(WorkspaceContext::class)->runFor($other, fn () => wsTemplate('Idegen', (string) __('editor.defaults.footerAddress')));
    $this->workspace->update(['settings' => ['postal_address' => WS_ADDRESS]]);

    wsAs($this)->post('/settings/workspace/apply-address');

    $html = app(WorkspaceContext::class)->runFor($other, fn () => (string) Template::query()->whereKey($foreign->getKey())->sole()->html);

    expect($html)->not->toContain('Nádor');
});

it('cím nélkül nincs mit cserélni: hibaüzenet, a sablon változatlan', function () {
    $template = wsTemplate('Helyőrző', (string) __('editor.defaults.footerAddress'));

    wsAs($this)->post('/settings/workspace/apply-address')->assertSessionHas('error');

    expect(app(TemplateCompliance::class)->hasPlaceholderAddress((array) $template->fresh()->blocks))->toBeTrue();
});

it('D318: a csere után SEMELYIK audit-sorban nincs ott a postai cím', function () {
    wsTemplate('Helyőrző', (string) __('editor.defaults.footerAddress'));
    wsAs($this)->put('/settings/workspace', ['timezone' => '', 'postal_address' => WS_ADDRESS]);
    wsAs($this)->post('/settings/workspace/apply-address')->assertSessionHas('success');

    // Az elmentett lábléc-blokk és a tárolt sablon ugyanezt a címet viszi.
    SavedBlock::create(['name' => 'Lábléc', 'kind' => 'block', 'block' => ['type' => 'footer', 'attrs' => ['address' => WS_ADDRESS]]]);
    $stored = StoredTemplate::create(['name' => 'kozos']);
    StoredTemplateVersion::create(['stored_template_id' => $stored->getKey(), 'version' => 1, 'body' => '<p>'.WS_ADDRESS.'</p>', 'body_text' => WS_ADDRESS, 'is_active' => true]);

    $all = AuditLog::query()->get()->map(fn (AuditLog $row) => json_encode([$row->before, $row->after, $row->context], JSON_UNESCAPED_UNICODE))->implode("\n");

    expect(AuditLog::query()->where('action', 'workspace.address_applied')->sole()->context['templates'])->toBe(1)
        ->and($all)->not->toContain('Nádor');
});

it('a más írásmódú és a tördelt helyőrzőt is megtalálja, mint a kampánykapu', function () {
    wsTemplate('Nagybetűs', "1  EXAMPLE Street,\n1000 Example City");
    wsTemplate('Orosz', mb_strtoupper((string) __('editor.defaults.footerAddress', [], 'ru')));
    $this->workspace->update(['settings' => ['postal_address' => WS_ADDRESS]]);

    expect(app(PlaceholderAddresses::class)->replace($this->workspace))->toBe(['replaced' => 2, 'skipped' => []])
        ->and(app(PlaceholderAddresses::class)->count())->toBe(0);
});

it('egy nem menthető sablon nem állítja meg a többit, nem fogyaszt keretet, és név szerint megjelenik', function () {
    $broken = wsTemplate('Hibás', (string) __('editor.defaults.footerAddress'));
    $blocks = (array) $broken->blocks;
    $blocks[0]['children'][0]['children'][] = ['type' => 'nincs-ilyen'];
    DB::table('templates')->where('id', $broken->getKey())->update(['blocks' => json_encode($blocks)]);
    $good = wsTemplate('Jó', (string) __('editor.defaults.footerAddress'));
    $this->workspace->update(['settings' => ['postal_address' => WS_ADDRESS]]);

    expect(app(PlaceholderAddresses::class)->replace($this->workspace, batch: 1))->toBe(['replaced' => 1, 'skipped' => ['Hibás']])
        ->and((string) $good->fresh()->html)->toContain('Nádor');

    wsAs($this)->post('/settings/workspace/apply-address')->assertSessionHas('error', fn (string $message) => str_contains($message, 'Hibás'));
});
