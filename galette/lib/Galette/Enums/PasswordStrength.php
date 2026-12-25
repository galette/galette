<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Enums;

/**
 * How strong a member password has to be
 *
 * Values are the ones stored in pref_password_strength and are ordered, so
 * they can be compared: the higher, the stricter. They are also the scores
 * passwords get, from 0 (guessed at once) to 4 (out of reach); a password
 * is accepted when its score reaches the required level.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
enum PasswordStrength: int
{
    case None = 0;
    case Weak = 1;
    case Medium = 2;
    case Strong = 3;
    case VeryStrong = 4;

    /**
     * Is that level at least the given one?
     *
     * @param self $level Level to compare to
     */
    public function isAtLeast(self $level): bool
    {
        return $this->value >= $level->value;
    }

    /**
     * Get translated label
     */
    public function getLabel(): string
    {
        return match ($this) {
            self::None => _T('None'),
            self::Weak => _T('Weak'),
            self::Medium => _T('Medium'),
            self::Strong => _T('Strong'),
            self::VeryStrong => _T('Very strong'),
        };
    }

    /**
     * Get translated label of a password score
     *
     * No password scores "None": the lowest score is a very weak one.
     */
    public function getScoreLabel(): string
    {
        return $this === self::None ? _T('Very weak') : $this->getLabel();
    }
}
