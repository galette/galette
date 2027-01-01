<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use Slim\Routing\RouteParser;
use ArrayObject;
use Galette\Entity\Adherent;
use Galette\IO\File;
use Galette\IO\FileTrait;
use Galette\IO\UploadExtensions;
use Galette\IO\UploadSize;
use Galette\Repository\Members;
use Galette\Util\Html;
use PHPMailer\PHPMailer\PHPMailer;
use Psr\Http\Message\UploadedFileInterface;

use function Safe\glob;
use function Safe\mkdir;
use function Safe\rename;
use function Safe\rmdir;
use function Safe\unlink;

/**
 * Mailing features
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property      string             $subject
 * @property      string             $message
 * @property      bool               $html
 * @property      int                $current_step
 * @property-read int                $step
 * @property      int|string         $id
 * @property-read string             $alt_message
 * @property-read string             $wrapped_message
 * @property-read PHPMailer          $mail
 * @property-read string[]           $errors
 * @property-read MailingRecipient[] $recipients
 * @property-read MailingRecipient[] $unreachables
 * @property-read string|false|null  $tmp_path
 * @property      File[]             $attachments
 * @property-read string             $sender_name
 * @property-read string             $sender_address
 * @property      int                $history_id
 * @property      bool               $public
 */
class Mailing extends GaletteMail
{
    use FileTrait;

    public const int STEP_START = 0;
    public const int STEP_PREVIEW = 1;
    public const int STEP_SEND = 2;
    public const int STEP_SENT = 3;

    public const string MIME_HTML = 'text/html';
    public const string MIME_TEXT = 'text/plain';
    public const string MIME_DEFAULT = self::MIME_TEXT;

    private string|int $id;

    /** @var array<int, MailingRecipient> */
    private array $unreachables = [];
    /** @var array<int, MailingRecipient> */
    private array $mrecipients = [];
    private int $current_step;

    private string $mime_type;

    private ?string $tmp_path = null;
    private int $history_id;
    /** Listed on the public page once sent */
    private bool $public = false;

    /**
     * Default constructor
     *
     * @param Preferences                           $preferences Preferences instance
     * @param I18n                                  $i18n        I18n instance
     * @param RouteParser                           $routeparser Route parser
     * @param Db                                    $zdb         Database instance
     * @param ObjectFactory                         $factory     Objects factory
     * @param array<int, Adherent|MailingRecipient> $members     Members or recipients
     * @param ?int                                  $id          Identifier, defaults to null
     */
    public function __construct(
        Preferences $preferences,
        I18n $i18n,
        RouteParser $routeparser,
        Db $zdb,
        ObjectFactory $factory,
        array $members = [],
        ?int $id = null
    ) {
        parent::__construct(
            preferences: $preferences,
            i18n: $i18n,
            routeparser: $routeparser,
            zdb: $zdb,
            factory: $factory
        );
        //attachments are stored by File instances, but the errors they return
        //are worded here: both need to know the limits
        $this->init(
            extensions: UploadExtensions::get($preferences),
            maxlength: UploadSize::Attachments->get($preferences)
        );
        $this->id = $id ?? $this->generateNewId();

        $this->current_step = self::STEP_START;
        $this->mime_type = self::MIME_DEFAULT;
        /** TODO: add a preference that propose default mime-type to use,
            then init it here */
        if (count($members)) {
            //Check which members have a valid email address and which have not
            $this->setRecipients($members);
        }
        $this->loadAttachments();
    }

    /**
     * Generate new mailing id and temporary path
     */
    private function generateNewId(): string
    {
        $id = '';
        $chars = 'abcdefghjkmnpqrstuvwxyz0123456789';
        $i = 0;
        $size = 30;
        while ($i <= $size - 1) {
            $num = mt_rand(0, strlen($chars) - 1) % strlen($chars);
            $id .= substr($chars, $num, 1);
            $i++;
        }

        $this->id = $id;
        $this->generateTmpPath($id);
        return $id;
    }

