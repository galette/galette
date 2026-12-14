<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

/**
 * Required modules checking
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CheckModules
{
    /** @var array<string,string> */
    private array $good = [];
    /** @var array<int,string> */
    private array $should = [];
    /** @var array<int,string> */
    private array $missing = [];

    /** @var array<string,bool> */
    private array $modules = [
        //name      => required
        'SimpleXML' => true,
        'ctype'     => true,
        'dom'       => true,
        'fileinfo'  => true,
        'filter'    => true,
        'gd'        => true,
        'gettext'   => true,
        'iconv'     => true,
        'intl'      => true,
        'mbstring'  => true,
        'pdo'       => true,
        'session'   => true,
        'curl'      => true,
        'openssl'   => false
    ];


    /**
     * Constructor
     *
     * @param bool $do Whether to do checks, defaults to true
     */
    public function __construct(bool $do = true)
    {
        if ($do === true) {
            $this->doCheck();
        }
    }

    /**
     * Check various modules and dispatch them between:
     * - good: module that are present,
     * - may: modules that may be present but are not,
     * - should: modules that should be present but are not,
     * - missing: required modules that are missing
     *
     * @param bool $translated Use translations (default to true)
     */
    public function doCheck(bool $translated = true): void
    {
        $string = ($translated ? _T("'%s' module") : "'%s' module");
        foreach ($this->modules as $name => $required) {
            if ($name == 'pdo') {
                $this->checkPdo($translated);
            } else {
                $this->checkModule($name, $required, $string);
            }
        }
    }

    /**
     * Check one of mysql or pgsql PDO driver is present
     *
     * @param bool $translated Use translations
     */
    private function checkPdo(bool $translated): void
    {
        $mstring = "either 'mysql' or 'pgsql' PDO driver";
        if ($translated) {
            $mstring = _T("either 'mysql' or 'pgsql' PDO driver");
        }
        if (
            !$this->isExtensionLoaded('pdo_mysql')
            && !$this->isExtensionLoaded('pdo_pgsql')
        ) {
            $this->missing[] = $mstring;
        } else {
            $this->good['pdo'] = $mstring;
        }
    }

    /**
     * Check a module is present
     *
     * @param string $name     Module name
     * @param bool   $required Is module required
     * @param string $string   Module label, %s being replaced with its name
     */
    private function checkModule(string $name, bool $required, string $string): void
    {
        $mstring = str_replace('%s', $name, $string);
        if ($this->isExtensionLoaded($name)) {
            $this->good[$name] = $mstring;
        } elseif ($required) {
            $this->missing[] = $mstring;
        } else {
            $this->should[] = $mstring;
        }
    }

    /**
     * HTML formatted results for checks
     *
     * @param bool $translated Use translations (default to true)
     */
    public function toHtml(bool $translated = true): string
    {
        $html = '';

        $html_elt = '<li><span>%1$s</span><span><i class="ui %2$s icon" aria-hidden="true"></i>'
            . '<span class="visually-hidden">%3$s</span></span></li>';
        if (count($this->missing) > 0) {
            $ko = ($translated ? _T('Ko') : 'Ko');
            foreach ($this->missing as $m) {
                $html .= sprintf($html_elt, $m, 'red times', $ko);
            }
        }

        if (count($this->good) > 0) {
            $ok = ($translated ? _T('Ok') : 'Ok');
            foreach ($this->good as $m) {
                $html .= sprintf($html_elt, $m, 'green check', $ok);
            }
        }

        if (count($this->should) > 0) {
            foreach ($this->should as $m) {
                $html .= sprintf(
                    '<li><span>%1$s</span><span><i class="ui %2$s icon" aria-hidden="true"></i></span></li>',
                    $m,
                    'yellow exclamation circle'
                );
            }
        }

        return $html;
    }

    /**
     * Retrieve checked modules, along with their required state
     *
     * @return array<string,bool>
     */
    public function getModules(): array
    {
        return $this->modules;
    }

    /**
     * Check if it is ok to use Galette with current modules
     */
    public function isValid(): bool
    {
        return count($this->missing) === 0;
    }

    /**
     * Check if a specific module is OK for that instance
     *
     * @param string $module Module name to check
     */
    public function isGood(string $module): bool
    {
        return isset($this->good[$module]);
    }

    /**
     * Retrieve good modules
     *
     * @return array<string,string>
     */
    public function getGoods(): array
    {
        return $this->good;
    }

    /**
     * Retrieve modules that should be present
     *
     * @return array<int,string>
     */
    public function getShoulds(): array
    {
        return $this->should;
    }

    /**
     * Retrieve missing modules
     *
     * @return array<int,string>
     */
    public function getMissings(): array
    {
        return $this->missing;
    }

    /**
     * Check if a module is loaded
     *
     * @param string $ext Module name
     */
    protected function isExtensionLoaded(string $ext): bool
    {
        return extension_loaded($ext);
    }
}
