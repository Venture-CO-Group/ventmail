<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * A `workspaces.settings` ÍRÁSA (v1.12 · 1. csomag): időzóna és postai cím.
 *
 * Sor-zár alatt, KULCSONKÉNT összefésülve: a jsonb oszlop más kulcsai (pl. `locale`) nem
 * vesznek el. A két mező együtt mentődik; párhuzamos mentésnél az utolsó nyer. Az üres érték a kulcsot eltávolítja — a fogyasztók
 * (`WorkspaceTimezone`, `EditorCatalog`, `MergeVariables`) a hiányzó kulcsra esnek vissza.
 */
final class WorkspaceSettings
{
    public const TIMEZONE = 'timezone';

    public const POSTAL_ADDRESS = 'postal_address';

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return list<string> a ténylegesen megváltozott kulcsok */
    public function update(Workspace $workspace, ?string $timezone, ?string $postalAddress): array
    {
        return DB::transaction(function () use ($workspace, $timezone, $postalAddress): array {
            $locked = Workspace::query()->whereKey($workspace->getKey())->lockForUpdate()->firstOrFail();

            $before = (array) ($locked->settings ?? []);
            $after = $before;

            foreach ([self::TIMEZONE => $timezone, self::POSTAL_ADDRESS => $postalAddress] as $key => $value) {
                if ($value === null || $value === '') {
                    unset($after[$key]);
                } else {
                    $after[$key] = $value;
                }
            }

            $changed = array_values(array_filter(
                [self::TIMEZONE, self::POSTAL_ADDRESS],
                static fn (string $key): bool => ($before[$key] ?? null) !== ($after[$key] ?? null),
            ));

            if ($changed === []) {
                return [];
            }

            $locked->forceFill(['settings' => $after])->save();
            $workspace->setRawAttributes($locked->getAttributes(), true);

            // D318: a postai cím ÉRTÉKE nem kerül az append-only naplóba (egyéni vállalkozónál
            // lakcím lehet) — csak a változás ténye.
            $zoneChanged = in_array(self::TIMEZONE, $changed, true);
            $this->audit->log(
                'workspace.settings_updated',
                $locked,
                before: $zoneChanged ? [self::TIMEZONE => $before[self::TIMEZONE] ?? null] : [],
                after: $zoneChanged ? [self::TIMEZONE => $after[self::TIMEZONE] ?? null] : [],
                context: ['changed' => $changed],
            );

            return $changed;
        });
    }

    public static function postalAddress(Workspace $workspace): string
    {
        $value = ((array) ($workspace->settings ?? []))[self::POSTAL_ADDRESS] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    public static function timezone(Workspace $workspace): string
    {
        $value = ((array) ($workspace->settings ?? []))[self::TIMEZONE] ?? '';

        return is_string($value) ? $value : '';
    }
}
