<?php

declare(strict_types=1);

namespace App\Modules\Template\Services;

use App\Modules\Campaign\Models\Campaign;
use App\Modules\Campaign\Models\CampaignVariant;
use App\Modules\Journey\Models\Journey;
use App\Modules\Journey\Models\JourneyRun;
use App\Modules\Journey\Models\JourneyStep;
use App\Modules\Template\Models\Template;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * HOL HASZNÁLJÁK a sablont úgy, hogy a törlése egy FUTÓ küldést törne el (B2)?
 *
 * - kampány ütemezve / küldés alatt / szüneteltetve (a folytatás `no_template`-re futna);
 * - ilyen kampány változata (A/B);
 * - aktív vagy szüneteltetett journey `send_email` lépése.
 *
 * A piszkozat kampány nem blokkol (még nem küld, a szerkesztője választhat másikat), a
 * `sent` / `canceled` végállapot sem (a levél már kiment, a soft delete a tartalmát nem
 * érinti — és egy egyszer használt sablon különben soha nem lenne törölhető).
 */
final class TemplateUsage
{
    private const ACTIVE_CAMPAIGN = ['scheduled', 'sending', 'paused'];

    private const ACTIVE_JOURNEY = ['active', 'paused'];

    /**
     * ÍRHATÓ-E a sablon a jelenlegi felhasználónak? (review B1) — `null`, ha igen; különben a
     * felhasználónak szóló indoklás.
     *
     * Az AKTÍV kampányhoz (ütemezett / küldés alatti / szüneteltetett, változattal együtt) vagy
     * aktív journey-hez kötött sablon tartalma a JÓVÁHAGYOTT, kiküldés előtt álló levél. A
     * v1.12 óta a küldés a RÖGZÍTETT verziót használja (`TemplatePins`), de a deploy előtt élesített
     * soroknál nincs pin (ott az élő sablon megy ki), és a következő közzététel az új tartalmat
     * viszi. Írása ezért `template.publish`
     * képességet kér — a `template.create` (szerző) ezt nem kerülheti meg. A kézi mentés, az
     * autosave és a verzió-visszaállítás egyaránt ezt kérdezi.
     *
     * Miért TILTÁS, és nem „vissza vázlatba" (D116 mintája): a D116 a kampány SAJÁT
     * szerkesztőjében, kifejezett mentésre dolgozik, és a `scheduled → draft` érvényes átmenet.
     * Itt egy sablon TÖBB kampányban és journey-ben is élhet, a `sending` / `paused` kampányt és
     * az aktív journey-t nem lehet vázlatba venni, és egy másik képernyőn futó AUTOSAVE csendben
     * vonna vissza (akár több) publikáló által ütemezett kampányt. Az egységes, kiszámítható
     * szabály: publikálási jog nélkül az aktív sablon nem írható; a szerző másolatot készíthet.
     */
    public function writeDenial(Template $template): ?string
    {
        if (Gate::allows('template.publish')) {
            return null;
        }

        $blockers = $this->blockers($template);

        if ($blockers['campaigns'] === [] && $blockers['journeys'] === []) {
            return null;
        }

        return __('studio.templates.publishLocked', [
            'uses' => implode(', ', [...$blockers['campaigns'], ...$blockers['journeys']]),
        ]);
    }

