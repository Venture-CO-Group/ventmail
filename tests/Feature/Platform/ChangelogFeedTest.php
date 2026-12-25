<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
 | `GET /changelog.json` — a ventMail kiadási jegyzetei a ventHub számára (ventHub
 | `docs/integrations/changelog-feed.md`): {entries: [{id, version, title, body, kind, published_at}]}.
 |
 | A forrás KÉZZEL szerkesztett, ügyfélnek szóló fájl (`resources/changelog/public.json`), NEM a
 | `CHANGELOG.md`: az utóbbi belső üzemeltetési részleteket tartalmaz. Publikus, hitelesítés
 | nélküli, de rate-limitelt; süti és munkamenet nélkül.
 */

it('publishes the feed in the shape ventHub reads', function (): void {
    $response = $this->getJson('http://app.ventmail.app/changelog.json')->assertOk();

    $entries = $response->json('entries');
    expect($entries)->toBeArray()->not->toBeEmpty();

    $ids = [];
    $previous = PHP_INT_MAX;

    foreach ($entries as $entry) {
        expect(array_keys($entry))->toBe(['id', 'version', 'title', 'body', 'kind', 'published_at'])
            ->and($entry['id'])->toMatch('/^[A-Za-z0-9._:-]{1,64}$/')
            ->and($entry['version'])->toMatch('/^\d+\.\d+\.\d+$/')
            ->and($entry['kind'])->toBeIn(['feature', 'improvement', 'fix'])
            ->and($entry['published_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/')
            ->and(mb_strlen($entry['title']))->toBeLessThanOrEqual(200)
            ->and(mb_strlen($entry['body']))->toBeLessThanOrEqual(4000)
            // plain text: no HTML, no Markdown link, no internal reference
            ->and($entry['title'].$entry['body'])->not->toMatch('/[<>]|\]\(|HUMAN-QUEUE|\bD\d{2,}\b|#\d+/');

        $at = strtotime($entry['published_at']);
        expect($at)->toBeLessThanOrEqual($previous);
        $previous = $at;
        $ids[] = $entry['id'];
    }

    expect(array_unique($ids))->toHaveCount(count($ids));
});

it('is public, cacheable and stateless', function (): void {
    $response = $this->get('http://app.ventmail.app/changelog.json')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/json')
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=')
        ->and($response->headers->getCookies())->toBe([]);
});

it('is rate limited', function (): void {
    $route = Route::getRoutes()->getByName('changelog');

    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toContain('throttle:changelog');
});

it('is not served on the product page host', function (): void {
    $this->get('http://ventmail.app/changelog.json')->assertNotFound();
});
