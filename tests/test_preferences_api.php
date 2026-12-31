<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Test API for managing preferences in E2E tests
 *
 * This file provides endpoints to dynamically modify Galette preferences
 * during Playwright tests without requiring UI interactions.
 *
 * Available actions:
 * - enable_public_pages: Enable public pages with specified visibility
 * - disable_public_pages: Disable public pages
 * - set_public_page_visibility: Set visibility for a specific public page
 * - restore_default_public_pages: Restore default public pages configuration
 * - get_public_pages_config: Get current public pages configuration
 * - configure_mail: Configure SMTP mailing (used with a local mail catcher)
 * - reset_mail: Disable mailing and reset batching/throttling preferences
 * - set_two_factor_mode: Set the second factor policy
 * - reset_two_factor: Clear every second factor, so a run starts from a known
 *   state even after a previous one failed halfway through
 * - enable_maps: Enable maps, on a raster background and with no center set
 * - disable_maps: Disable maps and restore their default background
 * - remove_position: Remove the position of a member (member: its id)
 * - no_towns: Have the town search of a member find no town, without querying
 *   nominatim (member: its id)
 * - reset_registration: Forget the instance has been registered on the telemetry server
 * - set_telemetry_reminder: Have telemetry refused for a year, so it is asked for again, or back
 *   as it is on a new instance (due: bool)
 * - set_first_launch: Set the state of the first launch assistant (state: pending or done)
 * - get_values: Get some preferences values (names: list of preferences names)
 * - set_values: Set some preferences values (values: preferences values, by name)
 * - allow_local_webhooks: Enable webhooks, local addresses included, or disable them (allow: bool)
 * - remove_webhook: Remove a webhook, if it still exists (webhook: its id)
 */

use Galette\Core\Db;
use Galette\Core\GaletteMail;
use Galette\Core\Plugins;
use Galette\Core\Preferences;
use Galette\Entity\Adherent;
use Galette\Entity\Webhook;
use Galette\Enums\PublicPageVisibility;
use Galette\Maps\Center;
use Galette\Maps\Coordinates;
use Galette\Maps\NominatimTowns;
use Galette\Maps\Positions;
use Galette\Maps\TileProviders;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Laminas\Db\Adapter\Adapter;

use function Safe\file_get_contents;
use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\preg_match;
use function Safe\unlink;

// Define constants for Galette
if (!defined('GALETTE_ROOT')) {
    define('GALETTE_ROOT', __DIR__ . '/../galette/'); //@phpstan-ignore theCodingMachineSafe.function
}
if (!defined('GALETTE_BASE_PATH')) {
    define('GALETTE_BASE_PATH', '../../'); //@phpstan-ignore theCodingMachineSafe.function
}

//This script deliberately skips includes/galette.inc.php, so the constants that
//file defaults have to be stated here: Db logging asks Galette whether debug is
//on before running the very first query.
if (!defined('GALETTE_DEBUG')) {
    define('GALETTE_DEBUG', value: false); //@phpstan-ignore theCodingMachineSafe.function
}

// Load Galette config and autoloader only
require_once GALETTE_ROOT . 'includes/sys_config/versions.inc.php';
require_once GALETTE_ROOT . 'includes/sys_config/paths.inc.php';
require_once GALETTE_CONFIG_PATH . 'config.inc.php';
require_once GALETTE_ROOT . 'vendor/autoload.php';

//this bootstrap skips includes/galette.inc.php, which is where the flag is
//normally settled; Db::log() reads it on every query
if (!defined('GALETTE_DEBUG')) {
    define('GALETTE_DEBUG', value: false); //@phpstan-ignore theCodingMachineSafe.function
}

// Manually instantiate required objects
$zdb = new Db();
$preferences = new Preferences($zdb);

header('Content-Type: application/json');

