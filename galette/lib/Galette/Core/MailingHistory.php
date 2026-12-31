<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use ArrayObject;
use Galette\Helpers\SqlDatesHelper;
use Laminas\Db\Sql\Select;
use Throwable;
use Analog\Analog;
use Galette\Access\AccessControl;
use Galette\Entity\Adherent;
use Galette\Filters\MailingsList;
use Galette\Repository\Members;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Predicate\Expression as PredicateExpression;

/**
 * Mailing features
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property MailingsList $filters
 */
class MailingHistory extends History
{
    public const string TABLE = 'mailing_history';
    public const string PK = 'mailing_id';

    public const int FILTER_DC_SENT = 0;
    public const int FILTER_SENT = 1;
    public const int FILTER_NOT_SENT = 2;
    /** Stored unsent, but with a queue still draining */
    public const int FILTER_SENDING = 3;

    private int $id;
    private string $date;
    private string $subject;
    private string $message;
    /** @var array<int, MailingRecipient> */
    private array $recipients;
    private int $sender;
    private ?string $sender_name = null;
    private ?string $sender_address = null;
    private bool $sent = false;
    private bool $public = false;

    /**
     * Default constructor
     *
     * @param Db                $zdb         Database
     * @param Login             $login       Login
     * @param Preferences       $preferences Preferences
     * @param MailingsList|null $filters     Filtering
     * @param Mailing|null      $mailing     Mailing
     */
    public function __construct(
        Db $zdb,
        Login $login,
        Preferences $preferences,
        ?MailingsList $filters = null,
        private readonly ?Mailing $mailing = null
    ) {
        $filters ??= new MailingsList($preferences);

        parent::__construct(zdb: $zdb, login: $login, preferences: $preferences, filters: $filters);
    }

