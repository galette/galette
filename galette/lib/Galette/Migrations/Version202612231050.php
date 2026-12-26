<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Schema\TableBuilder;

/**
 * Create outgoing webhooks, and the queue of their deliveries
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231050 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Webhooks');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->createTable('webhooks', static fn(TableBuilder $table) => $table
            ->id('id_webhook')
            ->string('name', 100)
            ->string('url', 2048, binary: true)
            ->string('secret', 255, binary: true)
            ->text('events')
            ->tiny('access_level', default: 2)
            ->boolean('active', default: true)
            ->datetime('creation_date')
            ->datetime('modification_date'));
        $this->createTable('webhooks_deliveries', static fn(TableBuilder $table) => $table
            ->id('id_delivery')
            ->reference(
                name: 'id_webhook',
                table: 'webhooks',
                column: 'id_webhook',
                on_delete: ReferentialAction::CASCADE
            )
            ->string('message_id', 64)
            ->string('event_type', 100)
            ->longText('payload')
            ->tiny('access_level')
            ->tiny('status', default: 0)
            ->unsigned('attempts', default: 0)
            ->datetime('next_attempt_at', nullable: true)
            ->datetime('claimed_at', nullable: true)
            ->datetime('delivered_at', nullable: true)
            ->datetime('last_attempt_at', nullable: true)
            ->small('response_code', nullable: true)
            ->text('last_error', nullable: true)
            ->datetime('creation_date')
            ->unique(['id_webhook', 'message_id'], mysql: 'galette_webhooks_deliveries_message')
            ->index(
                ['status', 'next_attempt_at'],
                pgsql: 'galette_webhooks_deliveries_status_idx',
                mysql: 'galette_webhooks_deliveries_status'
            )
            ->index(
                ['last_attempt_at'],
                pgsql: 'galette_webhooks_deliveries_last_attempt_idx',
                mysql: 'galette_webhooks_deliveries_last_attempt'
            ));
    }
}
