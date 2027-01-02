<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

/**
 * Display settings of the visitor
 *
 * Text size, animations and links, chosen from the display menu of the pages.
 * They belong to the device, not to the account: a single cookie, written by the
 * browser, holds the ones that differ from the default. Stylesheets read them
 * from the attributes of the html element.
 *
 * The color scheme has its own cookie, see Authentication::getColorScheme().
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class DisplaySettings
{
    /** Cookie holding the settings, as a query string; ui/js/common.js writes it */
    public const string COOKIE = 'galette_display';

    /** Settings, and the values they accept besides the default one */
    private const array VALUES = [
        'text-size' => ['115', '130'],
        'motion' => ['reduce'],
        'links' => ['underline'],
    ];

    /** @var array<string, string> Settings that differ from the default */
    private array $settings;

    /**
     * Main constructor
     *
     * @param ?string $cookie Value of the cookie; anything unknown in it is ignored
     */
    public function __construct(?string $cookie = null)
    {
        parse_str($cookie ?? '', $values);
        $settings = [];
        foreach (self::VALUES as $name => $accepted) {
            $value = $values[$name] ?? null;
            if (is_string($value) && in_array($value, $accepted, strict: true)) {
                $settings[$name] = $value;
            }
        }
        $this->settings = $settings;
    }

    /**
     * Get the settings of current request
     */
    public static function fromCookies(): self
    {
        $cookie = $_COOKIE[self::COOKIE] ?? null;
        //an array if the cookie is named "galette_display[]"
        return new self(is_string($cookie) ? $cookie : null);
    }

    /**
     * Get the value of a setting
     *
     * @return ?string null for the default one
     */
    public function get(string $name): ?string
    {
        return $this->settings[$name] ?? null;
    }

    /**
     * Get attributes of the html element; none for default settings
     *
     * @return array<string, string>
     */
    public function getAttributes(): array
    {
        $attributes = [];
        foreach ($this->settings as $name => $value) {
            $attributes['data-' . $name] = $value;
        }
        return $attributes;
    }
}
