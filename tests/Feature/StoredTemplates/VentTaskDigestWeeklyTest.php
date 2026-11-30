<?php

declare(strict_types=1);

use App\Modules\StoredTemplates\Services\TemplateRenderer;

/*
 | ventTask digest v2 (HUMAN-QUEUE H41 there): the sectioned weekly layout renders the request
 | ventTask's SendDigests builds — every section with its heading and lines, an empty section
 | (null heading, empty lines) as nothing visible, and the old `tasks` / `more` ignored.
 */

function venttaskWeeklyRequest(): array
{
    return [
        'subject' => 'Your week · Nov 30 – Dec 6', 'heading' => 'Your week · Nov 30 – Dec 6',
        'summary' => 'Good morning, Anna! Here is what waits for you this week, from 2 workspaces.',
        'tasks' => 'LEGACY-LINES', 'more' => null,
        'cta_label' => 'Open My day', 'cta_url' => 'https://task.ventureco.app/w/acme',
        'settings_label' => 'Notification settings', 'settings_url' => 'https://task.ventureco.app/w/acme/settings/notifications',
        'footer' => 'You get this because you asked for a weekly summary.', 'locale' => 'hu',
        'template_version' => '2', 'period' => 'weekly',
        'schedule' => 'Weekly · Monday 07:00 · change: Settings → Notifications',
        'overdue_heading' => 'Overdue · 1', 'overdue_lines' => 'Invoice <draft> · Nov 28',
        'due_heading' => 'Due this week · 2', 'due_lines' => "Launch plan · Tuesday\nReview · Friday",
        'assigned_heading' => null, 'assigned_lines' => '',
        'mentions_heading' => null, 'mentions_lines' => '',
        'status_heading' => 'Status updates · 1', 'status_lines' => 'Website — on track (Bea, Nov 29)',
    ];
}

function venttaskWeeklyFile(string $ext): string
{
    return (string) file_get_contents(resource_path("mail-templates/venttask/venttask_digest_weekly.{$ext}"));
}

it('renders every non-empty section with its heading and escaped lines', function (): void {
    $html = (new TemplateRenderer)->render(venttaskWeeklyFile('html'), venttaskWeeklyRequest());

    expect($html)->toContain('<html lang="hu"')
        ->toContain('>Overdue · 1</div>')
        ->toContain('Invoice &lt;draft&gt; · Nov 28')
        ->toContain("Launch plan · Tuesday\nReview · Friday")
        ->toContain('>Status updates · 1</div>')
        ->toContain('Weekly · Monday 07:00')
        ->toContain('href="https://task.ventureco.app/w/acme"')
        ->not->toContain('{{')
        ->not->toContain('LEGACY-LINES');
});

it('leaves an empty section as empty boxes only, in html and text', function (): void {
    $html = (new TemplateRenderer)->render(venttaskWeeklyFile('html'), venttaskWeeklyRequest());

    // assigned + mentions: an empty heading box and an empty lines box (margins collapse through).
    expect(substr_count($html, 'text-transform:uppercase;color:#5A6076;word-break:break-word;"></div>'))->toBe(2)
        ->and(substr_count($html, 'white-space:pre-line;word-break:break-word;"></div>'))->toBe(2);

    $text = (new TemplateRenderer)->render(venttaskWeeklyFile('txt'), venttaskWeeklyRequest(), false);

    expect($text)->toContain("Overdue · 1\nInvoice <draft> · Nov 28")
        ->not->toContain('{{')
        ->not->toContain('LEGACY-LINES');
});
