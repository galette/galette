<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use Galette\Core\ObjectFactory;
use Galette\Core\Logo;
use Galette\Core\I18n;
use Galette\Core\Preferences;
use Galette\Entity\Contribution;
use Galette\Entity\Adherent;
use Galette\Entity\PdfModel;
use Analog\Analog;

use function Safe\realpath;

/**
 * Contribution PDF: invoices and receipts
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class PdfContribution extends Pdf
{
    private readonly PdfModel $model;
    private string $path;

    /**
     * Main constructor
     *
     * @param Contribution  $contrib Contribution
     * @param Preferences   $prefs   Preferences instance
     * @param I18n          $i18n    I18n instance
     * @param Logo          $logo    Logo
     * @param ObjectFactory $factory Objects factory
     */
    public function __construct(
        private readonly Contribution $contrib,
        Preferences $prefs,
        I18n $i18n,
        Logo $logo,
        ObjectFactory $factory
    ) {
        $this->model = $factory->make(PdfModel::getTypeClass(
            $this->contrib->model ?? throw new \LogicException('Contribution type is required to print it.')
        ));

        $member = $factory->make(
            Adherent::class,
            [
                'args' => $this->contrib->member,
                'deps' => ['dynamics' => true]
            ]
        );

        $this->model->setMember($member);
        $this->model->setContribution($this->contrib);

        $this->filename = __("contribution");
        $this->filename .= '_' . $this->contrib->id . '_';

        if ($this->model->type === PdfModel::RECEIPT_MODEL) {
            $this->filename .= __("receipt");
        } else {
            $this->filename .= __("invoice");
        }
        $this->filename .= '.pdf';

        parent::__construct(preferences: $prefs, i18n: $i18n, logo: $logo, model: $this->model);

        $this->PageHeader();
        $this->PageBody();
    }

    /**
     * Store PDF
     *
     * @param string $path Path
     */
    public function store(string $path): bool
    {
        if (file_exists($path) && is_dir($path) && is_writable($path)) {
            $this->path = $path . '/' . $this->filename;
            $this->storeAs($this->path);
            return true;
        } else {
            Analog::log(
                __METHOD__ . ' ' . $path
                . ' does not exists or is not a directory or is not writeable.',
                Analog::ERROR
            );
        }
        return false;
    }

    /**
     * Get store path
     */
    public function getPath(): string
    {
        return realpath($this->path);
    }

    /**
     * Get filename
     */
    public function getFilename(): string
    {
        return $this->filename;
    }
}
