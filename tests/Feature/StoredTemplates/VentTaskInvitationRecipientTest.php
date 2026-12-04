<?php

declare(strict_types=1);

use App\Modules\StoredTemplates\Services\TemplateRenderer;

/*
 | ventTask M8.0 (invitee onboarding): the invitation shows the invited address — the one to sign
 | in or create a Venture account with — on its own line right above the button. The line is the
 | renderer's trusted `recipient_email` (TemplateRenderer::renderForRecipient, the real To
 | address), never the caller's `recipient`: a sender cannot make it show a different address,
 | and it is never empty. `recipient` is still accepted (older and current ventTask send it).
 */

function venttaskInvitationRequest(): array
{
    return [
        'subject' => 'Anna invited you to Acme on ventTask', 'heading' => 'Join Acme',
        'intro' => 'Anna invited you to Acme as Member. To accept, sign in or create your Venture account with bea@example.com.',
        'note' => null, 'cta_label' => 'Accept the invitation', 'cta_url' => 'https://task.ventureco.app/invite/abc',
        'expires' => 'This invitation expires in 7 days.', 'footer' => 'If you did not expect this, you can ignore this e-mail.',
        'locale' => 'de', 'recipient' => 'someone-else@example.com',
    ];
}

function venttaskInvitationFile(string $ext): string
{
    return (string) file_get_contents(resource_path("mail-templates/venttask/venttask_invitation.{$ext}"));
}

function venttaskInvitationRender(string $ext, string $to, array $request): string
{
    return (new TemplateRenderer)->renderForRecipient(venttaskInvitationFile($ext), $to, [], $request, escape: $ext === 'html');
}

it('shows the real To address, escaped, right above the button in the html part', function (): void {
    $html = venttaskInvitationRender('html', 'bea+x&y@example.com', venttaskInvitationRequest());

    expect($html)->toContain('<html lang="de"')
        ->toMatch('/>bea\+x&amp;y@example\.com<\/p>\s*<table role="presentation"[^>]*><tr><td align="center"[^>]*><a href="https:\/\/task\.ventureco\.app\/invite\/abc"/')
        ->not->toContain('someone-else@example.com')
        ->not->toContain('{{');
});

it('shows the real To address in the text part, not the caller-provided one', function (): void {
    $text = venttaskInvitationRender('txt', 'bea+x&y@example.com', venttaskInvitationRequest());

    expect($text)->toContain("\nbea+x&y@example.com\n")
        ->not->toContain('someone-else@example.com')
        ->not->toContain('{{');
});

it('still shows the address when an older sender omits recipient', function (): void {
    $request = venttaskInvitationRequest();
    unset($request['recipient']);

    expect(venttaskInvitationRender('html', 'bea@example.com', $request))->toMatch('/>bea@example\.com<\/p>\s*<table role="presentation"/')
        ->not->toMatch('/font-weight:600[^>]*><\/p>/');
    expect(venttaskInvitationRender('txt', 'bea@example.com', $request))->toContain("\nbea@example.com\n");
});
