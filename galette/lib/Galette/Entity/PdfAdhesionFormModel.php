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
}