    /**
     * A KÜLDÉSRE ÉLESÍTETT sablon-sorok zárja (`FOR UPDATE`, id-sorrendben, review SEC4-S1) — a kampány
     * indítása / ütemezése és a journey publikálása hívja a SAJÁT tranzakciójában. A szerkesztő
     * mentése (`FOR UPDATE`) addig vár; utána a `writeDenial()` már az aktív használatot látja.
     * A v1.12 óta nem megosztott: az élesítés verziót is rögzíthet (`TemplatePins`), és két megosztott
     * zár egyidejű bővítése holtpont.
     *
     * @param  list<int|null>  $ids  sablon-id-k
     */
    public function lockForActivation(array $ids): void
    {
        $ids = array_values(array_unique(array_filter($ids, static fn ($id): bool => $id !== null)));

        if ($ids !== []) {
            Template::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    /** @param list<string> $uuids sablon-uuid-k (a journey lépései uuid-dal hivatkoznak) */
    public function lockForActivationByUuid(array $uuids): void
    {
        // CSAK érvényes uuid (review m5-r5 S1): a `uuid` oszlop típusos, egy `"x"` hivatkozás
        // `22P02`-vel 500-at adna a validátor `reference_missing` hibája helyett.
        $uuids = array_values(array_unique(array_filter(
            array_map(static fn ($uuid): string => strtolower(trim((string) $uuid)), $uuids),
            static fn (string $uuid): bool => Str::isUuid($uuid),
        )));

        if ($uuids !== []) {
            Template::query()->whereIn('uuid', $uuids)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    /**
     * AKTÍV HASZNÁLAT több sablonra egyszerre (v1.12 · 5. csomag) — ugyanaz a szabály, mint a
     * `blockers()`-é (paritásteszt őrzi), de a sablonok számától FÜGGETLEN számú lekérdezéssel.
     *
     * - `locked`: a mostani felhasználónak írásvédett-e;
     * - `live`: van-e köztük olyan küldés, amely NEM rögzített verziót visz (a v1.12 előtt élesített
     *   sor) — arra a sablon módosítása azonnal hat.
     *
     * @param  iterable<Template>  $templates
     * @return array<int, array{names: list<string>, locked: bool, live: bool}> sablon-id → használat
     */
    public function activeUses(iterable $templates): array
    {
        $ids = [];

        foreach ($templates as $template) {
            $ids[(string) $template->uuid] = (int) $template->getKey();
        }

        if ($ids === []) {
            return [];
        }

        $names = [];
        $live = [];
        $active = Campaign::query()->whereIn('status', self::ACTIVE_CAMPAIGN)->get(['id', 'name', 'template_id', 'template_version_id']);
        $campaigns = $active->pluck('name', 'id');

        foreach ($active->whereIn('template_id', $ids) as $campaign) {
            $names[(int) $campaign->template_id]['c'.$campaign->getKey()] = (string) $campaign->name;
            $live[(int) $campaign->template_id] = ($live[(int) $campaign->template_id] ?? false) || $campaign->template_version_id === null;
        }

        foreach (CampaignVariant::query()->whereIn('campaign_id', $campaigns->keys())->whereIn('template_id', $ids)->get(['campaign_id', 'template_id', 'template_version_id']) as $variant) {
            $names[(int) $variant->template_id]['c'.$variant->campaign_id] = (string) $campaigns[$variant->campaign_id];
            $live[(int) $variant->template_id] = ($live[(int) $variant->template_id] ?? false) || $variant->template_version_id === null;
        }

        $journeys = Journey::query()->whereIn('status', self::ACTIVE_JOURNEY)->get(['id', 'name', 'current_version_id'])->keyBy('id');
        // Egy KORÁBBI verzió lépése csak akkor küld, ha van még rajta futó kontakt.
        $running = JourneyRun::query()->whereIn('journey_id', $journeys->keys())->whereIn('status', ['active', 'waiting'])
            ->distinct()->get(['journey_id', 'journey_version_id'])
            ->map(static fn (JourneyRun $run): string => $run->journey_id.':'.$run->journey_version_id)->flip();

        $steps = JourneyStep::query()->where('type', 'send_email')->whereIn('journey_id', $journeys->keys())
            ->whereIn('config->template', array_keys($ids))
            ->get(['journey_id', 'journey_version_id', 'config', 'template_version_id']);

        foreach ($steps as $step) {
            $id = $ids[(string) $step->config['template']];
            $journey = $journeys[$step->journey_id];
            $sends = $step->journey_version_id === $journey->current_version_id || $running->has($step->journey_id.':'.$step->journey_version_id);

            $names[$id]['j'.$step->journey_id] = (string) $journey->name;
            $live[$id] = ($live[$id] ?? false) || ($sends && $step->template_version_id === null);
        }

        $locked = ! Gate::allows('template.publish');
        $result = [];

        foreach ($names as $id => $uses) {
            sort($uses);
            $result[$id] = ['names' => array_values($uses), 'locked' => $locked, 'live' => $live[$id]];
        }

        return $result;
    }

    /** @return array{campaigns: list<string>, journeys: list<string>} a blokkoló hivatkozások nevei */
    public function blockers(Template $template): array
    {
        $activeCampaigns = Campaign::query()->whereIn('status', self::ACTIVE_CAMPAIGN);

        $campaigns = (clone $activeCampaigns)
            ->where(function ($query) use ($template): void {
                $query->where('template_id', $template->getKey())
                    ->orWhereIn('id', CampaignVariant::query()->where('template_id', $template->getKey())->select('campaign_id'));
            })
            ->orderBy('name')
            ->pluck('name')
            ->map(static fn ($name) => (string) $name)
            ->all();

        $journeys = Journey::query()
            ->whereIn('status', self::ACTIVE_JOURNEY)
            ->whereIn('id', JourneyStep::query()
                ->where('type', 'send_email')
                ->where('config->template', (string) $template->uuid)
                ->select('journey_id'))
            ->orderBy('name')
            ->pluck('name')
            ->map(static fn ($name) => (string) $name)
            ->all();

        return ['campaigns' => array_values($campaigns), 'journeys' => array_values($journeys)];
    }
}
