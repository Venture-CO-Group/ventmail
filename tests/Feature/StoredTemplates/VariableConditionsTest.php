<?php

declare(strict_types=1);

use App\Modules\StoredTemplates\Services\ConditionalContent;
use App\Modules\StoredTemplates\Services\TemplateRenderer;

/*
 | A tárolt sablon VÁLTOZÓ-FELTÉTELE (`kind: variable`).
 |
 | Egy tárolt sablon (a workspace saját törzse, `template=` néven küldve) egy szakaszt a hívó
 | egyetlen változójának megléte szerint mutathat vagy rejthet el — például a ventPay dunning-
 | levele a kártyafrissítő gombot csak akkor, ha a ventPay `card_update_url`-t küldött. A
 | Studio feltételei (`field`, `segment`) ezen az úton NEM értékelődnek ki (D58 változatlan),
 | és a Studio sem kap új feltétel-típust. DB nélkül fut.
 */

function variableMarker(string $field, string $op): string
{
    return ConditionalContent::open(['kind' => 'variable', 'field' => $field, 'op' => $op]);
}

it('shows a variable section only when the variable is set', function (): void {
    $body = 'a'.variableMarker('card_update_url', 'is_set').'B'.ConditionalContent::END
        .variableMarker('card_update_url', 'is_not_set').'C'.ConditionalContent::END.'d';

    expect(ConditionalContent::applyVariables($body, ['card_update_url' => 'x']))->toBe('aBd')
        ->and(ConditionalContent::applyVariables($body, []))->toBe('aCd')
        ->and(ConditionalContent::applyVariables($body, ['card_update_url' => null]))->toBe('aCd')
        ->and(ConditionalContent::applyVariables($body, ['card_update_url' => '  ']))->toBe('aCd');
});

it('accepts only a well-formed https URL for the https operators', function (string $value, bool $https): void {
    $body = variableMarker('card_update_url', 'is_https_url').'CTA'.ConditionalContent::END
        .variableMarker('card_update_url', 'is_not_https_url').'ACCOUNT'.ConditionalContent::END;

    expect(ConditionalContent::applyVariables($body, ['card_update_url' => $value]))->toBe($https ? 'CTA' : 'ACCOUNT');
})->with([
    'https' => ['https://pay.example.test/p/card/tok_placeholder', true],
    'upper-case scheme' => ['HTTPS://pay.example.test/p/card/tok_placeholder', true],
    'http' => ['http://pay.example.test/p/card/tok_placeholder', false],
    'javascript' => ['javascript:alert(1)', false],
    'protocol-relative' => ['//pay.example.test/p/card/x', false],
    'userinfo' => ['https://pay.example.test@evil.example/p/card/x', false],
    'whitespace' => ["https://pay.example.test/p/card/x\r\nX: y", false],
    'no host' => ['https:///p/card/x', false],
    'not a url' => ['card', false],
    'empty' => ['', false],
]);

it('treats an array variable as not an https URL', function (): void {
    $body = variableMarker('card_update_url', 'is_https_url').'CTA'.ConditionalContent::END;

    expect(ConditionalContent::applyVariables($body, ['card_update_url' => ['https://x.example']]))->toBe('');
});

it('keeps Studio markers and foreign comments as content on the stored-template path (D58)', function (): void {
    $field = ConditionalContent::open(['kind' => 'field', 'field' => 'contact.first_name', 'op' => 'is_set']);
    $body = '<p>a</p>'.$field.'<p>VIP</p>'.ConditionalContent::END.'<!--vm:other-->x<!--vm:if:!!!-->y'.ConditionalContent::END;

    expect(ConditionalContent::applyVariables($body, []))->toBe(ConditionalContent::unmark($body))
        ->and(ConditionalContent::applyVariables('<p>a</p><!--vm:if:unclosed <p>b</p>', []))->toBe(ConditionalContent::unmark('<p>a</p><!--vm:if:unclosed <p>b</p>'));
});

