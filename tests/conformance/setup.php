<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Prepare a test instance for the OpenID Connect conformance suite: set its
 * address, add both applications the suite plays, and write its configuration.
 *
 * Usage: GALETTE_TESTS=1 DB=pgsql php tests/conformance/setup.php <configuration file to write>
 */

use Galette\Core\Db;
use Galette\Core\Preferences;
use Galette\Entity\OAuthClient;
use Galette\OAuth\OpenIdProvider;

use function Safe\file_put_contents;

if (PHP_SAPI !== 'cli' || getenv('GALETTE_TESTS') !== '1' || !isset($argv[1])) {
    echo "Usage: GALETTE_TESTS=1 DB=pgsql php tests/conformance/setup.php <file>\n";
    exit(1);
}

require_once __DIR__ . '/../test_env.inc.php';
const GALETTE_DEBUG = false;
require_once GALETTE_ROOT . 'includes/sys_config/versions.inc.php';
require_once GALETTE_ROOT . 'includes/sys_config/paths.inc.php';
require_once GALETTE_CONFIG_PATH . 'config.inc.php';
require_once GALETTE_ROOT . 'vendor/autoload.php';

const ISSUER = 'https://galette.test';
const SUITE = 'https://localhost.emobix.co.uk:8443/test/a/galette/';
//a member whose file is complete, see galette:seed-fixtures
const LOGIN = 'luke.skywalker';
const PASSWORD = 'G@l3tte-E2E!';

$zdb = new Db();
$update = $zdb->update(Preferences::TABLE);
$update->set(['val_pref' => ISSUER])->where(['nom_pref' => 'pref_galette_url']);
$zdb->execute($update);
if (!(new Preferences($zdb))->updateOpenIdEnabled(enabled: true)) {
    throw new RuntimeException('Signing in on other sites cannot be enabled.');
}

//those of a previous run: their secrets are lost
$delete = $zdb->delete(OAuthClient::TABLE);
$delete->where->like('name', 'Conformance suite%');
$zdb->execute($delete);

$clients = [];
foreach (['client' => 1, 'client2' => 2, 'client_secret_post' => 3] as $key => $number) {
    $client = new OAuthClient($zdb);
    $client->setName('Conformance suite ' . $number)
        ->setConfidential(confidential: true)
        ->setRedirectUris(SUITE . "callback\n" . SUITE . 'callback?dummy1=lorem&dummy2=ipsum')
        ->setLogoutUris(SUITE . 'post_logout_redirect')
        ->setScopes(OpenIdProvider::SCOPES);
    $errors = $client->validate();
    if ($errors !== [] || !$client->save()) {
        throw new RuntimeException('Application cannot be stored. ' . implode(' ', $errors));
    }
    $clients[$key] = ['client_id' => $client->getClientId(), 'client_secret' => $client->getSecret()];
}

/**
 * Have the browser of the suite visit an address
 *
 * @param string                            $path  Path on Galette
 * @param list<array<string, string|mixed>> $tasks What to do there
 *
 * @return array{match: string, tasks: list<array<string, string|mixed>>}
 */
$visit = static fn(string $path, array $tasks): array => ['match' => ISSUER . $path . '*', 'tasks' => $tasks];

/**
 * Check which page is displayed, and keep it: the suite leaves those to a
 * human, and is happy with any of them
 *
 * @param string $content XPath of what is only found on the expected page
 * @param string $action  What to do with the page
 *
 * @return list<int|string>
 */
$keep = static fn(string $content, string $action = 'update-image-placeholder'): array => [
    'wait', 'xpath', '//body[.//' . $content . ']', 10, '.+', $action
];
$login_form = 'input[@id="password"]';

$login = static fn(array $first = []): array => [
    'task' => 'Log in',
    'optional' => true,
    'match' => ISSUER . '/login*',
    'commands' => [
        ...$first,
        ['text', 'id', 'login', LOGIN],
        ['text', 'id', 'password', PASSWORD],
        ['click', 'css', 'input[type=submit]']
    ]
];
$consent = [
    'task' => 'Agree',
    'optional' => true,
    'match' => ISSUER . '/oauth/authorize*',
    'commands' => [['click', 'name', 'authorize']]
];
$back = [
    'task' => 'Back on the site',
    'match' => '*/test/*/callback*',
    'commands' => [['wait', 'id', 'submission_complete', 10]]
];
$authorize = $visit('/oauth/authorize', [$login(), $consent, $back]);
$authorize_again = $visit(
    '/oauth/authorize',
    [$login([$keep($login_form, 'update-image-placeholder-optional')]), $consent, $back]
);
$refused = $visit('/oauth/authorize', [$login(), [
    'task' => 'Refused by Galette',
    'match' => ISSUER . '/oauth/authorize*',
    'commands' => [$keep('div[contains(@class, "error message")]//code')]
]]);
$logout = $visit('/oauth/logout', [
    [
        'task' => 'Confirm',
        'optional' => true,
        'match' => ISSUER . '/oauth/logout*',
        'commands' => [['click', 'css', 'form[action*="/oauth/logout"] [type=submit]']]
    ],
    ['task' => 'Back on the site', 'match' => '*/test/*/post_logout_redirect*']
]);
//not sent back to the site: logged out, or asked first when nothing proves who asks
$logged_out = $visit('/oauth/logout', [[
    'task' => 'Logged out, on Galette',
    'match' => ISSUER . '/login*',
    'commands' => [$keep($login_form)]
]]);
$logout_asked = $visit('/oauth/logout', [[
    'task' => 'Asked before logging out',
    'match' => ISSUER . '/oauth/logout*',
    'commands' => [$keep('form[contains(@action, "/oauth/logout")]')]
]]);

$override = [
    'oidcc-prompt-login' => ['browser' => [$authorize_again]],
    'oidcc-max-age-1' => ['browser' => [$authorize_again]],
    'oidcc-response-type-missing' => ['browser' => [$refused]],
    'oidcc-ensure-registered-redirect-uri' => ['browser' => [$refused]],
    'oidcc-ensure-request-object-with-redirect-uri' => ['browser' => [$refused]]
];
foreach (
    [
        'bad-post-logout-redirect-uri' => $logged_out,
        'query-added-to-post-logout-redirect-uri' => $logged_out,
        'no-post-logout-redirect-uri' => $logged_out,
        'modified-id-token-hint' => $logout_asked,
        'bad-id-token-hint' => $logout_asked,
        'no-id-token-hint' => $logout_asked,
        'no-params' => $logout_asked,
        'only-state' => $logout_asked
    ] as $module => $expected
) {
    $override['oidcc-rp-initiated-logout-' . $module] = ['browser' => [$authorize, $expected]];
}

$configuration = [
    'alias' => 'galette',
    'description' => 'Galette',
    'server' => ['discoveryUrl' => ISSUER . '/.well-known/openid-configuration'],
    ...$clients,
    'browser' => [$authorize, $logout],
    'override' => $override
];
file_put_contents(
    $argv[1],
    json_encode($configuration, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
);