    /**
     * Generate temporary path
     *
     * @param ?string $id Random id, defaults to null
     *
     * @return string Generated temporary path
     */
    private function generateTmpPath(?string $id = null): string
    {
        $id ??= $this->generateNewId();
        $this->tmp_path = GALETTE_ATTACHMENTS_PATH . $id . '/';
        return $this->tmp_path;
    }

    /**
     * Load mailing attachments
     */
    private function loadAttachments(): void
    {
        if (
            isset($this->tmp_path)
            && trim($this->tmp_path) !== ''
        ) {
            $dir = $this->tmp_path;
        } else {
            $dir = GALETTE_ATTACHMENTS_PATH . $this->id . '/';
        }

        $files = glob($dir . '*.*');
        foreach ($files as $file) {
            $f = new File($dir);
            $f->setFileName(str_replace($dir, '', $file));
            $this->attachments[] = $f;
        }
    }

    /**
     * Get the mailing being composed as plain data, to keep it in session
     *
     * Attachments are not part of it: they are files, found again from the
     * mailing identifier or its temporary path.
     *
     * @return array<string, mixed>
     */
    public function toDraft(): array
    {
        return [
            'id' => $this->id,
            'history_id' => $this->history_id ?? null,
            'tmp_path' => $this->tmp_path,
            'current_step' => $this->current_step,
            'subject' => $this->getSubject(),
            'message' => $this->getMessage(),
            'html' => $this->isHTML(),
            'public' => $this->public,
            'sender' => $this->getStoredSender(),
            'recipients' => array_merge($this->mrecipients, $this->unreachables),
        ];
    }

    /**
     * Restore a mailing being composed from data returned by toDraft()
     *
     * @param array<string, mixed> $draft Mailing data
     */
    public function restoreDraft(array $draft): self
    {
        $this->id = $draft['id'];
        if ($draft['history_id'] !== null) {
            $this->history_id = $draft['history_id'];
        }
        $this->tmp_path = $draft['tmp_path'];
        $this->current_step = $draft['current_step'];
        //the message was cleaned when it was set
        $this->setSubject($draft['subject']);
        $this->setMessage($draft['message']);
        $this->isHTML($draft['html']);
        //a draft kept in session before an update does not have it
        $this->public = $draft['public'] ?? false;
        if ($draft['sender']['name'] !== null || $draft['sender']['address'] !== null) {
            $this->setStoredSender($draft['sender']['name'], $draft['sender']['address']);
        }
        $this->setRecipients($draft['recipients']);
        $this->attachments = [];
        $this->loadAttachments();
        return $this;
    }

    /**
     * Loads a mailing from history
     *
     * @param ArrayObject<string, mixed> $rs      Mailing entry
     * @param Members                    $members Members repository, to load recipients
     * @param bool                       $new     True if we create a 'new' mailing,
     *                                            false otherwise (from preview for
     *                                            example)
     */
    public function loadFromHistory(ArrayObject $rs, Members $members, bool $new = true): bool
    {
        try {
            if (Galette::isSerialized($rs->mailing_recipients)) {
                $orig_recipients = unserialize($rs->mailing_recipients);
            } else {
                $orig_recipients = Galette::jsonDecode($rs->mailing_recipients);
            }
        } catch (\Throwable $e) {
            Logs::exception($e, 'Unable to retrieve recipients for mailing ' . $rs->mailing_id, Analog::ERROR);
            $orig_recipients = [];
        }

        $_recipients = [];
        if (count($orig_recipients) > 0) {
            $_recipients = $members->getArrayList(
                ids: array_keys($orig_recipients),
                parent: true
            );
        }
        $this->setRecipients($_recipients !== false ? $_recipients : []);
        $this->subject = $rs->mailing_subject;
        $this->message = $rs->mailing_body;
        $this->html = $this->message != strip_tags($this->message);
        if ($rs->mailing_sender_name !== null || $rs->mailing_sender_address !== null) {
            $this->setStoredSender(
                $rs->mailing_sender_name,
                $rs->mailing_sender_address
            );
        }
        //if mailing has already been sent, generate a new id and copy attachments
        if ($rs->mailing_sent && $new) {
            $this->generateNewId();
            $this->copyAttachments((int)$rs->mailing_id);
        } else {
            $this->tmp_path = null;
            $this->id = (int)$rs->mailing_id;
            if (!$this->attachments) {
                $this->loadAttachments();
            }
            $this->history_id = (int)$rs->mailing_id;
            //a copy of a sent mailing is private, until its author says otherwise
            $this->public = (bool)$rs->mailing_public;
        }
        return true;
    }

