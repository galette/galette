<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Controllers\CrudController;
use Galette\Tests\GaletteRoutingTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Cancelled forms
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AllowMockObjectsWithoutExpectations]
class CancelFormTest extends GaletteRoutingTestCase
{
    /**
     * Forms that can be cancelled
     *
     * @return array<string, array{string, array<string, string>, class-string<CrudController>}>
     */
    public static function formsProvider(): array
    {
        return [
            'contributions types' => [
                'doAddContributionType',
                [],
                \Galette\Controllers\Crud\ContributionsTypesController::class,
            ],
            'documents' => [
                'doAddDocument',
                [],
                \Galette\Controllers\Crud\DocumentsController::class,
            ],
            'add dynamic field' => [
                'doAddDynamicField',
                ['form_name' => 'adh'],
                \Galette\Controllers\Crud\DynamicFieldsController::class,
            ],
            'edit dynamic field' => [
                'doEditDynamicField',
                ['form_name' => 'contrib', 'id' => '1'],
                \Galette\Controllers\Crud\DynamicFieldsController::class,
            ],
            'payment types' => [
                'storePaymentType',
                [],
                \Galette\Controllers\Crud\PaymentTypeController::class,
            ],
            'roles' => [
                'doEditRole',
                ['id' => '1'],
                \Galette\Controllers\Crud\RolesController::class,
            ],
            'saved searches' => [
                'doEditSearch',
                ['id' => '1'],
                \Galette\Controllers\Crud\SavedSearchesController::class,
            ],
            'scheduled payments' => [
                'doAddScheduledPayment',
                ['id_cotis' => '1'],
                \Galette\Controllers\Crud\ScheduledPaymentController::class,
            ],
            'status' => [
                'doAddStatus',
                [],
                \Galette\Controllers\Crud\StatusController::class,
            ],
            'titles' => [
                'storeTitle',
                [],
                \Galette\Controllers\Crud\TitlesController::class,
            ],
            'webhooks' => [
                'doAddWebhook',
                [],
                \Galette\Controllers\Crud\WebhooksController::class,
            ],
        ];
    }

    /**
     * Test a cancelled form redirects to its cancel URI, and changes nothing
     *
     * @param string                       $route            Form storage route
     * @param array<string, string>        $args             Route arguments
     * @param class-string<CrudController> $controller_class Controller class
     */
    #[DataProvider('formsProvider')]
    public function testCancel(string $route, array $args, string $controller_class): void
    {
        $this->logSuperAdmin();

        $request = $this->createRequest($route, $args, 'POST');
        $request = $request->withParsedBody(['cancel' => '1']);
        $test_response = $this->app->handle($request);

        $controller = $this->container->make($controller_class);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(
            [$controller->cancelUri($args)],
            $test_response->getHeader('Location')
        );
        $this->expectFlashData([]);
    }
}
