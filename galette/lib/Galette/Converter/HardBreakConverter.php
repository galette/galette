<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Converter;

use League\HTMLToMarkdown\ElementInterface;

/**
 * Line break converter
 *
 * Always a line break: parent keeps some of them as HTML in emphasized text,
 * which would show up in plain text; see {@link TextConverter}.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class HardBreakConverter extends \League\HTMLToMarkdown\Converter\HardBreakConverter
{
    /**
     * Converts BR element to a line break.
     *
     * @param ElementInterface $element Element to convert
     */
    public function convert(ElementInterface $element): string
    {
        return "\n";
    }
}