// Security check: only accessible via test router
// The test router (tests/router_e2e.php) is only used in E2E test context
// Additional security could be added here if needed (e.g., checking for specific header)

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), associative: true);
        $action = $input['action'] ?? '';

        switch ($action) {
            case 'enable_public_pages':
                $visibility = $input['visibility'] ?? PublicPageVisibility::UpToDateMembers->value;
                $preferences->pref_bool_publicpages = true;
                $preferences->pref_publicpages_visibility_generic = $visibility;
                $preferences->pref_publicpages_visibility_memberslist = $visibility;
                $preferences->pref_publicpages_visibility_membersgallery = $visibility;
                $preferences->pref_publicpages_visibility_stafflist = $visibility;
                $preferences->pref_publicpages_visibility_staffgallery = $visibility;
                $preferences->pref_publicpages_visibility_documents = $visibility;
                $preferences->store();
                echo json_encode(['success' => true, 'message' => 'Public pages enabled']);
                break;

            case 'disable_public_pages':
                $preferences->pref_bool_publicpages = false;
                $preferences->store();
                echo json_encode(['success' => true, 'message' => 'Public pages disabled']);
                break;

            case 'set_public_page_visibility':
                $pageName = $input['page_name'] ?? '';
                $visibility = $input['visibility'] ?? PublicPageVisibility::UpToDateMembers->value;

                if (empty($pageName)) {
                    throw new \RuntimeException('page_name is required');
                }

                $preferences->$pageName = $visibility;
                $preferences->store();
                echo json_encode(['success' => true, 'message' => "Visibility set for {$pageName}"]);
                break;

            case 'restore_default_public_pages':
                $preferences->pref_bool_publicpages = true;
                $preferences->pref_publicpages_visibility_generic = PublicPageVisibility::UpToDateMembers->value;
                $preferences->pref_publicpages_visibility_memberslist = PublicPageVisibility::UpToDateMembers->value;
                $preferences->pref_publicpages_visibility_membersgallery = PublicPageVisibility::UpToDateMembers->value;
                $preferences->pref_publicpages_visibility_stafflist = PublicPageVisibility::UpToDateMembers->value;
                $preferences->pref_publicpages_visibility_staffgallery = PublicPageVisibility::UpToDateMembers->value;
                $preferences->pref_publicpages_visibility_documents = PublicPageVisibility::UpToDateMembers->value;
                $preferences->store();
                echo json_encode(['success' => true, 'message' => 'Default public pages configuration restored']);
                break;

            case 'set_two_factor_mode':
                $preferences->pref_2fa_mode = (int)($input['mode'] ?? \Galette\Core\TwoFactorAuth::MODE_OPTIONAL);
                $preferences->store();
                echo json_encode(['success' => true, 'message' => 'Second factor mode set']);
                break;

            case 'reset_two_factor':
                //the super administrator keeps its own in the preferences
                $preferences->pref_2fa_superadmin_secret = '';
                $preferences->pref_2fa_superadmin_enabled = false;
                $preferences->pref_2fa_superadmin_timeslice = 0;
                $preferences->pref_2fa_suspended_until = 0;
                $preferences->pref_2fa_mode = \Galette\Core\TwoFactorAuth::MODE_OPTIONAL;
                $preferences->store();

                //members have rows, and so do the throttling counters: a run
                //that locked an account out must not poison the next one
                foreach (['twofactor_codes', 'twofactor', 'auth_attempts'] as $table) {
                    $delete = $zdb->delete($table);
                    $zdb->execute($delete);
                }
                echo json_encode(['success' => true, 'message' => 'Second factors cleared']);
                break;

            case 'configure_mail':
                //point Galette to a local SMTP catcher (e.g. Mailpit) and set
                //batching/throttling so mass mailings go through the queue
                $preferences->pref_mail_method = GaletteMail::METHOD_SMTP;
                $preferences->pref_mail_smtp_host = $input['host'] ?? '127.0.0.1';
                $preferences->pref_mail_smtp_port = $input['port'] ?? 1025;
                $preferences->pref_mail_smtp_auth = false;
                $preferences->pref_mail_smtp_secure = false;
                $preferences->pref_mail_smtp_keepalive = true;
                $preferences->pref_mail_batch_size = $input['batch_size'] ?? 2;
                $preferences->pref_mail_batch_delay = $input['batch_delay'] ?? 0;
                $preferences->pref_mail_hourly_limit = $input['hourly_limit'] ?? 0;
                $preferences->pref_mail_daily_limit = $input['daily_limit'] ?? 1000;
                $preferences->store();
                echo json_encode(['success' => true, 'message' => 'Mail configured']);
                break;

            case 'reset_mail':
                $preferences->pref_mail_method = GaletteMail::METHOD_DISABLED;
                $preferences->pref_mail_batch_size = 0;
                $preferences->pref_mail_batch_delay = 0;
                $preferences->pref_mail_hourly_limit = 0;
                $preferences->pref_mail_daily_limit = 0;
                $preferences->store();
                echo json_encode(['success' => true, 'message' => 'Mail reset']);
                break;

            case 'enable_maps':
                //raster: tests do not depend on WebGL being available
                $preferences->pref_maps_enabled = true;
                $preferences->{TileProviders::PREF_PROVIDER} = 'osm';
                $preferences->{Center::PREF_LATITUDE} = '';
                $preferences->{Center::PREF_LONGITUDE} = '';
                $preferences->store();
                echo json_encode(['success' => true, 'message' => 'Maps enabled']);
                break;

            case 'disable_maps':
                $preferences->pref_maps_enabled = false;
                $preferences->{TileProviders::PREF_PROVIDER} = TileProviders::DEFAULT;
                $preferences->store();
                echo json_encode(['success' => true, 'message' => 'Maps disabled']);
                break;

            case 'remove_position':
                (new Positions($zdb))->remove(Coordinates::TYPE, (int)($input['member'] ?? 0));
                echo json_encode(['success' => true, 'message' => 'Position removed']);
                break;

            case 'no_towns':
                //the position page searches the member town before it answers:
                //an empty answer is kept, so nominatim is never waited for
                $select = $zdb->select(Adherent::TABLE)
                    ->columns(['ville_adh', 'pays_adh'])
                    ->where([Adherent::PK => (int)($input['member'] ?? 0)]);
                $member = $zdb->execute($select)->current();
                if ($member === null) {
                    throw new \RuntimeException('Unknown member');
                }
                $client = new Client([
                    'handler' => HandlerStack::create(new MockHandler([new Response(200, [], '[]')]))
                ]);
                (new NominatimTowns($preferences, $client))->search(
                    (string)$member->ville_adh,
                    $member->pays_adh
                );
                echo json_encode(['success' => true, 'message' => 'No towns']);
                break;

            case 'allow_local_webhooks':
                $preferences->pref_webhooks_allow_local = (bool)($input['allow'] ?? true);
                //disabled by default: no test event would be sent
                $preferences->pref_webhooks_enabled = (bool)($input['allow'] ?? true);
                $preferences->store();
                echo json_encode(['success' => true, 'message' => 'Local webhooks set']);
                break;

            case 'remove_webhook':
                $select = $zdb->select(Webhook::TABLE)->where([Webhook::PK => (int)($input['webhook'] ?? 0)]);
                $row = $zdb->execute($select)->current();
                if ($row !== null) {
                    (new Webhook($zdb, $row))->delete();
                }
                echo json_encode(['success' => true, 'message' => 'Webhook removed']);
                break;

            case 'reset_registration':
                //Galette maintains it itself: no preference setter takes it
                $update = $zdb->update(Preferences::TABLE);
                $update->set(['val_pref' => ''])->where(['nom_pref' => 'pref_registration_date']);
                $zdb->execute($update);
                echo json_encode(['success' => true, 'message' => 'Registration reset']);
                break;

            case 'set_telemetry_reminder':
                $due = (bool)($input['due'] ?? false);
                $preferences->updateTelemetryEnabled(enabled: !$due);
                $preferences->updateTelemetryReminder($due ? new \Safe\DateTime('-1 day') : null);
                echo json_encode(['success' => true, 'message' => 'Telemetry reminder set']);
                break;

            case 'set_first_launch':
                $preferences->updateFirstLaunch((string)($input['state'] ?? Preferences::FIRST_LAUNCH_DONE));
                echo json_encode(['success' => true, 'message' => 'First launch state set']);
                break;

            case 'get_values':
                $values = [];
                foreach ((array)($input['names'] ?? []) as $name) {
                    $values[$name] = $preferences->$name;
                }
                echo json_encode(['success' => true, 'values' => $values]);
                break;

            case 'set_values':
                foreach ((array)($input['values'] ?? []) as $name => $value) {
                    $preferences->$name = $value;
                }
                $preferences->store();
                echo json_encode(['success' => true, 'message' => 'Values set']);
                break;

            case 'set_plugin_db_version':
                //version stored for a plugin database; none means not installed
                $plugin = (string)($input['plugin'] ?? '');
                if ($plugin === '') {
                    throw new \RuntimeException('plugin is required');
                }
                $delete = $zdb->delete(Plugins::TABLE)->where([Plugins::PK => $plugin]);
                $zdb->execute($delete);
                if (isset($input['version'])) {
                    $insert = $zdb->insert(Plugins::TABLE);
                    $insert->values([Plugins::PK => $plugin, 'version' => (string)$input['version']]);
                    $zdb->execute($insert);
                }
                echo json_encode(['success' => true, 'message' => "Database version set for {$plugin}"]);
                break;

            case 'reset_plugins_db':
                //back to plugins never installed nor disabled: their tables,
                //stored versions and explicit deactivation are removed
                $plugins = (array)($input['plugins'] ?? []);
                $tables = (array)($input['tables'] ?? []);
                foreach ($tables as $table) {
                    if (preg_match('/^[a-z0-9_]+$/', (string)$table) !== 1) {
                        throw new \RuntimeException('Invalid table name');
                    }
                    $zdb->db->query('DROP TABLE IF EXISTS ' . PREFIX_DB . $table, Adapter::QUERY_MODE_EXECUTE);
                }
                foreach ($plugins as $plugin) {
                    if (preg_match('/^[a-zA-Z0-9_-]+$/', (string)$plugin) !== 1) {
                        throw new \RuntimeException('Invalid plugin id');
                    }
                    $delete = $zdb->delete(Plugins::TABLE)->where([Plugins::PK => $plugin]);
                    $zdb->execute($delete);
                    $disabled = sprintf('%1$s/plugin_%2$s_disabled', GALETTE_PLUGINS_DATA_PATH, $plugin);
                    if (file_exists($disabled)) {
                        unlink($disabled);
                    }
                }
                echo json_encode(['success' => true, 'message' => 'Plugins databases reset']);
                break;

            default:
                throw new \RuntimeException("Unknown action: {$action}");
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $action = $_GET['action'] ?? '';

        if ($action === 'get_public_pages_config') {
            echo json_encode([
                'enabled' => $preferences->pref_bool_publicpages,
                'generic' => $preferences->pref_publicpages_visibility_generic,
                'memberslist' => $preferences->pref_publicpages_visibility_memberslist,
                'membersgallery' => $preferences->pref_publicpages_visibility_membersgallery,
                'stafflist' => $preferences->pref_publicpages_visibility_stafflist,
                'staffgallery' => $preferences->pref_publicpages_visibility_staffgallery,
                'documents' => $preferences->pref_publicpages_visibility_documents,
            ]);
        } else {
            throw new \RuntimeException("Unknown GET action: {$action}");
        }
    } else {
        throw new \RuntimeException('Only POST and GET methods are supported');
    }
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
    ]);
}
