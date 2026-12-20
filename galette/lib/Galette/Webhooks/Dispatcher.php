<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Webhooks;

use Analog\Analog;
use ArrayObject;
use Galette\Core\Db;
use Galette\Core\Logs;
use Galette\Core\Preferences;
use Galette\Entity\Webhook;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\RequestOptions;
use Laminas\Db\Sql\Expression;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Sends queued webhooks deliveries
 *
 * Several workers may run at once (cron, console, end of request): each row
 * is claimed with an update that only matches a pending row, as the mailing
 * queue does, so that a delivery is never sent twice concurrently.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Dispatcher
{
    public const int MAX_ATTEMPTS = 6;
    /** Delay before next attempt, in seconds, indexed by failed attempts count */
    public const array BACKOFF = [1 => 60, 2 => 300, 3 => 1800, 4 => 7200, 5 => 28800];
    /** How long a claim is honoured, in minutes */
    public const int CLAIM_TIMEOUT = 10;
    /** How long delivered and failed rows are kept, in days */
    public const int RETENTION_DAYS = 30;
    public const int BATCH_SIZE = 50;
    /** Stored response or error excerpt length */
    public const int EXCERPT_LENGTH = 1024;

    public const float TIMEOUT = 5.0;
    public const float CONNECT_TIMEOUT = 2.0;
    /** cURL options; a request giving its own replaces those of the client */
    private const array CURL_OPTIONS = [CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS];

    private readonly ClientInterface $client;

    /**
     * Constructor
     *
     * @param Db               $zdb    Database instance
     * @param ClockInterface   $clock  Clock
     * @param TargetGuard      $guard  Allowed target addresses
     * @param ?ClientInterface $client HTTP client, mainly for tests
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly ClockInterface $clock,
        private readonly TargetGuard $guard,
        ?ClientInterface $client = null
    ) {
        $this->client = $client ?? new Client([
            RequestOptions::TIMEOUT => self::TIMEOUT,
            RequestOptions::CONNECT_TIMEOUT => self::CONNECT_TIMEOUT,
            'curl' => self::CURL_OPTIONS,
        ]);
    }

    /**
     * Are webhooks enabled on this instance?
     *
     * Read from database rather than from the loaded preferences: a running
     * worker must stop as soon as they are disabled.
     */
    public function isEnabled(): bool
    {
        $select = $this->zdb->select(Preferences::TABLE);
        $select->columns(['val_pref'])->where(['nom_pref' => 'pref_webhooks_enabled'])->limit(1);
        $row = $this->zdb->execute($select)->current();
        //PostgreSQL stores a false boolean as "f"
        return $row !== null && !in_array((string)$row->val_pref, ['', '0', 'f'], strict: true);
    }

    /**
     * Send due deliveries
     *
     * @param int  $limit       Maximum number of deliveries to send
     * @param ?int $time_budget No new delivery is started once this many seconds have passed
     */
    public function process(int $limit = self::BATCH_SIZE, ?int $time_budget = null): DispatchReport
    {
        $deadline = $this->getDeadline($time_budget);
        $this->releaseStaleClaims();

        $select = $this->zdb->select(DeliveryQueue::TABLE, 'd');
        $select
            ->columns([DeliveryQueue::PK])
            ->join(
                ['w' => PREFIX_DB . Webhook::TABLE],
                'd.' . Webhook::PK . ' = w.' . Webhook::PK,
                []
            )
            ->where([
                'd.status' => DeliveryQueue::STATUS_PENDING,
                'w.active' => $this->zdb->boolValue(value: true),
            ])
            ->order(['d.next_attempt_at', 'd.' . DeliveryQueue::PK])
            ->limit($limit);
        $select->where->lessThanOrEqualTo('d.next_attempt_at', $this->now());

        $report = new DispatchReport();
        foreach ($this->zdb->execute($select) as $row) {
            if ($this->isPast($deadline)) {
                break;
            }
            $result = $this->deliver((int)$row->{DeliveryQueue::PK});
            if ($result !== null) {
                $report->add($result);
            }
        }

        $this->purge();
        return $report;
    }

    /**
     * Send given deliveries, if they are still pending
     *
     * @param array<int> $ids         Deliveries identifiers
     * @param ?int       $time_budget No new delivery is started once this many seconds have passed
     */
    public function processIds(array $ids, ?int $time_budget = null): DispatchReport
    {
        //without PHP-FPM nor cron, a delivery whose worker died would remain claimed, and could not be retried
        $this->releaseStaleClaims();
        $deadline = $this->getDeadline($time_budget);
        $report = new DispatchReport();
        foreach ($ids as $id) {
            if ($this->isPast($deadline)) {
                break;
            }
            $result = $this->deliver($id);
            if ($result !== null) {
                $report->add($result);
            }
        }

        //the only dispatch of instances without PHP-FPM nor cron
        $this->purge();
        return $report;
    }

    /**
     * Send a single delivery right away, whatever its status and schedule
     *
     * Used to retry a delivery or to send a test event from the webhook page.
     * Nothing is sent, nor changed, while webhooks are disabled.
     *
     * @param int $id Delivery identifier
     */
    public function sendNow(int $id): ?DeliveryResult
    {
        if (!$this->isEnabled()) {
            return null;
        }

        $update = $this->zdb->update(DeliveryQueue::TABLE);
        $update
            ->set([
                'status' => DeliveryQueue::STATUS_PENDING,
                'claimed_at' => null,
                'next_attempt_at' => $this->now(),
            ])
            ->where->equalTo(DeliveryQueue::PK, $id)
            ->notEqualTo('status', DeliveryQueue::STATUS_SENDING);
        $this->zdb->execute($update);
        return $this->deliver($id, scheduled: false);
    }

    /**
     * Claim and send a delivery
     *
     * @param int  $id        Delivery identifier
     * @param bool $scheduled Send only if due, to an active webhook
     *
     * @return ?DeliveryResult Null if not sent: another worker took it, it is not due, or webhooks are disabled
     */
    private function deliver(int $id, bool $scheduled = true): ?DeliveryResult
    {
        //checked before each delivery: no attempt is counted, all of them are kept for later
        if (!$this->isEnabled()) {
            return null;
        }

        $claim = $this->claim($id, $scheduled);
        if ($claim === null) {
            return null;
        }

        try {
            return $this->send($id, $claim);
        } catch (Throwable $e) {
            //a claimed delivery must never be left in sending state
            Logs::exception($e, sprintf('Webhook delivery #%1$d cannot be sent', $id));
            return $this->release($id, $claim, $e);
        }
    }

    /**
     * Send a claimed delivery
     *
     * @param int    $id    Delivery identifier
     * @param string $claim Claim date
     */
    private function send(int $id, string $claim): ?DeliveryResult
    {
        $row = $this->load($id);
        if ($row === null) {
            return null;
        }

        try {
            $webhook = new Webhook($this->zdb, (int)$row->{Webhook::PK});
        } catch (Throwable $e) {
            // no log: already logged by AbstractEntity::load(), and stored on the delivery
            return $this->markFailed(
                row: $row,
                claim: $claim,
                code: null,
                error: 'Webhook cannot be loaded: ' . $e->getMessage(),
                final: true
            );
        }

        if ((int)$row->access_level > $webhook->getAccessLevel()) {
            //access level has been lowered since: payload holds data the webhook must not get anymore
            return $this->markFailed(
                row: $row,
                claim: $claim,
                code: null,
                error: 'Webhook access level has been lowered since this notification was queued.',
                final: true
            );
        }

        $payload = (string)$row->payload;
        $timestamp = $this->clock->now()->getTimestamp();
        try {
            //checked at each attempt: the host may resolve elsewhere since the webhook has been stored
            $resolve = $this->guard->check($webhook->getUrl());
            $headers = (new Signer($webhook->getSecret()))->getHeaders((string)$row->message_id, $timestamp, $payload);
            $curl = self::CURL_OPTIONS;
            if ($resolve !== []) {
                $curl[CURLOPT_RESOLVE] = $resolve;
            }
            if (!$this->guard->allowsLocal()) {
                //a proxy resolves the host itself, the checked addresses would not be used;
                //an empty value disables proxies from environment variables as well
                $curl[CURLOPT_PROXY] = '';
            }
            $response = $this->client->request('POST', $webhook->getUrl(), [
                'curl' => $curl,
                RequestOptions::HEADERS => $headers + [
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'Galette/' . ltrim(GALETTE_VERSION, 'v'),
                ],
                RequestOptions::BODY => $payload,
                //only an excerpt of the answer is kept, see below
                RequestOptions::SINK => new ExcerptSink(self::EXCERPT_LENGTH),
                //a redirection could lead anywhere, including to non http targets
                RequestOptions::ALLOW_REDIRECTS => false,
                //error statuses are handled below, they are not exceptional
                RequestOptions::HTTP_ERRORS => false,
            ]);
        } catch (Throwable $e) {
            // no log: network errors, timeouts, a forbidden target and an invalid stored secret
            // are stored on the delivery, and shown on its deliveries page
            return $this->markFailed(row: $row, claim: $claim, code: null, error: $e->getMessage());
        }

        $code = $response->getStatusCode();
        if ($code >= 200 && $code < 300) {
            return $this->markDelivered($row, $claim, $code);
        }

        //only an excerpt of the answer is kept
        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $error = sprintf('HTTP %1$d: %2$s', $code, $body->read(self::EXCERPT_LENGTH));
        if ($code === 410) {
            //receiver asks not to be called anymore, as Standard Webhooks recommends
            try {
                if ($this->disable($webhook)) {
                    Analog::log(
                        sprintf(
                            'Webhook "%1$s" has been disabled, its receiver answered 410 Gone.',
                            $webhook->getName()
                        ),
                        Analog::WARNING
                    );
                }
            } catch (Throwable $e) {
                //the delivery is given up anyway
                Logs::exception($e, sprintf('Webhook "%1$s" cannot be disabled', $webhook->getName()));
            }
            return $this->markFailed(row: $row, claim: $claim, code: $code, error: $error, final: true);
        }
        return $this->markFailed(row: $row, claim: $claim, code: $code, error: $error);
    }

    /**
     * Disable a webhook whose receiver is gone
     *
     * Only the receiver that answered is disabled: settings changed meanwhile,
     * such as a new URL, are kept as they are.
     *
     * @param Webhook $webhook Webhook, as it was when the delivery was sent
     *
     * @return bool Whether webhook has been disabled
     */
    private function disable(Webhook $webhook): bool
    {
        $update = $this->zdb->update(Webhook::TABLE);
        $update
            ->set([
                'active' => $this->zdb->boolValue(value: false),
                'modification_date' => $this->now(),
            ])
            ->where([
                Webhook::PK => $webhook->getId(),
                'url' => $webhook->getUrl(),
                'secret' => $webhook->getStoredSecret(),
            ]);
        return $this->zdb->execute($update)->count() === 1;
    }

    /**
     * Record an unexpected failure of a claimed delivery
     *
     * Counted as a failed attempt; if even that cannot be stored, the delivery
     * is given up rather than sent again and again.
     *
     * @param int       $id    Delivery identifier
     * @param string    $claim Claim date
     * @param Throwable $e     Failure
     */
    private function release(int $id, string $claim, Throwable $e): ?DeliveryResult
    {
        try {
            $row = $this->load($id);
            if ($row !== null) {
                return $this->markFailed(
                    row: $row,
                    claim: $claim,
                    code: null,
                    error: 'Unexpected error: ' . $e->getMessage()
                );
            }
        } catch (Throwable $store_error) {
            Logs::exception($store_error, sprintf('Webhook delivery #%1$d failure cannot be stored', $id));
        }

        $error = 'Unexpected error, details are in Galette logs.';
        try {
            $update = $this->zdb->update(DeliveryQueue::TABLE);
            $update
                ->set([
                    'status' => DeliveryQueue::STATUS_FAILED,
                    'attempts' => new Expression('attempts + 1'),
                    'claimed_at' => null,
                    'next_attempt_at' => null,
                    //a delivery sent again is no longer delivered
                    'delivered_at' => null,
                    'last_attempt_at' => $this->now(),
                    'response_code' => null,
                    'last_error' => $error,
                ])
                ->where($this->getClaimWhere($id, $claim));
            if ($this->zdb->execute($update)->count() === 1) {
                return new DeliveryResult(
                    id: $id,
                    status: DeliveryQueue::STATUS_FAILED,
                    status_code: null,
                    error: $error
                );
            }
        } catch (Throwable $release_error) {
            Logs::exception($release_error, sprintf('Webhook delivery #%1$d cannot be released', $id));
        }
        return null;
    }

    /**
     * Take ownership of a pending delivery
     *
     * Deliveries are selected before being claimed: by then, another worker may
     * have sent one and scheduled its next attempt, or disabled its webhook.
     *
     * @param int  $id        Delivery identifier
     * @param bool $scheduled Claim only if due, for an active webhook
     *
     * @return ?string Claim date, identifying the claim; null if the delivery cannot be claimed
     */
    private function claim(int $id, bool $scheduled): ?string
    {
        $claim = $this->now();
        $update = $this->zdb->update(DeliveryQueue::TABLE);
        $update
            ->set(['status' => DeliveryQueue::STATUS_SENDING, 'claimed_at' => $claim])
            ->where([DeliveryQueue::PK => $id, 'status' => DeliveryQueue::STATUS_PENDING]);
        if ($scheduled) {
            $active = $this->zdb->select(Webhook::TABLE);
            $active
                ->columns([Webhook::PK])
                ->where(['active' => $this->zdb->boolValue(value: true)]);
            $update->where
                ->lessThanOrEqualTo('next_attempt_at', $this->now())
                ->in(Webhook::PK, $active);
        }
        return $this->zdb->execute($update)->count() === 1 ? $claim : null;
    }

    /**
     * Get condition matching a delivery as long as it is claimed by this worker
     *
     * A claim this worker took too long to complete may have been released and
     * taken by another worker: its outcome must not overwrite the other one.
     *
     * @param int    $id    Delivery identifier
     * @param string $claim Claim date
     *
     * @return array<string, int|string>
     */
    private function getClaimWhere(int $id, string $claim): array
    {
        return [
            DeliveryQueue::PK => $id,
            'status' => DeliveryQueue::STATUS_SENDING,
            'claimed_at' => $claim,
        ];
    }

    /**
     * Load a delivery row
     *
     * @param int $id Delivery identifier
     *
     * @return ?ArrayObject<string, mixed>
     */
    private function load(int $id): ?ArrayObject
    {
        $select = $this->zdb->select(DeliveryQueue::TABLE);
        $select->where([DeliveryQueue::PK => $id])->limit(1);
        $row = $this->zdb->execute($select)->current();
        return $row instanceof ArrayObject ? $row : null;
    }

    /**
     * Record a successful delivery
     *
     * @param ArrayObject<string, mixed> $row   Delivery row
     * @param string                     $claim Claim date
     * @param int                        $code  HTTP status code
     *
     * @return ?DeliveryResult Null if the claim has been lost meanwhile
     */
    private function markDelivered(ArrayObject $row, string $claim, int $code): ?DeliveryResult
    {
        $update = $this->zdb->update(DeliveryQueue::TABLE);
        $update
            ->set([
                'status' => DeliveryQueue::STATUS_DELIVERED,
                'attempts' => new Expression('attempts + 1'),
                'claimed_at' => null,
                'next_attempt_at' => null,
                'delivered_at' => $this->now(),
                'last_attempt_at' => $this->now(),
                'response_code' => $code,
                'last_error' => null,
            ])
            ->where($this->getClaimWhere((int)$row->{DeliveryQueue::PK}, $claim));
        if ($this->zdb->execute($update)->count() !== 1) {
            return null;
        }
        return new DeliveryResult(
            id: (int)$row->{DeliveryQueue::PK},
            status: DeliveryQueue::STATUS_DELIVERED,
            status_code: $code,
            error: null
        );
    }

    /**
     * Record a failed attempt, scheduling the next one if any
     *
     * @param ArrayObject<string, mixed> $row   Delivery row
     * @param string                     $claim Claim date
     * @param ?int                       $code  HTTP status code, if a response was received
     * @param string                     $error Error message
     * @param bool                       $final Do not retry
     *
     * @return ?DeliveryResult Null if the claim has been lost meanwhile
     */
    private function markFailed(
        ArrayObject $row,
        string $claim,
        ?int $code,
        string $error,
        bool $final = false
    ): ?DeliveryResult {
        $attempts = (int)$row->attempts + 1;
        $final = $final || $attempts >= self::MAX_ATTEMPTS;
        $status = $final ? DeliveryQueue::STATUS_FAILED : DeliveryQueue::STATUS_PENDING;
        //an excerpt can cut a character in two, and an answer may not be UTF-8 at all:
        //mb_substr() replaces invalid sequences, the database would reject them
        //PostgreSQL rejects NUL bytes in text values
        $error = mb_substr(str_replace("\0", '', $error), 0, self::EXCERPT_LENGTH);

        $update = $this->zdb->update(DeliveryQueue::TABLE);
        $update
            ->set([
                'status' => $status,
                'attempts' => $attempts,
                'claimed_at' => null,
                'next_attempt_at' => $final ? null : $this->now(self::BACKOFF[$attempts]),
                //a delivery sent again is no longer delivered
                'delivered_at' => null,
                'last_attempt_at' => $this->now(),
                'response_code' => $code,
                'last_error' => $error,
            ])
            ->where($this->getClaimWhere((int)$row->{DeliveryQueue::PK}, $claim));
        if ($this->zdb->execute($update)->count() !== 1) {
            return null;
        }

        Analog::log(
            sprintf(
                'Webhook delivery #%1$d (%2$s) failed, attempt %3$d/%4$d: %5$s',
                (int)$row->{DeliveryQueue::PK},
                (string)$row->event_type,
                $attempts,
                self::MAX_ATTEMPTS,
                $error
            ),
            $final ? Analog::WARNING : Analog::INFO
        );
        return new DeliveryResult(
            id: (int)$row->{DeliveryQueue::PK},
            status: $status,
            status_code: $code,
            error: $error
        );
    }

    /**
     * Hand back deliveries of a worker that never came back
     *
     * Such a delivery may or may not have reached its receiver; sending it
     * again is acceptable since receivers deduplicate on the message identifier.
     */
    private function releaseStaleClaims(): void
    {
        $update = $this->zdb->update(DeliveryQueue::TABLE);
        $update->set(['status' => DeliveryQueue::STATUS_PENDING, 'claimed_at' => null]);
        $update->where
            ->equalTo('status', DeliveryQueue::STATUS_SENDING)
            ->lessThan('claimed_at', $this->now(-self::CLAIM_TIMEOUT * 60));
        $this->zdb->execute($update);
    }

    /**
     * Remove deliveries completed long ago
     *
     * Measured from the last attempt: a notification queued long ago, for a
     * webhook that has been disabled meanwhile, keeps its history once sent.
     */
    private function purge(): void
    {
        try {
            $delete = $this->zdb->delete(DeliveryQueue::TABLE);
            $delete->where
                ->in('status', [DeliveryQueue::STATUS_DELIVERED, DeliveryQueue::STATUS_FAILED])
                ->lessThan('last_attempt_at', $this->now(-self::RETENTION_DAYS * 86400));
            $this->zdb->execute($delete);
        } catch (Throwable $e) {
            //housekeeping must never get in the way of a sending
            Logs::exception($e, 'Unable to purge webhooks deliveries', Analog::WARNING);
        }
    }

    /**
     * Get the timestamp after which no delivery should be started
     *
     * @param ?int $time_budget Time budget, in seconds
     */
    private function getDeadline(?int $time_budget): ?int
    {
        return $time_budget === null ? null : $this->clock->now()->getTimestamp() + $time_budget;
    }

    /**
     * Has deadline passed?
     *
     * @param ?int $deadline Deadline timestamp, if any
     */
    private function isPast(?int $deadline): bool
    {
        return $deadline !== null && $this->clock->now()->getTimestamp() >= $deadline;
    }

    /**
     * Get database formatted date
     *
     * @param int $offset Offset from now, in seconds
     */
    private function now(int $offset = 0): string
    {
        return $this->clock->now()->modify(sprintf('%+d seconds', $offset))->format('Y-m-d H:i:s');
    }
}
