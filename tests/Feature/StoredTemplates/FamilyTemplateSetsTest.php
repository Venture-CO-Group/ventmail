<?php

declare(strict_types=1);

use App\Modules\StoredTemplates\Services\TemplateRenderer;

/*
 | A család alkalmazásainak tárolt sablonkészletei (`resources/mail-templates/<set>/`) a
 | manifesztjeik ellen: `docs/integration/manifests/<set>.json` (a másolatok tulajdonosa az
 | adott app-repó `docs/integration/ventmail-templates.json`-ja; itt csak a teszt
 | önállósága miatt él másolat). DB nélkül fut.
 */

const FAMILY_SET_DIRS = ['ventsso' => 'ventsso', 'ventsec' => 'ventsec', 'ventcookie' => 'ventcookie', 'vemoa' => 'vemoa', 'ventpay' => 'ventpay', 'venttask' => 'venttask', 'nexago' => 'nexago', 'venthub' => 'venthub', 'ventsupport' => 'ventsupport', 'ventwatch' => 'ventwatch'];

/** @return array<string, array{0: string, 1: string, 2: string, 3: array<string, mixed>, 4: ?string}> */
function familyTemplateCases(): array
{
    $cases = [];

    foreach (FAMILY_SET_DIRS as $set => $dir) {
        $manifestPath = dirname(__DIR__, 3)."/docs/integration/manifests/{$set}.json";

        if (! is_file($manifestPath)) {
            continue;
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);

        // A language-neutral set (`locale_variable`): the app sends the translated text and the
        // recipient's language as a variable; the one manifest locale is the `lang` fallback.
        $localeVariable = $manifest['locale_variable'] ?? null;

        if ($localeVariable !== null && count($manifest['locales']) !== 1) {
            throw new LogicException("{$set}: `locale_variable` needs exactly one manifest locale (the fallback)");
        }

        foreach ($manifest['templates'] as $template) {
            foreach ($manifest['locales'] as $locale) {
                // Fix wire name (`name`): the app sends exactly this, with no locale suffix —
                // then the set carries one locale (a bilingual body), so the name stays unique.
                if (isset($template['name']) && count($manifest['locales']) !== 1) {
                    throw new LogicException("{$set}/{$template['key']}: a fixed `name` needs exactly one manifest locale");
                }

                $name = $template['name'] ?? "{$manifest['prefix']}-{$template['key']}-{$locale}";
                $cases["{$set}/{$name}"] = [$dir, $name, $locale, $template, $localeVariable];
            }
        }
    }

    return $cases;
}

/** @return array<string, array{0: string, 1: string, 2: string, 3: array<string, mixed>, 4: ?string}> */
function familyLinkCases(): array
{
    return array_filter(familyTemplateCases(), static fn (array $case): bool => $case[3]['required_links'] !== []);
}

/** @return list<string> */
function familyPlaceholders(string $body): array
{
    preg_match_all('/\{\{\s*([A-Za-z0-9_.-]+)\s*(?:\|\|[^}]*?)?\s*\}\}/', $body, $matches);

    return array_values(array_unique($matches[1]));
}

function familyFile(string $dir, string $name, string $ext): string
{
    $path = resource_path("mail-templates/{$dir}/{$name}.{$ext}");
    expect(is_file($path))->toBeTrue("hiányzik: {$dir}/{$name}.{$ext}");

    return (string) file_get_contents($path);
}

it('has every manifest set present', function (): void {
    expect(familyTemplateCases())->not->toBeEmpty();
});

