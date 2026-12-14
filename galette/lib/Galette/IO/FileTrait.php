<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use Analog\Analog;
use Galette\Core\Logs;
use Galette\Util\Filesize;
use Psr\Http\Message\UploadedFileInterface;
use Safe\Exceptions\FilesystemException;

use function Safe\copy;
use function Safe\finfo_open;
use function Safe\preg_match;

/**
 * Files
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

trait FileTrait
{
    public const int INVALID_FILENAME = -1;
    public const int INVALID_EXTENSION = -2;
    public const int FILE_TOO_BIG = -3;
    public const int IMAGE_TOO_SMALL = -4;
    public const int MIME_NOT_ALLOWED = -5;
    public const int NEW_FILE_EXISTS = -6;
    public const int INVALID_FILE = -7;
    public const int CANT_WRITE = -8;
    public const int MAX_FILE_SIZE = 2048;
    public const int MIN_CROP_SIZE = 267;

    //array keys contain literal value of each forbidden character
    //(to be used when showing an error).
    //Maybe is there a better way to handle this...
    /** @var array<string,string> */
    protected array $bad_chars = [
        '.'    =>    '\.',
        '\\'    =>    '\\\\',
        "'"    =>    "'",
        ' '    =>    ' ',
        '/'    =>    '\/',
        ':'    =>    ':',
        '*'    =>    '\*',
        '?'    =>    '\?',
        '"'    =>    '"',
        '<'    =>    '<',
        '>'    =>    '>',
        '|'    =>    '|'
    ];

    protected ?string $name;
    protected ?string $name_wo_ext;
    protected ?string $extension;
    protected ?string $dest_dir;
    /** @var array<string> */
    protected array $allowed_extensions = [];
    /** @var array<string,string> */
    protected array $allowed_mimes = [];
    protected int $maxlength;
    protected int $mincropsize;

    /** @var string[] */
    protected array $upload_errors = [];

    /**
     * Initialization
     *
     * @param ?string               $dest        File destination directory
     * @param ?array<int,string>    $extensions  Array of permitted extensions
     * @param ?array<string,string> $mimes       Array of permitted mime types
     * @param ?int                  $maxlength   Maximum length for each file
     * @param ?int                  $mincropsize Minimum image side size required for cropping
     */
    protected function init(
        ?string $dest = null,
        ?array $extensions = null,
        ?array $mimes = null,
        ?int $maxlength = null,
        ?int $mincropsize = null
    ): void {
        if ($dest !== null && !str_ends_with($dest, '/')) {
            //normalize path
            $dest .= '/';
        }
        $this->dest_dir = $dest;
        if ($extensions !== null) {
            $this->allowed_extensions = $extensions;
        }
        if ($mimes !== null) {
            $this->allowed_mimes = $mimes;
        }
        $this->maxlength = $maxlength ?? self::MAX_FILE_SIZE;
        $this->mincropsize = $mincropsize ?? self::MIN_CROP_SIZE;
    }

    /**
     * Copy existing file to new Location
     *
     * @param string $dest Destination directory
     */
    public function copyTo(string $dest): bool
    {
        try {
            copy(
                $this->dest_dir . $this->name,
                $dest . $this->name
            );
            $this->dest_dir = $dest;
            return true;
        } catch (FilesystemException $e) {
            Logs::exception(
                $e,
                'Unable to copy ' . $this->dest_dir . $this->name . ' to ' . $dest,
                Analog::WARNING
            );
            return false;
        }
    }

    /**
     * Do a file upload
     *
     * @param UploadedFileInterface[]|array<string, UploadedFileInterface []> $request_files Array of uploaded files (typically from PSR7 request)
     * @param string                                                          $key           Key to look for in uploaded files
     * @param callable|null                                                   $callback      Callback to use for storing the file. If null, will use $this->storeFile()
     */
    public function upload(array $request_files, string $key, ?callable $callback = null): bool
    {
        $this->upload_errors = []; //Reset errors

        $callback ??= [$this, 'storeFile'];

        if (!isset($request_files[$key]) || count($request_files) === 0) { // @phpstan-ignore identical.alwaysFalse
            return true;
        }

        foreach ($request_files as $upload_key => $uploaded_files) {
            if ($upload_key !== $key) {
                continue;
            }

            if (!is_array($uploaded_files)) {
                $uploaded_files = [$uploaded_files];
            }

            $this->handleUpload($uploaded_files, $callback);
        }

        return count($this->upload_errors) === 0;
    }

    /**
     * Handle the upload of files
     *
     * @param UploadedFileInterface[] $uploaded_files Array of uploaded files
     * @param callable                $callback       Callback to use for storing the file
     */
    private function handleUpload(array $uploaded_files, callable $callback): void
    {
        foreach ($uploaded_files as $uploaded_file) {
            if ($uploaded_file->getError() === UPLOAD_ERR_OK) {
                $res = $callback($uploaded_file);
                if ($res < 0) {
                    //what to do if one of attachments fail? should other be removed?
                    $this->upload_errors[] = $this->getErrorMessageFromCode($res);
                }
            } elseif ($uploaded_file->getError() !== UPLOAD_ERR_NO_FILE) {
                Analog::log(
                    $this->getPhpErrorMessage($uploaded_file->getError()),
                    Analog::WARNING
                );
                $this->upload_errors[] = $this->getPhpErrorMessage(
                    $uploaded_file->getError()
                );
            }
        }
    }

    /**
     * Get upload errors
     *
     * @return string[]
     */
    public function uploadErrors(): array
    {
        return $this->upload_errors;
    }

    /**
     * Stores a file on the disk
     *
     * @param UploadedFileInterface $file Uploaded file
     *
     * @return true|int result of the storage process
     */
    public function storeFile(UploadedFileInterface $file): bool|int
    {
        $class = static::class;

        $this->name = $file->getClientFilename();

        //First, does the file have a valid name?
        $reg = "/^([^" . implode('', $this->bad_chars) . "]+)\.";
        if (count($this->allowed_extensions) > 0) {
            $reg .= "(" . implode('|', $this->allowed_extensions) . ")";
        } else {
            $reg .= "(.*)";
        }
        $reg .= "$/i";
        if (!preg_match($reg, (string)$this->name, $matches)) {
            return $this->rejectFileName();
        }

        Analog::log(
            '[' . $class . '] Filename and extension are OK, proceed.',
            Analog::DEBUG
        );
        $this->name_wo_ext = $matches[1];
        $this->extension = strtolower($matches[2]);
        if ($this->extension == 'jpeg') {
            //jpeg is an allowed extension,
            //but we change it to jpg to reduce further tests :)
            $this->extension = 'jpg';
        }

        if (UnsafeFiles::hasUnsafeExtension((string)$this->name)) {
            Analog::log(
                '[' . $class . '] Refused file ' . $this->name . ', a web server could run it.',
                Analog::ERROR
            );
            return self::INVALID_FILE;
        }

        //Second, let's check file size
        if ($file->getSize() > ($this->maxlength * 1024)) {
            Analog::log(
                '[' . $class . '] File is too big (' . Filesize::fromBytes($file->getSize())
                . ' for maximum authorized ' . Filesize::fromKilobytes($this->maxlength) . ')',
                Analog::ERROR
            );
            return self::FILE_TOO_BIG;
        } else {
            Analog::log('[' . $class . '] Filesize is OK, proceed', Analog::DEBUG);
        }

        $mime = $this->getMimeType($file->getStream()->getMetadata('uri'));

        if (
            UnsafeFiles::isUnsafeMimeType($mime)
            || (count($this->allowed_mimes) > 0 && !in_array($mime, $this->allowed_mimes))
        ) {
            Analog::log(
                '[' . $class . '] Mimetype `' . $mime . '` not allowed',
                Analog::ERROR
            );
            return self::MIME_NOT_ALLOWED;
        } else {
            Analog::log(
                '[' . $class . '] Mimetype is allowed, proceed',
                Analog::DEBUG
            );
        }

        return $this->writeOnDisk($file);
    }

    /**
     * Log why the uploaded file name is invalid
     *
     * @return int error code
     */
    private function rejectFileName(): int
    {
        $class = static::class;

        $erreg = "/^([^" . implode('', $this->bad_chars) . "]+)\.(.*)/i";
        $m = preg_match($erreg, (string)$this->name, $errmatches);

        $err_msg = '[' . $class . '] ';
        if ($m == 1) {
            //ok, we got a good filename and an extension. Extension is bad :)
            $err_msg .= 'Invalid extension for file ' . $this->name . '.';
            $ret = self::INVALID_EXTENSION;
        } else {
            $err_msg = 'Invalid filename `' . $this->name . '` (Tip: ';
            $err_msg .= str_replace(
                '%s',
                htmlentities($this->getBadChars()),
                "file name should not contain any of: %s). "
            );
            $ret = self::INVALID_FILENAME;
        }

        Analog::log(
            $err_msg,
            Analog::ERROR
        );
        return $ret;
    }

    /**
     * Build destination path
     */
    protected function buildDestPath(): string
    {
        return $this->dest_dir . $this->name;
    }

    /**
     * Write file on disk
     *
     * @param UploadedFileInterface $file Uploaded file
     *
     * @return true|int
     */
    public function writeOnDisk(UploadedFileInterface $file): bool|int
    {
        $new_file = $this->buildDestPath();

        if (file_exists($new_file)) {
            Analog::log(
                '[' . static::class . '] File `' . $new_file . '` already exists',
                Analog::ERROR
            );
            return self::NEW_FILE_EXISTS;
        }

        try {
            $file->moveTo($new_file);
        } catch (\Throwable $e) {
            Logs::exception($e, '[' . static::class . '] Unable to write file', Analog::ERROR);
            return self::CANT_WRITE;
        }

        return true;
    }

    /**
     * Get destination dir
     */
    public function getDestDir(): ?string
    {
        return $this->dest_dir;
    }

    /**
     * Set destination directory
     *
     * @param string $dir Directory
     */
    public function setDestDir(string $dir): void
    {
        $this->dest_dir = $dir;
    }

    /**
     * Get file name
     */
    public function getFileName(): ?string
    {
        return $this->name ?? null;
    }

    /**
     * Set file name
     *
     * @param string $name file name
     */
    public function setFileName(string $name): void
    {
        $this->name = $name;
    }

    /**
     * Returns unauthorized characters literal values quoted, comma separated values
     *
     * @return string comma separated disallowed characters
     */
    public function getBadChars(): string
    {
        return '`' . implode('`, `', array_keys($this->bad_chars)) . '`';
    }

    /**
     * Returns allowed extensions
     *
     * @return string comma separated allowed extensions
     */
    public function getAllowedExts(): string
    {
        return implode(', ', $this->allowed_extensions);
    }

    /**
     * Returns the maximum size a file may have, in Ko
     */
    public function getMaxLength(): int
    {
        return $this->maxlength;
    }

    /**
     * Set limits uploaded files must follow
     *
     * @param int                $maxlength  Maximum length for each file, in Ko
     * @param ?array<int,string> $extensions Permitted extensions; unchanged when null
     */
    public function setUploadLimits(int $maxlength, ?array $extensions = null): void
    {
        $this->maxlength = $maxlength;
        if ($extensions !== null) {
            $this->allowed_extensions = $extensions;
        }
    }

    /**
     * Return the array of allowed mime types
     *
     * @return array<string,string>
     */
    public function getAllowedMimeTypes(): array
    {
        return $this->allowed_mimes;
    }

    /**
     * Get file mime type
     *
     * @param string $file File
     */
    public static function getMimeType(string $file): string
    {
        $class = static::class;

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = @finfo_file($finfo, $file);

        if ($mime === false) {
            Analog::log(
                '[' . $class . '] Unable to find mimetype for file ' . $file . ', using a generic one',
                Analog::WARNING
            );
            return 'application/octet-stream';
        }

        Analog::log(
            '[' . $class . '] Found mimetype : ' . $mime . ' for file ' . $file,
            Analog::INFO
        );
        return $mime;
    }

    /**
     * Return textual error message
     *
     * @param int $code The error code
     *
     * @return string Localized message
     */
    protected function getErrorMessageFromCode(int $code): string
    {
        $error = _T("An error occurred :(");

        $error = match ($code) {
            self::INVALID_FILENAME => _T("File name is invalid, it should not contain any special character or space."),
            self::INVALID_EXTENSION => str_replace(
                '%s',
                $this->getAllowedExts(),
                _T("File extension is not allowed, only %s files are.")
            ),
            self::FILE_TOO_BIG => sprintf(
                //TRANS: parameter is the maximum allowed size, units included
                _T('File is too big. Maximum allowed size is %1$s'),
                Filesize::fromKilobytes($this->maxlength)
            ),
            self::IMAGE_TOO_SMALL => sprintf(
                _T('Image is too small. The minimum image side size allowed is %1$spx'),
                $this->mincropsize
            ),
            self::MIME_NOT_ALLOWED => _T("Mime-Type not allowed"),
            self::NEW_FILE_EXISTS => _T("A file with that name already exists!"),
            self::INVALID_FILE => _T("File does not comply with requirements."),
            self::CANT_WRITE => _T("Unable to write file or temporary file"),
            default => $error,
        };

        return $error;
    }

    /**
     * Return textual error message
     *
     * @param int $code The error code
     *
     * @return string Localized message
     */
    public function getErrorMessage(int $code): string
    {
        return $this->getErrorMessageFromCode($code);
    }

    /**
     * Return textual error message send by PHP after upload attempt
     *
     * @param int $error_code The error code
     *
     * @return string Localized message
     */
    public function getPhpErrorMessage(int $error_code): string
    {
        return match ($error_code) {
            UPLOAD_ERR_INI_SIZE => _T("The uploaded file exceeds the upload_max_filesize directive in php.ini"),
            UPLOAD_ERR_FORM_SIZE => _T("The uploaded file exceeds the MAX_FILE_SIZE directive that was specified in the HTML form"),
            UPLOAD_ERR_PARTIAL => _T("The uploaded file was only partially uploaded"),
            UPLOAD_ERR_NO_FILE => _T("No file was uploaded"),
            UPLOAD_ERR_NO_TMP_DIR => _T("Missing a temporary folder"),
            UPLOAD_ERR_CANT_WRITE => _T("Failed to write file to disk"),
            UPLOAD_ERR_EXTENSION => _T("File upload stopped by extension"),
            default => _T("Unknown upload error"),
        };
    }
}
