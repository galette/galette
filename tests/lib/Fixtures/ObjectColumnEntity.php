<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Fixtures;

use Galette\Entity\AbstractEntity;
use Galette\Entity\Attributes\Column;

/**
 * Entity with a column typed with a class, which no column type matches
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ObjectColumnEntity extends AbstractEntity
{
    public const string TABLE = 'object_column';
    public const string PK = 'id_object_column';

    #[Column(self::PK)]
    protected int $id;
    #[Column('created')]
    public ?\DateTimeImmutable $created = null;
}
