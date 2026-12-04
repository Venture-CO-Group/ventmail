<?php

declare(strict_types=1);

use App\Modules\StoredTemplates\Services\TemplateRenderer;

/*
 | ventSSO v1.13.1 `SECURITY_ALERT` · `event: unverified_account_reclaimed` (+ `method`). API sends
 | have no conditional blocks, so the one security-alert body explains every event by its code;
 | the reclaim explanation says what happened, what was removed and what to do if the earlier
 | account was the recipient's own. ventSSO's manifest covers hu|en (FamilyTemplateSetsTest); the
 | set also ships de, fr, it, es and ru for when ventSSO widens its e-mail languages.
 */

/** @return array<string, array{0: string, 1: string, 2: list<string>}> locale => subject, key phrases of the reclaim text */
function ssoSecurityAlertLocales(): array
{
    return [
        'en' => ['en', 'Security alert', ['passkey', 'registered']],
        'hu' => ['hu', 'Biztonsági értesítés', ['jelkulcs', 'regisztrált']],
        'de' => ['de', 'Sicherheitshinweis', ['Passkey', 'registriert']],
        'fr' => ['fr', 'Alerte de sécurité', ['clé d’accès', 'inscrit']],
        'it' => ['it', 'Avviso di sicurezza', ['passkey', 'registrato']],
        'es' => ['es', 'Alerta de seguridad', ['llave de acceso', 'registrado']],
        'ru' => ['ru', 'Уведомление безопасности', ['ключ доступа', 'зарегистрировал']],
    ];
}

function ssoSecurityAlertFile(string $locale, string $ext): string
{
    $path = resource_path("mail-templates/ventsso/sso-security_alert-{$locale}.{$ext}");
    expect(is_file($path))->toBeTrue("hiányzik: ventsso/sso-security_alert-{$locale}.{$ext}");

    return (string) file_get_contents($path);
}

/** @return array<string, mixed> */
function ssoSecurityAlertManifest(): array
{
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/docs/integration/manifests/ventsso.json'), true, flags: JSON_THROW_ON_ERROR);

    return collect($manifest['templates'])->firstWhere('key', 'security_alert');
}

/** @return list<string> */
function ssoSecurityAlertPlaceholders(string $body): array
{
    preg_match_all('/\{\{\s*([A-Za-z0-9_.-]+)\s*(?:\|\|[^}]*?)?\s*\}\}/', $body, $matches);
    $vars = array_values(array_unique($matches[1]));
    sort($vars);

    return $vars;
}

it('documents the reclaim event and its method variable in the manifest copy', function (): void {
    $template = ssoSecurityAlertManifest();

    expect($template['events'])->toHaveKey('unverified_account_reclaimed')
        ->and($template['events']['unverified_account_reclaimed']['variables'])->toBe(['method'])
        ->and($template['variables'])->toHaveKey('method');
});

it('ships every locale with a one-line subject and the same variables in html and txt', function (string $locale, string $subject): void {
    expect(ssoSecurityAlertFile($locale, 'subject'))->toBe($subject."\n");

    $allowed = array_keys(ssoSecurityAlertManifest()['variables']);
    $html = ssoSecurityAlertPlaceholders(ssoSecurityAlertFile($locale, 'html'));

    expect($html)->toBe(ssoSecurityAlertPlaceholders(ssoSecurityAlertFile($locale, 'txt')))
        ->and(array_diff($html, $allowed))->toBe([])
        ->and($html)->toContain('method');
})->with(ssoSecurityAlertLocales());

it('keeps every locale email-safe and in its own language', function (string $locale): void {
    $html = ssoSecurityAlertFile($locale, 'html');

    expect($html)->toContain('<html lang="'.$locale.'"')
        ->toContain('max-width:600px')
        ->toContain('role="presentation"')
        ->toContain('display:none;max-height:0');
    expect(preg_match('/<script|<link\b|<iframe|@import|url\(|<form|javascript:/i', $html))->toBe(0);
    expect(preg_match('/(?:src|href)="http/i', $html))->toBe(0);
})->with(ssoSecurityAlertLocales());

