<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Updates;

use Galette\Entity\Adherent;
use Galette\Updater\AbstractUpdater;

/**
 * Galette 0.70 upgrade script
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UpgradeTo070 extends AbstractUpdater
{
    protected ?string $db_version = '0.700';

    /**
     * Main constructor
     */
    public function __construct()
    {
        parent::__construct();
        $this->setSqlScripts('0.70');
    }

    /**
     * Pre stuff, if any.
     * Will be executed first.
     */
    protected function preUpdate(): bool
    {
        if (!$this->zdb->isPostgres()) {
            $this->hashPlainPasswords();
        }
        return true;
    }

    /**
     * Hash passwords stored as plain text before 0.63
     *
     * Done from PHP since MySQL 9.6 removed the MD5() function.
     */
    private function hashPlainPasswords(): void
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns([Adherent::PK, 'mdp_adh']);
        $select->where->isNotNull('mdp_adh');
        $members = $this->zdb->execute($select)->toArray();

        foreach ($members as $member) {
            if (strlen((string)$member['mdp_adh']) === 32) {
                continue;
            }
            $update = $this->zdb->update(Adherent::TABLE);
            $update
                ->set(['mdp_adh' => md5((string)$member['mdp_adh'])])
                ->where([Adherent::PK => $member[Adherent::PK]]);
            $this->zdb->execute($update);
        }
    }

    /**
     * Update instructions
     */
    protected function update(): bool
    {
        $this->zdb->convertToUTF($this->installer->getTablesPrefix());
        return true;
    }
}
