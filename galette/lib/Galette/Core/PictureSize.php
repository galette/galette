<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

/**
 * Sizes a picture can be asked at
 *
 * Only the biggest one is stored when a picture is sent; the others are made
 * from it when they are asked for, and can be made again at any time.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
enum PictureSize: string
{
    /** As it is displayed in pages */
    case Thumb = 'thumb';
    /** Twice the displayed size, for high density screens and for printing */
    case Thumb2x = 'thumb2x';
    /** As it is stored */
    case Full = 'full';

    /**
     * Largest side of a picture at that size, in pixels
     *
     * @param int $thumb_size Largest side of the picture as it is displayed
     *
     * @return ?int null for the stored picture, its size is its own
     */
    public function box(int $thumb_size): ?int
    {
        return match ($this) {
            self::Thumb => $thumb_size,
            self::Thumb2x => $thumb_size * 2,
            self::Full => null,
        };
    }
}
