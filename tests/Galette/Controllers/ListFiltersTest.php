<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Controllers\AbstractController;
use Galette\Core\Pagination;
use Galette\Entity\PaymentType;
use Galette\Tests\GaletteRoutingTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Filters posted to lists
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AllowMockObjectsWithoutExpectations]
class ListFiltersTest extends GaletteRoutingTestCase
{
    /**
     * Lists filtered on a period
     *
     * @return array<string, array{string, array<string, string>, class-string<AbstractController>, string, class-string<Pagination>, string}>
     */
    public static function listsProvider(): array
    {
        return [
            'contributions' => [
                'filterContributions',
                ['type' => 'contributions'],
                \Galette\Controllers\Crud\ContributionsController::class,
                'contributions',
                \Galette\Filters\ContributionsList::class,
                'rstart_date_filter',
            ],
            'transactions' => [
                'filterContributions',
                ['type' => 'transactions'],
                \Galette\Controllers\Crud\ContributionsController::class,
                'transactions',
                \Galette\Filters\TransactionsList::class,
                'rstart_date_filter',
            ],
            'scheduled payments' => [
                'filterScheduledPayments',
                [],
                \Galette\Controllers\Crud\ScheduledPaymentController::class,
                'scheduled_payments',
                \Galette\Filters\ScheduledPaymentsList::class,
                'rstart_date_filter',
            ],
            'documents' => [
                'documentsFilter',
                [],
                \Galette\Controllers\Crud\DocumentsController::class,
                'documents',
                \Galette\Filters\DocumentsList::class,
                'raw_start_date_filter',
            ],
            'mailings' => [
                'mailings_filter',
                [],
                \Galette\Controllers\Crud\MailingsController::class,
                'mailings',
                \Galette\Filters\MailingsList::class,
                'raw_start_date_filter',
            ],
            'history' => [
                'history_filter',
                [],
                \Galette\Controllers\HistoryController::class,
                'history',
                \Galette\Filters\HistoryList::class,
                'raw_start_date_filter',
            ],
        ];
    }

    /**
     * Get the session key of a list filters
     *
     * @param class-string<AbstractController> $controller_class Controller class
     * @param string                           $name             Filter name
     */
    private function getSessionKey(string $controller_class, string $name): string
    {
        $controller = new $controller_class($this->container);
        return $controller->getFilterName($name);
    }

    /**
     * Post filters, and get them back from the session
     *
     * @param string               $route Filter route
     * @param array<string,string> $args  Route arguments
     * @param string               $key   Session key
     * @param array<string,mixed>  $post  Posted data
     * @param array<string,mixed>  $flash Expected flash messages
     */
    private function post(string $route, array $args, string $key, array $post, array $flash = []): Pagination
    {
        $request = $this->createRequest($route, $args, 'POST');
        $request = $request->withParsedBody($post);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData($flash);

        $filters = $this->session->$key;
        $this->assertInstanceOf(Pagination::class, $filters);
        return $filters;
    }

    /**
     * Test rows per page and period
     *
     * @param string                           $route            Filter route
     * @param array<string,string>             $args             Route arguments
     * @param class-string<AbstractController> $controller_class Controller class
     * @param string                           $name             Filter name
     * @param class-string<Pagination>         $filters_class    Filters class
     * @param string                           $iso_start        Name of the ISO start date
     */
    #[DataProvider('listsProvider')]
    public function testShownRowsAndPeriod(
        string $route,
        array $args,
        string $controller_class,
        string $name,
        string $filters_class,
        string $iso_start
    ): void {
        $this->logSuperAdmin();
        $key = $this->getSessionKey($controller_class, $name);
        unset($this->session->$key);

        $filters = $this->post(
            route: $route,
            args: $args,
            key: $key,
            post: ['nbshow' => '50', 'start_date_filter' => '2024', 'end_date_filter' => '2025-02']
        );
        $this->assertInstanceOf($filters_class, $filters);
        $this->assertSame(50, $filters->show);
        $this->assertSame('2024-01-01', $filters->__get($iso_start));
        $this->assertSame('2025-02-28', $filters->__get(str_replace('start', 'end', $iso_start)));

        //a number of rows that is not a number is ignored; other fields are kept
        $filters = $this->post(route: $route, args: $args, key: $key, post: ['nbshow' => 'all']);
        $this->assertSame(50, $filters->show);
        $this->assertSame('2024-01-01', $filters->__get($iso_start));

        //only the posted end changes
        $filters = $this->post(
            route: $route,
            args: $args,
            key: $key,
            post: ['nbshow' => '0', 'start_date_filter' => '']
        );
        $this->assertSame(0, $filters->show);
        $this->assertNull($filters->__get($iso_start));
        $this->assertSame('2025-02-28', $filters->__get(str_replace('start', 'end', $iso_start)));

        unset($this->session->$key);
    }

    /**
     * Payment types filters
     *
     * @return array<string, array{string, array<string, string>, class-string<AbstractController>, string, bool}>
     */
    public static function paymentTypesProvider(): array
    {
        return [
            'contributions' => [
                'filterContributions',
                ['type' => 'contributions'],
                \Galette\Controllers\Crud\ContributionsController::class,
                'contributions',
                true,
            ],
            'scheduled payments' => [
                'filterScheduledPayments',
                [],
                \Galette\Controllers\Crud\ScheduledPaymentController::class,
                'scheduled_payments',
                false,
            ],
        ];
    }

    /**
     * Test payment type filter
     *
     * @param string                           $route            Filter route
     * @param array<string,string>             $args             Route arguments
     * @param class-string<AbstractController> $controller_class Controller class
     * @param string                           $name             Filter name
     * @param bool                             $schedulable      Whether scheduled payment type can be chosen
     */
    #[DataProvider('paymentTypesProvider')]
    public function testPaymentType(
        string $route,
        array $args,
        string $controller_class,
        string $name,
        bool $schedulable
    ): void {
        $this->logSuperAdmin();
        $key = $this->getSessionKey($controller_class, $name);
        unset($this->session->$key);

        $filters = $this->post(
            route: $route,
            args: $args,
            key: $key,
            post: ['payment_type_filter' => (string)PaymentType::CHECK]
        );
        $this->assertSame(PaymentType::CHECK, $filters->__get('payment_type_filter'));

        $unknown = ['error_detected' => ['- Unknown payment type!']];
        $filters = $this->post(
            route: $route,
            args: $args,
            key: $key,
            post: ['payment_type_filter' => '999'],
            flash: $unknown
        );
        $this->assertSame(PaymentType::CHECK, $filters->__get('payment_type_filter'));

        $filters = $this->post(
            route: $route,
            args: $args,
            key: $key,
            post: ['payment_type_filter' => (string)PaymentType::SCHEDULED],
            flash: $schedulable ? [] : $unknown
        );
        $this->assertSame(
            $schedulable ? PaymentType::SCHEDULED : PaymentType::CHECK,
            $filters->__get('payment_type_filter')
        );

        $filters = $this->post(route: $route, args: $args, key: $key, post: ['payment_type_filter' => '-1']);
        $this->assertNull($filters->__get('payment_type_filter'));

        unset($this->session->$key);
    }
}