it('never uses ventMail-reserved variable names', function (string $dir, string $name, string $locale, array $template): void {
    // A ventMail felülírja őket (Message::bodyLinkVariables, TemplateRenderer::renderForRecipient).
    $reserved = ['unsubscribe_url', 'preferences_url', 'browser_url', 'recipient_email', 'current_year'];

    expect(array_intersect($reserved, array_keys($template['variables'])))->toBe([], "{$name}: foglalt változónév a manifesztben");

    // A body may READ `recipient_email`: the renderer sets it from the real To address, after the
    // caller's variables, so it is trusted (venttask_invitation shows it above the button).
    $readable = ['recipient_email'];

    foreach (['html', 'txt', 'subject'] as $ext) {
        expect(array_values(array_diff(array_intersect($reserved, familyPlaceholders(familyFile($dir, $name, $ext))), $readable)))->toBe([], "{$name}.{$ext}: foglalt változónév");
    }
})->with(familyTemplateCases());

it('ships html, txt and subject for every manifest key and locale', function (string $dir, string $name): void {
    foreach (['html', 'txt', 'subject'] as $ext) {
        expect(trim(familyFile($dir, $name, $ext)))->not->toBe('');
    }
})->with(familyTemplateCases());

it('uses only manifest variables, with no malformed placeholders', function (string $dir, string $name, string $locale, array $template): void {
    // `recipient_email` is renderer-provided (the To address), never a caller variable.
    $allowed = [...array_keys($template['variables']), 'recipient_email'];

    foreach (['html', 'txt', 'subject'] as $ext) {
        $body = familyFile($dir, $name, $ext);

        expect(substr_count($body, '{{'))->toBe(preg_match_all('/\{\{\s*[A-Za-z0-9_.-]+\s*(?:\|\|[^}]*?)?\s*\}\}/', $body), "{$name}.{$ext}: hibás helyőrző");
        expect(substr_count($body, '%recipient'))->toBe(0);

        foreach (familyPlaceholders($body) as $var) {
            expect(in_array($var, $allowed, true))->toBeTrue("{$name}.{$ext}: ismeretlen változó {$var}");
        }
    }
})->with(familyTemplateCases());

it('keeps the html and txt twins on the same variables', function (string $dir, string $name, string $locale, array $template, ?string $localeVariable): void {
    $html = familyFile($dir, $name, 'html');

    // A language-neutral set has no literal <title> or `lang`: the subject and the language
    // variable live in <head> and on <html>, which the text part has no counterpart for.
    // Only these sets compare the <body>; every other set compares the whole document.
    if ($localeVariable !== null) {
        expect(preg_match('/<body\b.*<\/body>/s', $html, $body))->toBe(1, "{$name}.html: nincs <body>");
        $html = $body[0];
    }

    $html = familyPlaceholders($html);
    $txt = familyPlaceholders(familyFile($dir, $name, 'txt'));
    sort($html);
    sort($txt);

    expect($html)->toBe($txt);
})->with(familyTemplateCases());

it('carries every required link in both html and txt', function (string $dir, string $name, string $locale, array $template): void {
    foreach ($template['required_links'] as $var) {
        expect(familyFile($dir, $name, 'html'))->toContain('href="{{ '.$var.' }}"');
        expect(familyPlaceholders(familyFile($dir, $name, 'txt')))->toContain($var);
    }
})->with(familyLinkCases());

it('uses the manifest subject as a single line', function (string $dir, string $name, string $locale, array $template): void {
    $subject = familyFile($dir, $name, 'subject');

    expect($subject)->toBe($template['subject'][$locale]."\n");
    expect(substr_count(rtrim($subject, "\n"), "\n"))->toBe(0);
})->with(familyTemplateCases());

it('keeps the html email-safe', function (string $dir, string $name, string $locale, array $template, ?string $localeVariable): void {
    $html = familyFile($dir, $name, 'html');

    // Literal language, or — only for a set that declares it — the language variable with
    // the manifest locale as its fallback (never an empty `lang`).
    expect($html)->toContain($localeVariable === null
        ? '<html lang="'.$locale.'"'
        : '<html lang="{{ '.$localeVariable.' || '.$locale.' }}"');
    expect($html)->toContain('max-width:600px');
    expect($html)->toContain('role="presentation"');
    expect(preg_match('/<script|<link\b|<iframe|@import|url\(|<form|javascript:/i', $html))->toBe(0);
    expect(preg_match('/(?:src|href)="http/i', $html))->toBe(0, 'külső erőforrás vagy beégetett link');
    expect(preg_match('/<img\b(?![^>]*\balt=)/i', $html))->toBe(0, '<img> alt nélkül');
    expect($html)->toContain('display:none;max-height:0');
})->with(familyTemplateCases());

