<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\DynamicFields;

use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Dynamic fields test
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class DynamicField extends GaletteTestCase
{
    /**
     * Test loadFieldType
     */
    public function testLoadFieldType(): void
    {
        $this->assertFalse(\Galette\DynamicFields\DynamicField::loadFieldType($this->zdb, 10));

        $field_data = [
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic text field',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::TEXT,
            'field_required'    => true,
            'field_repeat'      => 1
        ];

        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $field_data['field_type']);
        $stored = $df->store($field_data);
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $df->getErrors() + $df->getWarnings()
            )
        );
        $this->assertEquals(
            $df,
            \Galette\DynamicFields\DynamicField::loadFieldType($this->zdb, self::notNull($df->getId()))
        );
        $this->assertSame('adh', $df->getForm());
        $this->assertSame(1, $df->getIndex());

        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $field_data['field_type']);
        $field_data['field_name'] = 'Another one';
        $stored = $df->store($field_data);
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $df->getErrors() + $df->getWarnings()
            )
        );
        $this->assertEquals(
            $df,
            \Galette\DynamicFields\DynamicField::loadFieldType($this->zdb, self::notNull($df->getId()))
        );
        $this->assertSame(2, $df->getIndex());

        $field_data['field_name'] = 'Another one - modified';
        $stored = $df->store($field_data);
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $df->getErrors() + $df->getWarnings()
            )
        );
        $this->assertSame($field_data['field_name'], $df->getName());
    }

    /**
     * Permissions names provider
     *
     * @return array<array{perm: int, name: string}>
     */
    public static function permsProvider(): array
    {
        $list = \Galette\DynamicFields\DynamicField::getPermissionsList();
        $perms = [];
        foreach ($list as $perm => $name) {
            $perms[] = [
                'perm' => $perm,
                'name' => $name
            ];
        }
        return $perms;
    }

    /**
     * Test getPermissionsList
     */
    public function testGetPermissionsList(): void
    {
        $expected = [];
        foreach (self::permsProvider() as $perm) {
            $expected[$perm['perm']] = $perm['name'];
        }

        $this->assertArrayNotHasKey(
            \Galette\Entity\FieldsConfig::ALL,
            \Galette\DynamicFields\DynamicField::getPermissionsList()
        );

        $this->assertSame($expected, \Galette\DynamicFields\DynamicField::getPermissionsList());
    }

    /**
     * Test getPermissionName
     *
     * @param int    $perm Permission
     * @param string $name Name
     */
    #[DataProvider('permsProvider')]
    public function testGetPermissionName(int $perm, string $name): void
    {
        $field_data = [
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic separator ' . $name,
            'field_perm'        => $perm,
            'field_type'        => \Galette\DynamicFields\DynamicField::SEPARATOR,
            'field_required'    => false,
            'field_repeat'      => null
        ];

        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $field_data['field_type']);
        $stored = $df->store($field_data);
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $df->getErrors() + $df->getWarnings()
            )
        );
        $this->assertSame($name, $df->getPermissionName());
    }

    /**
     * Test getFormsNames
     */
    public function testGetFormsNames(): void
    {
        //core forms only: the test plugin declares one, which is checked with plugins
        \Galette\Repository\DynamicFieldsSet::resetForms();
        $expected = [];
        foreach ($this->formNamesProvider() as $form) {
            $expected[$form['form']] = $form['expected'];
        }
        $this->assertSame($expected, \Galette\DynamicFields\DynamicField::getFormsNames());
    }

    /**
     * Form names provider
     *
     * @return array<array{form: string, expected: string}>
     */
    public static function formNamesProvider(): array
    {
        return [
            [
                'form' => 'adh',
                'expected' => "Members"
            ],
            [
                'form' => 'contrib',
                'expected' => "Contributions"
            ],
            [
                'form' => 'trans',
                'expected' => "Transactions"
            ],
            [
                'form' => 'prefs',
                'expected' => "Settings"
            ]
        ];
    }

    /**
     * Test getFormTitle
     *
     * @param string $form     Form name
     * @param string $expected Expected name
     */
    #[DataProvider('formNamesProvider')]
    public function testGetFormTitle(string $form, string $expected): void
    {
        $this->assertSame($expected, \Galette\DynamicFields\DynamicField::getFormTitle($form));
    }

    /**
     * Test getValues
     */
    public function testGetValues(): void
    {
        $field_data = [
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic choice',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::CHOICE,
            'field_required'    => false,
            'field_repeat'      => null,
            'fixed_values'      => implode("\n", [
                'One',
                'Two',
                'Three'
            ])
        ];

        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $field_data['field_type']);
        $stored = $df->store($field_data);
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $df->getErrors() + $df->getWarnings()
            )
        );

        $df->load(self::notNull($df->getId()));
        $this->assertSame(['One', 'Two', 'Three'], $df->getValues());
        $this->assertSame("One\nTwo\nThree", $df->getValues(imploded: true));
        $this->assertSame(1, $df->getIndex());
    }

    /**
     * Test check
     */
    public function testCheck(): void
    {
        $values = [
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic choice',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::CHOICE,
            'field_required'    => false,
            'field_repeat'      => null,
            'fixed_values'      => implode("\n", [
                'One',
                'Two',
                'Three'
            ])
        ];
        $orig_values = $values;
        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $values['field_type']);

        $this->assertTrue($df->check($values));
        $this->assertSame([], $df->getErrors());

        $values['form_name'] = 'unk';
        $this->assertFalse($df->check($values));
        $this->assertSame(['Unknown form!'], $df->getErrors());

        $values['field_perm'] = 42;
        $this->assertFalse($df->check($values));
        $this->assertSame(['Unknown permission!', 'Unknown form!'], $df->getErrors());

        $values = $orig_values;
        $values['field_perm'] = '';
        $this->assertFalse($df->check($values));
        $this->assertSame(['Missing required field permissions!'], $df->getErrors());

        unset($values['field_perm']);
        $this->assertFalse($df->check($values));
        $this->assertSame(['Missing required field permissions!'], $df->getErrors());

        $values = $orig_values;
        $values['form_name'] = '';
        $this->assertFalse($df->check($values));
        $this->assertSame(['Missing required form!'], $df->getErrors());
        $values = $orig_values;
        unset($values['form_name']);
        $this->assertFalse($df->check($values));
        $this->assertSame(['Missing required form!'], $df->getErrors());

        $values = $orig_values;
        $values['field_name'] = '';
        $this->assertFalse($df->check($values));
        $this->assertSame(['Missing required field name!'], $df->getErrors());
        $values = $orig_values;
        unset($values['field_name']);
        $this->assertFalse($df->check($values));
        $this->assertSame(['Missing required field name!'], $df->getErrors());
        $this->assertFalse($df->store($values));

        $values = $orig_values;
        $values['field_name'] = '   ';
        $this->assertFalse($df->check($values));
        $this->assertSame(['Missing required field name!'], $df->getErrors());

        //separators require a name as well
        $separator = \Galette\DynamicFields\DynamicField::getFieldType(
            $this->zdb,
            \Galette\DynamicFields\DynamicField::SEPARATOR
        );
        $values = $orig_values;
        $values['field_type'] = \Galette\DynamicFields\DynamicField::SEPARATOR;
        $values['field_name'] = '';
        $this->assertFalse($separator->check($values));
        $this->assertSame(['Missing required field name!'], $separator->getErrors());
        $values['field_name'] = 'A separator';
        $this->assertTrue($separator->check($values));
        $this->assertSame([], $separator->getErrors());

        //no error since field type does not have width
        $this->assertFalse($df->hasWidth());
        $values = $orig_values;
        $values['field_width'] = 'ten pixels';
        $this->assertTrue($df->check($values));
        $this->assertSame([], $df->getErrors());

        $values = [
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic choice',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::TEXT,
            'field_required'    => false,
            'field_repeat'      => null
        ];
        $orig_values = $values;
        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $values['field_type']);
        $this->assertTrue($df->hasWidth());
        $this->assertTrue($df->hasHeight());

        $values['field_width'] = '100%';
        $this->assertFalse($df->check($values));
        $this->assertSame(['- Width must be a positive integer!'], $df->getErrors());
        $this->assertFalse($df->store($values));

        $values['field_width'] = 0;
        $this->assertFalse($df->check($values));
        $this->assertSame(['- Width must be a positive integer!'], $df->getErrors());
        $this->assertFalse($df->store($values));

        $values = $orig_values;
        $values['field_height'] = '100%';
        $this->assertFalse($df->check($values));
        $this->assertSame(['- Height must be a positive integer!'], $df->getErrors());
        $this->assertFalse($df->store($values));

        $values['field_height'] = 0;
        $this->assertFalse($df->check($values));
        $this->assertSame(['- Height must be a positive integer!'], $df->getErrors());
        $this->assertFalse($df->store($values));

        $values = [
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic choice',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::LINE,
            'field_required'    => false,
            'field_repeat'      => null
        ];
        $orig_values = $values;
        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $values['field_type']);
        $this->assertTrue($df->hasSize());

        $values['field_size'] = '100%';
        $this->assertFalse($df->check($values));
        $this->assertSame(['- Size must be a positive integer!'], $df->getErrors());
        $this->assertFalse($df->store($values));

        $values['field_size'] = 0;
        $this->assertFalse($df->check($values));
        $this->assertSame(['- Size must be a positive integer!'], $df->getErrors());
        $this->assertFalse($df->store($values));

        $values = $orig_values;
        $values['field_min_size'] = '100%';
        $this->assertFalse($df->check($values));
        $this->assertSame(['- Min size must be a positive integer!'], $df->getErrors());
        $this->assertFalse($df->store($values));

        $values['field_min_size'] = 0;
        $this->assertFalse($df->check($values));
        $this->assertSame(['- Min size must be a positive integer!'], $df->getErrors());
        $this->assertFalse($df->store($values));

        $values = $orig_values;
        $values['field_min_size'] = 10;
        $values['field_size'] = 5;
        $this->assertFalse($df->check($values));
        $this->assertSame(['- Min size must be lower than size!'], $df->getErrors());
        $this->assertFalse($df->store($values));

        $values['field_size'] = 10;
        $this->assertTrue($df->check($values));

        $values['field_size'] = 15;
        $this->assertTrue($df->check($values));

        $values = $orig_values;
        $values['field_repeat'] = 'yes';
        $this->assertFalse($df->check($values));
        $this->assertSame(['- Repeat must be an integer!'], $df->getErrors());
        $this->assertFalse($df->store($values));

        $values['field_repeat'] = 2;
        $this->assertTrue($df->check($values));
        $this->assertSame([], $df->getErrors());
        $this->assertTrue($df->store($values));
        $this->assertTrue($df->isRepeatable());

        //a single occurrence is not a repetition, no occurrence at all neither
        $values['field_repeat'] = 1;
        $this->assertTrue($df->check($values));
        $this->assertFalse($df->isRepeatable());

        //zero means as many occurrences as wanted
        $values['field_repeat'] = 0;
        $this->assertTrue($df->check($values));
        $this->assertTrue($df->isRepeatable());

        unset($values['field_repeat']);
        $this->assertTrue($df->check($values));
        $this->assertNull($df->getRepeat());
        $this->assertFalse($df->isRepeatable());

        //a field that is not multi valued never takes a repeat
        $values = [
            'form_name'         => 'adh',
            'field_name'        => 'A text field that cannot repeat',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::TEXT,
            'field_required'    => false,
            'field_repeat'      => 3
        ];
        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $values['field_type']);
        $this->assertFalse($df->isMultiValued());
        $this->assertTrue($df->check($values));
        $this->assertSame([], $df->getErrors());
        $this->assertNull($df->getRepeat());
        $this->assertFalse($df->isRepeatable());
    }

    /**
     * Test move
     */
    public function testMove(): void
    {
        $field_data = [
            'form_name'         => 'adh',
            'field_name'        => 'A first text field',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::TEXT,
            'field_required'    => true,
            'field_repeat'      => 1
        ];

        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $field_data['field_type']);
        $stored = $df->store($field_data);
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $df->getErrors() + $df->getWarnings()
            )
        );
        $this->assertEquals(
            $df,
            \Galette\DynamicFields\DynamicField::loadFieldType($this->zdb, self::notNull($df->getId()))
        );
        $this->assertSame(1, $df->getIndex());
        $df_id_1 = self::notNull($df->getId());

        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $field_data['field_type']);
        $field_data['field_name'] = 'A second text field';
        $stored = $df->store($field_data);
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $df->getErrors() + $df->getWarnings()
            )
        );
        $this->assertEquals(
            $df,
            \Galette\DynamicFields\DynamicField::loadFieldType($this->zdb, self::notNull($df->getId()))
        );
        $this->assertSame(2, $df->getIndex());
        $df_id_2 = self::notNull($df->getId());

        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $field_data['field_type']);
        $field_data['field_name'] = 'A third text field';
        $stored = $df->store($field_data);
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $df->getErrors() + $df->getWarnings()
            )
        );
        $this->assertEquals(
            $df,
            \Galette\DynamicFields\DynamicField::loadFieldType($this->zdb, self::notNull($df->getId()))
        );
        $this->assertSame(3, $df->getIndex());
        $df_id_3 = self::notNull($df->getId());

        $this->assertTrue($df->move(\Galette\DynamicFields\DynamicField::MOVE_UP));
        $df->load($df_id_1);
        $this->assertSame(1, $df->getIndex());

        $df->load($df_id_2);
        $this->assertSame(3, $df->getIndex());

        $df->load($df_id_3);
        $this->assertSame(2, $df->getIndex());

        $df->load($df_id_1);
        $this->assertTrue($df->move(\Galette\DynamicFields\DynamicField::MOVE_DOWN));
        $df->load($df_id_1);
        $this->assertSame(2, $df->getIndex());

        $df->load($df_id_2);
        $this->assertSame(3, $df->getIndex());

        $df->load($df_id_3);
        $this->assertSame(1, $df->getIndex());
    }

    /**
     * Test remove
     */
    public function testRemove(): void
    {
        $field_data = [
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic choice',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::CHOICE,
            'field_required'    => false,
            'field_repeat'      => null,
            'fixed_values'      => implode("\n", [
                'One',
                'Two',
                'Three'
            ])
        ];
        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $field_data['field_type']);
        $stored = $df->store($field_data);
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $df->getErrors() + $df->getWarnings()
            )
        );
        $df_id = self::notNull($df->getId());


        $this->assertTrue($df->remove());

        $this->assertFalse(\Galette\DynamicFields\DynamicField::loadFieldType($this->zdb, $df_id));
    }

    /**
     * Test information
     */
    public function testInformation(): void
    {
        $field_data = [
            'form_name'         => 'adh',
            'field_name'        => 'A first text field',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::TEXT,
            'field_information' => '<p>This is an important information.</p><p>And here an xss...  <img src=img.png onerror=alert(1) /></p>'
        ];

        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $field_data['field_type']);
        $stored = $df->store($field_data);
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $df->getErrors() + $df->getWarnings()
            )
        );
        $this->assertEquals(
            $df,
            \Galette\DynamicFields\DynamicField::loadFieldType($this->zdb, self::notNull($df->getId()))
        );

        $this->assertSame('<p>This is an important information.</p><p>And here an xss...  <img src="img.png" alt="img.png" /></p>', $df->getInformation());
    }
}