    /**
     * Copy attachments from another mailing
     *
     * @param int $id Original mailing id
     */
    private function copyAttachments(int $id): void
    {
        $source_dir = GALETTE_ATTACHMENTS_PATH . $id . '/';
        $dest_dir = GALETTE_ATTACHMENTS_PATH . $this->id . '/';

        if (file_exists($source_dir)) {
            if (file_exists($dest_dir)) {
                throw new \RuntimeException(
                    str_replace(
                        '%s',
                        (string)$this->id,
                        'Attachments directory already exists for mailing %s!'
                    )
                );
            } else {
                //create directory
                mkdir($dest_dir);
                //copy attachments from source mailing and populate attachments
                $this->attachments = [];
                $files = glob($source_dir . '*.*');
                foreach ($files as $file) {
                    $f = new File($source_dir);
                    $f->setFileName(str_replace($source_dir, '', $file));
                    $f->copyTo($dest_dir);
                    $this->attachments[] = $f;
                }
            }
        } else {
            Analog::log(
                'No attachments in source directory',
                Analog::DEBUG
            );
        }
    }

    /**
     * Apply final header to email and send it :-)
     */
    public function send(): int
    {
        $m = [];
        foreach ($this->mrecipients as $recipient) {
            foreach ($recipient->getValidEmails() as $email) {
                $m[$email] = $recipient->name;
            }
        }
        parent::setRecipients($m);
        return parent::send();
    }

    /**
     * Count the addresses the mailing is sent to: a member may be reached at several, or share one
     */
    public function countAddresses(): int
    {
        $addresses = [];
        foreach ($this->mrecipients as $recipient) {
            foreach ($recipient->getValidEmails() as $email) {
                $addresses[$email] = true;
            }
        }
        return count($addresses);
    }

    /**
     * Set mailing recipients
     *
     * Members are kept as recipients, not as members themselves, so that the
     * mailing can be stored in session.
     *
     * @param array<int, Adherent|MailingRecipient> $members Members or recipients
     *
     * @return bool
     * FIXME: same name as parent method, but different arguments
     */
    public function setRecipients(array $members): bool //@phpstan-ignore method.childParameterType (see FIXME)
    {
        $m = [];
        $this->mrecipients = [];
        $this->unreachables = [];

        foreach ($members as $member) {
            $recipient = $member instanceof Adherent ? MailingRecipient::fromMember($member) : $member;

            if ($recipient->isReachable()) {
                if (!in_array($recipient, $this->mrecipients)) {
                    $this->mrecipients[] = $recipient;
                }
                foreach ($recipient->getValidEmails() as $email) {
                    $m[$email] = $recipient->name;
                }
            } elseif (!in_array($recipient, $this->unreachables)) {
                $this->unreachables[] = $recipient;
            }
        }
        return parent::setRecipients($m);
    }

    /**
     * Store mailing attachments
     *
     * @param UploadedFileInterface $file Uploaded file
     *
     * @return true|int error code
     */
    public function storeFile(UploadedFileInterface $file): bool|int
    {
        $tmp_path = $this->tmp_path ?? $this->generateTmpPath();

        if (!file_exists($tmp_path)) {
            //directory does not exist, create it
            mkdir($tmp_path);
        }

        if (!is_dir($tmp_path)) {
            throw new \RuntimeException(
                $tmp_path . ' should be a directory!'
            );
        }

        //store files
        $attachment = new File(
            $tmp_path,
            extensions: $this->allowed_extensions,
            maxlength: $this->maxlength
        );
        $res = $attachment->storeFile($file);
        if ($res < 0) {
            return $res;
        } else {
            $this->attachments[] = $attachment;
        }

        return true;
    }

