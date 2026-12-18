<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions\OAuth;

use Galette\Api\Actions\AbstractAction;
use Galette\Core\Db;
use Galette\OAuth\ServerFactory;

/**
 * Base action of the OAuth 2 endpoints applications call
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
abstract class AbstractOAuthAction extends AbstractAction
{
    /**
     * Constructor
     *
     * @param Db            $zdb     Database
     * @param ServerFactory $factory Authorization server factory
     */
    public function __construct(
        protected readonly Db $zdb,
        protected readonly ServerFactory $factory
    ) {
    }
}
