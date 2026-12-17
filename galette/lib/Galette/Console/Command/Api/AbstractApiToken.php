<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\Api;

use DI\Attribute\Inject;
use Galette\Console\Command\AbstractCommand;
use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Entity\Adherent;

/**
 * Base API tokens command
 *
 * Running these commands requires access to the server, which stands as the
 * authentication here - just like the installer.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
abstract class AbstractApiToken extends AbstractCommand
{
    #[Inject]
    protected Db $zdb;
    #[Inject]
    protected Preferences $preferences;
    #[Inject]
    protected Login $login;
    #[Inject]
    protected History $history;

    /**
     * Find a member id from its login
     *
     * Login only: Adherent::loadFromLoginOrMail() also matches an email address.
     *
     * @param string $member_login Member login
     */
    protected function findMemberId(string $member_login): ?int
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns([Adherent::PK])->where(['login_adh' => $member_login])->limit(1);
        $row = $this->zdb->execute($select)->current();
        return $row === null ? null : (int)$row->{Adherent::PK};
    }

    /**
     * Record an action in history, on behalf of the super administrator
     *
     * @param string $action   Action
     * @param string $argument Argument
     */
    protected function addHistory(string $action, string $argument): void
    {
        $this->login->logAdmin($this->preferences->pref_admin_login, $this->preferences, challenge: false);
        $this->history->add($action, $argument);
    }
}
