<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Galette\Debug\DebugBar;
use Slim\Routing\RouteParser;
use Galette\IO\File;
use Galette\Util\Html;
use PHPMailer\PHPMailer\SMTP;
use Throwable;
use Analog\Analog;
use Analog\Logger;
use Closure;
use PHPMailer\PHPMailer\PHPMailer;

use function Safe\ini_get;
use function Safe\preg_match;

/**
 * Generic email for Galette
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class GaletteMail
{
    public const int MAIL_ERROR = 0;
    public const int MAIL_SENT = 1;
    /** Some of the messages a batched sending is made of have left, not all */
    public const int MAIL_PARTIAL = 2;

    public const int METHOD_DISABLED = 0;
    public const int METHOD_PHPMAIL = 1;
    public const int METHOD_SMTP = 2;
    //value 3 (former METHOD_QMAIL) is no longer used, do not reuse it
    //value 4 (former METHOD_GMAIL) is no longer used, do not reuse it
    public const int METHOD_SENDMAIL = 5;

    /** Timeout, in seconds, a connection test is given */
    public const int CONNECTION_TIMEOUT = 10;

    private readonly string $sender_name;
    private readonly string $sender_address;
    /** Sender stored in database */
    private ?string $db_sender_name = null;
    /** Sender mail stored in database */
    private ?string $db_sender_address = null;

    private string $subject;
    private string $message;
    private bool $html = false;
    private int $word_wrap = 70;
    private int $timeout = 300;

    /** @var array<int, string> */
    private array $errors = [];
    /** @var array<string, string> */
    private array $recipients = [];
    /** @var array<string, string> Recipients a message has actually left for */
    private array $sent_recipients = [];

    private PHPMailer $mail;
    /** @var array<int,File> */
    protected array $attachments = [];

    /** Is the sending quota already handled by the caller? */
    private bool $quota_managed = false;

    /**
     * Has the current request been sent by a logged in user?
     *
     * Without the Galette base URL, links in mails are built on the Host
     * header of the request, which is whatever its sender chose. Only a
     * logged in user is trusted with that: anonymous requests send nothing
     * until the URL is set.
     */
    private static bool $trusted_request = false;

    /**
     * Creates the PHPMailer instances, when set
     *
     * Mails are built deep inside mailings, queues and reminders; tests use
     * it to get a double that does not actually send anything.
     */
    private static ?Closure $mailer_factory = null;

    /**
     * Constructor
     *
     * @param Preferences   $preferences Preferences instance
     * @param I18n          $i18n        I18n instance
     * @param RouteParser   $routeparser Route parser, for links in the signature
     * @param Db            $zdb         Database instance
     * @param ObjectFactory $factory     Objects factory
     */
    public function __construct(
        protected readonly Preferences $preferences,
        protected readonly I18n $i18n,
        protected readonly RouteParser $routeparser,
        protected readonly Db $zdb,
        protected readonly ObjectFactory $factory
    ) {
        $this->sender_name = $preferences->pref_email_nom;
        $this->sender_address = $preferences->pref_email;
        if (!$this->preferences->pref_bool_wrap_mails) {
            $this->word_wrap = 0;
        }
    }

    /**
     * Set the factory that creates PHPMailer instances, null to restore default
     *
     * For tests only, see createMailer().
     *
     * @param ?Closure(): PHPMailer $factory Factory
     */
    public static function setMailerFactory(?Closure $factory): void
    {
        self::$mailer_factory = $factory;
    }

    /**
     * Create the underlying PHPMailer instance.
     * Extracted as a seam so tests can inject a double that does not
     * actually send anything.
     */
    protected function createMailer(): PHPMailer
    {
        if (self::$mailer_factory !== null) {
            return (self::$mailer_factory)();
        }
        return new PHPMailer();
    }

    /**
     * Initialize PHPMailer
     */
    private function initMailer(): void
    {
        $this->mail = $this->createMailer();
        $this->mail->Timeout = $this->timeout;

        switch ($this->preferences->pref_mail_method) {
            case self::METHOD_SMTP:
                $this->configureSmtp();
                break;
            case self::METHOD_SENDMAIL:
                // telling the class to use Sendmail transport
                $this->mail->IsSendmail();
                break;
        }

        $this->mail->CharSet = 'UTF-8';
        $this->mail->SetLanguage($this->i18n->getAbbrev());

        if ($this->word_wrap > 0) {
            $this->mail->WordWrap = $this->word_wrap;
        }
    }

    /**
     * Configure PHPMailer to send emails using a SMTP server
     */
    private function configureSmtp(): void
    {
        //if we want to send emails using a smtp server
        $this->mail->IsSMTP();
        // enables SMTP debug information
        if (Galette::isDebugEnabled()) {
            $this->mail->SMTPDebug = SMTP::DEBUG_CONNECTION;
            //cannot use a callable here; this prevents class to be serialized
            //see https://bugs.galette.eu/issues/1468
            //a PSR-3 logger holds no closure, and brings the SMTP
            //exchange to Galette logs; credentials are kept hidden
            //below SMTP::DEBUG_LOWLEVEL
            $this->mail->Debugoutput = new Logger();
        }

        $this->mail->Host = $this->preferences->pref_mail_smtp_host;
        $this->mail->SMTPAuth = $this->preferences->pref_mail_smtp_auth;

        if (!$this->preferences->pref_mail_smtp_secure || $this->preferences->pref_mail_allow_unsecure) {
            //Allow "unsecure" SMTP connections if user has asked fot it or
            //if user did not request TLS explicitly
            $this->mail->SMTPOptions = [
                'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'allow_self_signed' => true
                ]
            ];
        }

        if ($this->preferences->pref_mail_smtp_port) {
            // set the SMTP port for the SMTP server
            $this->mail->Port = $this->preferences->pref_mail_smtp_port;
        } else {
            $this->mail->Port = $this->preferences->pref_mail_smtp_secure ? 587 : 25;
            Analog::log(
                sprintf(
                    '[%1$s]No SMTP port provided. Switch to default (%2$s).',
                    static::class,
                    $this->mail->Port
                ),
                Analog::INFO
            );
        }

        if ($this->preferences->pref_mail_smtp_secure && $this->mail->Port == 465) {
            $this->mail->SMTPSecure = "ssl";
        } elseif ($this->preferences->pref_mail_smtp_secure && $this->mail->Port == 587) {
            $this->mail->SMTPSecure = "tls";
        }

        // SMTP account username
        $this->mail->Username   = $this->preferences->pref_mail_smtp_user;
        // SMTP account password
        $this->mail->Password   = ProvidedSecret::get(ProvidedSecret::SMTP_PASSWORD)
            ?? $this->preferences->pref_mail_smtp_password;
        //keep the SMTP connection open across messages (mailing batches)
        $this->mail->SMTPKeepAlive = (bool)$this->preferences->pref_mail_smtp_keepalive;
    }

    /**
     * Sets the recipients
     * For mailing convenience; all recipients will be added as BCC,
     * regular recipient will be the sender.
     *
     * @param array<string, string> $recipients Array (mail=>name) of all recipients
     */
    public function setRecipients(array $recipients): bool
    {
        $res = true;

        if (!isset($this->mail)) {
            $this->initMailer();
        }

        $this->mail->ClearBCCs();
        if ($recipients !== []) {
            $this->recipients = [];
            foreach ($recipients as $mail => $name) {
                if (self::isValidEmail($mail)) {
                    $this->recipients[$mail] = $name;
                    $this->mail->AddBCC($mail, $name);
                } else {
                    //one of addresses is not valid:
                    //- set $res to false
                    //- clear BCCs
                    //- log an INFO
                    $res = false;
                    Analog::log(
                        '[' . static::class
                        . '] One of recipients address is not valid.',
                        Analog::INFO
                    );
                    $this->mail->ClearBCCs();
                    break;
                }
            }
        }

        return $res;
    }

    /**
     * Apply final header to email and send it :-)
     *
     * @return int GaletteMail::MAIL_SENT, GaletteMail::MAIL_ERROR, or
     *             GaletteMail::MAIL_PARTIAL when a batched sending only
     *             partly left (see getSentRecipients)
     */
    public function send(): int
    {
        //reinit errors array
        $this->errors = [];
        $this->sent_recipients = [];

        if (!$this->isSendingAllowed()) {
            return self::MAIL_ERROR;
        }

        if (!$this->checkQuota()) {
            return self::MAIL_ERROR;
        }

        //when a batch size is set and there are more recipients than
        //this size, split the mailing into several messages
        $batch_size = (int)$this->preferences->pref_mail_batch_size;
        if ($batch_size > 0 && count($this->recipients) > $batch_size) {
            return $this->sendBatched(
                $batch_size,
                (int)$this->preferences->pref_mail_batch_delay
            );
        }

        $this->prepareMessage();

        //set at least on real recipient (not bcc)
        if (count($this->recipients) === 1) {
            //there is only one recipient, clean bcc and readd as simple recipient
            $this->mail->ClearBCCs();
            $this->mail->AddAddress(
                key($this->recipients),
                current($this->recipients)
            );
        } else {
            //we're sending a mailing. Set main recipient to sender
            $this->mail->AddAddress(
                $this->getSenderAddress(),
                $this->getSenderName()
            );
        }

        try {
            //let's send the email
            $sent = $this->mail->Send();
            DebugBar::addMail($this->mail, $sent);
            if (!$sent) {
                $this->errors[] = $this->mail->ErrorInfo;
                Analog::log(
                    'An error occurred sending email to: '
                    . implode(', ', array_keys($this->recipients))
                    . "\n" . $this->mail->ErrorInfo,
                    Analog::INFO
                );
                $this->releaseMailer();
                return self::MAIL_ERROR;
            } else {
                $txt = '';
                foreach ($this->recipients as $k => $v) {
                    $txt .= $v . ' (' . $k . '), ';
                }
                Analog::log(
                    'An email has been sent to: ' . $txt,
                    Analog::INFO
                );
                $this->sent_recipients = $this->recipients;
                $this->recordQuota($this->recipients);
                $this->releaseMailer();
                return self::MAIL_SENT;
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Error sending message', Analog::ERROR);
            $this->errors[] = $e->getMessage();
            $this->releaseMailer();
            return self::MAIL_ERROR;
        }
    }

    /**
     * Can a message leave at all?
     *
     * A disabled method sets no transport up, and PHPMailer would then fall
     * back to PHP mail(): callers are not trusted to have checked. A demo
     * hands its credentials to everyone, members addresses included, so it
     * never sends anything, whatever its preferences say.
     */
    private function isSendingAllowed(): bool
    {
        if (Galette::isDemo()) {
            Analog::log(
                '[' . static::class . '] Email not sent: application runs under demo mode.',
                Analog::INFO
            );
            $this->errors[] = _T("Application runs under demo mode. This functionnality is not enabled, sorry.");
            return false;
        }

        if ($this->preferences->pref_mail_method <= self::METHOD_DISABLED) {
            Analog::log(
                '[' . static::class . '] Email not sent: emailing has been disabled in the preferences.',
                Analog::INFO
            );
            $this->errors[] = _T("Emailing has been disabled in the preferences.");
            return false;
        }

        if (!self::canBuildLinks($this->preferences)) {
            Analog::log(
                '[' . static::class . '] Email not sent: Galette base URL is not set and the request is anonymous.',
                Analog::WARNING
            );
            $this->errors[] = _T("Email cannot be sent. Please contact an administrator.");
            return false;
        }

        return true;
    }

    /**
     * Trust the Host header of the current request to build links in mails
     *
     * Called once the user is known to be logged in; the test suite calls it
     * as well, since it sends mails without going through any middleware.
     *
     * @param bool $trusted Whether the current request is trusted
     */
    public static function trustRequest(bool $trusted = true): void
    {
        self::$trusted_request = $trusted;
    }

    /**
     * Can mails sent during the current request carry links to Galette?
     *
     * @param Preferences $preferences Preferences instance
     */
    public static function canBuildLinks(Preferences $preferences): bool
    {
        return self::$trusted_request || $preferences->hasConfiguredURL();
    }

    /**
     * Check the configured transport can be reached, without sending anything
     *
     * Setting a mail server up takes several tries, and each one of them used
     * to cost a real message. Errors, when there are any, are available from
     * getErrors().
     */
    public function testConnection(): bool
    {
        $this->errors = [];

        if ($this->preferences->pref_mail_method <= self::METHOD_DISABLED) {
            $this->errors[] = _T("Emailing has been disabled in the preferences.");
            return false;
        }

        $mailer = $this->getPhpMailer();
        //someone is waiting in front of the page; do not hold it for the five
        //minutes a real transfer is allowed to take
        $mailer->Timeout = self::CONNECTION_TIMEOUT;

        $connected = match ($this->preferences->pref_mail_method) {
            self::METHOD_SMTP => $this->connectSmtp($mailer),
            self::METHOD_SENDMAIL => $this->checkSendmailBinary($mailer),
            self::METHOD_PHPMAIL => $this->checkPhpMail(),
            default => $this->unknownMethod()
        };

        $this->releaseMailer();

        return $connected;
    }

    /**
     * Report a sending method this version knows nothing about
     */
    private function unknownMethod(): bool
    {
        $this->errors[] = sprintf(
            _T("Unknown emailing method '%s'."),
            (string)$this->preferences->pref_mail_method
        );

        return false;
    }

    /**
     * Open then close an SMTP session
     *
     * smtpConnect() also authenticates when SMTPAuth is on, so credentials and
     * TLS are really exercised, not just the socket.
     *
     * @param PHPMailer $mailer Mailer the transport has been set up on
     */
    private function connectSmtp(PHPMailer $mailer): bool
    {
        try {
            if (!$mailer->smtpConnect()) {
                //smtpConnect() does not fill ErrorInfo; the SMTP session holds
                //the only account of what went wrong
                $this->errors[] = $this->smtpErrorMessage($mailer->getSMTPInstance()->getError());
                return false;
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot connect to SMTP server', Analog::WARNING);
            $this->errors[] = $e->getMessage();
            return false;
        }

        $mailer->smtpClose();
        return true;
    }

    /**
     * Turn an SMTP error into something an administrator can act on
     *
     * @param array<string, string> $error Error as reported by the SMTP session
     */
    private function smtpErrorMessage(array $error): string
    {
        $reason = $error['error'] ?? '';
        if ($reason === '') {
            return _T("Unable to reach the SMTP server.");
        }

        //what the server, or the socket, had to say about it
        $details = array_filter([
            $error['detail'] ?? '',
            $error['smtp_code_ex'] ?? ''
        ]);

        if ($details === []) {
            return $reason;
        }

        return $reason . ': ' . implode(' ', $details);
    }

    /**
     * Check the sendmail binary can be run
     *
     * @param PHPMailer $mailer Mailer the transport has been set up on
     */
    private function checkSendmailBinary(PHPMailer $mailer): bool
    {
        //isSendmail() has already resolved the path and dropped the
        //arguments it may carry
        if (!is_executable($mailer->Sendmail)) {
            $this->errors[] = sprintf(
                _T("'%s' does not exist, or cannot be run."),
                $mailer->Sendmail
            );
            return false;
        }

        return true;
    }

    /**
     * Check PHP is able to hand a message over on its own
     */
    private function checkPhpMail(): bool
    {
        if (!function_exists('mail')) {
            $this->errors[] = _T("The PHP mail() function is not available on this server.");
            return false;
        }

        if (DIRECTORY_SEPARATOR !== '\\' && ini_get('sendmail_path') === '') {
            $this->errors[] = _T("PHP 'sendmail_path' directive is empty; mail() has nothing to hand messages to.");
            return false;
        }

        return true;
    }

    /**
     * Prepare the message (sender, reply-to, body, signature and attachments).
     * Recipients are *not* set here; they are handled by the caller so the
     * message can be reused across several batches.
     */
    private function prepareMessage(): void
    {
        if (!isset($this->mail)) {
            $this->initMailer();
        }

        //set sender
        $this->mail->SetFrom(
            $this->getSenderAddress(),
            $this->getSenderName()
        );
        // Add a Reply-To field in the email headers.
        // Fix bug #6654.
        if ($this->preferences->pref_email_reply_to) {
            $this->mail->AddReplyTo($this->preferences->pref_email_reply_to);
        } else {
            $this->mail->AddReplyTo($this->getSenderAddress());
        }

        if ($this->html) {
            //the email is html :(
            $this->mail->AltBody = $this->getTextMessage();
            $this->mail->IsHTML(isHtml: true);
        } else {
            //the email is plaintext :)
            $this->mail->AltBody = '';
            $this->mail->IsHTML(isHtml: false);
        }

        $this->mail->Subject = $this->subject;
        $this->mail->Body = $this->message;

        $signature = $this->preferences->getMailSignature($this->mail, $this->routeparser);
        if ($signature != '') {
            if ($this->html) {
                //we are sending HTML message
                //apply email sign to text version
                $this->mail->AltBody .= $this->preferences->getMailSignature($this->mail, $this->routeparser, as_text: true);
                //then apply email sign to HTML version
                $sign_style = 'color:grey;border-top:1px solid #ccc;margin-top:2em';
                $hsign = '<div style="' . $sign_style . '">'
                    . nl2br($signature) . '</div>';
                $this->mail->Body .= $hsign;
            } else {
                $this->mail->Body .= $this->preferences->getMailSignature($this->mail, $this->routeparser, as_text: true);
            }
        }

        //join attachments
        if (count($this->attachments) > 0) {
            foreach ($this->attachments as $attachment) {
                $this->mail->AddAttachment(
                    $attachment->getDestDir() . $attachment->getFileName()
                );
            }
        }
    }

    /**
     * Send the message to recipients in batches, reusing the SMTP connection.
     *
     * All recipients are added as BCC and split into chunks of at most
     * $batch_size addresses per message, with an optional delay between two
     * messages. This helps comply with mail servers that restrict the number
     * of recipients per message or the sending rate.
     *
     * @param positive-int $batch_size Maximum number of recipients (BCC) per message
     * @param int          $delay      Delay, in seconds, between two messages
     *
     * @return int GaletteMail::MAIL_SENT if every batch has been sent,
     *             GaletteMail::MAIL_PARTIAL if only some of them have,
     *             GaletteMail::MAIL_ERROR if none of them left
     */
    private function sendBatched(int $batch_size, int $delay): int
    {
        $this->prepareMessage();

        //mailing: the main recipient is always the sender, members stay in BCC
        $this->mail->ClearAddresses();
        $this->mail->AddAddress(
            $this->getSenderAddress(),
            $this->getSenderName()
        );

        $has_error = false;
        $chunks = array_chunk($this->recipients, $batch_size, preserve_keys: true);
        $nb_chunks = count($chunks);

        foreach ($chunks as $i => $chunk) {
            $this->mail->ClearBCCs();
            foreach ($chunk as $address => $name) {
                $this->mail->AddBCC($address, $name);
            }

            try {
                $sent = $this->mail->Send();
                DebugBar::addMail($this->mail, $sent);
                if (!$sent) {
                    $has_error = true;
                    $this->errors[] = $this->mail->ErrorInfo;
                    Analog::log(
                        'An error occurred sending mailing batch to: '
                        . implode(', ', array_keys($chunk))
                        . "\n" . $this->mail->ErrorInfo,
                        Analog::INFO
                    );
                } else {
                    Analog::log(
                        'A mailing batch has been sent to '
                        . count($chunk) . ' recipient(s).',
                        Analog::INFO
                    );
                    $this->sent_recipients += $chunk;
                    $this->recordQuota($chunk);
                }
            } catch (Throwable $e) {
                $has_error = true;
                $this->errors[] = $e->getMessage();
                Logs::exception($e, 'Error sending mailing batch', Analog::ERROR);
            }

            //pause between two messages, but not after the last one
            if ($delay > 0 && $i < $nb_chunks - 1) {
                sleep($delay);
            }
        }

        $this->releaseMailer();

        if (!$has_error) {
            return self::MAIL_SENT;
        }

        //what already left cannot be taken back: say so, so the caller does
        //not offer to send the whole thing again
        return count($this->sent_recipients) > 0
            ? self::MAIL_PARTIAL
            : self::MAIL_ERROR;
    }

    /**
     * Recipients the last send() actually delivered to.
     *
     * Only a batched sending can be partial; for any other message this is
     * either every recipient, or none of them.
     *
     * @return array<string, string> Recipients, as email => name
     */
    public function getSentRecipients(): array
    {
        return $this->sent_recipients;
    }

    /**
     * Tell this message its sending is already accounted for.
     *
     * Messages drained from the mailing queue have been counted, and allowed,
     * by the queue itself: they must neither be checked against the quota
     * twice nor recorded twice.
     *
     * @param bool $managed Whether the caller handles the quota
     */
    public function setQuotaManaged(bool $managed = true): self
    {
        $this->quota_managed = $managed;
        return $this;
    }

    /**
     * Get the quota bookkeeper for this message, if there is anything to book.
     *
     * Returns null when the caller already handles the quota, when there is no
     * database at hand, or when no quota is configured at all - in which case
     * nothing is ever counted nor written.
     */
    private function quotaLedger(): ?MailingQueue
    {
        if ($this->quota_managed) {
            return null;
        }

        $queue = $this->factory->make(MailingQueue::class, ['zdb' => $this->zdb, 'preferences' => $this->preferences]);
        return $queue->mustQueue() ? $queue : null;
    }

    /**
     * Is there enough quota left to send this message right now?
     *
     * A direct sending cannot wait for the next window: either the whole
     * message fits in what is left, or it is not sent at all.
     */
    private function checkQuota(): bool
    {
        $queue = $this->quotaLedger();
        if ($queue === null) {
            return true;
        }

        $remaining = $queue->getRemainingQuota();
        $required = count($this->recipients);
        if ($remaining === null || $remaining >= $required) {
            return true;
        }

        $this->errors[] = _T("Sending quota has been reached, message has not been sent.");
        Analog::log(
            'Sending quota reached (' . $remaining . ' left, ' . $required
            . ' required), message to ' . implode(', ', array_keys($this->recipients))
            . ' has not been sent.',
            Analog::WARNING
        );
        return false;
    }

    /**
     * Record recipients that have just been sent against the quota.
     *
     * @param array<string, string> $recipients Recipients, as email => name
     */
    private function recordQuota(array $recipients): void
    {
        $this->quotaLedger()?->recordDirect($recipients);
    }

    /**
     * Check if an email address is valid
     *
     * @param string $address the email address to check
     */
    public static function isValidEmail(string $address): bool
    {
        $valid = PHPMailer::ValidateAddress($address);
        if (!$valid) {
            Analog::log(
                '[GaletteMail] Address `' . $address . '` is not valid ',
                Analog::DEBUG
            );
        }
        return $valid;
    }

    /**
     * Check if a string is a URL
     *
     * @param string $url the URL to check
     */
    public static function isUrl(string $url): bool
    {
        $valid = preg_match(
            '|^http(s)?://\[?[a-z0-9-]+(.[a-z0-9-]+)*\]?(:\d+)?(/.*)?$|i',
            $url
        );
        if (!$valid) {
            Analog::log(
                '[GaletteMail] `' . $url . '` is not an url',
                Analog::DEBUG
            );
            return false;
        }
        return true;
    }

    /**
     * Get AltText for HTML emails
     *
     * @return string current message in plaintext format
     */
    protected function getTextMessage(): string
    {
        return Html::convertToText($this->message);
    }

    /**
     * Retrieve PHPMailer main object
     *
     * @return PHPMailer object
     */
    protected function getPhpMailer(): PHPMailer
    {
        if (!isset($this->mail)) {
            $this->initMailer();
        }

        return $this->mail;
    }

    /**
     * Is the email HTML formatted?
     *
     * @param ?bool $set The value to set
     */
    public function isHTML(?bool $set = null): bool
    {
        if (is_bool($set)) {
            $this->html = $set;
        }
        return $this->html;
    }

    /**
     * Get sender in the format "Name <address>"
     *
     * @param bool $stored Get sender stored in database, falls back to the one from preferences if none
     */
    public function getSender(bool $stored = false): string
    {
        return sprintf(
            '%s <%s>',
            ($stored ? $this->db_sender_name : null) ?? $this->sender_name,
            ($stored ? $this->db_sender_address : null) ?? $this->sender_address
        );
    }

    /**
     * Get sender name
     */
    public function getSenderName(): string
    {
        return $this->sender_name;
    }

    /**
     * Let the PHPMailer instance go
     *
     * Preferences keep a reference to it for the signature replacements, so it
     * outlives this object: close a kept alive SMTP connection now, while it
     * can still be logged, rather than when the request ends.
     */
    private function releaseMailer(): void
    {
        $this->mail->smtpClose();
        unset($this->mail);
    }

    /**
     * Get sender address
     */
    public function getSenderAddress(): string
    {
        return $this->sender_address;
    }

    /**
     * Get the subject
     *
     * @return string The subject
     */
    public function getSubject(): string
    {
        return $this->subject ?? '';
    }

    /**
     * Retrieve errors
     *
     * @return array<int,string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Get the message
     *
     * @return string The message
     */
    public function getMessage(): string
    {
        return $this->message ?? '';
    }

    /**
     * Get the message, wrapped
     *
     * @return string Wrapped message
     */
    public function getWrappedMessage(): string
    {
        if ($this->word_wrap > 0) {
            if (!isset($this->mail)) {
                $this->initMailer();
            }

            return $this->mail->wrapText(
                $this->message,
                $this->word_wrap
            );
        } else {
            return $this->message;
        }
    }

    /**
     * Sets the subject
     *
     * @param string $subject The subject
     */
    public function setSubject(string $subject): self
    {
        $this->subject = $subject;
        return $this;
    }

    /**
     * Sets the message
     *
     * @param string $message The message
     */
    public function setMessage(string $message): self
    {
        $this->message = $message;
        return $this;
    }

    /**
     * Sets the sender stored in database
     *
     * @param ?string $name    Sender name
     * @param ?string $address Sender address
     */
    public function setStoredSender(?string $name, ?string $address): self
    {
        $this->db_sender_name = $name;
        $this->db_sender_address = $address;
        return $this;
    }

    /**
     * Get sender stored along with a mailing, if any
     *
     * @return array{name: ?string, address: ?string}
     */
    public function getStoredSender(): array
    {
        return ['name' => $this->db_sender_name, 'address' => $this->db_sender_address];
    }

    /**
     * Set timeout on SMTP connexion
     *
     * @param int $timeout SMTP timeout
     */
    public function setTimeout(int $timeout): self
    {
        $this->timeout = $timeout;
        return $this;
    }
}