it('renders without leftover placeholders even when optional variables are missing', function (string $dir, string $name, string $locale, array $template): void {
    $renderer = new TemplateRenderer;
    $required = [];

    foreach ($template['variables'] as $var => $_) {
        $required[$var] = str_ends_with($var, '_url') || in_array($var, $template['required_links'], true) ? 'https://example.test/x?a=1&b=2' : "<b>{$var}</b>";
    }

    foreach (['html' => true, 'txt' => false] as $ext => $escape) {
        // Tárolt sablonként megy ki: a változó-feltételek (`kind: variable`) kiértékelődnek.
        $rendered = $renderer->render(familyFile($dir, $name, $ext), $required, $escape, variableConditions: true);

        expect($rendered)->not->toContain('{{');

        if ($escape) {
            expect($rendered)->not->toContain('<b>');
        }
    }

    // Hiányzó (nem kötelező) változókkal sem maradhat nyers helyőrző vagy üres link.
    $minimal = array_intersect_key($required, array_flip($template['required_links']));
    $partial = $renderer->render(familyFile($dir, $name, 'html'), $minimal, variableConditions: true);

    expect($partial)->not->toContain('{{');
    expect(preg_match('/href=""|background:;|color:;/', $partial))->toBe(0);
})->with(familyTemplateCases());

it('ships the ventPay dunning customer notice under its fixed name, bilingual, on the transactional channel', function (): void {
    $cases = familyTemplateCases();

    expect($cases)->toHaveKey('ventpay/ventpay.dunning.customer_action_required');

    [, , , $template] = $cases['ventpay/ventpay.dunning.customer_action_required'];

    expect($template['channel'])->toBe('transactional')
        ->and($template['audience'])->toBe('customer')
        ->and(array_keys($template['variables']))->toBe(['billing_document_id', 'failure_code', 'card_update_url'])
        ->and($template['required_links'])->toBe([])
        // A hitelesítő link `t:variables`-ben utazik (titkosítva, sosem visszhangzik).
        ->and($template['variables']['card_update_url'])->toContain('t:variables');

    $html = familyFile('ventpay', 'ventpay.dunning.customer_action_required', 'html');

    // Hungarian first, then English.
    expect(strpos($html, 'lang="hu"'))->toBeLessThan(strpos($html, 'lang="en"'));
});

it('keeps the ventPay customer notice free of card data and PSP names', function (): void {
    foreach (['html', 'txt', 'subject'] as $ext) {
        $body = familyFile('ventpay', 'ventpay.dunning.customer_action_required', $ext);

        // No PSP is named to the customer (ventPay golden rule 7), and the mail never asks for
        // or shows card data (golden rule 2) — no card number, CVC/CVV or expiry placeholder.
        expect(preg_match('/stripe|paypal|barion|simplepay|adyen|braintree|mollie|klarna/i', $body))->toBe(0, "PSP-név: {$ext}")
            ->and(preg_match('/\b(?:cvc|cvv|pan|card_number|last4|exp_month|exp_year)\b/i', $body))->toBe(0, "kártyaadat: {$ext}")
            ->and(preg_match('/src="/i', $body))->toBe(0, "kép: {$ext}");

        // The only link is ventPay's own card update link: no other href, no image.
        preg_match_all('/href="([^"]*)"/i', $body, $hrefs);
        expect(array_unique($hrefs[1]))->toBe($ext === 'html' ? ['{{ card_update_url }}'] : [], "link: {$ext}");
    }
});

