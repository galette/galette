<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\Api;

use Galette\Api\Middleware\FeatureEnabled;
use Galette\Console\Command\AbstractServiceSwitch;
use Galette\Core\FeatureFlagManager;

/**
 * Turn the REST API on or off from the command line
 *
 * The same as the setting, for when the interface is out of reach.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
abstract class AbstractApiSwitch extends AbstractServiceSwitch
{
    /**
     * Is the feature flag of the API on?
     */
    protected function isFlagOn(): bool
    {
        return (new FeatureFlagManager($this->preferences))->isEnabled(FeatureEnabled::FLAG);
    }

    /**
     * Tell the API does not answer without its feature flag
     */
    protected function warnFlagOff(): void
    {
        $this->io->warning(sprintf(
            'The API does not answer yet: it is experimental, turn it on with galette:feature:enable %s.',
            FeatureEnabled::FLAG
        ));
    }
}
