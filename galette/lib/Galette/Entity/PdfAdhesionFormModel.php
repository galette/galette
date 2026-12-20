<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use ArrayObject;
use Slim\Routing\RouteParser;
use Galette\Core\I18n;
use Galette\Core\Login;
use Galette\Core\Db;
use Galette\Core\Preferences;

/**
 * PDF form model
 *
 * @author Guillaume Rousse <guillomovitch@gmail.com>
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class PdfAdhesionFormModel extends PdfModel
{
    /**
     * Main constructor
     *
     * @param Db                                      $zdb         Database instance
     * @param Preferences                             $preferences Galette preferences
     * @param Login                                   $login       Login instance
     * @param I18n                                    $i18n        I18n instance
     * @param RouteParser                             $routeparser Route parser
     * @param ArrayObject<string,int|string>|int|null $args        Arguments
     */
    public function __construct(
        Db $zdb,
        Preferences $preferences,
        Login $login,
        I18n $i18n,
        RouteParser $routeparser,
        ArrayObject|int|null $args = null
    ) {
        parent::__construct(
            zdb: $zdb,
            preferences: $preferences,
            login: $login,
            i18n: $i18n,
            routeparser: $routeparser,
            type: self::ADHESION_FORM_MODEL,
            args: $args
        );
        $this->setLegacy()->setPatterns($this->getMemberPatterns());
    }

    /**
     * Set member related replacements, leaving blank the fields current user cannot see
     *
     * @param Adherent $member Member
     */
    public function setMember(Adherent $member): self
    {
        parent::setMember($member);

        $fields = [
            'titre_adh'      => ['adh_title'],
            'num_adh'        => ['adh_num'],
            'pseudo_adh'     => ['adh_nickname'],
            'sexe_adh'       => ['adh_gender'],
            'ddn_adh'        => ['adh_birth_date'],
            'lieu_naissance' => ['adh_birth_place'],
            'date_crea_adh'  => ['adh_creation_date'],
            'prof_adh'       => ['adh_profession'],
            'societe_adh'    => ['adh_company', '_adh_company'],
            'adresse_adh'    => ['adh_address', 'adh_address_multi'],
            'cp_adh'         => ['adh_zip'],
            'ville_adh'      => ['adh_town'],
            'pays_adh'       => ['adh_country'],
            'tel_adh'        => ['adh_phone'],
            'gsm_adh'        => ['adh_mobile'],
            'email_adh'      => ['adh_email', '_adh_email'],
            'login_adh'      => ['adh_login', '_adh_login']
        ];
        foreach ($fields as $field => $replacements) {
            if (!$member->canShowField($field, $this->login)) {
                $this->setReplacements(array_fill_keys($replacements, ''));
            }
        }

        return $this;
    }
}
