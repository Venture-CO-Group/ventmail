<?php

declare(strict_types=1);

use App\Modules\Identity\Data\SsoRecipient;
use App\Modules\Identity\Exceptions\SsoDirectoryUnavailable;
use App\Modules\Identity\Services\VentSsoDirectory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 | A ventSSO címtár (Admin API, client_credentials): egy alany → cím + nyelv, CSAK ha a
 | szervezet aktív tagja, a fiókja él és a címe megerősített. Minden más `null` (ugyanaz a
 | válasz, nem orákulum); a ventSSO hibája átmeneti kivétel. DB nélkül fut.
 */

const DIR_API = 'https://sso.example.test/api/admin/v1';
const DIR_TOKEN = 'https://sso.example.test/oauth/token';

beforeEach(function (): void {
    Cache::flush();
    config([
        'hub_messages.ventsso.admin_api_url' => DIR_API,
        'hub_messages.ventsso.token_url' => DIR_TOKEN,
        'hub_messages.ventsso.client_id' => 'ventmail-directory',
        'hub_messages.ventsso.client_secret' => 'test-secret-value',
    ]);
});

/** @param array<string, mixed> $user @param list<array<string, string>> $members */
function fakeSso(array $user = [], array $members = [['user_id' => '42', 'role' => 'member', 'status' => 'active']], int $orgStatus = 200, int $userStatus = 200): void
{
    Http::fake([
        DIR_TOKEN => Http::response(['access_token' => 'tok-1', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        DIR_API.'/organizations/7' => Http::response($orgStatus === 200 ? ['data' => ['id' => '7', 'members' => $members]] : ['error' => 'not_found'], $orgStatus),
        DIR_API.'/users/42' => Http::response($userStatus === 200 ? ['data' => array_merge([
            'id' => '42', 'email' => 'person@example.test', 'email_verified' => true, 'locale' => 'hu', 'disabled' => false,
        ], $user)] : ['error' => 'not_found'], $userStatus),
    ]);
}

it('resolves an active member with a verified address to the address and language', function (): void {
    fakeSso();

    $recipient = app(VentSsoDirectory::class)->resolve('7', '42');

    expect($recipient)->toEqual(new SsoRecipient('person@example.test', 'hu'));

    Http::assertSent(fn (Request $r) => $r->url() === DIR_TOKEN
        && $r['grant_type'] === 'client_credentials'
        && $r['scope'] === 'admin:users:read admin:orgs:read'
        && str_starts_with($r->header('Authorization')[0] ?? '', 'Basic '));
    Http::assertSent(fn (Request $r) => $r->url() === DIR_API.'/users/42' && $r->header('Authorization')[0] === 'Bearer tok-1');
});

it('answers null for every reason a person must not get the mail', function (array $user, array $members, int $orgStatus, int $userStatus): void {
    fakeSso($user, $members, $orgStatus, $userStatus);

    expect(app(VentSsoDirectory::class)->resolve('7', '42'))->toBeNull();
})->with([
    'unknown organization' => [[], [], 404, 200],
    'not a member' => [[], [['user_id' => '43', 'role' => 'member', 'status' => 'active']], 200, 200],
    'invited, not active' => [[], [['user_id' => '42', 'role' => 'member', 'status' => 'invited']], 200, 200],
    'suspended' => [[], [['user_id' => '42', 'role' => 'member', 'status' => 'suspended']], 200, 200],
    'unknown user' => [[], [['user_id' => '42', 'role' => 'member', 'status' => 'active']], 200, 404],
    'disabled account' => [['disabled' => true], [['user_id' => '42', 'role' => 'member', 'status' => 'active']], 200, 200],
    'unverified address' => [['email_verified' => false], [['user_id' => '42', 'role' => 'member', 'status' => 'active']], 200, 200],
    'no address' => [['email' => null], [['user_id' => '42', 'role' => 'member', 'status' => 'active']], 200, 200],
    'malformed address' => [['email' => "a@b.test\r\nBcc: x@evil.test"], [['user_id' => '42', 'role' => 'member', 'status' => 'active']], 200, 200],
]);

it('never asks for the user when the organization check fails', function (): void {
    fakeSso(members: []);

    app(VentSsoDirectory::class)->resolve('7', '42');

    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/users/'));
});

it('refuses identifiers that are not plain ids, without calling ventSSO', function (string $org, string $sub): void {
    fakeSso();

    expect(app(VentSsoDirectory::class)->resolve($org, $sub))->toBeNull();
    Http::assertNothingSent();
})->with([
    'path traversal org' => ['../users/42', '42'],
    'path traversal sub' => ['7', '../../clients/x'],
    'query in sub' => ['7', '42?x=1'],
    'empty' => ['', '42'],
]);

it('is unavailable (retryable) when ventSSO fails', function (int $status): void {
    Http::fake([
        DIR_TOKEN => Http::response(['access_token' => 'tok-1', 'expires_in' => 3600]),
        DIR_API.'/*' => Http::response(['error' => 'x'], $status),
    ]);

    app(VentSsoDirectory::class)->resolve('7', '42');
})->with([500, 502, 503, 429, 401, 403])->throws(SsoDirectoryUnavailable::class);

it('treats a 404 as "not found" only in the ventSSO Admin API\'s own shape', function (string $path, mixed $body): void {
    Http::fake([
        DIR_TOKEN => Http::response(['access_token' => 'tok-1', 'expires_in' => 3600]),
        DIR_API.'/organizations/7' => $path === 'organizations'
            ? Http::response($body, 404)
            : Http::response(['data' => ['id' => '7', 'members' => [['user_id' => '42', 'role' => 'member', 'status' => 'active']]]]),
        DIR_API.'/users/42' => Http::response($body, 404),
    ]);

    expect(app(VentSsoDirectory::class)->resolve('7', '42'))->toBeNull();
})->with([
    // UsersController / service endpoints: `{"error":"not_found"}`
    'user: error not_found' => ['users', ['error' => 'not_found']],
    'organization: error not_found' => ['organizations', ['error' => 'not_found']],
    // GET /organizations/{organization}: a route-model binding miss, Laravel's JSON 404
    'organization: route-binding miss' => ['organizations', ['message' => 'No query results for model [App\\Models\\Organization] 7']],
]);

it('is unavailable on a 404 that is not the ventSSO Admin API\'s (wrong URL, proxy, edge)', function (string $path, mixed $body): void {
    Http::fake([
        DIR_TOKEN => Http::response(['access_token' => 'tok-1', 'expires_in' => 3600]),
        DIR_API.'/organizations/7' => $path === 'organizations'
            ? Http::response($body, 404)
            : Http::response(['data' => ['id' => '7', 'members' => [['user_id' => '42', 'role' => 'member', 'status' => 'active']]]]),
        DIR_API.'/users/42' => Http::response($body, 404),
    ]);

    app(VentSsoDirectory::class)->resolve('7', '42');
})->with([
    'html page' => ['organizations', '<html><body>404 Not Found</body></html>'],
    'empty body' => ['organizations', ''],
    'plain Laravel 404 (unknown route)' => ['organizations', ['message' => 'Not Found']],
    'other error code' => ['users', ['error' => 'route_not_found']],
    'user: route-binding text' => ['users', ['message' => 'No query results for model [App\\Models\\User] 42']],
])->throws(SsoDirectoryUnavailable::class);

it('is unavailable when the token cannot be had or the configuration is missing', function (): void {
    Http::fake([DIR_TOKEN => Http::response(['error' => 'invalid_client'], 401)]);

    expect(fn () => app(VentSsoDirectory::class)->resolve('7', '42'))->toThrow(SsoDirectoryUnavailable::class);

    config(['hub_messages.ventsso.client_secret' => '']);
    expect(fn () => app(VentSsoDirectory::class)->resolve('7', '42'))->toThrow(SsoDirectoryUnavailable::class);
});

it('is unavailable on a network error', function (): void {
    Http::fake([
        DIR_TOKEN => Http::response(['access_token' => 'tok-1', 'expires_in' => 3600]),
        DIR_API.'/*' => fn () => throw new ConnectionException('timeout'),
    ]);

    app(VentSsoDirectory::class)->resolve('7', '42');
})->throws(SsoDirectoryUnavailable::class);

it('refuses a plain-http admin API', function (): void {
    config(['hub_messages.ventsso.admin_api_url' => 'http://sso.example.test/api/admin/v1']);
    fakeSso();

    expect(fn () => app(VentSsoDirectory::class)->resolve('7', '42'))->toThrow(SsoDirectoryUnavailable::class);
    Http::assertNothingSent();
});

it('caches the token, and drops it after a 401', function (): void {
    $tokens = 0;
    $revoked = false;
    Http::fake(function (Request $r) use (&$tokens, &$revoked) {
        if ($r->url() === DIR_TOKEN) {
            $tokens++;

            return Http::response(['access_token' => 'tok-'.$tokens, 'expires_in' => 3600]);
        }

        if ($revoked && $r->header('Authorization')[0] === 'Bearer tok-1') {
            return Http::response(['error' => 'invalid_token'], 401);
        }

        return str_ends_with($r->url(), '/organizations/7')
            ? Http::response(['data' => ['id' => '7', 'members' => [['user_id' => '42', 'role' => 'member', 'status' => 'active']]]])
            : Http::response(['data' => ['id' => '42', 'email' => 'person@example.test', 'email_verified' => true, 'locale' => 'en', 'disabled' => false]]);
    });

    app(VentSsoDirectory::class)->resolve('7', '42');
    app(VentSsoDirectory::class)->resolve('7', '42');
    expect($tokens)->toBe(1);

    $revoked = true;
    expect(fn () => app(VentSsoDirectory::class)->resolve('7', '42'))->toThrow(SsoDirectoryUnavailable::class);

    // the 401 dropped tok-1: the next call asks for a new token and goes through
    expect(app(VentSsoDirectory::class)->resolve('7', '42'))->toEqual(new SsoRecipient('person@example.test', 'en'))
        ->and($tokens)->toBe(2);
});