/** @return array{0: string, 1: string} the dunning notice rendered as it is sent: [html, txt] */
function dunningRendered(array $variables): array
{
    $renderer = new TemplateRenderer;

    return [
        $renderer->render(familyFile('ventpay', 'ventpay.dunning.customer_action_required', 'html'), $variables, variableConditions: true),
        $renderer->render(familyFile('ventpay', 'ventpay.dunning.customer_action_required', 'txt'), $variables, escape: false, variableConditions: true),
    ];
}

it('shows the card update call to action, bilingual, when ventPay sends an https card_update_url', function (): void {
    $url = 'https://pay.example.test/p/card/tok_placeholder_0001';
    [$html, $txt] = dunningRendered(['billing_document_id' => 'doc-1', 'failure_code' => null, 'card_update_url' => $url]);

    // A button per language, the exact link, untracked (the token is a credential).
    expect(substr_count($html, '<a href="'.$url.'" data-vm-notrack'))->toBe(2)
        ->and($html)->toContain('>Kártya frissítése</a>')->toContain('>Update your card</a>')
        // Validity is worded generically (ventPay owns the duration); the card itself is entered
        // on the provider's hosted page, so the mail says the update STARTS on ventPay's page.
        ->and($html)->toContain('korlátozott ideig érvényes')->toContain('egyszer használható')
        ->and($html)->toContain('valid for a limited time')->toContain('used once')
        ->and($html)->toContain('a ventPay oldalán indul')->toContain("starts on ventPay's page")
        ->and($html)->not->toContain('72')->not->toContain('pay.ventureco.app')
        // The account-only wording (and its "never from a link" warning) does not contradict the button.
        ->and($html)->not->toContain('ne levélben kapott linkről')->not->toContain('not from a link in a message')
        ->and($html)->not->toContain('<!--vm:');

    expect($txt)->toContain('Kártya frissítése: '.$url)->toContain('Update your card: '.$url)
        ->and($txt)->toContain('korlátozott ideig érvényes')->toContain('valid for a limited time')
        ->and($txt)->not->toContain('72')->not->toContain('pay.ventureco.app')
        ->and($txt)->not->toContain('ne levélben kapott linkről')
        ->and($txt)->not->toContain('<!--vm:')->not->toContain("\n\n\n");

    // No tracking parameter is added to the link.
    expect(preg_match('/utm_|[?&]vm_/i', $html.$txt))->toBe(0);
});

it('keeps the account wording, with no link, when ventPay sends no card_update_url', function (?string $value): void {
    $variables = ['billing_document_id' => 'doc-1', 'failure_code' => 'card_declined'];

    if ($value !== null) {
        $variables['card_update_url'] = $value;
    }

    [$html, $txt] = dunningRendered($variables);

    foreach ([$html, $txt] as $body) {
        expect($body)->toContain('lépj be annak az alkalmazásnak a fiókjába')
            ->toContain('sign in to the account of the app you pay through')
            ->toContain('ne levélben kapott linkről')
            ->not->toContain('Kártya frissítése')->not->toContain('Update your card')
            ->not->toContain('korlátozott ideig')->not->toContain('<!--vm:')->not->toContain("\n\n\n");
    }

    expect($html)->not->toContain('href=');
})->with([
    'not sent' => [null],
    // https-only: anything else is not shown as a button, nor as text.
    'http' => ['http://pay.ventureco.app/p/card/tok_placeholder'],
    'javascript' => ['javascript:alert(1)'],
]);

