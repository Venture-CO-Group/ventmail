<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Template\Services\PlaceholderAddresses;
use App\Modules\Template\Services\TemplateCompliance;
use App\Modules\Tenancy\Services\WorkspaceContext;
use App\Modules\Tenancy\Services\WorkspaceSettings;
use Closure;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * WORKSPACE-BEÁLLÍTÁSOK (v1.12 · 1. csomag): időzóna és postai cím.
 *
 * A postai cím a marketing levél kötelező láblécéé; amíg csak a helyőrző cím van a sablonban, a
 * kampány nem indítható (D64). Írás és olvasás: `workspace.manage` (owner, admin).
 */
final class WorkspaceSettingsController
{
    private const ADDRESS_MIN = 10;

    private const ADDRESS_MAX = 300;

    private const ADDRESS_LINES = 5;

    public function show(WorkspaceContext $context, PlaceholderAddresses $placeholders): Response
    {
        Gate::authorize('workspace.manage');

        $workspace = $context->workspace();

        return Inertia::render('Tenancy/Settings', [
            'settings' => [
                'timezone' => WorkspaceSettings::timezone($workspace),
                'postalAddress' => WorkspaceSettings::postalAddress($workspace),
            ],
            'workspaceName' => (string) $workspace->name,
            'timezones' => DateTimeZone::listIdentifiers(),
            'placeholderTemplates' => $placeholders->count(),
            'addressMax' => self::ADDRESS_MAX,
        ]);
    }

    public function update(Request $request, WorkspaceContext $context, WorkspaceSettings $settings): RedirectResponse
    {
        Gate::authorize('workspace.manage');

        $raw = $request->input('postal_address');

        if (is_string($raw)) {
            $request->merge(['postal_address' => self::normalize($raw)]);
        }

        // `present`: egy hiányzó mező HIBA, nem törlés — az üres érték a tudatos törlés.
        $validated = $request->validate([
            'timezone' => ['present', 'nullable', 'string', Rule::in(DateTimeZone::listIdentifiers())],
            'postal_address' => ['bail', 'present', 'nullable', 'string', 'min:'.self::ADDRESS_MIN, 'max:'.self::ADDRESS_MAX, self::addressRule()],
        ], [
            'timezone.in' => __('ventmail.workspaceSettings.validation.timezone'),
            'postal_address.min' => __('ventmail.workspaceSettings.validation.length', ['min' => self::ADDRESS_MIN, 'max' => self::ADDRESS_MAX]),
            'postal_address.max' => __('ventmail.workspaceSettings.validation.length', ['min' => self::ADDRESS_MIN, 'max' => self::ADDRESS_MAX]),
        ]);

        $settings->update($context->workspace(), $validated['timezone'], $validated['postal_address']);

        return back()->with('success', __('ventmail.workspaceSettings.saved'));
    }

    /** A helyőrző cím cseréje a meglévő sablonokban — külön, kifejezett művelet. */
    public function applyAddress(WorkspaceContext $context, PlaceholderAddresses $placeholders, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('workspace.manage');
        Gate::authorize('template.publish');

        $workspace = $context->workspace();

        if (WorkspaceSettings::postalAddress($workspace) === '') {
            return back()->with('error', __('ventmail.workspaceSettings.addressMissing'));
        }

        ['replaced' => $replaced, 'skipped' => $skipped] = $placeholders->replace($workspace);

        if ($replaced > 0) {
            $audit->log('workspace.address_applied', $workspace, context: ['templates' => $replaced]);
        }

        if ($skipped !== []) {
            return back()->with('error', __('ventmail.workspaceSettings.appliedPartly', [
                'count' => $replaced,
                'skipped' => count($skipped),
                'names' => implode(', ', array_slice($skipped, 0, 5)).(count($skipped) > 5 ? ', …' : ''),
            ]));
        }

        return back()->with('success', __('ventmail.workspaceSettings.applied', ['count' => $replaced]));
    }

    /** Soronként vágva, üres sorok nélkül, egységes sortöréssel. */
    private static function normalize(string $value): ?string
    {
        $lines = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $value) ?: []), static fn (string $line): bool => $line !== '');

        return $lines === [] ? null : implode("\n", $lines);
    }

    private static function addressRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $value = (string) $value;

            // Vezérlő-, láthatatlan és irányjelző karakter, XML-ben tiltott kódpont (az MJML-fordító
            // kivételt dob rá), illetve merge-tag bármelyik alakban: a cím a levél láblécébe íródik, és
            // ott a `{{ … }}`, a `%7B%7B` és a `%recipient…%` címzettenként oldódna fel.
            if (preg_match('/(?!\n)[\p{Cc}\p{Cf}\p{Cn}\p{Co}\x{2028}\x{2029}]/u', $value) !== 0
                || preg_match('/\{\{|\}\}|%7B|%7D|%recipient/i', $value) === 1) {
                $fail(__('ventmail.workspaceSettings.validation.characters'));

                return;
            }

            if (substr_count($value, "\n") >= self::ADDRESS_LINES) {
                $fail(__('ventmail.workspaceSettings.validation.lines', ['max' => self::ADDRESS_LINES]));

                return;
            }

            if (preg_match('/\p{L}/u', $value) !== 1 || TemplateCompliance::isPlaceholderAddress($value)) {
                $fail(__('ventmail.workspaceSettings.validation.placeholder'));
            }
        };
    }
}
