<?php

declare(strict_types=1);

/*
 | ventHub személyes értesítő levelei (`POST /v1/hub/messages`).
 |
 | A ventHub e-mail-címet SOHA nem küld és nem tárol: a címzett egy ventSSO alany (`sub`), a címet
 | és a nyelvet a ventMail oldja fel a ventSSO Admin API-ból. A kulcs külön scope-ot kap
 | (`messages:send:sso`, csak az ops CLI adja ki: `ventmail:api-key:issue`), a csatorna mindig
 | `transactional`, a levél a PreSendGate-en megy át.
 | Szerződés: a ventHub repó `docs/integrations/ventmail-notifications-api.md`-je.
 */

$list = static fn (?string $value, string $default): array => array_values(array_filter(array_map(
    static fn (string $item): string => strtolower(trim($item)),
    explode(',', $value ?? $default),
), static fn (string $item): bool => $item !== ''));

return [
    /*
     | A címzett-feloldó: `none` (alap; minden kérés 503 DIRECTORY_UNAVAILABLE, semmi nem megy ki)
     | vagy `ventsso` (Admin API, client_credentials). Ismeretlen érték boot-hiba.
     */
    'directory' => env('HUB_MESSAGES_DIRECTORY', 'none'),

    'ventsso' => [
        // pl. https://sso.ventureco.app/api/admin/v1
        'admin_api_url' => env('VENTSSO_ADMIN_API_URL', ''),
        // Üresen az OIDC-discovery `token_endpoint`-ja.
        'token_url' => env('VENTSSO_DIRECTORY_TOKEN_URL', ''),
        'client_id' => env('VENTSSO_DIRECTORY_CLIENT_ID', ''),
        'client_secret' => env('VENTSSO_DIRECTORY_CLIENT_SECRET', ''),
        // Csak olvasás: a tagság (orgs) és a cím + nyelv (users).
        'scope' => env('VENTSSO_DIRECTORY_SCOPE', 'admin:users:read admin:orgs:read'),
        'timeout' => (int) env('VENTSSO_DIRECTORY_TIMEOUT', 5),
    ],

    /*
     | Mely workspace-ek kulcsai küldhetnek ezen a végponton (workspace slugok, vesszővel; élesben
     | `venture`). A végpont BÁRKINEK ír, akit a ventSSO címtár felold — ügyfél-workspace kulcsa ezért
     | nem használhatja. Üres lista = senki (fail-closed): 403 WORKSPACE_NOT_ALLOWED, címtár-hívás nélkül.
     */
    'workspaces' => $list(env('HUB_MESSAGES_WORKSPACES'), ''),

    // A feladó: a kulcs workspace-ének VERIFIKÁLT domainjén kell lennie — ezt a végpont a címzett
    // feloldása ELŐTT ellenőrzi (különben 503 SENDER_DOMAIN_UNVERIFIED, címtár-hívás nélkül).
    'from_email' => env('HUB_MESSAGES_FROM', 'notifications@ventureco.app'),
    'from_name' => env('HUB_MESSAGES_FROM_NAME', 'ventHub'),

    /*
     | A levélbe kerülő linkek (inbox_url, action_url) csak ezeken a hosztokon (és aldomainjeiken)
     | lehetnek. A ventHub saját linkje (inbox_url) idegen hoszton 422; az app gombja (action_url)
     | idegen hoszton kimarad, a levél a ventHub-linkkel megy.
     */
    'link_hosts' => $list(env('HUB_MESSAGES_LINK_HOSTS'), 'ventureco.app,ventsign.app,venturl.app,ventdocs.app,app.ventmail.app'),

    // Személyenkénti plafon (workspace + alany), óránként: egy elszabadult hívó se árassza el.
    'per_recipient_per_hour' => (int) env('HUB_MESSAGES_PER_RECIPIENT_PER_HOUR', 60),

    // A tárolt sablon: `<prefix>-<locale>` (ventmail:templates:import <workspace> venthub).
    'templates' => [
        'venthub.notification' => 'venthub-notification',
    ],
    'locales' => ['hu', 'en'],
    'fallback_locale' => 'en',

    // A levélben látszó app-név (a ventHub katalógusának kulcsa → megjelenő név).
    'app_names' => [
        'venthub' => 'ventHub', 'ventsso' => 'ventSSO', 'ventpay' => 'ventPay', 'ventmail' => 'ventMail',
        'ventvault' => 'ventVault', 'ventcookie' => 'ventCookie', 'ventsign' => 'ventSign',
        'ventsupport' => 'ventSupport', 'venturl' => 'ventURL', 'ventdocs' => 'ventDocs',
        'ventstudio' => 'ventStudio', 'ventpass' => 'ventPass', 'ventpost' => 'ventPost',
        'venttask' => 'ventTask', 'engh' => 'engH',
    ],
];
