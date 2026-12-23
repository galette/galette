<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Schema\TableBuilder;
use Galette\Core\I18n;
use Galette\Entity\Texts;

/**
 * Store customized emails texts only, others follow translations
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231090 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Emails texts');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        //hash of the default text a customized one comes from
        $this->addColumn('texts', static fn(TableBuilder $table) => $table
            ->string('tdefault_sum', 40, nullable: true));
        $this->dropColumn('texts', 'tcomment');
        $this->releaseDefaultTexts(GALETTE_ROOT . 'install/scripts/mail-texts-sums.php');
    }

    /**
     * Remove emails texts that were copied at installation and never customized
     *
     * They follow translations from now on. A text is removed only when both its
     * subject and its body have been released as default ones for its reference, in
     * its language or in English (untranslated ones were copied as is). Any other is kept.
     *
     * @param string $file Hashes of released texts; bin/mail-texts-sums writes it, it is not versioned
     */
    private function releaseDefaultTexts(string $file): void
    {
        $known = file_exists($file);
        $released = $known ? require $file : [];
        $available = array_map(static fn(I18n $lang): string => $lang->getID(), (new I18n(I18n::DEFAULT_LANG))->getList());

        $select = $this->zdb->select(Texts::TABLE);
        $select->columns([Texts::PK, 'tref', 'tsubject', 'tbody', 'tlang']);
        $defaults = [];
        $kept = 0;
        foreach ($this->zdb->execute($select) as $row) {
            $is_default = true;
            foreach (['tsubject', 'tbody'] as $field) {
                $sums = array_merge(
                    $released[$row->tref][$row->tlang][$field] ?? [],
                    $released[$row->tref][I18n::DEFAULT_LANG][$field] ?? []
                );
                $is_default = $is_default && in_array(Texts::sum((string)$row->$field), $sums, strict: true);
            }
            if ($is_default) {
                $defaults[] = (int)$row->{Texts::PK};
            } elseif (in_array($row->tlang, $available, strict: true)) {
                //former languages codes are kept as well, but are not used: do not count them
                $kept++;
            }
        }

        if ($defaults !== []) {
            $delete = $this->zdb->delete(Texts::TABLE);
            $delete->where([Texts::PK => $defaults]);
            $this->zdb->execute($delete);
            $this->report->success(
                sprintf(
                    //TRANS: %1$s is a number of texts, all languages included
                    _T('Emails texts that were not customized now follow translations updates: %1$s.'),
                    (string)count($defaults)
                )
            );
        }
        if ($kept > 0 && !$known) {
            $this->report->warning(
                sprintf(
                    //TRANS: %1$s is a file path
                    _T('Emails texts are all kept as customized ones: default ones of former versions are unknown, %1$s is missing.'),
                    $file
                )
            );
        }
        if ($kept > 0) {
            $this->report->success(
                sprintf(
                    //TRANS: %1$s is a number of texts, all languages included
                    _T('Customized emails texts, kept as they are: %1$s.'),
                    (string)$kept
                )
            );
        }
    }
}
