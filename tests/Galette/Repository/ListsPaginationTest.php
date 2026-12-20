<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Repository;

use Galette\Core\Pagination;
use Galette\Enums\SQLOrder;
use Galette\Tests\GaletteTestCase;

/**
 * Lists pagination tests
 *
 * Rows share the same values, only their identifier tells them apart.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListsPaginationTest extends GaletteTestCase
{
    private const int ROWS = 130;
    private const int PER_PAGE = 20;
    private const string DATE = '2026-01-15';

    protected int $seed = 20261220101500;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->logSuperAdmin();
    }

    /**
     * Insert rows that share the same values
     *
     * @param string               $table  Table name
     * @param string               $pk     Primary key
     * @param array<string, mixed> $values Values
     * @param ?string              $unique Column that requires a distinct value, if any
     *
     * @return array<int, int> Identifiers, ascending
     */
    private function insertRows(string $table, string $pk, array $values, ?string $unique = null): array
    {
        $known = $this->getIds($table, $pk);
        for ($i = 0; $i < self::ROWS; $i++) {
            if ($unique !== null) {
                $values[$unique] = 'stable' . $this->seed . $i;
            }
            $insert = $this->zdb->insert($table);
            $insert->values($values);
            $this->zdb->execute($insert);
        }

        $ids = array_values(array_diff($this->getIds($table, $pk), $known));
        $this->assertCount(self::ROWS, $ids);
        return $ids;
    }

    /**
     * Get all identifiers from a table
     *
     * @param string $table Table name
     * @param string $pk    Primary key
     *
     * @return array<int, int> Identifiers, ascending
     */
    private function getIds(string $table, string $pk): array
    {
        $select = $this->zdb->select($table);
        $select->columns([$pk]);
        $ids = [];
        foreach ($this->zdb->execute($select) as $row) {
            $ids[] = (int)$row->$pk;
        }
        sort($ids);
        return $ids;
    }

    /**
     * Go through all pages, for each sort and direction
     *
     * @param array<int, int>                  $ids     Expected identifiers, ascending
     * @param Pagination                       $filters List filters
     * @param array<int, int|string>           $orders  Sorts to check
     * @param callable(): iterable<int, mixed> $getPage Get identifiers of current page
     */
    private function checkPages(array $ids, Pagination $filters, array $orders, callable $getPage): void
    {
        $filters->show = self::PER_PAGE;
        foreach ($orders as $order) {
            $filters->orderby = $order;
            foreach ([SQLOrder::ASC, SQLOrder::DESC] as $direction) {
                $filters->setDirection($direction);
                $found = [];
                for ($page = 1; $page <= (int)ceil(self::ROWS / self::PER_PAGE); $page++) {
                    $filters->current_page = $page;
                    foreach ($getPage() as $id) {
                        $found[] = (int)$id;
                    }
                    $this->assertSame(self::ROWS, $filters->counter);
                }

                $case = sprintf('Sort %1$s %2$s', $order, $direction->value);
                $this->assertCount(self::ROWS, array_unique($found), $case . ': rows are missing');
                $this->assertSame(
                    $direction === SQLOrder::ASC ? $ids : array_reverse($ids),
                    $found,
                    $case . ': identifier is not the last sort column'
                );
            }
        }
    }

    /**
     * Get identifiers from a list
     *
     * @param iterable<int, mixed> $list List
     * @param string               $pk   Primary key
     *
     * @return array<int, int>
     */
    private function pluck(iterable $list, string $pk): array
    {
        $ids = [];
        foreach ($list as $row) {
            $ids[] = (int)$row->$pk;
        }
        return $ids;
    }

    /**
     * Insert contributions
     *
     * @return array<int, int>
     */
    private function insertContributions(): array
    {
        return $this->insertRows(
            \Galette\Entity\Contribution::TABLE,
            \Galette\Entity\Contribution::PK,
            [
                'id_adh'                => $this->getMemberOne()->id,
                'id_type_cotis'         => 1,
                'montant_cotis'         => 10,
                'type_paiement_cotis'   => \Galette\Entity\PaymentType::CASH,
                'date_enreg'            => self::DATE,
                'date_debut_cotis'      => self::DATE,
                'date_fin_cotis'        => self::DATE
            ]
        );
    }

    /**
     * Test contributions
     */
    public function testContributions(): void
    {
        $ids = $this->insertContributions();
        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $this->checkPages(
            ids: $ids,
            filters: $filters,
            orders: [
                $filters::ORDERBY_DATE,
                $filters::ORDERBY_BEGIN_DATE,
                $filters::ORDERBY_END_DATE,
                $filters::ORDERBY_MEMBER,
                $filters::ORDERBY_TYPE,
                $filters::ORDERBY_AMOUNT,
                $filters::ORDERBY_PAYMENT_TYPE,
                $filters::ORDERBY_ID
            ],
            getPage: fn(): array => $this->pluck($contributions->getList(), $contributions::PK)
        );
    }

    /**
     * Test transactions
     */
    public function testTransactions(): void
    {
        $ids = $this->insertRows(
            \Galette\Entity\Transaction::TABLE,
            \Galette\Entity\Transaction::PK,
            [
                'id_adh'                => $this->getMemberOne()->id,
                'trans_date'            => self::DATE,
                'trans_amount'          => 10,
                'trans_desc'            => 'Stable',
                'type_paiement_trans'   => \Galette\Entity\PaymentType::CASH
            ]
        );
        $filters = new \Galette\Filters\TransactionsList($this->preferences);
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['filters' => $filters]);
        $this->checkPages(
            ids: $ids,
            filters: $filters,
            orders: [
                $filters::ORDERBY_DATE,
                $filters::ORDERBY_MEMBER,
                $filters::ORDERBY_AMOUNT,
                $filters::ORDERBY_PAYMENT_TYPE,
                $filters::ORDERBY_ID
            ],
            getPage: fn(): array => $this->pluck($transactions->getList(), $transactions::PK)
        );
    }

    /**
     * Test scheduled payments
     */
    public function testScheduledPayments(): void
    {
        $contributions = $this->insertContributions();
        $ids = $this->insertRows(
            \Galette\Entity\ScheduledPayment::TABLE,
            \Galette\Entity\ScheduledPayment::PK,
            [
                'id_cotis'          => $contributions[0],
                'id_paymenttype'    => \Galette\Entity\PaymentType::CASH,
                'creation_date'     => self::DATE,
                'scheduled_date'    => self::DATE,
                'amount'            => 10
            ]
        );
        $filters = new \Galette\Filters\ScheduledPaymentsList($this->preferences);
        $scheduled = $this->container->make(\Galette\Repository\ScheduledPayments::class, ['filters' => $filters]);
        $this->checkPages(
            ids: $ids,
            filters: $filters,
            orders: [
                $filters::ORDERBY_DATE,
                $filters::ORDERBY_MEMBER,
                $filters::ORDERBY_SCHEDULED_DATE,
                $filters::ORDERBY_CONTRIBUTION,
                $filters::ORDERBY_AMOUNT,
                $filters::ORDERBY_PAYMENT_TYPE,
                $filters::ORDERBY_PAID,
                $filters::ORDERBY_ID
            ],
            getPage: fn(): array => $this->pluck($scheduled->getList(as_object: false), $scheduled::PK)
        );
    }

    /**
     * Test documents
     */
    public function testDocuments(): void
    {
        $ids = $this->insertRows(
            \Galette\Entity\Document::TABLE,
            \Galette\Entity\Document::PK,
            [
                'type'          => 'Stable',
                'visible'       => \Galette\Entity\FieldsConfig::ALL,
                'filename'      => 'stable.pdf',
                'creation_date' => self::DATE
            ]
        );
        $filters = new \Galette\Filters\DocumentsList($this->preferences);
        $documents = new \Galette\Repository\Documents($this->zdb, $this->login, $filters);
        $this->checkPages(
            ids: $ids,
            filters: $filters,
            orders: [
                $filters::ORDERBY_DATE,
                $filters::ORDERBY_TYPE,
                $filters::ORDERBY_NAME,
                $filters::ORDERBY_ID
            ],
            getPage: fn(): array => array_keys($documents->getList())
        );
    }

    /**
     * Test saved searches
     */
    public function testSavedSearches(): void
    {
        $ids = $this->insertRows(
            \Galette\Entity\SavedSearch::TABLE,
            \Galette\Entity\SavedSearch::PK,
            [
                'name'          => 'Stable',
                'form'          => 'Adherent',
                'parameters'    => '{}',
                'creation_date' => self::DATE
            ]
        );
        $filters = new \Galette\Filters\SavedSearchesList($this->preferences);
        $searches = new \Galette\Repository\SavedSearches(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: $filters
        );
        $this->checkPages(
            ids: $ids,
            filters: $filters,
            orders: [$filters::ORDERBY_DATE],
            getPage: fn(): array => $this->pluck($searches->getList(), $searches::PK)
        );
    }

    /**
     * Test history
     */
    public function testHistory(): void
    {
        $ids = $this->insertRows(
            \Galette\Core\History::TABLE,
            \Galette\Core\History::PK,
            [
                'date_log'      => self::DATE,
                'ip_log'        => '127.0.0.1',
                'adh_log'       => 'stable',
                'action_log'    => 'Stable'
            ]
        );
        $filters = new \Galette\Filters\HistoryList($this->preferences);
        $filters->action_filter = 'Stable';
        $history = new \Galette\Core\History(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: $filters
        );
        $this->checkPages(
            ids: $ids,
            filters: $filters,
            orders: [
                $filters::ORDERBY_DATE,
                $filters::ORDERBY_IP,
                $filters::ORDERBY_USER,
                $filters::ORDERBY_ACTION
            ],
            getPage: fn(): array => $this->pluck($history->getHistory(), $history::PK)
        );
    }

    /**
     * Test mailings
     */
    public function testMailings(): void
    {
        $ids = $this->insertRows(
            \Galette\Core\MailingHistory::TABLE,
            \Galette\Core\MailingHistory::PK,
            [
                'mailing_sender'        => $this->getMemberOne()->id,
                'mailing_sender_name'   => 'Stable',
                'mailing_subject'       => 'Stable',
                'mailing_body'          => 'Stable',
                'mailing_date'          => self::DATE,
                'mailing_recipients'    => '[]',
                'mailing_sent'          => true
            ]
        );
        $filters = new \Galette\Filters\MailingsList($this->preferences);
        $mailings = new \Galette\Core\MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: $filters
        );
        $this->checkPages(
            ids: $ids,
            filters: $filters,
            orders: [
                $filters::ORDERBY_DATE,
                $filters::ORDERBY_SENDER,
                $filters::ORDERBY_SUBJECT,
                $filters::ORDERBY_SENT
            ],
            getPage: fn(): array => $this->pluck($mailings->getHistory(), $mailings::PK)
        );
    }

    /**
     * Test members, from management and public lists
     */
    public function testMembers(): void
    {
        $ids = $this->insertRows(
            table: \Galette\Entity\Adherent::TABLE,
            pk: \Galette\Entity\Adherent::PK,
            values: [
                'id_statut'         => \Galette\Entity\Status::DEFAULT_STATUS,
                'nom_adh'           => 'Stable',
                'prenom_adh'        => 'Order',
                'sexe_adh'          => 0,
                'adresse_adh'       => '',
                'ville_adh'         => 'Stable',
                'date_crea_adh'     => self::DATE,
                'date_modif_adh'    => self::DATE,
                'activite_adh'      => true,
                'bool_exempt_adh'   => true,
                'bool_display_info' => true,
                'pref_lang'         => 'en_US'
            ],
            unique: 'login_adh'
        );
        $orders = [
            \Galette\Repository\Members::ORDERBY_NAME,
            \Galette\Repository\Members::ORDERBY_NICKNAME,
            \Galette\Repository\Members::ORDERBY_STATUS,
            \Galette\Repository\Members::ORDERBY_FEE_STATUS,
            \Galette\Repository\Members::ORDERBY_MODIFDATE,
            \Galette\Repository\Members::ORDERBY_ID,
            'id_adh',
            'ville_adh'
        ];

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $this->checkPages(
            ids: $ids,
            filters: $filters,
            orders: $orders,
            getPage: fn(): array => $this->pluck($members->getMembersList(), $members::PK)
        );

        //a restricted fields list
        $this->checkPages(
            ids: $ids,
            filters: $filters,
            orders: [\Galette\Repository\Members::ORDERBY_NAME],
            getPage: fn(): array => $this->pluck(
                $members->getMembersList(fields: ['nom_adh', 'prenom_adh']),
                $members::PK
            )
        );

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $this->checkPages(
            ids: $ids,
            filters: $filters,
            orders: [\Galette\Repository\Members::ORDERBY_NAME],
            getPage: fn(): array => $this->pluck($members->getPublicList(with_photos: false)['members'], 'id')
        );
    }
}
