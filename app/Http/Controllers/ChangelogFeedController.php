<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * `GET /changelog.json` — a ventMail ügyfélnek szóló kiadási jegyzetei (a ventHub óránként olvassa,
 * ventHub `docs/integrations/changelog-feed.md`). A forrás a kézzel szerkesztett
 * `resources/changelog/public.json`, NEM a `CHANGELOG.md` (az belső üzemeltetési részleteket is
 * tartalmaz). Csak a szerződés mezői mennek ki; egy hibás bejegyzés kimarad, nem töri a feedet.
 */
final class ChangelogFeedController
{
    private const KINDS = ['feature', 'improvement', 'fix'];

    public function __invoke(): JsonResponse
    {
        $decoded = json_decode((string) @file_get_contents(resource_path('changelog/public.json')), true);
        $entries = [];

        foreach ((array) ($decoded['entries'] ?? []) as $entry) {
            if (! is_array($entry) || ! is_string($entry['id'] ?? null) || preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $entry['id']) !== 1
                || ! is_string($entry['title'] ?? null) || ! in_array($entry['kind'] ?? null, self::KINDS, true)
                || ! is_string($entry['published_at'] ?? null) || strtotime($entry['published_at']) === false) {
                continue;
            }

            $entries[] = [
                'id' => $entry['id'],
                'version' => is_string($entry['version'] ?? null) ? $entry['version'] : null,
                'title' => mb_substr(strip_tags($entry['title']), 0, 200),
                'body' => mb_substr(strip_tags(is_string($entry['body'] ?? null) ? $entry['body'] : ''), 0, 4000),
                'kind' => $entry['kind'],
                'published_at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($entry['published_at'])),
            ];
        }

        usort($entries, fn (array $a, array $b): int => strcmp($b['published_at'], $a['published_at']));

        return response()->json(['entries' => $entries], 200, [
            'Cache-Control' => 'public, max-age=3600',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
