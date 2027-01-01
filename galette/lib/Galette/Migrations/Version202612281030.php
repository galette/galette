<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Schema\TableBuilder;

/**
 * Create what other applications need: accesses to the API, and webhooks
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612281030 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('API and webhooks');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->createWebhooks();
        $this->createApplications();
    }

    /**
     * Create outgoing webhooks, and the queue of their deliveries
     */
    private function createWebhooks(): void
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

    /**
     * Create applications members can give an access to the API, with their tokens, codes and keys
     */
    private function createApplications(): void
    {
        $this->createTable('oauth_clients', static fn(TableBuilder $table) => $table
            ->id('id_client')
            ->string('name', 100)
            ->string('client_id', 64, binary: true)
            ->string(
                name: 'secret_hash',
                length: 64,
                nullable: true,
                binary: true,
                fixed: true
            )
            ->text('redirect_uris', binary: true)
            ->string('scopes', 255, binary: true)
            ->boolean('active', default: true)
            ->boolean('trusted', default: false)
            ->string(
                name: 'access_level',
                length: 20,
                default: 'active',
                binary: true
            )
            ->text('logout_uris', nullable: true, binary: true)
            ->datetime('creation_date')
            ->unique(['client_id'], mysql: 'galette_oauth_clients_client_id'));
        $this->createTable('api_tokens', static fn(TableBuilder $table) => $table
            ->id('id_token')
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->reference(
                name: 'id_client',
                table: 'oauth_clients',
                column: 'id_client',
                on_delete: ReferentialAction::CASCADE,
                nullable: true
            )
            ->string('name', 100)
            ->string(
                name: 'token_hash',
                length: 64,
                binary: true,
                fixed: true
            )
            ->string('scopes', 255, binary: true)
            ->text('allowed_addresses', nullable: true, binary: true)
            ->datetime('creation_date')
            ->datetime('last_used_date', nullable: true)
            ->datetime('expiration_date', nullable: true)
            ->unique(['token_hash'], mysql: 'galette_api_tokens_hash'));
        $this->createTable('oauth_codes', static fn(TableBuilder $table) => $table
            ->string(name: 'code_hash', length: 64, binary: true, fixed: true)
            ->reference(
                name: 'id_client',
                table: 'oauth_clients',
                column: 'id_client',
                on_delete: ReferentialAction::CASCADE
            )
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->datetime('expiration_date')
            ->string(
                name: 'nonce',
                length: 255,
                nullable: true,
                binary: true
            )
            ->big('auth_time', nullable: true)
            ->string(
                name: 'family',
                length: 32,
                nullable: true,
                binary: true,
                fixed: true
            )
            ->datetime('used_date', nullable: true)
            ->primary('code_hash'));
        $this->createTable('oauth_refresh_tokens', static fn(TableBuilder $table) => $table
            ->string(
                name: 'token_hash',
                length: 64,
                binary: true,
                fixed: true
            )
            ->string(
                name: 'family',
                length: 32,
                binary: true,
                fixed: true
            )
            ->reference(
                name: 'id_token',
                table: 'api_tokens',
                column: 'id_token',
                on_delete: ReferentialAction::CASCADE,
                nullable: true
            )
            ->datetime('expiration_date')
            ->primary('token_hash')
            ->index(
                ['family'],
                pgsql: 'galette_oauth_refresh_tokens_family_idx',
                mysql: 'galette_oauth_refresh_tokens_family'
            ));
        $this->createTable('oauth_consents', static fn(TableBuilder $table) => $table
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->reference(
                name: 'id_client',
                table: 'oauth_clients',
                column: 'id_client',
                on_delete: ReferentialAction::CASCADE
            )
            ->string('scopes', 255, binary: true)
            ->datetime('consent_date')
            ->primary('id_adh', 'id_client'));
        $this->createTable('oauth_keys', static fn(TableBuilder $table) => $table
            ->id('id_key')
            ->string('kid', 64, binary: true)
            ->text('public_key', binary: true)
            ->text('private_key', binary: true)
            ->datetime('creation_date')
            ->datetime('retired_date', nullable: true)
            ->unique(['kid'], mysql: 'galette_oauth_keys_kid'));

        //Galette mobile application; a public one, it has no secret
        $clients = $this->getTableName('oauth_clients');
        $known = $this->connection->fetchOne('SELECT id_client FROM ' . $clients . " WHERE client_id = 'galette-mobile'");
        if ($known === false) {
            $this->execute(
                'INSERT INTO ' . $clients . ' (name, client_id, redirect_uris, scopes, creation_date)'
                . " VALUES ('Galette Mobile', 'galette-mobile', 'eu.galette:/oauth', 'read', CURRENT_TIMESTAMP)"
            );
        }
    }
}
