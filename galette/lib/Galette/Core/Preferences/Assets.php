<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Preferences;

use Analog\Analog;
use Galette\Core\Logo;
use Galette\Core\PrintLogo;
use Psr\Http\Message\UploadedFileInterface;

/**
 * The files preferences produce
 *
 * Uploading a logo has nothing to do with reading or writing a preference.
 * It only lives next to them because a preference is what triggers it.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class Assets
{
    /**
     * Store an uploaded logo
     *
     * @param Logo|PrintLogo        $logo          Logo instance
     * @param UploadedFileInterface $uploaded_file Uploaded file
     *
     * @return array<string> Errors, empty when the logo was stored
     */
    public function storeLogo(Logo|PrintLogo $logo, UploadedFileInterface $uploaded_file): array
    {
        $errors = [];

        if ($uploaded_file->getError() === UPLOAD_ERR_OK) {
            $res = $logo->storeFile($uploaded_file);
            if ($res !== true) {
                $errors[] = $logo->getErrorMessage($res);
            }
        } elseif ($uploaded_file->getError() !== UPLOAD_ERR_NO_FILE) {
            $errors[] = $logo->getPhpErrorMessage($uploaded_file->getError());
        }

        if ($errors !== []) {
            Analog::log(
                'Some errors were thrown while attempting to edit/store the logo' . "\n"
                . print_r($errors, return: true),
                Analog::WARNING
            );
        }

        return $errors;
    }
}
