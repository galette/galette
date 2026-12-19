<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Plugins;

/**
 * Mail texts provider interface
 *
 * A plugin implementing it on its main class adds its own emails to the
 * "Emails content" page: they are edited and translated like the core ones,
 * and sent with Entity\Texts. Only customized ones are stored.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
interface TextsProviderInterface
{
    /**
     * Get default texts, translated in the current language
     *
     * References are 20 characters at most, and must not collide with core
     * ones nor with other plugins': prefix them with something of the plugin.
     *
     * @return list<array{tref: string, tsubject: string, tbody: string, tcomment: string}>
     */
    public function getTexts(): array;

    /**
     * Get patterns texts of the plugin may use, besides core ones
     *
     * Keys are replacement keys, to give to Entity\Texts::setReplacements();
     * patterns are regular expressions, as '/{OBJECT_NAME}/'.
     *
     * @return array<string, array{title: string, pattern: string}>
     */
    public function getTextsPatterns(): array;
}