it('escapes the card update link in the html and never puts it in the subject', function (): void {
    [$html] = dunningRendered(['billing_document_id' => 'doc-1', 'card_update_url' => 'https://pay.example.test/p/card/a?x=1&y="><b>']);

    expect($html)->toContain('href="https://pay.example.test/p/card/a?x=1&amp;y=&quot;&gt;&lt;b&gt;"')
        ->and($html)->not->toContain('"><b>');

    expect(familyFile('ventpay', 'ventpay.dunning.customer_action_required', 'subject'))->not->toContain('card_update_url');
    expect(preg_match('/<title>[^<]*\{\{/', familyFile('ventpay', 'ventpay.dunning.customer_action_required', 'html')))->toBe(0);
});

it('shows the dunning failure code neutrally, with a fallback when ventPay sends none', function (): void {
    $renderer = new TemplateRenderer;

    foreach (['html' => true, 'txt' => false] as $ext => $escape) {
        $template = familyFile('ventpay', 'ventpay.dunning.customer_action_required', $ext);

        $with = $renderer->render($template, ['billing_document_id' => 'doc-1', 'failure_code' => 'card_declined'], $escape, variableConditions: true);
        expect($with)->toContain('doc-1')->toContain('card_declined')->not->toContain('{{');

        // `failure_code` is nullable in ventPay's contract: the line must still read as a sentence.
        $without = $renderer->render($template, ['billing_document_id' => 'doc-1', 'failure_code' => null], $escape, variableConditions: true);
        expect($without)->toContain('doc-1')->toContain('nincs megadva')->toContain('not given')->not->toContain('{{');
    }
});

it('marks the language of every bilingual ventPay preheader and footer sentence', function (): void {
    foreach (['ventpay.operator_alert', 'ventpay.dunning.customer_action_required', 'ventpay.invoice.document_ready'] as $name) {
        $html = familyFile('ventpay', $name, 'html');

        // A HU · EN line (outside the lang="hu" / lang="en" cells) carries its language per sentence,
        // so a screen reader or translator does not read the English half as Hungarian.
        preg_match_all('/<(?:p|div)\b[^>]*>([^<]*(?:<(?!\/?(?:p|div)\b)[^<]*)*) · ([^<]*(?:<(?!\/?(?:p|div)\b)[^<]*)*)<\/(?:p|div)>/u', $html, $lines);

        foreach ($lines[0] as $line) {
            if (str_contains($line, 'Venture co. group · ventPay') || str_contains($line, '{{ alert_kind }} · {{ occurred_at }}')) {
                continue;
            }

            expect($line)->toContain('<span lang="hu">')->toContain('<span lang="en">');
        }

        expect(count($lines[0]))->toBeGreaterThan(1, "{$name}: nincs kétnyelvű sor");
    }
});

it('declares the language variable on every template of a language-neutral set', function (string $dir, string $name, string $locale, array $template, ?string $localeVariable): void {
    if ($localeVariable === null) {
        expect(familyFile($dir, $name, 'html'))->not->toContain('<html lang="{{');

        return;
    }

    expect(array_key_exists($localeVariable, $template['variables']))->toBeTrue("{$name}: a `{$localeVariable}` nincs a manifeszt változói között");
})->with(familyTemplateCases());

/** @return array{0: string, 1: string} the document-ready notice rendered as it is sent: [html, txt] */
function documentReadyRendered(array $variables): array
{
    $renderer = new TemplateRenderer;

    return [
        $renderer->render(familyFile('ventpay', 'ventpay.invoice.document_ready', 'html'), $variables, variableConditions: true),
        $renderer->render(familyFile('ventpay', 'ventpay.invoice.document_ready', 'txt'), $variables, escape: false, variableConditions: true),
    ];
}

it('ships the ventPay document-ready notice under its fixed name, bilingual, to the customer', function (): void {
    $cases = familyTemplateCases();

    expect($cases)->toHaveKey('ventpay/ventpay.invoice.document_ready');

    [, , , $template] = $cases['ventpay/ventpay.invoice.document_ready'];

    expect($template['channel'])->toBe('transactional')
        ->and($template['audience'])->toBe('customer')
        ->and(array_keys($template['variables']))->toBe(['billing_document_id', 'document_number', 'document_url'])
        ->and($template['required_links'])->toBe(['document_url'])
        ->and($template['variables']['document_url'])->toContain('t:variables');

    $html = familyFile('ventpay', 'ventpay.invoice.document_ready', 'html');

    expect(strpos($html, 'lang="hu"'))->toBeLessThan(strpos($html, 'lang="en"'));
});

