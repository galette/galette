<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Tests\GaletteTestCase;

/**
 * Mailing history tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MailingHistory extends GaletteTestCase
{
    protected int $seed = 20240131082138;

    /**
     * Test history workflow
     */
    public function testHistoryFlow(): void
    {
        $this->logSuperAdmin();
        $mh = new \Galette\Core\MailingHistory(
            $this->zdb,
            $this->login,
            $this->preferences
        );

        //start from an empty history; database may already hold entries (seeded fixtures for
        //example). Test runs in a transaction, this is rolled back on teardown.
        $this->zdb->execute($this->zdb->delete(\Galette\Core\MailingHistory::TABLE));

        //nothing in the logs at the beginning
        $list = $mh->getHistory();
        $this->assertCount(0, $list);

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $adh1 = $this->getMemberOne();
        $adh2 = $this->getMemberTwo();
        $filters->selected = [self::notNull($adh1->id), self::notNull($adh2->id)];

        $m = $this->container->make(\Galette\Repository\Members::class);
        $members = $m->getArrayList($filters->selected);
        $mailing = $this->container->make(\Galette\Core\Mailing::class, ['members' => $members]);

        $mailing->subject = 'Test mailing';
        $mailing->message = 'This is a test mailing';
        $mailing->current_step = \Galette\Core\Mailing::STEP_SEND;

        $mh = new \Galette\Core\MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: null,
            mailing: $mailing
        );
        //user store mailing request (not send yet)
        $this->assertTrue($mh->storeMailing());

        //one entry in the logs
        $list = $mh->getHistory();
        $this->assertCount(1, $list);

        /** @var \ArrayObject<string, mixed> $entry */
        $entry = $list[0];
        $this->assertSame('Test mailing', $entry['mailing_subject']);
        $this->assertCount(2, $entry['mailing_recipients']);
        $this->assertEquals(0, $entry['mailing_sent']);
        $this->assertSame(0, $entry['attachments']);

        $first_not_sent_id = (int)$entry['mailing_id'];

        $mailing = $this->container->make(\Galette\Core\Mailing::class, ['members' => $members]);
        $mh = new \Galette\Core\MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: null,
            mailing: $mailing
        );
        $this->assertTrue($mh::loadFrom(zdb: $this->zdb, id: $first_not_sent_id, mailing: $mailing, members: $this->container->make(\Galette\Repository\Members::class), new: false));

        $this->assertSame('Test mailing', $mailing->subject);
        $this->assertCount(2, $entry['mailing_recipients']);
        $this->assertSame(0, $entry['attachments']);

        //change and store again (still not send yet)
        $mailing->subject = 'Test mailing (changed)';
        $this->assertTrue($mh->storeMailing());

        //still one entry in the logs
        $list = $mh->getHistory();
        $this->assertCount(1, $list);

        /** @var \ArrayObject<string, mixed> $entry */
        $entry = $list[0];
        $second_not_sent_id = (int)$entry['mailing_id'];
        $this->assertSame('Test mailing (changed)', $entry['mailing_subject']);
        $this->assertCount(2, $entry['mailing_recipients']);
        $this->assertEquals(0, $entry['mailing_sent']);
        $this->assertSame(0, $entry['attachments']);
        $this->assertSame($first_not_sent_id, $second_not_sent_id);

        $mailing = $this->container->make(\Galette\Core\Mailing::class, ['members' => $members]);
        $mh = new \Galette\Core\MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: null,
            mailing: $mailing
        );
        $this->assertTrue($mh::loadFrom(zdb: $this->zdb, id: $second_not_sent_id, mailing: $mailing, members: $this->container->make(\Galette\Repository\Members::class), new: false));

        //store "sent" mailing
        $this->assertTrue($mh->storeMailing(sent: true));

        //still one entry in the logs
        $list = $mh->getHistory();
        $this->assertCount(1, $list);

        /** @var \ArrayObject<string, mixed> $entry */
        $entry = $list[0];
        $this->assertSame('Test mailing (changed)', $entry['mailing_subject']);
        $this->assertCount(2, $entry['mailing_recipients']);
        $this->assertEquals(1, $entry['mailing_sent']);
        $this->assertSame(0, $entry['attachments']);
        $this->assertSame($second_not_sent_id, (int)$entry['mailing_id']);

        //add another mailing in history
        $mailing = $this->container->make(\Galette\Core\Mailing::class, ['members' => $members]);

        $mailing->subject = 'Filter subject test, été';
        $mailing->message = 'This is a test mailing for filters';
        $mailing->current_step = \Galette\Core\Mailing::STEP_SEND;

        $filters = new \Galette\Filters\MailingsList($this->preferences);
        $mh = new \Galette\Core\MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: $filters,
            mailing: $mailing
        );
        //user store mailing request (not send yet)
        $this->assertTrue($mh->storeMailing());

        //still one entry in the logs
        $list = $mh->getHistory();
        $this->assertCount(2, $list);

        $filters->subject_filter = 'filter';
        $list = $mh->getHistory();
        $this->assertCount(1, $list);

        //uppercase accented letters are lowered too
        $filters->subject_filter = 'ÉTÉ';
        $list = $mh->getHistory();
        $this->assertCount(1, $list);

        $filters->subject_filter = null;
        $filters->sent_filter = \Galette\Core\MailingHistory::FILTER_SENT;
        $list = $mh->getHistory();
        $this->assertCount(1, $list);

        /** @var \ArrayObject<string, mixed> $entry */
        $entry = $list[0];
        $this->assertSame('Test mailing (changed)', $entry['mailing_subject']);
        $this->assertCount(2, $entry['mailing_recipients']);
        $this->assertEquals(1, $entry['mailing_sent']);
    }

    /**
     * Test that a mailing whose queue still has to drain is told apart from
     * one that was never sent.
     */
    public function testSendingMailingIsFlagged(): void
    {
        $this->logSuperAdmin();

        $this->zdb->execute($this->zdb->delete(\Galette\Core\MailingQueue::TABLE));
        $this->zdb->execute($this->zdb->delete(\Galette\Core\MailingHistory::TABLE));

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($this->getMemberOne()->id), self::notNull($this->getMemberTwo()->id)];
        $members = ($this->container->make(\Galette\Repository\Members::class))->getArrayList($filters->selected);

        $mailing = $this->container->make(\Galette\Core\Mailing::class, ['members' => $members]);
        $mailing->subject = 'Queued mailing';
        $mailing->message = 'This one is still on its way';
        $mailing->current_step = \Galette\Core\Mailing::STEP_SEND;

        $mh = new \Galette\Core\MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: null,
            mailing: $mailing
        );
        $this->assertTrue($mh->storeMailing(sent: false));

        //stored unsent, with nothing queued yet: this is a draft
        /** @var list<\ArrayObject<string, mixed>> $list */
        $list = $mh->getHistory();
        $this->assertCount(1, $list);
        $this->assertFalse($list[0]['mailing_sending']);

        //its recipients are now waiting to be sent
        $queue = $this->container->make(\Galette\Core\MailingQueue::class);
        $this->assertSame(2, $queue->enqueue((int)$mailing->id, $mailing->recipients));

        /** @var list<\ArrayObject<string, mixed>> $list */
        $list = $mh->getHistory();
        $this->assertCount(1, $list);
        $this->assertEquals(0, $list[0]['mailing_sent']);
        $this->assertTrue($list[0]['mailing_sending']);

        //once the queue is empty, it is not on its way any more
        $update = $this->zdb->update(\Galette\Core\MailingQueue::TABLE);
        $update->set(
            [
                'status'  => \Galette\Core\MailingQueue::STATUS_SENT,
                'sent_at' => date('Y-m-d H:i:s')
            ]
        );
        $update->where(['mailing_id' => (int)$mailing->id]);
        $this->zdb->execute($update);

        /** @var list<\ArrayObject<string, mixed>> $list */
        $list = $mh->getHistory();
        $this->assertFalse($list[0]['mailing_sending']);
    }

    /**
     * Test the sent filter tells the three states apart.
     */
    public function testSentFilter(): void
    {
        $this->logSuperAdmin();

        $this->zdb->execute($this->zdb->delete(\Galette\Core\MailingQueue::TABLE));
        $this->zdb->execute($this->zdb->delete(\Galette\Core\MailingHistory::TABLE));

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($this->getMemberOne()->id), self::notNull($this->getMemberTwo()->id)];
        $members = ($this->container->make(\Galette\Repository\Members::class))->getArrayList($filters->selected);

        $ids = [];
        foreach (['Sent one' => true, 'Draft one' => false, 'Queued one' => false] as $subject => $sent) {
            $mailing = $this->container->make(\Galette\Core\Mailing::class, ['members' => $members]);
            $mailing->subject = $subject;
            $mailing->message = 'Body of ' . $subject;
            $mailing->current_step = \Galette\Core\Mailing::STEP_SEND;

            $mh = new \Galette\Core\MailingHistory(
                zdb: $this->zdb,
                login: $this->login,
                preferences: $this->preferences,
                filters: null,
                mailing: $mailing
            );
            $this->assertTrue($mh->storeMailing(sent: $sent));
            $ids[$subject] = (int)$mailing->id;
        }

        $queue = $this->container->make(\Galette\Core\MailingQueue::class);
        $this->assertSame(2, $queue->enqueue($ids['Queued one'], $mailing->recipients));

        $list_filters = new \Galette\Filters\MailingsList($this->preferences);
        $mh = new \Galette\Core\MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: $list_filters
        );

        $subjects = function (int $filter) use ($mh, $list_filters): array {
            $list_filters->sent_filter = $filter;
            /** @var array<int, string> $found */
            $found = [];
            /** @var \ArrayObject<string, mixed> $entry */
            foreach ($mh->getHistory() as $entry) {
                $found[] = (string)$entry['mailing_subject'];
            }
            sort($found);
            return $found;
        };

        $this->assertSame(
            ['Draft one', 'Queued one', 'Sent one'],
            $subjects(\Galette\Core\MailingHistory::FILTER_DC_SENT)
        );
        $this->assertSame(['Sent one'], $subjects(\Galette\Core\MailingHistory::FILTER_SENT));
        $this->assertSame(['Queued one'], $subjects(\Galette\Core\MailingHistory::FILTER_SENDING));
        //a mailing on its way is no longer counted among those that never left
        $this->assertSame(['Draft one'], $subjects(\Galette\Core\MailingHistory::FILTER_NOT_SENT));

        //once its queue is empty, it falls back among the unsent ones
        $update = $this->zdb->update(\Galette\Core\MailingQueue::TABLE);
        $update->set(
            [
                'status'  => \Galette\Core\MailingQueue::STATUS_SENT,
                'sent_at' => date('Y-m-d H:i:s')
            ]
        );
        $update->where(['mailing_id' => $ids['Queued one']]);
        $this->zdb->execute($update);

        $this->assertSame([], $subjects(\Galette\Core\MailingHistory::FILTER_SENDING));
        $this->assertSame(
            ['Draft one', 'Queued one'],
            $subjects(\Galette\Core\MailingHistory::FILTER_NOT_SENT)
        );
    }

    /**
     * Test the date filters include the whole days they are given.
     */
    public function testDatesFilter(): void
    {
        $this->logSuperAdmin();

        $this->zdb->execute($this->zdb->delete(\Galette\Core\MailingQueue::TABLE));
        $this->zdb->execute($this->zdb->delete(\Galette\Core\MailingHistory::TABLE));

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($this->getMemberOne()->id)];
        $members = ($this->container->make(\Galette\Repository\Members::class))->getArrayList($filters->selected);

        $dates = [
            'Early one' => '2025-03-10 00:00:00',
            'Afternoon one' => '2025-03-10 14:30:00',
            'Late one' => '2025-03-10 23:59:59',
            'Next day one' => '2025-03-11 00:00:00',
        ];
        foreach ($dates as $subject => $date) {
            $mailing = $this->container->make(\Galette\Core\Mailing::class, ['members' => $members]);
            $mailing->subject = $subject;
            $mailing->message = 'Body of ' . $subject;
            $mailing->current_step = \Galette\Core\Mailing::STEP_SEND;

            $mh = new \Galette\Core\MailingHistory(
                zdb: $this->zdb,
                login: $this->login,
                preferences: $this->preferences,
                filters: null,
                mailing: $mailing
            );
            $this->assertTrue($mh->storeMailing(sent: true));

            $update = $this->zdb->update(\Galette\Core\MailingHistory::TABLE);
            $update->set(['mailing_date' => $date]);
            $update->where([\Galette\Core\MailingHistory::PK => (int)$mailing->id]);
            $this->zdb->execute($update);
        }

        $list_filters = new \Galette\Filters\MailingsList($this->preferences);
        $mh = new \Galette\Core\MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: $list_filters
        );

        $subjects = function (string $start, string $end) use ($mh, $list_filters): array {
            $list_filters->start_date_filter = $start;
            $list_filters->end_date_filter = $end;
            /** @var array<int, string> $found */
            $found = [];
            /** @var \ArrayObject<string, mixed> $entry */
            foreach ($mh->getHistory() as $entry) {
                $found[] = (string)$entry['mailing_subject'];
            }
            sort($found);
            return $found;
        };

        //a mailing sent on the last day of the period is in it
        $this->assertSame(
            ['Afternoon one', 'Early one', 'Late one'],
            $subjects('2025-03-10', '2025-03-10')
        );
        $this->assertSame(['Next day one'], $subjects('2025-03-11', '2025-03-11'));
        $this->assertSame(
            ['Afternoon one', 'Early one', 'Late one'],
            $subjects('', '2025-03-10')
        );
        $this->assertSame(['Next day one'], $subjects('2025-03-11', ''));
    }

    /**
     * Test sender stored in history is only used for display, never for sending.
     */
    public function testStoredSender(): void
    {
        $this->logSuperAdmin();

        $this->zdb->execute($this->zdb->delete(\Galette\Core\MailingHistory::TABLE));

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($this->getMemberOne()->id)];
        $members = ($this->container->make(\Galette\Repository\Members::class))->getArrayList($filters->selected);

        $mailing = $this->container->make(\Galette\Core\Mailing::class, ['members' => $members]);
        $mailing->subject = 'Sender mailing';
        $mailing->message = 'Which sender?';

        $mh = new \Galette\Core\MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: null,
            mailing: $mailing
        );
        $this->assertTrue($mh->storeMailing());
        $mailing_id = (int)$mailing->id;

        $prefs_sender = sprintf(
            '%s <%s>',
            $this->preferences->pref_email_nom,
            $this->preferences->pref_email
        );

        //entry from former versions, with a custom sender
        $update = $this->zdb->update(\Galette\Core\MailingHistory::TABLE);
        $update->set(
            [
                'mailing_sender_name'       => 'Former sender',
                'mailing_sender_address'    => 'former@galette.eu'
            ]
        );
        $update->where(['mailing_id' => $mailing_id]);
        $this->zdb->execute($update);

        $mailing = $this->container->make(\Galette\Core\Mailing::class);
        $this->assertTrue(\Galette\Core\MailingHistory::loadFrom(zdb: $this->zdb, id: $mailing_id, mailing: $mailing, members: $this->container->make(\Galette\Repository\Members::class), new: false));
        $this->assertSame('Former sender <former@galette.eu>', $mailing->getSender(stored: true));
        $this->assertSame($prefs_sender, $mailing->getSender());
        $this->assertSame($this->preferences->pref_email, $mailing->getSenderAddress());

        //entry without any stored sender
        $update = $this->zdb->update(\Galette\Core\MailingHistory::TABLE);
        $update->set(
            [
                'mailing_sender_name'       => new \Laminas\Db\Sql\Expression('NULL'),
                'mailing_sender_address'    => new \Laminas\Db\Sql\Expression('NULL')
            ]
        );
        $update->where(['mailing_id' => $mailing_id]);
        $this->zdb->execute($update);

        $mailing = $this->container->make(\Galette\Core\Mailing::class);
        $this->assertTrue(\Galette\Core\MailingHistory::loadFrom(zdb: $this->zdb, id: $mailing_id, mailing: $mailing, members: $this->container->make(\Galette\Repository\Members::class), new: false));
        $this->assertSame($prefs_sender, $mailing->getSender(stored: true));
    }

    /**
     * Store a mailing to member one
     *
     * @param string $subject Subject
     * @param bool   $sent    Whether it has been sent
     * @param bool   $public  Whether it is public
     *
     * @return int Mailing identifier
     */
    private function storeMailing(string $subject, bool $sent, bool $public): int
    {
        $members = ($this->container->make(\Galette\Repository\Members::class))->getArrayList([self::notNull($this->getMemberOne()->id)]);
        $mailing = $this->container->make(\Galette\Core\Mailing::class, ['members' => $members]);
        $mailing->subject = $subject;
        $mailing->message = 'Body of ' . $subject;
        if ($public) {
            $mailing->public = true;
        }

        $mh = new \Galette\Core\MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: null,
            mailing: $mailing
        );
        $this->assertTrue($mh->storeMailing(sent: $sent));
        return (int)$mailing->id;
    }

    /**
     * Load a stored mailing
     *
     * @param int  $id  Mailing identifier
     * @param bool $new Whether it is loaded to create a new one
     */
    private function loadMailing(int $id, bool $new): \Galette\Core\Mailing
    {
        $mailing = $this->container->make(\Galette\Core\Mailing::class);
        $this->assertTrue(
            \Galette\Core\MailingHistory::loadFrom(
                zdb: $this->zdb,
                id: $id,
                mailing: $mailing,
                members: $this->container->make(\Galette\Repository\Members::class),
                new: $new
            )
        );
        return $mailing;
    }

    /**
     * Only sent mailings explicitly made public are listed on the public page
     */
    public function testPublicMailings(): void
    {
        $this->logSuperAdmin();
        $this->zdb->execute($this->zdb->delete(\Galette\Core\MailingHistory::TABLE));
        $this->assertFalse(\Galette\Core\MailingHistory::hasPublic($this->zdb));

        //private unless told otherwise
        $private = $this->storeMailing('Private one', sent: true, public: false);
        $draft = $this->storeMailing('Public draft', sent: false, public: true);
        $this->assertFalse(\Galette\Core\MailingHistory::hasPublic($this->zdb));

        $public = $this->storeMailing('Public one', sent: true, public: true);
        $this->assertTrue(\Galette\Core\MailingHistory::hasPublic($this->zdb));

        $mh = new \Galette\Core\MailingHistory($this->zdb, $this->login, $this->preferences);
        $list = $mh->getPublicList();
        $this->assertCount(1, $list);
        $this->assertSame(1, $mh->getCount());
        $this->assertSame($public, (int)$list[0]['mailing_id']);
        $this->assertSame(0, $list[0]['attachments']);
        $this->assertEqualsCanonicalizing(
            ['mailing_id', 'mailing_date', 'mailing_subject', 'attachments'],
            array_keys($list[0]->getArrayCopy())
        );

        $members = $this->container->make(\Galette\Repository\Members::class);
        foreach ([$private, $draft, 0] as $id) {
            $mailing = $this->container->make(\Galette\Core\Mailing::class);
            $this->assertNull(\Galette\Core\MailingHistory::loadPublic(zdb: $this->zdb, id: $id, mailing: $mailing, members: $members));
        }

        $mailing = $this->container->make(\Galette\Core\Mailing::class);
        $this->assertNotNull(\Galette\Core\MailingHistory::loadPublic(zdb: $this->zdb, id: $public, mailing: $mailing, members: $members));
        $this->assertSame('Body of Public one', $mailing->message);
        $this->assertSame([], $mailing->recipients);

        //existing mailings can be made public, or private again; doing it twice is harmless
        $this->assertTrue($mh->setPublic($private, public: true));
        $this->assertTrue($mh->setPublic($private, public: true));
        $this->assertCount(2, $mh->getPublicList());
        $this->assertTrue($mh->setPublic($private, public: false));
        $this->assertTrue($mh->setPublic($public, public: false));
        $this->assertCount(0, $mh->getPublicList());
        $this->assertFalse($mh->setPublic(0, public: true));
    }

    /**
     * Public mailings are ordered and paginated
     */
    public function testPublicMailingsPagination(): void
    {
        $this->logSuperAdmin();
        $this->zdb->execute($this->zdb->delete(\Galette\Core\MailingHistory::TABLE));
        foreach (['B', 'C', 'A'] as $subject) {
            $this->storeMailing($subject, sent: true, public: true);
        }

        $filters = new \Galette\Filters\MailingsList($this->preferences);
        $filters->show = 2;
        $filters->orderby = \Galette\Filters\MailingsList::ORDERBY_SUBJECT;
        $filters->setDirection(\Galette\Enums\SQLOrder::ASC);
        $mh = new \Galette\Core\MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: $filters
        );
        $this->assertSame(['A', 'B'], array_column($mh->getPublicList(), 'mailing_subject'));
        $this->assertSame(3, $mh->getCount());
        $filters->current_page = 2;
        $this->assertSame(['C'], array_column($mh->getPublicList(), 'mailing_subject'));
    }

    /**
     * A draft keeps its visibility, the copy of a sent mailing is private
     */
    public function testPublicKeptOrNot(): void
    {
        $this->logSuperAdmin();

        $draft = $this->loadMailing($this->storeMailing('Public draft', sent: false, public: true), new: true);
        $this->assertTrue($draft->public);

        //kept in session while it is composed
        $restored = $this->container->make(\Galette\Core\Mailing::class)->restoreDraft($draft->toDraft());
        $this->assertTrue($restored->public);
        $former = $draft->toDraft();
        unset($former['public']);
        $restored = $this->container->make(\Galette\Core\Mailing::class)->restoreDraft($former);
        $this->assertFalse($restored->public);

        $sent = $this->storeMailing('Public one', sent: true, public: true);
        $this->assertTrue($this->loadMailing($sent, new: false)->public);
        $this->assertFalse($this->loadMailing($sent, new: true)->public);
    }
}
