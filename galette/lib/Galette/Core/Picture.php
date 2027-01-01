<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Psr\Http\Message\UploadedFileInterface;
use Safe\Exceptions\FilesystemException;
use Safe\Exceptions\ImageException;
use Slim\Psr7\Response;
use Throwable;
use Analog\Analog;
use Galette\Exception\MissingAssetException;
use Galette\IO\FileTrait;
use Galette\IO\UploadSize;
use GdImage;
use UnhandledMatchError;

use function Safe\file_get_contents;
use function Safe\filemtime;
use function Safe\fopen;
use function Safe\fwrite;
use function Safe\getimagesize;
use function Safe\imagealphablending;
use function Safe\imagecreatefromgif;
use function Safe\imagecreatefromjpeg;
use function Safe\imagecreatefrompng;
use function Safe\imagecreatefromwebp;
use function Safe\imagecreatetruecolor;
use function Safe\imagesavealpha;
use function Safe\imagecopyresampled;
use function Safe\imageflip;
use function Safe\mkdir;
use function Safe\preg_match;
use function Safe\readfile;
use function Safe\realpath;
use function Safe\rename;
use function Safe\rewind;
use function Safe\unlink;

/**
 * Picture handling
 *
 * @author Frédéric Jacquot <gna@logeek.com>
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Picture
{
    use FileTrait {
        writeOnDisk as protected trait_writeOnDisk;
        storeFile as protected trait_store;
        getMimeType as protected trait_getMimeType;
        upload as protected trait_upload;
    }

    /** Largest side of a stored picture, in pixels, when preferences are not at hand */
    public const int DEFAULT_MAX_SIZE = 1600;
    /** Where smaller versions of pictures are kept, in the storage directory */
    protected const string THUMBS_DIR = 'thumbs/';
    private const array EXTENSIONS = ['jpg', 'png', 'gif', 'webp'];
    /** Quality of the JPEG and WebP pictures that are written */
    private const int QUALITY = 90;

    protected string|int $id;
    protected int $height;
    protected int $width;
    protected int $optimal_height;
    protected int $optimal_width;
    protected string $file_path;
    protected string $format;
    protected string $mime;
    protected bool $has_picture = false;
    /** Path of the default picture, when it could not be found on disk */
    protected ?string $missing_asset = null;
    /** Whether file_path comes from the default picture */
    private bool $on_default_path = false;
    protected string $store_path = GALETTE_PHOTOS_PATH;
    /** Largest width of the stored picture; smaller versions are made from it */
    protected int $max_width = self::DEFAULT_MAX_SIZE;
    /** Largest height of the stored picture */
    protected int $max_height = self::DEFAULT_MAX_SIZE;
    /** Largest side of the picture as it is displayed */
    protected int $thumb_size = 200;
    /** Rewrite pictures that do not need to be resized, to drop their metadata */
    protected bool $rewrite_small = true;
    /** @var ?array<string, mixed> */
    private ?array $cropping = null;

    /**
     * Default constructor.
     *
     * @param string|int|null $id_adh the id of the member
     */
    public function __construct(string|int|null $id_adh = null)
    {
        $this->init(
            dest: null,
            extensions: ['jpeg', 'jpg', 'png', 'gif', 'webp'],
            mimes: [
                'jpg'    =>    'image/jpeg',
                'png'    =>    'image/png',
                'gif'    =>    'image/gif',
                'webp'   =>    'image/webp'
            ],
            maxlength: UploadSize::Images->get()
        );

        // '!==' needed, otherwise ''==0
        if (!empty($id_adh)) {
            $this->id = $id_adh;
            $this->has_picture = $this->checkFileOnFS();
        }

        // if we still have no picture, take the default one
        if (empty($this->file_path)) {
            $this->getDefaultPicture();
        }

        //we should not have an empty file_path, but...
        if (!empty($this->file_path) && !$this->setSizes() && !$this->on_default_path) {
            //picture could not be read; fall back to the default one
            $this->has_picture = false;
            $this->getDefaultPicture();
            if (!empty($this->file_path)) {
                $this->setSizes();
            }
        }
    }

    /**
     * "Magic" function called on unserialize
     *
     * @param array<string, mixed> $data Data to unserialize
     */
    public function __unserialize(array $data): void
    {
        if (isset($data['id'])) {
            $this->id = $data['id'];
        }
        //file may have been deleted since the object has been serialized
        $this->has_picture = isset($this->id) && $this->checkFileOnFS();

        // if we still have no picture, take the default one
        if (empty($this->file_path)) {
            $this->getDefaultPicture();
        }

        //we should not have an empty file_path, but...
        if (!empty($this->file_path) && !$this->setSizes() && !$this->on_default_path) {
            //picture could not be read; fall back to the default one
            $this->has_picture = false;
            $this->getDefaultPicture();
            if (!empty($this->file_path)) {
                $this->setSizes();
            }
        }
    }

    /**
     * Check if current file is present on the File System
     *
     * @return bool true if file is present on FS, false otherwise
     */
    private function checkFileOnFS(): bool
    {
        $file_wo_ext = $this->store_path . $this->id;
        if (file_exists($file_wo_ext . '.jpg')) {
            $this->file_path = realpath($file_wo_ext . '.jpg');
            $this->format = 'jpg';
            $this->mime = 'image/jpeg';
            return true;
        } elseif (file_exists($file_wo_ext . '.png')) {
            $this->file_path = realpath($file_wo_ext . '.png');
            $this->format = 'png';
            $this->mime = 'image/png';
            return true;
        } elseif (file_exists($file_wo_ext . '.gif')) {
            $this->file_path = realpath($file_wo_ext . '.gif');
            $this->format = 'gif';
            $this->mime = 'image/gif';
            return true;
        } elseif (file_exists($file_wo_ext . '.webp')) {
            $this->file_path = realpath($file_wo_ext . '.webp');
            $this->format = 'webp';
            $this->mime = 'image/webp';
            return true;
        }
        return false;
    }

    /**
     * Gets the default picture to show, anyway
     */
    protected function getDefaultPicture(): void
    {
        $this->format = 'png';
        $this->mime = 'image/png';
        $this->has_picture = false;
        $this->setDefaultPath(Themes::assetPath('images/default.png'));
    }

    /**
     * Set path to the default picture, if it can be found.
     *
     * A missing default picture means assets have not been built. Rather than
     * failing here - pictures are built from the dependency container, long
     * before any error page can be rendered - the failure is recorded and
     * reported when the picture is actually used.
     *
     * @param string $path Path to the default picture
     */
    protected function setDefaultPath(string $path): void
    {
        $this->on_default_path = true;

        //realpath() cannot be trusted here: its cache outlives the request
        //(realpath_cache_ttl, 120s by default), so it keeps resolving paths
        //removed meanwhile by another process - a build, or a branch switch.
        if (!file_exists($path)) {
            $this->missing_asset = $path;
            return;
        }

        $this->file_path = realpath($path);
        $this->missing_asset = null;
    }

    /**
     * Intended path of the picture file, whether it exists or not.
     *
     * Unlike getPath(), this does not throw on a missing file; it is meant for
     * subclasses that build upon another picture.
     */
    protected function getDefaultPath(): ?string
    {
        return $this->missing_asset ?? ($this->file_path ?? null);
    }

    /**
     * Throw if the picture file is not available.
     *
     * @throws MissingAssetException
     */
    protected function checkAvailable(): void
    {
        if ($this->missing_asset !== null) {
            throw new MissingAssetException($this->missing_asset);
        }
    }

    /**
     * Set picture sizes
     */
    private function setSizes(): bool
    {
        try {
            [$width, $height] = getimagesize($this->file_path);
        } catch (Throwable) {
            // no log: reported as MissingAssetException when the picture is used.
            //file went away since its path was resolved; never fail here,
            //pictures are built long before an error page can be rendered.
            //Falling back to the default picture clears this again.
            $this->missing_asset = $this->file_path;
            unset($this->file_path);
            return false;
        }

        $this->height = $height;
        $this->width = $width;
        [$this->optimal_width, $this->optimal_height] = $this->fitIn($width, $height, $this->thumb_size);

        return true;
    }

    /**
     * Get the size of a picture once it fits in a square, keeping its proportions
     *
     * A picture that already fits in is not enlarged.
     *
     * @param int $width  Picture width
     * @param int $height Picture height
     * @param int $box    Side of the square
     *
     * @return array{int, int} Width and height
     */
    private function fitIn(int $width, int $height, int $box): array
    {
        if ($width <= $box && $height <= $box) {
            return [$width, $height];
        }

        //same calculation as resizeImage(): a smaller version is as large as announced
        $ratio = $width / $height;
        return $width > $height
            ? [$box, max(1, (int)round($box / $ratio))]
            : [max(1, (int)round($box * $ratio)), $box];
    }

    /**
     * Get image file contents in stdOut
     */
    public function getContents(): void
    {
        $this->checkAvailable();
        readfile($this->file_path);
    }

    /**
     * Set header and displays the picture.
     *
     * @param Response $response Response
     *
     * @return Response the binary file
     */
    public function display(Response $response): Response
    {
        $this->checkAvailable();
        $response = $response->withHeader('Content-Type', $this->mime)
            ->withHeader('Content-Transfer-Encoding', 'binary')
            ->withHeader('Expires', '0')
            ->withHeader('Cache-Control', 'must-revalidate')
            ->withHeader('Pragma', 'public');

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, file_get_contents($this->file_path));
        rewind($stream);

        return $response->withBody(new \Slim\Psr7\Stream($stream));
    }

    /**
     * Deletes a picture file, and its smaller versions
     *
     * @return bool true if image was successfully deleted, false otherwise
     */
    public function delete(): bool
    {
        // take back default picture
        $this->getDefaultPicture();
        // fix sizes
        $this->setSizes();

        if (!$this->removeStored()) {
            return false;
        }
        $this->removeDerivatives();

        $this->has_picture = false;
        return true;
    }

    /**
     * Remove stored picture files, whatever their format
     *
     * @param ?string $keep Extension of the file to keep, when it is about to be replaced
     *
     * @return bool false if a file could not be removed
     */
    private function removeStored(?string $keep = null): bool
    {
        foreach (self::EXTENSIONS as $ext) {
            if ($ext === $keep) {
                continue;
            }
            if (!$this->removeFile($this->store_path . $this->id . '.' . $ext)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Remove smaller versions of the picture; they are made again when asked for
     */
    private function removeDerivatives(): void
    {
        foreach (PictureSize::cases() as $size) {
            $box = $size->box($this->thumb_size);
            if ($box === null) {
                continue;
            }
            foreach (self::EXTENSIONS as $ext) {
                $this->removeFile($this->getDerivativePath($box, $ext));
            }
        }
    }

    /**
     * Remove a file, if it exists
     *
     * @param string $file File path
     *
     * @return bool false if the file exists and could not be removed
     */
    private function removeFile(string $file): bool
    {
        if (!file_exists($file)) {
            return true;
        }
        try {
            unlink($file);
        } catch (Throwable $e) {
            //unable to remove file that exists!
            Logs::exception($e, 'The file ' . $file . ' was found on the disk but cannot be removed.');
            return false;
        }
        return true;
    }

    /**
     * Get path of a smaller version of the picture
     *
     * @param int    $box Largest side, in pixels
     * @param string $ext File extension
     */
    private function getDerivativePath(int $box, string $ext): string
    {
        return $this->store_path . self::THUMBS_DIR . $this->id . '_' . $box . '.' . $ext;
    }

    /**
     * Get a smaller version of the picture, made when it is missing or older than the picture
     *
     * @param int $box Largest side, in pixels
     *
     * @return ?string File path; null when the picture itself has to be used:
     *                 it is not larger, or its smaller version cannot be made
     */
    private function getDerivative(int $box): ?string
    {
        //never enlarged
        if ($this->width <= $box && $this->height <= $box) {
            return null;
        }

        $path = $this->getDerivativePath($box, $this->format);
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        try {
            clearstatcache();
            if (is_file($path) && filemtime($path) >= filemtime($this->file_path)) {
                return $path;
            }

            if (
                !$this->ensureDirectory($this->store_path . self::THUMBS_DIR)
                || !$this->render(
                    source: $this->file_path,
                    ext: $this->format,
                    dest: $tmp,
                    max_width: $box,
                    max_height: $box
                )
            ) {
                $this->removeFile($tmp);
                return null;
            }

            //written aside then renamed: a request must never read a half written file
            rename($tmp, $path);
            return $path;
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                '[' . static::class . '] Unable to make a smaller version of `' . $this->file_path . '`, it is used as is',
                Analog::WARNING
            );
            $this->removeFile($tmp);
            return null;
        }
    }

    /**
     * Do a file upload
     *
     * @param UploadedFileInterface[] $request_files Array of uploaded files (typically from PSR7 request)
     * @param string                  $key           Key to look for in uploaded files
     * @param Preferences             $preferences   Preferences instance, for size and ratio
     * @param callable|null           $callback      Callback to use for storing the file. If null, will use $this->storeFile()
     * @param ?array<string,mixed>    $cropping      Cropping properties
     */
    public function upload(
        array $request_files,
        string $key,
        Preferences $preferences,
        ?callable $callback = null,
        ?array $cropping = null
    ): bool {
        $this->setUploadLimits(UploadSize::Images->get($preferences));
        $this->setMaxSize((int)$preferences->pref_picture_max_size);

        $callback = function ($uploaded_file) use ($cropping, $preferences) {
            if ($preferences->pref_force_picture_ratio == 1 && isset($cropping)) {
                return $this->storeFile($uploaded_file, $cropping);
            } else {
                return $this->storeFile($uploaded_file);
            }
        };

        return $this->trait_upload($request_files, $key, $callback);
    }

    /**
     * Set the largest side of the picture that will be stored
     *
     * A larger picture is reduced when it is sent; smaller versions are made
     * from the stored one, which is therefore never less than the largest of them.
     *
     * @param int $size Largest side, in pixels
     */
    public function setMaxSize(int $size): void
    {
        $size = max($size, (int)PictureSize::Thumb2x->box($this->thumb_size));
        $this->max_width = $size;
        $this->max_height = $size;
    }

    /**
     * Stores an image on the disk
     *
     * @param UploadedFileInterface $file     The uploaded file
     * @param ?array<string, mixed> $cropping Cropping properties
     *
     * @return true|int
     */
    public function storeFile(UploadedFileInterface $file, ?array $cropping = null): bool|int
    {
        $this->cropping = $cropping;
        return $this->trait_store($file);
    }

    /**
     * Build destination path
     */
    protected function buildDestPath(): string
    {
        return $this->dest_dir . $this->id . '.' . $this->extension;
    }

    /**
     * Get file mime type
     *
     * @param string $file File
     */
    public static function getMimeType(string $file): string
    {
        try {
            $info = getimagesize($file);
            return $info['mime'];
        } catch (ImageException) {
            // no log: not an image, fall back to the generic mime type detection
            return static::trait_getMimeType($file);
        }
    }

    /**
     * Write file on disk
     *
     * The picture is made aside, then takes the place of the previous one:
     * when something fails, the previous picture is left as it was.
     *
     * @param UploadedFileInterface $file Uploaded file
     *
     * @return true|int
     */
    public function writeOnDisk(UploadedFileInterface $file): bool|int
    {
        if (!$this->ensureStorePath()) {
            return self::CANT_WRITE;
        }
        $this->setDestDir($this->store_path);
        $source = $file->getStream()->getMetadata('uri');
        $current = getimagesize($source);

        // Source image must have minimum dimensions to match the cropping process requirements
        // and ensure the final picture will fit the maximum allowed resizing dimensions.
        if (isset($this->cropping['ratio']) && isset($this->cropping['focus'])) {
            if ($current[0] < $this->mincropsize || $current[1] < $this->mincropsize) {
                $min_current = min($current[0], $current[1]);
                Analog::log(
                    '[' . static::class . '] Image is too small. The minimum image side size allowed is '
                    . $this->mincropsize . 'px, but current is ' . $min_current . 'px.',
                    Analog::ERROR
                );
                return self::IMAGE_TOO_SMALL;
            } else {
                Analog::log('[' . static::class . '] Image dimensions are OK, proceed', Analog::DEBUG);
            }
        }

        $extension = $this->extension ?? throw new \LogicException('Stored picture has no extension.');
        $dest = $this->buildDestPath();
        $tmp = $dest . '.' . bin2hex(random_bytes(4)) . '.tmp';
        try {
            // current[0] gives width; current[1] gives height
            $made = $this->makeStorable(source: $source, ext: $extension, dest: $tmp, size: [$current[0], $current[1]]);
            if (!$made) {
                //stored as it was sent
                $file->moveTo($tmp);
            }

            //takes the place of a previous picture of the same format at once
            rename($tmp, $dest);
            if ($made) {
                //sent file is used up, as when it is moved
                $this->removeFile($source);
            }
        } catch (Throwable $e) {
            Logs::exception($e, '[' . static::class . '] Unable to write file', Analog::ERROR);
            $this->removeFile($tmp);
            return self::CANT_WRITE;
        }

        //a previous picture of another format is only dropped now that the new one is stored
        if (!$this->removeStored(keep: $extension)) {
            //two pictures cannot be kept: the previous one stays
            $this->removeFile($dest);
            return self::CANT_WRITE;
        }

        $this->removeDerivatives();

        //load the picture that has just been stored
        clearstatcache();
        $this->on_default_path = false;
        $this->missing_asset = null;
        $this->has_picture = $this->checkFileOnFS();
        $this->setSizes();

        return true;
    }

    /**
     * Make the picture to store out of the one that was sent
     *
     * It is reduced when it is too large, cropped when asked to, and otherwise
     * rewritten to drop its metadata.
     *
     * @param string          $source Sent file path
     * @param string          $ext    File's extension
     * @param string          $dest   Path to write to
     * @param array{int, int} $size   Width and height of the sent picture
     *
     * @return bool false when the sent file has to be stored as is
     */
    private function makeStorable(string $source, string $ext, string $dest, array $size): bool
    {
        [$width, $height] = $size;
        $crop = isset($this->cropping['ratio']) && isset($this->cropping['focus']);
        if ($crop || $width > $this->max_width || $height > $this->max_height) {
            return $this->render(
                source: $source,
                ext: $ext,
                dest: $dest,
                max_width: $this->max_width,
                max_height: $this->max_height,
                cropping: $this->cropping,
                turn: true
            );
        }

        //a picture that would be displayed sideways is turned, even when it is otherwise kept as is
        if ($this->rewrite_small || $ext === 'jpg' && $this->getOrientation($source) !== 1) {
            return $this->rewriteImage($source, $ext, $dest);
        }

        return false;
    }

    /**
     * Create storage directory if it does not exist yet
     */
    protected function ensureStorePath(): bool
    {
        return $this->ensureDirectory($this->store_path);
    }

    /**
     * Create a directory pictures are written to, if it does not exist yet
     *
     * @param string $path Directory path
     */
    private function ensureDirectory(string $path): bool
    {
        if (is_dir($path)) {
            return true;
        }

        //a trailing slash would hide a file that is in the way
        if (file_exists(rtrim($path, '/'))) {
            Analog::log(
                '[' . static::class . '] Unable to store pictures, `' . $path
                . '` is not a directory.',
                Analog::ERROR
            );
            return false;
        }

        try {
            mkdir($path, 0o755, recursive: true);
        } catch (FilesystemException $e) {
            Logs::exception(
                $e,
                '[' . static::class . '] Unable to create pictures directory `' . $path . '`',
                Analog::ERROR
            );
            return false;
        }

        Analog::log(
            '[' . static::class . '] Pictures directory `' . $path . '` has been created',
            Analog::INFO
        );
        return true;
    }

    /**
     * Resize and eventually crop an image
     *
     * Kept for plugins, with what they rely on: a smaller image is enlarged,
     * and EXIF orientation is applied when the source image is replaced, not
     * when another file is created from it, its size must match the source's one.
     *
     * @param string                $source     The source image
     * @param string                $ext        File's extension
     * @param ?string               $dest       The destination image.
     *                                          If null, we'll use the source image. Defaults to null
     * @param ?array<string, mixed> $cropping   Cropping properties
     * @param ?int                  $max_width  Maximum width, defaults to picture's one
     * @param ?int                  $max_height Maximum height, defaults to picture's one
     */
    protected function resizeImage(
        string $source,
        string $ext,
        ?string $dest = null,
        ?array $cropping = null,
        ?int $max_width = null,
        ?int $max_height = null
    ): bool {
        if ($dest == null) {
            $dest = $source;
        }

        return $this->render(
            source: $source,
            ext: $ext,
            dest: $dest,
            max_width: $max_width ?? $this->max_width,
            max_height: $max_height ?? $this->max_height,
            cropping: $cropping,
            turn: $dest === $source,
            enlarge: true
        );
    }

    /**
     * Write a resized, and eventually cropped, version of an image
     *
     * @param string                $source     The source image
     * @param string                $ext        File's extension
     * @param string                $dest       The destination image
     * @param int                   $max_width  Maximum width
     * @param int                   $max_height Maximum height
     * @param ?array<string, mixed> $cropping   Cropping properties
     * @param bool                  $turn       Apply EXIF orientation of the source
     * @param bool                  $enlarge    Enlarge an image that is smaller than the maximum sizes
     */
    private function render(
        string $source,
        string $ext,
        string $dest,
        int $max_width,
        int $max_height,
        ?array $cropping = null,
        bool $turn = false,
        bool $enlarge = false
    ): bool {
        $class = static::class;

        if (!function_exists("gd_info")) {
            Analog::log(
                '[' . $class . '] GD is not present - '
                . 'pictures could not be resized!',
                Analog::ERROR
            );
            return false;
        }

        $h = $max_height;
        $w = $max_width;

        if (!$this->isFormatSupported($ext)) {
            return false;
        }

        $image = $this->loadImage($source, $ext);
        // Sizes and cropping are calculated on the image as it is displayed. It
        // is turned once resized: turning the source would need twice the memory.
        $orientation = $ext === 'jpg' && $turn ? $this->getOrientation($source) : 1;
        $swap = $orientation >= 5;
        $cur_width = $swap ? imagesy($image) : imagesx($image);
        $cur_height = $swap ? imagesx($image) : imagesy($image);

        $ratio = $cur_width / $cur_height;

        // Part of the image to keep, all of it by default.
        $crop_width = $cur_width;
        $crop_height = $cur_height;
        $crop_x = 0;
        $crop_y = 0;
        if (isset($cropping['ratio']) && isset($cropping['focus'])) {
            // Calculate cropping and resizing dimensions
            [$crop_width, $crop_height, $w, $h] = $this->getCropSize(
                ratio_name: $cropping['ratio'],
                cur_size: [$cur_width, $cur_height],
                w: $w,
                h: $h
            );
            // Calculate focus coordinates
            [$crop_x, $crop_y] = $this->getCropFocus(
                focus: $cropping['focus'],
                cur_size: [$cur_width, $cur_height],
                crop_size: [$crop_width, $crop_height]
            );
        } elseif ($cur_width > $cur_height) {
            // Otherwise, calculate image size according to the source's ratio.
            $h = round($w / $ratio);
        } else {
            $w = round($h * $ratio);
        }

        if (!$enlarge && ($w > $crop_width || $h > $crop_height)) {
            // Kept part is smaller than the requested size: it is kept at its own.
            $w = $crop_width;
            $h = $crop_height;
        }

        // Back to the source image, as it is stored.
        [$crop_x, $crop_y] = $this->getStoredFocus(
            orientation: $orientation,
            focus: [$crop_x, $crop_y],
            cur_size: [$cur_width, $cur_height],
            crop_size: [$crop_width, $crop_height]
        );
        if ($swap) {
            [$crop_width, $crop_height] = [$crop_height, $crop_width];
            [$w, $h] = [$h, $w];
        }

        //fix typehints; a very long picture must keep one pixel at least
        $h = max(1, (int)$h);
        $w = max(1, (int)$w);
        $crop_x = (int)$crop_x;
        $crop_y = (int)$crop_y;
        $crop_width = (int)$crop_width;
        $crop_height = (int)$crop_height;

        // Resized image.
        $thumb = imagecreatetruecolor($w, $h);

        // Turn off alpha blending and set alpha flag. That prevent alpha
        // transparency to be saved as an arbitrary color (black in my tests)
        imagealphablending($image, enable: false);
        imagesavealpha($image, enable: true);
        imagealphablending($thumb, enable: false);
        imagesavealpha($thumb, enable: true);
        // Crop and resize at once: a cropped copy would need twice the memory.
        imagecopyresampled(
            dst_image: $thumb,
            src_image: $image,
            dst_x: 0,
            dst_y: 0,
            src_x: $crop_x,
            src_y: $crop_y,
            dst_width: $w,
            dst_height: $h,
            src_width: $crop_width,
            src_height: $crop_height
        );

        if ($orientation !== 1) {
            $thumb = $this->applyOrientation($thumb, $orientation);
        }

        return $this->saveImage(image: $thumb, ext: $ext, dest: $dest);
    }

    /**
     * Write an image to a file
     *
     * @param GdImage $image Image
     * @param string  $ext   File's extension
     * @param string  $dest  Path to write to
     */
    private function saveImage(GdImage $image, string $ext, string $dest): bool
    {
        return match ($ext) {
            'jpg' => imagejpeg($image, $dest, self::QUALITY), // @phpstan-ignore theCodingMachineSafe.function
            'png' => imagepng($image, $dest), // @phpstan-ignore theCodingMachineSafe.function
            'gif' => imagegif($image, $dest), // @phpstan-ignore theCodingMachineSafe.function
            'webp' => imagewebp($image, $dest, self::QUALITY), // @phpstan-ignore theCodingMachineSafe.function
            default => false
        };
    }

    /**
     * Can GD handle an image format?
     *
     * @param string $ext File extension
     */
    private function isFormatSupported(string $ext): bool
    {
        $supports = [
            'jpg'   => ['JPEG Support', 'JPEG'],
            'png'   => ['PNG Support', 'PNG'],
            'gif'   => ['GIF Create Support', 'GIF'],
            'webp'  => ['WebP Support', 'WebP']
        ];

        $ext = strtolower($ext);
        if (!isset($supports[$ext])) {
            return false;
        }

        [$info_key, $label] = $supports[$ext];
        if (!gd_info()[$info_key]) {
            Analog::log(
                '[' . static::class . '] GD has no ' . $label . ' Support - '
                . 'pictures could not be resized!',
                Analog::ERROR
            );
            return false;
        }
        return true;
    }

    /**
     * Get cropping dimensions, and resizing ones
     *
     * Cropping is based on the smallest side of the source in order to
     * provide as less focusing options as possible if the source doesn't
     * fit the final ratio (center, top, bottom, left, right).
     *
     * @param mixed           $ratio_name Requested ratio
     * @param array{int, int} $cur_size   Source width and height
     * @param float|int       $w          Resizing width
     * @param float|int       $h          Resizing height
     *
     * @return array{float|int, float|int, float|int, float|int} Cropping width and height, resizing width and height
     */
    private function getCropSize(mixed $ratio_name, array $cur_size, float|int $w, float|int $h): array
    {
        [$cur_width, $cur_height] = $cur_size;
        $crop_width = min($cur_width, $cur_height);
        $crop_height = $crop_width;
        switch ($ratio_name) {
            case 'portrait_ratio':
                // Calculate cropping dimensions
                if ($cur_width * 4 < $cur_height * 3) {
                    $crop_height = ceil($crop_width * 4 / 3);
                } else {
                    // Source is not as tall as the ratio: all its height is kept,
                    // a taller area would not fit in.
                    $crop_height = $cur_height;
                    $crop_width = ceil($crop_height * 3 / 4);
                }
                // Calculate resizing dimensions
                $w = ceil($h * 3 / 4);
                break;
            case 'landscape_ratio':
                // Calculate cropping dimensions
                if ($cur_width * 3 > $cur_height * 4) {
                    $crop_width = ceil($crop_height * 4 / 3);
                } else {
                    // Source is not as wide as the ratio: all its width is kept,
                    // a wider area would not fit in.
                    $crop_width = $cur_width;
                    $crop_height = ceil($crop_width * 3 / 4);
                }
                // Calculate resizing dimensions
                $h = ceil($w * 3 / 4);
                break;
        }
        return [$crop_width, $crop_height, $w, $h];
    }

    /**
     * Get cropping focus coordinates
     *
     * @param mixed                       $focus     Requested focus
     * @param array{int, int}             $cur_size  Source width and height
     * @param array{float|int, float|int} $crop_size Cropping width and height
     *
     * @return array{float|int, float|int} Cropping x and y
     */
    private function getCropFocus(mixed $focus, array $cur_size, array $crop_size): array
    {
        [$cur_width, $cur_height] = $cur_size;
        [$crop_width, $crop_height] = $crop_size;
        $crop_x = 0;
        $crop_y = 0;
        switch ($focus) {
            case 'center':
                $crop_x = ceil(($cur_width - $crop_width) / 2);
                $crop_y = ceil(($cur_height - $crop_height) / 2);
                break;
            case 'top':
                $crop_x = ceil(($cur_width - $crop_width) / 2);
                break;
            case 'bottom':
                $crop_y = $cur_height - $crop_height;
                break;
            case 'right':
                $crop_x = $cur_width - $crop_width;
                break;
        }
        return [$crop_x, $crop_y];
    }

    /**
     * Get cropping focus coordinates in the image as it is stored
     *
     * @param int                         $orientation EXIF orientation
     * @param array{float|int, float|int} $focus       Cropping x and y, in the displayed image
     * @param array{int, int}             $cur_size    Displayed width and height
     * @param array{float|int, float|int} $crop_size   Cropping width and height, in the displayed image
     *
     * @return array{float|int, float|int} Cropping x and y
     */
    private function getStoredFocus(int $orientation, array $focus, array $cur_size, array $crop_size): array
    {
        [$crop_x, $crop_y] = $focus;
        if (in_array($orientation, [2, 3, 6, 7], strict: true)) {
            $crop_x = $cur_size[0] - $crop_size[0] - $crop_x;
        }
        if (in_array($orientation, [3, 4, 7, 8], strict: true)) {
            $crop_y = $cur_size[1] - $crop_size[1] - $crop_y;
        }
        return $orientation >= 5 ? [$crop_y, $crop_x] : [$crop_x, $crop_y];
    }

    /**
     * Load an image
     *
     * @param string $source Image path
     * @param string $ext    File's extension
     */
    private function loadImage(string $source, string $ext): GdImage
    {
        return match ($ext) {
            'jpg' => imagecreatefromjpeg($source),
            'png' => imagecreatefrompng($source),
            'gif' => imagecreatefromgif($source),
            'webp' => imagecreatefromwebp($source),
            default => throw new UnhandledMatchError($ext),
        };
    }

    /**
     * Get EXIF orientation of a JPEG file
     *
     * @param string $source Image path
     *
     * @return int EXIF value, from 1 (nothing to do) to 8
     */
    private function getOrientation(string $source): int
    {
        if (!$this->canReadOrientation()) {
            return 1;
        }

        try {
            $exif = @exif_read_data($source);
        } catch (Throwable) {
            // no log: missing or malformed metadata, picture is used as is
            return 1;
        }

        $orientation = (int)($exif['Orientation'] ?? 1);
        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    /**
     * Can EXIF orientation be read? The extension is optional.
     */
    protected function canReadOrientation(): bool
    {
        return function_exists('exif_read_data');
    }

    /**
     * Turn an image according to its EXIF orientation
     *
     * @param GdImage $image       Image
     * @param int     $orientation EXIF orientation
     */
    private function applyOrientation(GdImage $image, int $orientation): GdImage
    {
        //imagerotate() turns counterclockwise
        $angle = match ($orientation) {
            3 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0
        };
        if ($angle !== 0) {
            //Safe version gives an argument PHP 8.3 no longer accepts
            $image = imagerotate($image, $angle, 0); // @phpstan-ignore theCodingMachineSafe.function
            if ($image === false) {
                throw new \RuntimeException('Unable to turn picture');
            }
        }

        if (in_array($orientation, [2, 5, 7], strict: true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        return $image;
    }

    /**
     * Write an image again without resizing it, to drop its metadata.
     *
     * @param string $source Image path
     * @param string $ext    File's extension
     * @param string $dest   Path to write to
     *
     * @return bool false when the image cannot be rewritten safely: it has to be kept as is
     */
    private function rewriteImage(string $source, string $ext, string $dest): bool
    {
        //GIF files have no EXIF metadata, and would lose their animation
        if ($ext === 'gif') {
            return false;
        }

        //without its metadata, the picture could be displayed sideways
        if ($ext === 'jpg' && !$this->canReadOrientation()) {
            Analog::log(
                '[' . static::class . '] EXIF extension is missing, picture metadata are kept.',
                Analog::WARNING
            );
            return false;
        }

        try {
            $image = $this->loadImage($source, $ext);
            if ($ext === 'jpg') {
                $image = $this->applyOrientation($image, $this->getOrientation($source));
            }
            imagealphablending($image, enable: false);
            imagesavealpha($image, enable: true);
            if (!$this->saveImage(image: $image, ext: $ext, dest: $dest)) {
                throw new \RuntimeException('Unable to write ' . $dest);
            }
            return true;
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                '[' . static::class . '] Unable to rewrite picture, its metadata are kept',
                Analog::WARNING
            );
            $this->removeFile($dest);
            return false;
        }
    }

    /**
     * Returns current file optimal height (resized)
     *
     * @return int optimal height
     */
    public function getOptimalHeight(): int
    {
        $this->checkAvailable();
        return (int)round($this->optimal_height, 1);
    }

    /**
     * Returns current file height
     *
     * @return int current height
     */
    public function getHeight(): int
    {
        $this->checkAvailable();
        return $this->height;
    }

    /**
     * Returns current file optimal width (resized)
     *
     * @return int optimal width
     */
    public function getOptimalWidth(): int
    {
        $this->checkAvailable();
        return (int)round($this->optimal_width, 1);
    }

    /**
     * Returns current file width
     *
     * @return int current width
     */
    public function getWidth(): int
    {
        $this->checkAvailable();
        return $this->width;
    }

    /**
     * Returns current file format
     */
    public function getFormat(): string
    {
        return $this->format;
    }

    /**
     * Have we got a picture?
     *
     * @return bool True if a picture matches adherent's id, false otherwise
     */
    public function hasPicture(): bool
    {
        return $this->has_picture;
    }

    /**
     * Returns full path of the picture, at the requested size
     *
     * Only the largest version is stored: smaller ones are made when they are
     * asked for. The stored picture is returned when it is not larger than the
     * requested size, or when its smaller version cannot be made.
     *
     * @param PictureSize $size Requested size; the stored picture by default
     *
     * @return string full file path
     */
    public function getPath(PictureSize $size = PictureSize::Full): string
    {
        $this->checkAvailable();
        $box = $size->box($this->thumb_size);
        if ($box === null || !$this->has_picture) {
            return $this->file_path;
        }
        return $this->getDerivative($box) ?? $this->file_path;
    }

    /**
     * Does the stored picture fit in a size?
     *
     * A larger one is served through a smaller version; when {@see getPath()}
     * still gives the stored picture, that version could not be made.
     *
     * @param PictureSize $size Size to fit in
     */
    public function fitsIn(PictureSize $size): bool
    {
        $box = $size->box($this->thumb_size);
        return $box === null || !$this->has_picture || ($this->width <= $box && $this->height <= $box);
    }

    /**
     * Returns current mime type
     */
    public function getMime(): string
    {
        return $this->mime;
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
     * Get ids of members that have a picture stored on disk
     *
     * @return array<int>
     */
    public static function getStoredIds(): array
    {
        if (!is_dir(GALETTE_PHOTOS_PATH)) {
            return [];
        }

        $ids = [];
        foreach (new \DirectoryIterator(GALETTE_PHOTOS_PATH) as $file) {
            if (
                $file->isFile()
                && preg_match('/^(\d+)\.(?:jpg|png|gif|webp)$/', $file->getFilename(), $matches)
            ) {
                $id = (int)$matches[1];
                $ids[$id] = $id;
            }
        }
        sort($ids);
        return $ids;
    }
}