it('shows the document button untracked, with the number and the 90 day validity, bilingual', function (): void {
    $url = 'https://pay.example.test/p/invoice/tok_placeholder_0001';
    [$html, $txt] = documentReadyRendered(['billing_document_id' => 'doc-1', 'document_number' => 'VEM-2026-1', 'document_url' => $url]);

    expect(substr_count($html, '<a href="'.$url.'" data-vm-notrack'))->toBe(2)
        ->and($html)->toContain('VEM-2026-1')->toContain('doc-1')
        ->and($html)->toContain('90 napig érvényes')->toContain('valid for 90 days')
        ->and($html)->not->toContain('<!--vm:');

    expect($txt)->toContain($url)->toContain('VEM-2026-1')->toContain('90 napig')->toContain('90 days')
        ->and($txt)->not->toContain('<!--vm:')->not->toContain("\n\n\n");

    expect(preg_match('/utm_|[?&]vm_/i', $html.$txt))->toBe(0);
});

it('leaves the document number line out when ventPay sends none', function (?string $number): void {
    [$html, $txt] = documentReadyRendered(['billing_document_id' => 'doc-1', 'document_number' => $number, 'document_url' => 'https://pay.example.test/p/invoice/x']);

    foreach ([$html, $txt] as $body) {
        expect($body)->toContain('doc-1')->not->toContain('{{')->not->toContain('<!--vm:')
            ->not->toContain('Dokumentumszám')->not->toContain('Document number');
    }

    expect($txt)->not->toContain("\n\n\n");
})->with(['null' => [null], 'empty' => ['']]);

it('keeps the document link and number out of the subject and the title, and the mail free of PSP names and card data', function (): void {
    $subject = familyFile('ventpay', 'ventpay.invoice.document_ready', 'subject');

    expect($subject)->not->toContain('{{')
        ->and(preg_match('/<title>[^<]*\{\{/', familyFile('ventpay', 'ventpay.invoice.document_ready', 'html')))->toBe(0);

    foreach (['html', 'txt', 'subject'] as $ext) {
        $body = familyFile('ventpay', 'ventpay.invoice.document_ready', $ext);

        expect(preg_match('/stripe|paypal|barion|simplepay|adyen|braintree|mollie|klarna/i', $body))->toBe(0, "PSP-név: {$ext}")
            ->and(preg_match('/\b(?:cvc|cvv|pan|card_number|last4|exp_month|exp_year)\b/i', $body))->toBe(0, "kártyaadat: {$ext}");

        preg_match_all('/href="([^"]*)"/i', $body, $hrefs);
        expect(array_unique($hrefs[1]))->toBe($ext === 'html' ? ['{{ document_url }}'] : [], "link: {$ext}");
    }
});

it('escapes the document link in the html', function (): void {
    [$html] = documentReadyRendered(['billing_document_id' => 'doc-1', 'document_url' => 'https://pay.example.test/p/invoice/a?x=1&y="><b>']);

    expect($html)->toContain('href="https://pay.example.test/p/invoice/a?x=1&amp;y=&quot;&gt;&lt;b&gt;"')
        ->and($html)->not->toContain('"><b>');
});

