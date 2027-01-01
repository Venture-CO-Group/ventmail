<?php

declare(strict_types=1);

namespace App\Modules\Template\Services;

use App\Modules\Template\Models\Template;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Services\WorkspaceSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A HELYŐRZŐ postai címek cseréje a meglévő sablonokban (v1.12 · 1. csomag, D319, D320).
 *
 * A lábléc címe a sablon blokk-fájába íródik: aki a postai cím beállítása ELŐTT készített
 * sablont, annál a kampányindítás a beállítás után is blokkolna (D64). A csere CSAK a katalógus
 * kitalált címét érinti; a kézzel beírt cím marad. Minden csere a szerkesztő mentési útján megy
 * (publikálási kapu, új verzió, audit), tehát visszaállítható.
 */
final class PlaceholderAddresses
{
    /** Egy kérésben legfeljebb ennyi sablon íródik át (a kihagyottak nem fogyasztják a keretet). */
    public const BATCH = 200;

    public function __construct(
        private readonly TemplateCompliance $compliance,
        private readonly TemplateEditorSaver $saver,
    ) {}

    public function count(): int
    {
        return $this->query()->count();
    }

    /** @return array{replaced: int, skipped: list<string>} az átírt sablonok száma és a kihagyottak neve */
    public function replace(Workspace $workspace, int $batch = self::BATCH): array
    {
        $replaced = 0;
        $skipped = [];

        foreach ($this->query()->orderBy('id')->pluck('name', 'id') as $id => $name) {
            if ($replaced >= $batch) {
                break;
            }

            try {
                $replaced += (int) DB::transaction(fn (): bool => $this->replaceOne($workspace, (int) $id));
            } catch (Throwable $e) {
                // Egy zárolt vagy a mai szabályoknak nem megfelelő sablon nem állítja meg a többit. A
                // kivétel szövege kimarad a naplóból: a sablon tartalmát (címet) idézheti.
                Log::warning('A helyőrző postai cím cseréje kimaradt egy sablonnál.', ['template_id' => $id, 'exception' => $e::class]);
                $skipped[] = (string) $name;
            }
        }

        return ['replaced' => $replaced, 'skipped' => $skipped];
    }

    private function replaceOne(Workspace $workspace, int $id): bool
    {
        // A CÍM FRISSEN, zár alatt: a futás közben javított cím helyett a régi nem íródhat be — az már
        // nem helyőrző, tehát a következő csere sem javítaná.
        $current = Workspace::query()->whereKey($workspace->getKey())->sharedLock()->firstOrFail();
        $address = WorkspaceSettings::postalAddress($current);

        // A fa a ZÁR ALATT olvasódik: egy közben mentett szerkesztés nem íródhat felül.
        $template = Template::query()->whereKey($id)->lockForUpdate()->first();

        if ($address === '' || $template === null || ! $this->compliance->hasPlaceholderAddress((array) $template->blocks)) {
            return false;
        }

        $this->saver->save($template, [
            'blocks' => $this->compliance->replacePlaceholderAddress((array) $template->blocks, $address),
        ], 'save');

        return true;
    }

    /**
     * Ugyanaz a normalizálás, mint a `TemplateCompliance::isPlaceholderAddress()`-é (kisbetű, egy
     * szóköz): amit a kampánykapu helyőrzőnek lát, azt a csere is megtalálja.
     *
     * @return Builder<Template>
     */
    private function query(): Builder
    {
        $placeholders = TemplateCompliance::placeholderAddresses();
        $normalized = static fn (string $sql): string => "lower(btrim(regexp_replace({$sql}, '\\s+', ' ', 'g')))";

        return Template::query()->whereRaw(
            "exists (select 1 from jsonb_path_query(blocks, '$.** ? (@.type == \"footer\").attrs.address') as a(value)"
            .' where '.$normalized("a.value #>> '{}'").' in ('.implode(',', array_fill(0, count($placeholders), $normalized('?::text'))).'))',
            $placeholders,
        );
    }
}