    /**
     * Move attachments with final id once mailing has been stored
     *
     * @param int $id Mailing history id
     */
    public function moveAttachments(int $id): void
    {
        if (
            isset($this->tmp_path)
            && trim($this->tmp_path) !== ''
            && count($this->attachments) > 0
        ) {
            foreach ($this->attachments as &$attachment) {
                $old_path = $attachment->getDestDir() . $attachment->getFileName();
                $new_path = GALETTE_ATTACHMENTS_PATH . $id . '/'
                    . $attachment->getFileName();
                if (!file_exists(GALETTE_ATTACHMENTS_PATH . $id)) {
                    mkdir(GALETTE_ATTACHMENTS_PATH . $id);
                }
                rename($old_path, $new_path);
                $attachment->setDestDir(GALETTE_ATTACHMENTS_PATH);
            }
            rmdir($this->tmp_path);
            $this->tmp_path = null;
        }
    }

    /**
     * Remove specified attachment
     *
     * @param string $name Filename
     */
    public function removeAttachment(string $name): void
    {
        $to_remove = null;
        if (
            isset($this->tmp_path)
            && trim($this->tmp_path) !== ''
            && file_exists($this->tmp_path)
        ) {
            $to_remove = $this->tmp_path;
        } elseif (file_exists(GALETTE_ATTACHMENTS_PATH . $this->id)) {
            $to_remove = GALETTE_ATTACHMENTS_PATH . $this->id;
        }

        if ($to_remove === null) {
            throw new \RuntimeException(
                'Unable to get attachments path!'
            );
        }

        $to_remove .= '/' . $name;

        if (!$this->attachments) {
            $this->loadAttachments();
        }

        if (!file_exists($to_remove)) {
            Analog::log(
                sprintf(
                    'File %1$s does not exists and cannot be removed!',
                    $name
                ),
                Analog::WARNING
            );
            return;
        }

        $i = 0;
        foreach ($this->attachments as $att) {
            if ($att->getFileName() == $name) {
                unset($this->attachments[$i]);
                unlink($to_remove);
                break;
            }
            $i++;
        }
    }

    /**
     * Remove mailing attachments
     *
     * @param bool $temp Remove only temporary attachments,
     *                   to avoid history breaking
     */
    public function removeAttachments(bool $temp = false): bool
    {
        $to_remove = null;
        if (
            isset($this->tmp_path)
            && trim($this->tmp_path) !== ''
            && file_exists($this->tmp_path)
        ) {
            $to_remove = $this->tmp_path;
        } elseif (file_exists(GALETTE_ATTACHMENTS_PATH . $this->id)) {
            if ($temp === true) {
                Analog::log(
                    'Remove temporary attachments of mailing #' . $this->id . ': attachments are stored, kept',
                    Analog::INFO
                );
                return false;
            }
            $to_remove = GALETTE_ATTACHMENTS_PATH . $this->id;
        }

        if ($to_remove !== null) {
            self::removeDirectory($to_remove);
        }
        return true;
    }

    /**
     * Remove attachments of a mailing stored in history
     *
     * @param int $id Mailing history identifier
     */
    public static function removeStoredAttachments(int $id): void
    {
        $dir = GALETTE_ATTACHMENTS_PATH . $id;
        if (file_exists($dir)) {
            self::removeDirectory($dir);
        }
    }