it('shows neither button nor link when ventPay sends no https document_url', function (mixed $url): void {
    [$html, $txt] = documentReadyRendered(['billing_document_id' => 'doc-1', 'document_number' => 'VEM-2026-1', 'document_url' => $url]);

    expect($html)->not->toContain('<a href=')->not->toContain('href=""')->not->toContain('{{')->not->toContain('<!--vm:')
        ->and($html)->toContain('A dokumentumot a szolgáltatódnál éred el.')->toContain('You can reach the document at your provider.')
        ->and($html)->toContain('doc-1')->toContain('VEM-2026-1');

    expect($txt)->not->toContain('{{')->not->toContain('<!--vm:')->not->toContain('http')->not->toContain('Dokumentum megtekintése')->not->toContain('View document')
        ->and($txt)->toContain('A dokumentumot a szolgáltatódnál éred el.')->toContain('You can reach the document at your provider.')
        ->and($txt)->not->toContain("\n\n\n");
})->with([
    'missing' => [null],
    'empty' => [''],
    'http' => ['http://pay.example.test/p/invoice/x'],
    'javascript' => ['javascript:alert(1)'],
]);

it('renders a ventSupport mail with its line breaks kept, and its button only for an https link', function (string $kind): void {
    $renderer = new TemplateRenderer;
    $file = fn (string $ext): string => familyFile('ventsupport', "ventsupport.{$kind}", $ext);
    $variables = ['subject' => '[VS-1042] S', 'sender' => 'ventCookie Support', 'ticket_key' => 'VS-1042', 'heading' => 'H', 'body' => "One <b>\nTwo {{ sender }}", 'cta_label' => 'View', 'footer' => 'F', 'locale' => 'hu'];

    $html = $renderer->render($file('html'), [...$variables, 'cta_url' => 'https://support.example.test/tickets/VS-1042'], variableConditions: true);
    expect($html)->toContain('<html lang="hu"')->toContain("One &lt;b&gt;\nTwo {{ sender }}")->toContain('white-space:pre-line')
        ->toContain('<a href="https://support.example.test/tickets/VS-1042" data-vm-notrack')->not->toContain('<!--vm:');

    foreach (['http://support.example.test', 'javascript:alert(1)', null] as $url) {
        expect($renderer->render($file('html'), [...$variables, 'cta_url' => $url], variableConditions: true))->not->toContain('<a ')
            ->and($renderer->render($file('txt'), [...$variables, 'cta_url' => $url], false, variableConditions: true))->not->toContain('View');
    }
})->with(['received', 'reply', 'fixed', 'closed', 'csat']);

it('renders a ventWatch notice with its button and its opt-out only for https links', function (string $cta, string $optout): void {
    $renderer = new TemplateRenderer;
    $variables = ['subject' => 'S', 'heading' => 'H', 'body' => "One <b>\nTwo", 'cta_label' => 'Confirm', 'cta_url' => $cta, 'footer' => 'F', 'optout_label' => 'Stop', 'optout_url' => $optout, 'locale' => 'hu'];
    $html = $renderer->render(familyFile('ventwatch', 'ventwatch.notice', 'html'), $variables, variableConditions: true);
    $txt = $renderer->render(familyFile('ventwatch', 'ventwatch.notice', 'txt'), $variables, false, variableConditions: true);

    expect($html)->toContain('<html lang="hu"')->toContain("One &lt;b&gt;\nTwo")->not->toContain('<!--vm:')->not->toContain('href=""')->not->toContain('javascript:')
        ->and($txt)->not->toContain('<!--vm:')->not->toContain('{{');

    foreach ([[$cta, 'Confirm'], [$optout, 'Stop']] as [$url, $label]) {
        $shown = str_starts_with($url, 'https://');
        expect(str_contains($html, 'href="'.$url.'" data-vm-notrack'))->toBe($shown)
            ->and(str_contains($html, $label))->toBe($shown)
            ->and(str_contains($txt, $label.': '.$url))->toBe($shown);
    }
})->with([
    'confirmation' => ['https://watch.example.test/confirm/x', ''],
    'alert' => ['', 'https://watch.example.test/unsubscribe/1'],
    'neither is https' => ['javascript:alert(1)', 'http://watch.example.test/x'],
]);
