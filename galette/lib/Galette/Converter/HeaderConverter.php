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
 * Header converter
 *
 * ATX style only (with #), and does not escape Markdown special characters;
 * see {@link TextConverter}.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class HeaderConverter extends \League\HTMLToMarkdown\Converter\HeaderConverter
{
    /**
     * Converts H1 to H6 elements to markdown.
     *
     * @param ElementInterface $element Element to convert
     */
    public function convert(ElementInterface $element): string
    {
        $value = $element->getValue();
        if ($value === '') {
            return "\n";
        }

        $level = (int)substr($element->getTagName(), 1, 1);
        return str_repeat('#', $level) . ' ' . $value . "\n\n";
    }
}