    /**
     * Remove a directory and its contents
     *
     * @param string $dir Directory to remove
     */
    private static function removeDirectory(string $dir): void
    {
        $rdi = new \RecursiveDirectoryIterator(
            $dir,
            \FilesystemIterator::SKIP_DOTS
        );
        $contents = new \RecursiveIteratorIterator(
            $rdi,
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($contents as $path) {
            if ($path->isFile()) {
                unlink($path->getPathname());
            } else {
                rmdir($path->getPathname());
            }
        }
        rmdir($dir);
    }

    /**
     * Does mailing already exists in history?
     */
    public function existsInHistory(): bool
    {
        return isset($this->history_id);
    }

    /**
     * Global getter method
     *
     * @param string $name name of the property we want to retrieve
     *
     * @return mixed the called property
     */
    public function __get(string $name): mixed
    {
        $forbidden = ['ordered'];
        if (!in_array($name, $forbidden)) {
            switch ($name) {
                case 'alt_message':
                    return $this->getTextMessage();
                case 'step':
                    return $this->current_step;
                case 'subject':
                    return $this->getSubject();
                case 'message':
                    return $this->getMessage();
                case 'wrapped_message':
                    return $this->getWrappedMessage();
                case 'html':
                    return $this->isHTML();
                case 'mail':
                    return $this->getPhpMailer();
                case 'errors':
                    return $this->getErrors();
                case 'recipients':
                    return $this->mrecipients;
                case 'tmp_path':
                    if (isset($this->tmp_path) && trim($this->tmp_path) !== '') {
                        return $this->tmp_path;
                    } else {
                        //no attachments
                        return false;
                    }
                    // no break
                case 'attachments':
                    return $this->attachments;
                case 'sender_name':
                    return $this->getSenderName();
                case 'sender_address':
                    return $this->getSenderAddress();
                case 'history_id':
                case 'public':
                    return $this->$name;
                default:
                    Analog::log(
                        '[' . static::class . 'Trying to get ' . $name,
                        Analog::DEBUG
                    );
                    return $this->$name;
            }
        } else {
            Analog::log(
                '[' . static::class . '] Unable to get ' . $name,
                Analog::ERROR
            );
            return false;
        }
    }

    /**
     * Global isset method
     * Required for twig to access properties via __get
     *
     * @param string $name name of the property we want to retrieve
     */
    public function __isset(string $name): bool
    {
        $forbidden = ['ordered'];
        if (!in_array($name, $forbidden)) {
            return match ($name) {
                'alt_message', 'step', 'subject', 'message', 'wrapped_message', 'html', 'mail', 'errors', 'recipients', 'tmp_path', 'attachments', 'sender_name', 'sender_address', 'public' => true,
                default => isset($this->$name),
            };
        }

        return false;
    }

    /**
     * Global setter method
     *
     * @param string $name  name of the property we want to assign a value to
     * @param mixed  $value a relevant value for the property
     */
    public function __set(string $name, mixed $value): void
    {
        switch ($name) {
            case 'subject':
                $this->setSubject($value);
                break;
            case 'message':
                //an HTML mailing is previewed with |raw: what is kept has to
                //be safe to render
                $this->setMessage(Html::clean((string)$value));
                break;
            case 'html':
                if (is_bool($value)) {
                    $this->isHTML($value);
                } else {
                    Analog::log(
                        '[' . static::class . '] Value for field `' . $name
                        . '` should be boolean - (' . gettype($value) . ')'
                        . $value . ' given',
                        Analog::WARNING
                    );
                }
                break;
            case 'public':
                $this->public = (bool)$value;
                break;
            case 'current_step':
                if (
                    is_int($value)
                    && ($value == self::STEP_START
                    || $value == self::STEP_PREVIEW
                    || $value == self::STEP_SEND
                    || $value == self::STEP_SENT)
                ) {
                    $this->current_step = $value;
                } else {
                    Analog::log(
                        '[' . static::class . '] Value for field `' . $name
                        . '` should be integer and know - (' . gettype($value) . ')'
                        . $value . ' given',
                        Analog::WARNING
                    );
                }
                break;
            case 'id':
                $this->id = $value;
                break;
            default:
                Analog::log(
                    '[' . static::class . '] Unable to set property `' . $name . '`',
                    Analog::WARNING
                );
        }
    }
}
