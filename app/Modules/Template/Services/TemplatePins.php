<?php

declare(strict_types=1);

namespace App\Modules\Template\Services;

use App\Modules\Template\Models\Template;
use App\Modules\Template\Models\TemplateVersion;
use Illuminate\Support\Facades\Log;

/**
 * VERZIÓ-PIN (v1.12 · 4. csomag, D326–D329): a küldésre élesített tartalom rögzítése.
 *
 * Ütemezéskor / indításkor / közzétételkor a sablon AKKORI tartalma verzióként rögzül, és a küldés
 * ezt olvassa — egy közben átírt sablon nem változtatja meg a jóváhagyott levelet, és egy kampány két
 * fele nem kaphat két különböző levelet.
 */
final class TemplatePins
{
    /** @var array<string, Template> „verzió:sablon” → lefordított tartalom (a verzió megváltoztathatatlan) */
    private array $resolved = [];

    public function __construct(private readonly TemplateVersions $versions) {}

    /** A sablon MOSTANI tartalmát hordozó verzió id-ja; ha nincs ilyen, elkészül. */
    public function pin(?int $templateId): ?int
    {
        // FRISS sor, FOR UPDATE: a `snapshot()` is ezt kéri, és egy megosztott zár bővítése két egyidejű
        // élesítésnél holtpont volna.
        $template = $templateId === null ? null : Template::query()->whereKey($templateId)->lockForUpdate()->first();

        if ($template === null) {
            return null;
        }

        $latest = $this->latest($template);

        if ($latest !== null && self::sameContent($template, $latest)) {
            return (int) $latest->getKey();
        }

        return (int) ($this->versions->snapshot($template, 'pin') ?? $this->latest($template))?->getKey() ?: null;
    }

    /**
     * A KIKÜLDENDŐ sablon. Pin nélkül (vagy változatlan tartalomnál) az élő sor; különben egy NEM
     * menthető másolat a rögzített verzió tartalmával, a blokkfából újrafordítva.
     *
     * `null`, ha a rögzített verzió nem oldható fel: a jóváhagyott tartalom helyett nem megy ki más.
     *
     * A hívás lekérdez és összehasonlít: a küldő köteg az eredményt megjegyzi (`SendCampaignChunk`).
     */
    public function resolve(?int $versionId, Template $live): ?Template
    {
        if ($versionId === null) {
            return $live;
        }

        $key = $versionId.':'.$live->getKey();

        if (isset($this->resolved[$key])) {
            return $this->resolved[$key];
        }

        $version = TemplateVersion::query()->whereKey($versionId)->where('template_id', $live->getKey())->first();

        if ($version === null) {
            Log::error('A rögzített sablonverzió nem található; a küldés nem esik vissza az élő sablonra.', [
                'template' => (string) $live->uuid,
                'version' => $versionId,
            ]);

            return null;
        }

        if (self::sameContent($live, $version)) {
            return $live;
        }

        $pinned = new Template;
        $pinned->forceFill([
            'id' => $live->getKey(),
            'uuid' => $live->uuid,
            'workspace_id' => $live->workspace_id,
            'name' => $version->name,
            'marketing' => $live->marketing,
            'subject' => $version->subject,
            'preheader' => $version->preheader,
            'blocks' => (array) $version->blocks,
            'styles' => $version->styles,
        ]);
        $pinned->recompile();

        return $this->resolved[$key] = $pinned;
    }

    /** Változott-e a sablon a rögzítés óta? Pin nélkül nincs mihez mérni: `false`. */
    public function changed(?int $versionId, ?Template $live): bool
    {
        if ($versionId === null || $live === null) {
            return false;
        }

        $version = TemplateVersion::query()->whereKey($versionId)->where('template_id', $live->getKey())->first();

        return $version !== null && ! self::sameContent($live, $version);
    }

    private function latest(Template $template): ?TemplateVersion
    {
        return TemplateVersion::query()->where('template_id', $template->getKey())->orderByDesc('number')->first();
    }

    /**
     * TARTALMI egyezés. Nem a `content_hash`: az a mentéskori kulcssorrendből készül, a `jsonb` viszont
     * átrendezi a kulcsokat, tehát a visszaolvasott sablon hash-e ugyanarra a tartalomra is más lehet.
     */
    private static function sameContent(Template $template, TemplateVersion $version): bool
    {
        return self::canonical($template) === self::canonical($version);
    }

    private static function canonical(Template|TemplateVersion $source): string
    {
        return json_encode(self::sorted([
            'subject' => (string) $source->subject,
            'preheader' => (string) $source->preheader,
            'blocks' => (array) $source->blocks,
            'styles' => (array) $source->styles,
        ]), JSON_THROW_ON_ERROR);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }
}
