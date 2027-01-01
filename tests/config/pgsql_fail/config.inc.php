<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/*
 * PostgreSQL's configuration file for tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

define("TYPE_DB", "pgsql");

if (file_exists(__DIR__ . '/local_config.inc.php')) {
    include_once __DIR__ . '/local_config.inc.php';
}
if (!defined('HOST_DB')) {
    define("HOST_DB", "localhost");
}
if (!defined('PORT_DB')) {
    define("PORT_DB", "5432");
}
if (!defined('USER_DB')) {
    define("USER_DB", "galette_tests");
}
if (!defined('PWD_DB')) {
    define("PWD_DB", "g@l3tte");
}
if (!defined('NAME_DB')) {
    define("NAME_DB", "galette_fail_tests");
}
if (!defined('PREFIX_DB')) {
    define("PREFIX_DB", "galette_");
}
