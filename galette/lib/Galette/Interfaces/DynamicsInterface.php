<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Interfaces;

use Galette\DynamicFields\DynamicField;
use Galette\Entity\DynamicFieldsHandle;

/**
 * Objects holding dynamic fields values, usually with the Dynamics trait
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
interface DynamicsInterface
{
    /**
     * Get dynamic fields form name
     */
    public function getFormName(): string;

    /**
     * Get ID, null when not stored yet
     */
    public function getID(): ?int;

    /**
     * Get dynamic fields, with the object values
     */
    public function getDynamicFields(): DynamicFieldsHandle;

    /**
     * Is a dynamic field hidden for this object?
     *
     * @param DynamicField $field Dynamic field
     */
    public function isDynamicFieldHidden(DynamicField $field): bool;

    /**
     * Is a dynamic field required for this object?
     *
     * @param DynamicField $field Dynamic field
     */
    public function isDynamicFieldRequired(DynamicField $field): bool;
}
