<?php

declare(strict_types=1);

namespace App\Modules\Template\Services;

use App\Modules\Template\Models\Template;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
    /** Egy kérésben legfeljebb ennyi sablon fordul újra. */
    public const BATCH = 200;

    public function __construct(
        private readonly TemplateCompliance $compliance,
        private readonly TemplateEditorSaver $saver,
    ) {}

    public function count(): int
    {
        return $this->query()->count();
    }

    /** @return int a ténylegesen átírt sablonok száma */
    public function replace(string $address): int
    {
        $replaced = 0;

        foreach ($this->query()->orderBy('id')->limit(self::BATCH)->pluck('id') as $id) {
            try {
                $replaced += DB::transaction(function () use ($id, $address): int {
                    // A fa a ZÁR ALATT olvasódik: egy közben mentett szerkesztés nem íródhat felül.
                    $template = Template::query()->whereKey($id)->lockForUpdate()->first();

                    if ($template === null || ! $this->compliance->hasPlaceholderAddress((array) $template->blocks)) {
                        return 0;
                    }

                    $this->saver->save($template, [
                        'blocks' => $this->compliance->replacePlaceholderAddress((array) $template->blocks, $address),
                    ], 'save');

                    return 1;
                });
            } catch (ValidationException|TemplatePublishLocked) {
                // Egy régi, a mai szabályoknak nem megfelelő vagy zárolt sablon nem állítja meg a többit;
                // a hátralévők számát az oldal kiírja.
                continue;
            }
        }

        return $replaced;
    }

    /** @return Builder<Template> */
    private function query(): Builder
    {
        $placeholders = TemplateCompliance::placeholderAddresses();

        return Template::query()->whereRaw(
            "exists (select 1 from jsonb_path_query(blocks, '$.** ? (@.type == \"footer\").attrs.address') as a(value)"
            .' where btrim(a.value #>> \'{}\') in ('.implode(',', array_fill(0, count($placeholders), '?')).'))',
            $placeholders,
        );
    }
}
