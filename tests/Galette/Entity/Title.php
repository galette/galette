<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Entity;

use Galette\Tests\GaletteTestCase;

/**
 * Status tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Title extends GaletteTestCase
{
    /**
     * Test title
     */
    public function testTitle(): void
    {
        global $zdb;
        $zdb = $this->zdb;

        $title = $this->container->make(\Galette\Entity\Title::class);

        $title->short = 'Te.';
        $title->long = 'Test';
        $this->assertTrue($title->store($this->zdb));

        $id = $title->id;
        $title = $this->container->make(\Galette\Entity\Title::class, ['args' => $id]); //reload

        //$title->long = 'Test title 🤘'; //FIXME: works locally, fails on gh actions...
        $title->long = 'Test title';
        $this->assertTrue($title->store($this->zdb));
        $title = $this->container->make(\Galette\Entity\Title::class, ['args' => $id]); //reload

        //$this->assertSame('Test title 🤘', $title->long); //FIXME: works locally, fails on gh actions...
        $this->assertSame('Test title', $title->long);

        $title = $this->container->make(\Galette\Entity\Title::class, ['args' => $id]); //reload
        $this->assertTrue($title->remove($this->zdb));

        $title = $this->container->make(\Galette\Entity\Title::class, ['args' => \Galette\Entity\Title::MR]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('You cannot delete Mr. or Mrs. titles!');
        $title->remove($this->zdb);
    }

    /**
     * Test values changed in preInsert() are the ones stored
     */
    public function testPreInsertChangesAreStored(): void
    {
        global $zdb;
        $zdb = $this->zdb;

        $title = $this->container->make(\Galette\Entity\Title::class);
        $title->short = '<b>Te.</b>';
        $title->long = '<i>Test</i>';
        $this->assertTrue($title->save());

        $title = $this->container->make(\Galette\Entity\Title::class, ['args' => $title->id]); //reload
        $this->assertSame('Te.', $title->short);
        $this->assertSame('Test', $title->long);
    }
}
