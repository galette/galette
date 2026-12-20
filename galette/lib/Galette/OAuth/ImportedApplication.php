<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use Galette\Entity\OAuthClient;

/**
 * What became of an application of the OAuth2 plugin
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class ImportedApplication
{
    /**
     * Constructor
     *
     * @param string       $identifier Identifier in the configuration file
     * @param ?OAuthClient $client     Application to store, null when it cannot be imported
     * @param bool         $known      Whether it has been imported already
     * @param list<string> $errors     Why it cannot be imported
     * @param list<string> $warnings   What has not been kept as it was
     */
    public function __construct(
        public string $identifier,
        public ?OAuthClient $client = null,
        public bool $known = false,
        public array $errors = [],
        public array $warnings = []
    ) {
    }
}