it('explains the reclaim event by its code, with the method, in html and txt', function (string $locale, string $subject, array $phrases): void {
    $variables = ['event' => 'unverified_account_reclaimed', 'method' => 'magic_link', 'locale' => $locale];
    $renderer = new TemplateRenderer;

    foreach (['html' => true, 'txt' => false] as $ext => $escape) {
        $body = $renderer->render(ssoSecurityAlertFile($locale, $ext), $variables, $escape);

        // The code twice: once as the event row's value, once as the explanation's label.
        expect(substr_count($body, 'unverified_account_reclaimed'))->toBeGreaterThanOrEqual(2, "{$locale}.{$ext}")
            ->and($body)->toContain('magic_link')
            ->and($body)->not->toContain('{{');

        foreach ($phrases as $phrase) {
            expect($body)->toContain($phrase);
        }

        // The other events keep their explanation too (one body for every event).
        foreach (['account_locked', 'social_linked', 'failed_per_minute', 'blocked_per_minute'] as $other) {
            expect($body)->toContain($other);
        }
    }
})->with(ssoSecurityAlertLocales());

it('shows a dash for the method of every other event', function (string $locale): void {
    $html = (new TemplateRenderer)->render(ssoSecurityAlertFile($locale, 'html'), ['event' => 'account_locked', 'minutes' => 15]);

    expect($html)->toContain('>15</td>')->not->toContain('{{');
    expect(substr_count($html, '>–</td>'))->toBe(3); // provider, count, method
})->with(ssoSecurityAlertLocales());

/** @return array<string, array{0: string, 1: string, 2: string}> locale => anti-phishing line, social_linked removal advice */
function ssoSecurityAlertAdvice(): array
{
    return [
        'en' => ['en', 'We never ask for your password or a code by e-mail. Open the Security page yourself, not from a link.', 'For social_linked, if it was not you, also remove the linked sign-in on your account’s Security page.'],
        'hu' => ['hu', 'Soha nem kérjük e-mailben a jelszavadat vagy egy kódot. A Biztonság oldalt magad nyisd meg, ne linkből.', 'social_linked esetén, ha nem te voltál, a kapcsolt bejelentkezést is távolítsd el a fiókod Biztonság oldalán.'],
        'de' => ['de', 'Wir fragen Sie niemals per E-Mail nach Ihrem Passwort oder einem Code. Öffnen Sie die Sicherheitsseite selbst, nicht über einen Link.', 'Bei social_linked: Wenn das nicht Sie waren, entfernen Sie außerdem die verknüpfte Anmeldung auf der Sicherheitsseite Ihres Kontos.'],
        'fr' => ['fr', 'Nous ne vous demandons jamais votre mot de passe ni un code par e-mail. Ouvrez vous-même la page Sécurité, pas depuis un lien.', 'Pour social_linked : si ce n’était pas vous, supprimez aussi la connexion liée sur la page Sécurité de votre compte.'],
        'it' => ['it', 'Non ti chiediamo mai la password o un codice via e-mail. Apri tu stesso la pagina Sicurezza, non da un link.', 'Per social_linked: se non sei stato tu, rimuovi anche l’accesso collegato nella pagina Sicurezza del tuo account.'],
        'es' => ['es', 'Nunca te pedimos tu contraseña ni un código por correo electrónico. Abre tú mismo la página Seguridad, no desde un enlace.', 'En social_linked: si no fuiste tú, elimina también el inicio de sesión vinculado en la página Seguridad de tu cuenta.'],
        'ru' => ['ru', 'Мы никогда не запрашиваем пароль или код по электронной почте. Открывайте страницу «Безопасность» сами, а не по ссылке.', 'Для social_linked: если это были не вы, также удалите привязанный способ входа на странице «Безопасность» вашей учётной записи.'],
    ];
}

it('warns against phishing and advises removing an unknown linked sign-in, in html and txt', function (string $locale, string $antiPhishing, string $removeLinked): void {
    $renderer = new TemplateRenderer;

    foreach (['html' => true, 'txt' => false] as $ext => $escape) {
        $body = $renderer->render(ssoSecurityAlertFile($locale, $ext), ['event' => 'social_linked', 'provider' => 'google'], $escape);

        expect($body)->toContain($antiPhishing)->toContain($removeLinked);
    }
})->with(ssoSecurityAlertAdvice());