it('rejects a malformed variable condition as a hidden section', function (array $condition): void {
    $body = 'a'.ConditionalContent::openEncoded(base64_encode((string) json_encode($condition))).'SECRET'.ConditionalContent::END.'b';

    expect(ConditionalContent::applyVariables($body, ['x' => 'https://ok.example', 'contact' => ['first_name' => 'y']]))->toBe('ab');
})->with([
    'nested field' => [['kind' => 'variable', 'field' => 'contact.first_name', 'op' => 'is_set']],
    'unknown op' => [['kind' => 'variable', 'field' => 'x', 'op' => 'equals']],
    'extra key' => [['kind' => 'variable', 'field' => 'x', 'op' => 'is_set', 'value' => 'y']],
    'upper-case field' => [['kind' => 'variable', 'field' => 'X', 'op' => 'is_set']],
]);

it('does not give the Studio a new condition kind', function (): void {
    expect(ConditionalContent::violation(['kind' => 'variable', 'field' => 'x', 'op' => 'is_set']))->not->toBeNull();

    // A Studio-úton (kampány, journey) a változó-feltétel érvénytelen jelölő: fail-closed, rejtve.
    $body = 'a'.variableMarker('x', 'is_set').'B'.ConditionalContent::END;
    expect(ConditionalContent::apply($body, ['x' => 'y']))->toBe('a');
});

it('renders a stored template with variable conditions before substitution', function (): void {
    $renderer = new TemplateRenderer;
    $body = variableMarker('link', 'is_https_url').'<a href="{{ link }}">Go</a>'.ConditionalContent::END
        .variableMarker('link', 'is_not_https_url').'<p>{{ name }}</p>'.ConditionalContent::END;

    expect($renderer->render($body, ['link' => 'https://x.example/?a=1&b=2'], variableConditions: true))
        ->toBe('<a href="https://x.example/?a=1&amp;b=2">Go</a>');

    // A behelyettesített érték nem csempészhet be feltétel-jelölőt (a feltétel előbb dől el).
    $injected = 'x'.variableMarker('link', 'is_not_https_url').'z';
    expect($renderer->render($body, ['name' => $injected], escape: false, variableConditions: true))->toBe('<p>'.$injected.'</p>');

    // Az alapértelmezés változatlan: jelölő ki, tartalom marad (D58).
    expect($renderer->render($body, []))->toBe('<a href="">Go</a><p></p>');

    expect($renderer->renderForRecipient($body, 'a@example.test', [], ['link' => 'https://x.example/'], variableConditions: true))
        ->toBe('<a href="https://x.example/">Go</a>');
});

it('never throws on deeply nested or unclosed markers on the stored-template path: it hides them and sends the rest', function (): void {
    $deep = '<p>eleje</p>'.str_repeat(variableMarker('x', 'is_set'), 40).'<p>rejtett</p>'.str_repeat(ConditionalContent::END, 40).'<p>vége</p>';

    expect(ConditionalContent::applyVariables($deep, []))->toBe('<p>eleje</p><p>vége</p>');

    // Bármilyen jelölő a határ (32) alatt: kivétel helyett a túl mély rész rejtett, a lezárás utáni rész kimegy.
    $field = ConditionalContent::open(['kind' => 'field', 'field' => 'contact.first_name', 'op' => 'is_set']);
    expect(ConditionalContent::applyVariables(str_repeat($field, 40).'<p>belül</p>'.str_repeat(ConditionalContent::END, 40).'<p>utána</p>', []))->toBe('<p>utána</p>')
        // a határon belül a D58 érvényes: a Studio-jelölő tartalma marad
        ->and(ConditionalContent::applyVariables(str_repeat($field, 30).'<p>belül</p>', []))->toBe('<p>belül</p>');

    // 40 le nem zárt `<!--vm:if:` jelölő: mint az `unmark()` — a jelölő-kezdet eltűnik, a maradék kimegy.
    $unclosed = '<p>a</p>'.str_repeat('<!--vm:if:', 40).'<p>b</p>';
    expect(ConditionalContent::applyVariables($unclosed, []))->toBe(ConditionalContent::unmark($unclosed))->toEndWith('<p>b</p>');
});