    /**
     * Get the entire history list
     *
     * @return array<int, ArrayObject<string, mixed>>
     */
    public function getHistory(): array
    {
        try {
            $select = $this->zdb->select($this->getTableName(), 'a');
            $select->join(
                name: ['b' => PREFIX_DB . Adherent::TABLE],
                on: 'a.mailing_sender=b.' . Adherent::PK,
                columns: ['nom_adh', 'prenom_adh'],
                type: $select::JOIN_LEFT
            );
            $this->buildWhereClause($select);
            $select->order($this->buildOrderClause());
            $this->count = $this->countRows(select: $select, pk: self::PK, label: 'history', reset_joins: true);
            $this->filters->setCounter($this->count);
            //add limits to retrieve only relevant rows
            $this->filters->setLimits($select);
            $results = $this->zdb->execute($select);

            $ret = [];
            foreach ($results as $r) {
                if ($r['mailing_sender'] !== null && $r['mailing_sender_name'] === null) {
                    $r['mailing_sender_name']
                        = Adherent::getSName($this->zdb, (int)$r['mailing_sender']);
                }

                $this->handleRecipients($r);

                $r['attachments'] = $this->countAttachments((int)$r[self::PK]);
                $ret[] = $r;
            }

            $this->flagSendings($ret);

            return $ret;
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to get history', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Count the attachments stored with a mailing
     *
     * @param int $id Mailing identifier
     */
    private function countAttachments(int $id): int
    {
        $attachments = 0;
        if (file_exists(GALETTE_ATTACHMENTS_PATH . $id)) {
            $rdi = new \RecursiveDirectoryIterator(
                GALETTE_ATTACHMENTS_PATH . $id,
                \FilesystemIterator::SKIP_DOTS
            );
            $contents = new \RecursiveIteratorIterator(
                $rdi,
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($contents as $path) {
                if ($path->isFile()) {
                    $attachments++;
                }
            }
        }
        return $attachments;
    }

    /**
     * Get the mailings displayed on the public page
     *
     * Neither the sender nor the recipients are read. Only pagination and
     * order are taken from the filters.
     *
     * @return array<int, ArrayObject<string, mixed>>
     */
    public function getPublicList(): array
    {
        try {
            $select = $this->zdb->select($this->getTableName(), 'a');
            $select->columns([self::PK, 'mailing_date', 'mailing_subject']);
            self::restrictToPublic($select);
            $select->order($this->buildOrderClause());
            $this->count = $this->countRows(select: $select, pk: self::PK, label: 'public mailings');
            $this->filters->setCounter($this->count);
            //add limits to retrieve only relevant rows
            $this->filters->setLimits($select);

            $list = [];
            foreach ($this->zdb->execute($select) as $r) {
                $r['attachments'] = $this->countAttachments((int)$r[self::PK]);
                $list[] = $r;
            }
            return $list;
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to get public mailings', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Is there any mailing to display on the public page?
     *
     * @param Db $zdb Database instance
     */
    public static function hasPublic(Db $zdb): bool
    {
        try {
            $select = $zdb->select(self::TABLE);
            $select->columns([self::PK]);
            self::restrictToPublic($select);
            $select->limit(1);

            return $zdb->execute($select)->count() > 0;
        } catch (Throwable $e) {
            //menus are part of every page, error ones included
            Logs::exception($e, 'Unable to look for public mailings', Analog::WARNING);
            return false;
        }
    }

    /**
     * Load a mailing for the public page
     *
     * @param Db      $zdb     Database instance
     * @param int     $id      Mailing identifier
     * @param Mailing $mailing Mailing object
     * @param Members $members Members repository
     *
     * @return ?string Date of the mailing; null when there is no such mailing, or when it is not public or not sent
     */
    public static function loadPublic(Db $zdb, int $id, Mailing $mailing, Members $members): ?string
    {
        $select = $zdb->select(self::TABLE);
        $select->columns([self::PK, 'mailing_subject', 'mailing_body', 'mailing_date', 'mailing_sent', 'mailing_public']);
        $select->where([self::PK => $id]);
        self::restrictToPublic($select);

        $results = $zdb->execute($select);
        if ($results->count() === 0) {
            Analog::log('No public mailing #' . $id, Analog::INFO);
            return null;
        }

        /** @var ArrayObject<string, mixed> $row */
        $row = $results->current();
        //neither the recipients nor the sender are needed: they are not even read
        $row['mailing_recipients'] = '[]';
        $row['mailing_sender_name'] = null;
        $row['mailing_sender_address'] = null;
        $mailing->loadFromHistory(rs: $row, members: $members, new: false);
        //messages from former releases may have been stored without being cleaned
        $mailing->message = $mailing->getMessage();
        return (string)$row['mailing_date'];
    }

    /**
     * Keep only mailings that are public, and have been sent
     *
     * @param Select $select Original select
     */
    private static function restrictToPublic(Select $select): void
    {
        $select->where('mailing_public = true');
        $select->where('mailing_sent = true');
    }

    /**
     * Make a mailing public, or private
     *
     * @param int  $id     Mailing identifier
     * @param bool $public Whether the mailing is public
     *
     * @return bool False when there is no such mailing
     */
    public function setPublic(int $id, bool $public): bool
    {
        try {
            //an update to the current value changes no row on MySQL
            $select = $this->zdb->select(self::TABLE);
            $select->columns([self::PK]);
            $select->where([self::PK => $id]);
            if ($this->zdb->execute($select)->count() === 0) {
                Analog::log('No mailing #' . $id . ' to make public or private', Analog::INFO);
                return false;
            }

            $update = $this->zdb->update(self::TABLE);
            $update->set(['mailing_public' => $public]);
            $update->where([self::PK => $id]);
            $this->zdb->execute($update);
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to change visibility of mailing #' . $id, Analog::ERROR);
            throw $e;
        }
    }

    /**
     * Tell apart the mailings that are still being sent.
     *
     * A mailing whose queue has yet to drain is stored unsent, just like a
     * draft or one that failed. Asking the queue is what separates them, in a
     * single query for the whole page.
     *
     * @param array<int, ArrayObject<string, mixed>> $logs History rows, flagged in place
     */
    private function flagSendings(array $logs): void
    {
        $ids = [];
        foreach ($logs as $log) {
            if (empty($log[self::PK]) || !empty($log['mailing_sent'])) {
                continue;
            }
            $ids[] = (int)$log[self::PK];
        }

        $sending = count($ids) > 0
            ? MailingQueue::getSendingMailingIds($this->zdb, $ids)
            : [];

        foreach ($logs as $log) {
            $log['mailing_sending'] = in_array((int)$log[self::PK], $sending, strict: true);
        }
    }

    /**
     * The mailings whose queue still holds recipients, as a subquery.
     *
     * Kept as a subquery rather than a list of ids: an empty set would have to
     * be turned into an impossible condition, and this clause is carried by
     * the count query as well as by the page itself.
     */
    private function getSendingMailings(): Select
    {
        return MailingQueue::getSendingSelect($this->zdb);
    }

    /**
     * Builds the order clause
     *
     * @return array<int, string> SQL ORDER clauses
     */
    protected function buildOrderClause(): array
    {
        $order = [];

        switch ($this->filters->orderby) {
            case MailingsList::ORDERBY_DATE:
                $order[] = 'mailing_date ' . $this->filters->getDirection();
                break;
            case MailingsList::ORDERBY_SENDER:
                $order[] = 'mailing_sender ' . $this->filters->getDirection();
                break;
            case MailingsList::ORDERBY_SUBJECT:
                $order[] = 'mailing_subject ' . $this->filters->getDirection();
                break;
            case MailingsList::ORDERBY_SENT:
                $order[] = 'mailing_sent ' . $this->filters->getDirection();
                break;
        }

        //unique last column, so that no row is skipped nor repeated from one page to another
        $order[] = 'a.' . self::PK . ' ' . $this->filters->getDirection();

        return $order;
    }

    /**
     * Builds where clause, for filtering on simple list mode
     *
     * @param Select $select Original select
     */
    protected function buildWhereClause(Select $select): void
    {
        try {
            SqlDatesHelper::addDateRange(
                select: $select,
                field: 'mailing_date',
                start: $this->filters->raw_start_date_filter,
                end: $this->filters->raw_end_date_filter,
                datetime: true
            );

            if ($this->filters->sender_filter) {
                $sender = $this->filters->sender_filter;
                if ($sender == '-1') {
                    $select->where('mailing_sender IS NULL');
                } else {
                    $select->where->equalTo(
                        'mailing_sender',
                        $sender
                    );
                }
            }

            switch ($this->filters->sent_filter) {
                case self::FILTER_SENT:
                    $select->where('mailing_sent = true');
                    break;
                case self::FILTER_SENDING:
                    $select->where('mailing_sent = false');
                    $select->where->in(self::PK, $this->getSendingMailings());
                    break;
                case self::FILTER_NOT_SENT:
                    //a mailing on its way is not a mailing that never left:
                    //it has a filter of its own, and stays out of this one
                    $select->where('mailing_sent = false');
                    $select->where->notIn(self::PK, $this->getSendingMailings());
                    break;
                case self::FILTER_DC_SENT:
                    //nothing to do here.
                    break;
            }


            if ($this->filters->subject_filter != '') {
                $select->where(
                    new PredicateExpression(
                        'LOWER(mailing_subject) LIKE ?',
                        ['%' . mb_strtolower((string)$this->filters->subject_filter) . '%']
                    )
                );
            }
        } catch (Throwable $e) {
            Logs::exception($e, __METHOD__, Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Can current user access a mailing from history?
     * Users browsing history can access all mailings, senders only the ones they sent.
     *
     * @param Db            $zdb    Database instance
     * @param AccessControl $access Access control
     * @param int           $id     Mailing identifier
     * @param Login         $login  Login instance
     */
    public static function canAccess(Db $zdb, AccessControl $access, int $id, Login $login): bool
    {
        if ($access->can('mailing:history', login: $login)) {
            return true;
        }

        if (!$login->isLogged() || !$access->can('mailing:send', login: $login)) {
            return false;
        }

        $select = $zdb->select(self::TABLE);
        $select->columns([self::PK]);
        $select->where([
            self::PK => $id,
            'mailing_sender' => $login->id
        ]);

        return $zdb->execute($select)->count() > 0;
    }

    /**
     * Load mailing from an existing one
     *
     * @param Db      $zdb     Database instance
     * @param int     $id      Model identifier
     * @param Mailing $mailing Mailing object
     * @param Members $members Members repository, to load recipients
     * @param bool    $new     True if we create a 'new' mailing,
     *                         false otherwise (from preview for
     *                         example)
     */
    public static function loadFrom(Db $zdb, int $id, Mailing $mailing, Members $members, bool $new = true): bool
    {
        try {
            $select = $zdb->select(self::TABLE);
            $select->where(['mailing_id' => $id]);

            $results = $zdb->execute($select);
            /** @var ArrayObject<string, mixed> $result */
            $result = $results->current();

            return $mailing->loadFromHistory(rs: $result, members: $members, new: $new);
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to load mailing model #' . $id, Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Store a mailing in the history
     *
     * @param bool $sent Defaults to false
     */
    public function storeMailing(bool $sent = false): bool
    {
        if ($this->mailing instanceof Mailing) {
            if ($this->mailing->sender_name != null) {
                $this->sender_name = $this->mailing->getSenderName();
                $this->sender_address = $this->mailing->getSenderAddress();
            }
            //0 (no member, as for superadmin) is stored as NULL
            $this->sender = $this->login->id ?? 0;
            $this->subject = $this->mailing->subject;
            $this->message = $this->mailing->message;
            $this->recipients = $this->mailing->recipients;
            $this->sent = $sent;
            $this->public = $this->mailing->public;
            $this->date = date('Y-m-d H:i:s');
            if (!$this->mailing->existsInHistory()) {
                $this->store();
                $this->mailing->id = $this->id;
                $this->mailing->moveAttachments($this->id);
            } else {
                if ($this->mailing->tmp_path !== false) {
                    //attachments are still in a temporary path, move them
                    $this->mailing->moveAttachments($this->id ?? $this->mailing->history_id);
                }
                //existing stored mailing. Just update row.
                $this->update();
            }
            return true;
        } else {
            Analog::log(
                '[' . __METHOD__
                . '] Mailing should be an instance of Mailing',
                Analog::ERROR
            );
            return false;
        }
    }

    /**
     * Prepare values fo insert/update
     *
     * @return array<string,mixed>
     */
    private function getPrepareValues(): array
    {
        $_recipients = [];
        if ($this->recipients != null) {
            foreach ($this->recipients as $_r) {
                $_recipients[$_r->id] = $_r->name . ' <' . implode(', ', $_r->getValidEmails()) . '>';
            }
        }

        $sender = ($this->sender === 0)
            ? new Expression('NULL') : $this->sender;
        $sender_name = $this->sender_name ?? new Expression('NULL');
        $sender_address = $this->sender_address ?? new Expression('NULL');

        return [
            'mailing_sender'            => $sender,
            'mailing_sender_name'       => $sender_name,
            'mailing_sender_address'    => $sender_address,
            'mailing_subject'           => $this->subject,
            'mailing_body'              => $this->message,
            'mailing_date'              => $this->date,
            'mailing_recipients'        => Galette::jsonEncode($_recipients),
            'mailing_sent'              => $this->sent,
            'mailing_public'            => $this->public
        ];
    }

    /**
     * Update in the database
     */
    public function update(): bool
    {
        try {
            $update = $this->zdb->update(self::TABLE);
            $update->set($this->getPrepareValues());
            $mailing = $this->mailing ?? throw new \LogicException('No mailing to update.');
            $update->where([self::PK => $mailing->history_id]);
            $this->zdb->execute($update);
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred updating Mailing', Analog::ERROR);
            throw $e;
        }
    }

    /**
     * Store in the database
     */
    public function store(): bool
    {
        try {
            $insert = $this->zdb->insert(self::TABLE);
            $insert->values($this->getPrepareValues());
            $this->zdb->execute($insert);

            $this->id = $this->zdb->getLastGeneratedValue($this);
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred storing Mailing', Analog::ERROR);
            throw $e;
        }
    }

    /**
     * Remove specified entries
     *
     * @param int|array<int> $ids  Mailing history entries identifiers
     * @param History        $hist History instance
     */
    public function removeEntries(int|array $ids, History $hist): bool
    {
        $list = is_array($ids) ? $ids : [$ids];

        try {
            foreach ($list as $id) {
                Mailing::removeStoredAttachments((int)$id);
            }

            $this->zdb->beginTransaction();

            //delete members
            $delete = $this->zdb->delete(self::TABLE);
            $delete->where->in(self::PK, $list);
            $this->zdb->execute($delete);

            //commit all changes
            $this->zdb->commit();

            //add an history entry
            $hist->add(
                _T("Delete mailing entries")
            );

            return true;
        } catch (Throwable $e) {
            $this->zdb->rollback();
            Logs::exception($e, 'Unable to delete selected mailing history entries', Analog::ERROR);
            return false;
        }
    }

    /**
     * Get table's name
     *
     * @param bool $prefixed Whether table name should be prefixed
     */
    protected function getTableName(bool $prefixed = false): string
    {
        if ($prefixed === true) {
            return PREFIX_DB . self::TABLE;
        } else {
            return self::TABLE;
        }
    }

    /**
     * Get table's PK
     */
    protected function getPk(): string
    {
        return self::PK;
    }

    /**
     * Get count for current query
     */
    public function getCount(): int
    {
        return $this->count;
    }

    /**
     * Handle mailing recipients
     *
     * @param ArrayObject<string, mixed> $row ResultSet row
     */
    private function handleRecipients(ArrayObject &$row): void
    {
        if ($row['mailing_recipients'] == null) {
            return;
        }

        $recipients = [];
        try {
            if (Galette::isSerialized($row['mailing_recipients'])) {
                $recipients = unserialize($row['mailing_recipients']);
            } else {
                $recipients = Galette::jsonDecode($row['mailing_recipients']);
            }
        } catch (\Throwable $e) {
            Logs::exception($e, 'Unable to retrieve recipients for mailing history ' . $row['mailing_id'], Analog::ERROR);
        }
        $row['mailing_recipients'] = $recipients;
    }
}
