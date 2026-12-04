<?php

declare(strict_types=1);

use App\Modules\StoredTemplates\Services\TemplateRenderer;

/*
 | ventTask M8.0 (invitee onboarding): the invitation carries `recipient`, the invited address —
 | the one to sign in or create a Venture account with. The template shows it on its own line
 | right above the button, escaped; an older sender that omits it leaves no placeholder and only
 | an empty, invisible paragraph behind (API sends have no conditional blocks).
 */

function venttaskInvitationRequest(): array
{
    return [
        'subject' => 'Anna invited you to Acme on ventTask', 'heading' => 'Join Acme',
        'intro' => 'Anna invited you to Acme as Member. To accept, sign in or create your Venture account with bea+<x>@example.com.',
        'note' => null, 'cta_label' => 'Accept the invitation', 'cta_url' => 'https://task.ventureco.app/invite/abc',
        'expires' => 'This invitation expires in 7 days.', 'footer' => 'If you did not expect this, you can ignore this e-mail.',
        'locale' => 'de', 'recipient' => 'bea+<x>@example.com',
    ];
}

function venttaskInvitationFile(string $ext): string
{
    return (string) file_get_contents(resource_path("mail-templates/venttask/venttask_invitation.{$ext}"));
}

it('shows the invited address, escaped, in the html part', function (): void {
    $html = (new TemplateRenderer)->render(venttaskInvitationFile('html'), venttaskInvitationRequest());

    expect($html)->toContain('<html lang="de"')
        ->toMatch('/>bea\+&lt;x&gt;@example\.com<\/p>\s*<table role="presentation"[^>]*><tr><td align="center"[^>]*><a href="https:\/\/task\.ventureco\.app\/invite\/abc"/')
        ->not->toContain('{{');
});

it('shows the invited address in the text part', function (): void {
    $text = (new TemplateRenderer)->render(venttaskInvitationFile('txt'), venttaskInvitationRequest(), false);

    expect($text)->toContain("\nbea+<x>@example.com\n")->not->toContain('{{');
});

it('leaves nothing visible when an older sender omits the address', function (): void {
    $request = venttaskInvitationRequest();
    unset($request['recipient']);

    $html = (new TemplateRenderer)->render(venttaskInvitationFile('html'), $request);

    // No border, background or padding on the line: empty, it is only a collapsed paragraph.
    expect($html)->toMatch('/<p class="vm-text"[^>]*font-weight:600[^>]*><\/p>\s*<table role="presentation"/')
        ->not->toContain('{{');

    expect((new TemplateRenderer)->render(venttaskInvitationFile('txt'), $request, false))->not->toContain('{{');
});
