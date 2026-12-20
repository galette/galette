<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

/**
 * What the repositories and the answer of one token request share
 *
 * The library only hands identifiers over from one to the other.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class GrantContext
{
    /** Value the application binds its request to the identity token with */
    public ?string $nonce = null;
    /** When the member signed in, as a timestamp */
    public ?int $auth_time = null;
    /** Is an authorization code being exchanged, rather than a refresh token? */
    public bool $from_code = false;
    /** Family of the code or refresh token being used: the tokens that replaced each other since the member agreed */
    public ?string $family = null;
    /** Family of a code or refresh token presented once more, long enough after it has been used */
    public ?string $replayed_family = null;
    /** Was it a code? */
    public bool $replayed_code = false;
}
