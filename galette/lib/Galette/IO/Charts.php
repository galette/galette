<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use Safe\DateTime;
use Galette\Core\Db;
use Galette\Core\Preferences;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Predicate\PredicateSet;
use Galette\Entity\Status;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Repository\Members;

use function Safe\json_encode;

/**
 * Charts class for galette
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Charts
{
    public const string DEFAULT_CHART = 'MembersStatusPie';
    public const string MEMBERS_STATUS_PIE = 'MembersStatusPie';
    public const string MEMBERS_STATEDUE_PIE = 'MembersStateDuePie';
    public const string CONTRIBS_TYPES_PIE = 'ContribsTypesPie';
    public const string COMPANIES_OR_NOT = 'CompaniesOrNot';
    public const string CONTRIBS_ALLTIME = 'ContribsAllTime';
    public const string MEMBERS_PER_PERIOD = 'MembersPerPeriod';

    /** @var array<string>  */
    private readonly array $types;
    /** @var array<string> */
    private array $charts;

    /**
     * Default constructor
     *
     * @param Db             $zdb         Database instance
     * @param Preferences    $preferences Preferences instance
     * @param ?array<string> $types       Charts types to cache
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Preferences $preferences,
        ?array $types = null
    ) {
        $types ??= [self::DEFAULT_CHART];
        $this->types = $types;
        $this->load();
    }

    /**
     * Loads charts data
     */
    private function load(): void
    {
        foreach ($this->types as $t) {
            $classname = "getChart" . $t;
            $this->$classname();
        }
    }

    /**
     * Retrieve loaded charts
     *
     * @return array<string,string>
     */
    public function getCharts(): array
    {
        return $this->charts;
    }

    /**
     * Loads data to produce a Pie chart based on members status
     */
    private function getChartMembersStatusPie(): void
    {
        $select = $this->zdb->select(Status::TABLE, 'a');
        $select->columns(
            [
                'cnt'       => new Expression('COUNT(a.' . Status::PK . ')'),
                'status'    => 'libelle_statut',
                'priority'  => 'priorite_statut'
            ]
        )->join(
            ['b' => PREFIX_DB . Adherent::TABLE],
            'a.' . Status::PK . '=b.' . Status::PK,
            []
        )
            ->where(['b.activite_adh' => new Expression('true')])
            ->order('a.priorite_statut')
            ->group('a.' . Status::PK);

        $results = $this->zdb->execute($select);

        $chart_labels = [];
        $chart_data = [];
        $staff_label = _T("Staff members");
        $staff_data = 0;
        foreach ($results as $r) {
            if ($r->priority >= Members::NON_STAFF_MEMBERS) {
                $chart_labels[] = _T($r->status);
                $chart_data[] = (int)$r->cnt;
            } else {
                $staff_data += $r->cnt;
            }
        }
        $chart_labels[] = $staff_label;
        $chart_data[] = $staff_data;
        $this->charts[self::MEMBERS_STATUS_PIE . 'Labels'] = json_encode($chart_labels);
        $this->charts[self::MEMBERS_STATUS_PIE . 'Data'] = json_encode($chart_data);
    }

    /**
     * Loads data to produce a Pie chart based on members state of dues
     */
    private function getChartMembersStateDuePie(): void
    {
        $chart_labels = [];
        $chart_data = [];
        $select = $this->zdb->select(Adherent::TABLE, 'a');
        $select->columns(
            [
                'cnt' => new Expression('COUNT(a.' . Adherent::PK . ')')
            ]
        )
            ->where(['activite_adh' => new Expression('true')])
            ->where(['bool_exempt_adh' => new Expression('true')]);

        $results = $this->zdb->execute($select);
        $result = $results->current();

        $chart_labels[] = _T("Due free");
        $chart_data[] = (int)$result->cnt;

        $select = $this->zdb->select(Adherent::TABLE, 'a');
        $select->columns(
            [
                'cnt' => new Expression('COUNT(a.' . Adherent::PK . ')')
            ]
        )
            ->where(['activite_adh' => new Expression('true')])
            ->where(['bool_exempt_adh' => new Expression('false')])
            ->where('date_echeance IS NULL');

        $results = $this->zdb->execute($select);
        $result = $results->current();

        $chart_labels[] = _T("Never contribute");
        $chart_data[] = (int)$result->cnt;

        $soon_date = new DateTime();
        $soon_date->modify('+30 day');

        $now = new DateTime();

        $select = $this->zdb->select(Adherent::TABLE, 'a');
        $select->columns(
            [
                'cnt' => new Expression('COUNT(a.' . Adherent::PK . ')')
            ]
        )
            ->where(['activite_adh' => new Expression('true')])
            ->where(['bool_exempt_adh' => new Expression('false')])
            ->where->lessThanOrEqualTo('date_echeance', $soon_date->format('Y-m-d'))
            ->greaterThanOrEqualTo('date_echeance', $now->format('Y-m-d'));

        $results = $this->zdb->execute($select);
        $result = $results->current();

        $chart_labels[] = _T("Impending due dates");
        $chart_data[] = (int)$result->cnt;

        $select = $this->zdb->select(Adherent::TABLE, 'a');
        $select->columns(
            [
                'cnt' => new Expression('COUNT(a.' . Adherent::PK . ')')
            ]
        )
            ->where(['activite_adh' => new Expression('true')])
            ->where(['bool_exempt_adh' => new Expression('false')])
            ->where->greaterThan('date_echeance', $now->format('Y-m-d'));

        $results = $this->zdb->execute($select);
        $result = $results->current();

        $chart_labels[] = _T("Up to date");
        $chart_data[] = (int)$result->cnt;

        $select = $this->zdb->select(Adherent::TABLE, 'a');
        $select->columns(
            [
                'cnt' => new Expression('COUNT(a.' . Adherent::PK . ')')
            ]
        )
            ->where(['activite_adh' => new Expression('true')])
            ->where(['bool_exempt_adh' => new Expression('false')])
            ->where->lessThan('date_echeance', $now->format('Y-m-d'));

        $results = $this->zdb->execute($select);
        $result = $results->current();

        $chart_labels[] = _T("Late");
        $chart_data[] = (int)$result->cnt;

        $this->charts[self::MEMBERS_STATEDUE_PIE . 'Labels'] = json_encode($chart_labels);
        $this->charts[self::MEMBERS_STATEDUE_PIE . 'Data'] = json_encode($chart_data);
    }

    /**
     * Loads data to produce a pie chart based on company/not company members
     */
    private function getChartCompaniesOrNot(): void
    {
        //non companies
        $select1 = $this->zdb->select(Adherent::TABLE);
        $select1->columns(
            [
                'cnt' => new Expression('COUNT(' . Adherent::PK . ')')
            ]
        )->where(
            [
                'societe_adh IS NULL',
                'societe_adh = \'\''
            ],
            PredicateSet::OP_OR
        );

        $select2 = $this->zdb->select(Adherent::TABLE);
        $select2->columns(
            [
                'cnt' => new Expression('COUNT(' . Adherent::PK . ')')
            ]
        )
            ->where('societe_adh IS NOT NULL')
            ->Where('societe_adh != \'\'');

        //companies
        $select1->combine($select2);

        $results = $this->zdb->execute($select1);

        $result = $results->current();
        $results->next();
        $next = $results->current();

        $individuals = $result->cnt;
        $companies = 0;
        if ($next) {
            $companies = $next->cnt;
        }

        $chart_labels = [
            _T("Individuals"),
            _T("Companies")
        ];
        $chart_data = [
            (int)$individuals,
            (int)$companies
        ];
        $this->charts[self::COMPANIES_OR_NOT . 'Labels'] = json_encode($chart_labels);
        $this->charts[self::COMPANIES_OR_NOT . 'Data'] = json_encode($chart_data);
    }

    /**
     * Loads data to produce a Pie chart based on contributions types
     */
    private function getChartContribsTypesPie(): void
    {
        $select = $this->zdb->select(ContributionsTypes::TABLE, 'a');
        $select->columns(
            [
                'cnt'       => new Expression('COUNT(a.' . ContributionsTypes::PK . ')'),
                'label'     => 'libelle_type_cotis',
                'extends'   => 'cotis_extension'
            ]
        )->join(
            ['b' => PREFIX_DB . Contribution::TABLE],
            'a.' . ContributionsTypes::PK . '=b.' . ContributionsTypes::PK,
            []
        )
            ->order('cotis_extension')
            ->group('a.' . ContributionsTypes::PK);

        $results = $this->zdb->execute($select);

        $chart_labels = [];
        $chart_data = [];
        foreach ($results as $r) {
            $chart_labels[] = _T($r->label);
            $chart_data[] = (int)$r->cnt;
        }
        $this->charts[self::CONTRIBS_TYPES_PIE . 'Labels'] = json_encode($chart_labels);
        $this->charts[self::CONTRIBS_TYPES_PIE . 'Data'] = json_encode($chart_data);
    }

    /**
     * Loads data to produce a Pie chart based on contributions types
     */
    private function getChartContribsAllTime(): void
    {
        $select = $this->zdb->select(Contribution::TABLE);

        $cols = [
            'date'      => null,
            'amount'    => new Expression('SUM(montant_cotis)')
        ];

        if ($this->zdb->isPostgres()) {
            $cols['date'] = new Expression('date_trunc(\'month\', date_enreg)');
            $groupby = new Expression('date_trunc(\'month\', date_enreg)');
        } else {
            $cols['date'] = new Expression('date_format(date_enreg, \'%Y-%m\')');
            $groupby = new Expression('date_format(date_enreg, \'%Y-%m\')');
        }

        $select->columns($cols)->group($groupby)->order('date ASC');

        $results = $this->zdb->execute($select);

        $chart_labels = [];
        $chart_data = [];
        foreach ($results as $r) {
            $d = new DateTime($r->date);
            $chart_labels[] = $d->format('Y-m');
            $chart_data[] = (float)$r->amount;
        }
        $this->charts[self::CONTRIBS_ALLTIME . 'Labels'] = json_encode($chart_labels);
        $this->charts[self::CONTRIBS_ALLTIME . 'Data'] = json_encode($chart_data);
    }

    /**
     * Loads data to produce a bar chart of members per membership period
     *
     * Members are counted as in the advanced search membership period
     * filter; see Members::getMembershipOverPeriodSelect().
     */
    private function getChartMembersPerPeriod(): void
    {
        $chart_labels = [];
        $chart_data = [];

        $oldest = Members::getOldestMembershipDate($this->zdb);
        if ($oldest !== null) {
            foreach ($this->preferences->getMembershipPeriods($oldest) as $period) {
                $select = Members::getMembershipOverPeriodSelect($this->zdb, $period['begin'], $period['end']);
                $select->columns(
                    ['cnt' => new Expression('COUNT(DISTINCT mp.' . Members::PK . ')')]
                );
                $chart_labels[] = $period['label'];
                $chart_data[] = (int)$this->zdb->execute($select)->current()->cnt;
            }
        }

        $this->charts[self::MEMBERS_PER_PERIOD . 'Labels'] = json_encode($chart_labels);
        $this->charts[self::MEMBERS_PER_PERIOD . 'Data'] = json_encode($chart_data);
    }
}
