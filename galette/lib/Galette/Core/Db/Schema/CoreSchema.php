<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Schema;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Types\Types;

/**
 * Tables of Galette, described once for both MySQL and PostgreSQL
 *
 * Used to create the database of new instances. Any change also needs a migration, for
 * existing ones: update tests check that both give the same database.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CoreSchema
{
    /** @var array<string, TableBuilder> */
    private array $tables = [];
    private readonly bool $postgres;

    /**
     * Constructor
     *
     * @param string           $prefix   Tables prefix
     * @param AbstractPlatform $platform Database engine
     */
    public function __construct(
        private readonly string $prefix,
        private readonly AbstractPlatform $platform
    ) {
        $this->postgres = $platform instanceof PostgreSQLPlatform;
        $this->describeMembers();
        $this->describeContributions();
        $this->describeSettings();
        $this->describeDynamicFields();
        $this->describeAuthentication();
        $this->describeMailings();
        $this->describeWebhooks();
        $this->describeApi();
        $this->describeGroups();
        $this->describeRoles();
        $this->describeMiscellaneous();
        $this->applyEngineDifferences();
    }

    /**
     * Get the queries that drop all tables
     *
     * On MySQL, checks of foreign keys have to be disabled first.
     *
     * @return list<string>
     */
    public function getDropQueries(): array
    {
        return array_map(
            fn(string $name): string => 'DROP TABLE IF EXISTS ' . $this->prefix . $name . ($this->postgres ? ' CASCADE' : ''),
            array_keys($this->tables)
        );
    }

    /**
     * Get the queries that create tables and their indexes
     *
     * @return array<string, list<string>> Queries, by table name with its prefix
     */
    public function getTablesQueries(): array
    {
        $queries = [];
        foreach ($this->tables as $name => $builder) {
            $queries[$this->prefix . $name] = $this->platform->getCreateTableSQL($builder->build());
        }
        return $queries;
    }

    /**
     * Get the queries that create foreign keys, once all tables are there
     *
     * @return list<string>
     */
    public function getForeignKeysQueries(): array
    {
        $queries = [];
        foreach ($this->tables as $builder) {
            $table = $builder->build()->getObjectName()->toSQL($this->platform);
            foreach ($builder->getForeignKeys() as $foreign_key) {
                $queries[] = $this->platform->getCreateForeignKeySQL($foreign_key, $table);
            }
        }
        return $queries;
    }

    /**
     * Describe a table
     *
     * @param string $name Table name, without prefix
     */
    private function table(string $name): TableBuilder
    {
        return $this->tables[$name] = new TableBuilder($name, $this->prefix, $this->postgres);
    }

    /**
     * Members, and what is attached to them
     */
    private function describeMembers(): void
    {
        $this->table('statuts')
            ->id('id_statut')
            ->string('libelle_statut', 255, default: '')
            ->small('priorite_statut', default: 0);

        $this->table('titles')
            ->id('id_title')
            ->string('short_label', 10, default: '')
            ->string(
                name: 'long_label',
                length: 100,
                nullable: true,
                default: ''
            );

        $this->table('adherents')
            ->id('id_adh')
            ->reference('id_statut', 'statuts', 'id_statut')
            ->string('nom_adh', 255, default: '')
            ->string('prenom_adh', 255, default: '')
            ->string('pseudo_adh', 255, default: '')
            ->string('societe_adh', 200, nullable: true)
            ->reference(
                name: 'titre_adh',
                table: 'titles',
                column: 'id_title',
                nullable: true
            )
            ->date('ddn_adh', nullable: true)
            ->small('sexe_adh')
            ->longText('adresse_adh')
            ->string('cp_adh', 10, default: '')
            ->string('ville_adh', 200, default: '')
            ->string('region_adh', 200, default: '')
            ->string('pays_adh', 200, nullable: true)
            ->string('tel_adh', 50, nullable: true)
            ->string('gsm_adh', 50, nullable: true)
            ->string('email_adh', 255, nullable: true)
            ->longText('info_adh', nullable: true)
            ->longText('info_public_adh', nullable: true)
            ->string('prof_adh', 150, nullable: true)
            ->string('login_adh', 255, default: '')
            ->string('mdp_adh', 255, default: '')
            ->date('date_crea_adh')
            ->date('date_modif_adh')
            ->boolean('activite_adh', default: false)
            ->boolean('bool_admin_adh', default: false)
            ->boolean('bool_exempt_adh', default: false)
            ->boolean('bool_display_info', default: false)
            ->date('date_echeance', nullable: true)
            ->string('pref_lang', 20, nullable: true)
            ->string('lieu_naissance', 255, nullable: true)
            ->longText('gpgid', nullable: true)
            ->string('fingerprint', 255, nullable: true)
            ->string('num_adh', 255, nullable: true)
            ->string(
                name: 'dedup_key',
                length: 255,
                nullable: true,
                binary: true
            )
            ->string('email_verified', 255, nullable: true)
            ->datetime('date_email_verified', nullable: true)
            ->unique(['login_adh'], pgsql: 'galette_adherents_login_adh_idx')
            //members with the same name, whatever accents or case
            ->index(['dedup_key'], pgsql: 'galette_adherents_dedup_key_idx', mysql: 'galette_adherents_dedup_key');

        $this->table('socials')
            ->id('id_social')
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE,
                nullable: true
            )
            ->string('type', 250)
            ->string('url', 255, nullable: true)
            ->index(['type'], pgsql: 'galette_socials_idx');

        //parents of members, all equal; the oldest link comes first
        $this->table('members_parents')
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->reference(
                name: 'id_parent',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->boolean('can_edit', default: true)
            ->datetime('creation_date')
            ->primary('id_adh', 'id_parent')
            ->index(['id_parent'], pgsql: 'galette_members_parents_id_parent_idx');

        //a parent asked whoever has an email address to become one: grants nothing until it is accepted
        $this->table('members_parents_invitations')
            ->id('id_invitation')
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            //as it was entered; the member who has it, if any, is the only one who can answer
            ->string('email', 255)
            ->reference(
                name: 'id_parent',
                table: 'adherents',
                column: 'id_adh',
                //kept, as when nobody has the address: whoever invited is not told a member had it
                on_delete: ReferentialAction::SET_NULL,
                nullable: true
            )
            ->reference(
                name: 'id_inviter',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->boolean('can_edit', default: true)
            ->datetime('creation_date')
            //kept until it expires, hidden: whoever said no is not asked again
            ->datetime('refusal_date', nullable: true)
            ->unique(
                ['id_adh', 'email'],
                mysql: 'galette_members_parents_invitations_email',
                pgsql: 'galette_members_parents_invitations_email_idx'
            )
            ->index(['id_parent'], pgsql: 'galette_members_parents_invitations_id_parent_idx')
            ->index(['id_inviter'], pgsql: 'galette_members_parents_invitations_id_inviter_idx');

        //geographic positions, of members and of plugins objects
        $this->table('positions')
            ->string('object_type', 50, binary: true)
            ->unsigned('object_id')
            ->decimal('latitude', 9, 6)
            ->decimal('longitude', 9, 6)
            ->primary('object_type', 'object_id');
    }

    /**
     * Contributions, transactions and payments
     */
    private function describeContributions(): void
    {
        $this->table('paymenttypes')
            ->id('type_id')
            ->string('type_name', 255);

        $this->table('types_cotisation')
            ->id('id_type_cotis')
            ->string('libelle_type_cotis', 255, default: '')
            ->longText('description')
            ->decimal(
                name: 'amount',
                precision: 15,
                scale: 2,
                nullable: true
            )
            ->small('cotis_extension', default: 0);

        $this->table('transactions')
            ->id('trans_id')
            ->date('trans_date')
            ->decimal('trans_amount', 15, 2)
            ->string('trans_desc', 255, default: '')
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                nullable: true
            )
            ->reference(
                name: 'type_paiement_trans',
                table: 'paymenttypes',
                column: 'type_id',
                nullable: true
            );

        $this->table('cotisations')
            ->id('id_cotis')
            ->reference('id_adh', 'adherents', 'id_adh')
            ->reference('id_type_cotis', 'types_cotisation', 'id_type_cotis')
            ->decimal('montant_cotis', 15, 2)
            ->reference('type_paiement_cotis', 'paymenttypes', 'type_id')
            ->longText('info_cotis', nullable: true)
            ->date('date_enreg')
            ->date('date_debut_cotis')
            ->date('date_fin_cotis', nullable: true)
            ->reference(
                name: 'trans_id',
                table: 'transactions',
                column: 'trans_id',
                nullable: true
            );

        $this->table('payments_schedules')
            ->id('id_schedule')
            ->reference(
                name: 'id_cotis',
                table: 'cotisations',
                column: 'id_cotis',
                on_delete: ReferentialAction::CASCADE
            )
            ->reference('id_paymenttype', 'paymenttypes', 'type_id')
            ->date('creation_date')
            ->date('scheduled_date')
            ->decimal('amount', 15, 2)
            ->boolean('paid', nullable: true, default: false)
            ->longText('comment', nullable: true);
    }

    /**
     * Settings, texts and models
     */
    private function describeSettings(): void
    {
        //its only row is the database version
        $this->table('database')
            ->version('version');

        $this->table('plugins')
            ->string('plugin_id', 100)
            ->version('version', nullable: true)
            ->primary('plugin_id');

        $this->table('preferences')
            ->id('id_pref')
            ->string('nom_pref', 100, default: '')
            ->text('val_pref')
            ->unique(['nom_pref'], pgsql: 'galette_preferences_nom_pref_idx');

        //customized automatic mails; others are default ones, translated
        $this->table('texts')
            ->id('tid')
            ->string('tref', 20)
            ->string('tsubject', 256)
            ->longText('tbody')
            ->string('tlang', 16)
            ->string('tdefault_sum', 40, nullable: true)
            ->unique(['tref', 'tlang'], mysql: 'localizedtxt', pgsql: 'galette_texts_localizedtxt_idx');

        $this->table('l10n')
            ->string('text_orig', 255)
            ->string('text_orig_sum', 40)
            ->string('text_locale', 15)
            ->integer('text_nref', default: 1)
            ->string('text_trans', 255, default: '')
            ->primary('text_orig_sum', 'text_locale');

        $this->table('fields_categories')
            ->id('id_field_category')
            ->string('table_name', 30)
            ->string('category', 100)
            ->small('position');

        $this->table('fields_config')
            ->string('table_name', 30)
            ->string('field_id', 30)
            ->boolean('required')
            ->tiny('visible')
            ->small('position')
            ->reference('id_field_category', 'fields_categories', 'id_field_category')
            ->boolean('list_visible')
            ->small('list_position')
            ->small('width_in_forms', default: 1)
            ->primary('table_name', 'field_id');

        $this->table('pdfmodels')
            ->id('model_id')
            ->string('model_name', 50)
            ->small('model_type')
            ->longText('model_header', nullable: true)
            ->longText('model_footer', nullable: true)
            ->longText('model_body', nullable: true)
            ->longText('model_styles', nullable: true)
            ->string('model_title', 250, nullable: true)
            ->string('model_subtitle', 250, nullable: true)
            ->reference(
                name: 'model_parent',
                table: 'pdfmodels',
                column: 'model_id',
                nullable: true
            );

        $this->table('import_model')
            ->id('model_id')
            ->longText('model_fields', nullable: true)
            ->datetime('model_creation_date');
    }

    /**
     * Dynamic fields
     */
    private function describeDynamicFields(): void
    {
        $this->table('field_types')
            ->id('field_id')
            ->string('field_form', 50)
            ->integer('field_index', default: 0)
            ->string('field_name', 255, default: '')
            ->integer('field_perm', default: 1)
            ->integer('field_type', default: 0)
            ->boolean('field_required', default: false)
            ->integer('field_pos', default: 0)
            ->integer('field_width', nullable: true)
            ->integer('field_height', nullable: true)
            ->integer('field_min_size', nullable: true)
            ->integer('field_size', nullable: true)
            ->integer('field_repeat', nullable: true)
            ->longText('field_information', nullable: true)
            ->small('field_width_in_forms', default: 1)
            ->boolean('field_information_above', default: false)
            ->json('field_specifications', nullable: true)
            ->index(['field_form'], pgsql: 'galette_field_types_field_form_idx');

        $this->table('dynamic_fields')
            //could be id_adh, trans_id, id_cotis
            ->integer('item_id', default: 0)
            ->reference('field_id', 'field_types', 'field_id')
            ->string('field_form', 50)
            ->integer('val_index', default: 0)
            ->longText('field_val', nullable: true)
            ->primary('item_id', 'field_id', 'field_form', 'val_index');
    }

    /**
     * Passwords, two-factor authentication and temporary links
     */
    private function describeAuthentication(): void
    {
        $this->table('tmppasswds')
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->string('tmp_passwd', 250)
            ->datetime('date_crea_tmp_passwd')
            ->primary('id_adh');

        $this->table('tmplinks')
            ->string('hash', 250)
            ->small('target')
            ->unsigned('id')
            ->datetime('creation_date')
            ->primary('target', 'id');

        //codes sent to check email addresses
        $this->table('email_checks')
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->string('email', 255)
            ->string('code', 255)
            ->small('attempts', default: 0)
            ->datetime('creation_date')
            ->primary('id_adh');

        $this->table('twofactor')
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->string('secret', 255)
            ->boolean('enabled', default: false)
            ->datetime('date_crea')
            ->datetime('date_confirm', nullable: true)
            ->big('last_timeslice', nullable: true)
            ->primary('id_adh');

        $this->table('twofactor_codes')
            ->id('id_code')
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->string('code', 255)
            ->datetime('date_used', nullable: true)
            ->index(['id_adh'], pgsql: 'galette_twofactor_codes_adh', mysql: 'galette_twofactor_codes_adh');

        //authentication attempts throttling
        $this->table('auth_attempts')
            ->id('id_attempt')
            ->string('scope', 64)
            ->string('identifier', 255)
            ->integer('failures', default: 0)
            ->datetime('first_failure', nullable: true)
            ->datetime('last_failure', nullable: true)
            ->datetime('locked_until', nullable: true)
            ->unique(['scope', 'identifier'], mysql: 'galette_auth_attempts_scope');
    }

    /**
     * Mailings and reminders
     */
    private function describeMailings(): void
    {
        $this->table('mailing_history')
            ->id('mailing_id')
            ->reference(
                name: 'mailing_sender',
                table: 'adherents',
                column: 'id_adh',
                nullable: true
            )
            ->string('mailing_subject', 255)
            ->longText('mailing_body')
            ->datetime('mailing_date')
            ->longText('mailing_recipients')
            ->boolean('mailing_sent')
            ->string('mailing_sender_name', 255, nullable: true)
            ->string('mailing_sender_address', 255, nullable: true)
            ->boolean('mailing_public', default: false);

        $this->table('mailing_queue')
            ->id('mailing_queue_id')
            ->tiny('kind', default: 0)
            ->reference(
                name: 'mailing_id',
                table: 'mailing_history',
                column: 'mailing_id',
                on_delete: ReferentialAction::CASCADE,
                nullable: true
            )
            ->integer('reminder_type', nullable: true)
            ->unsigned('recipient_id', nullable: true)
            ->string('recipient_email', 255)
            ->string('recipient_name', 255)
            ->tiny('status', default: 0)
            ->unsigned('attempts', default: 0)
            ->longText('last_error', nullable: true)
            ->datetime('scheduled_at', nullable: true)
            ->datetime('claimed_at', nullable: true)
            ->datetime('sent_at', nullable: true)
            ->string('dedup_key', 64, nullable: true)
            ->index(
                ['status', 'scheduled_at'],
                pgsql: 'galette_mailing_queue_status_idx',
                mysql: 'galette_mailing_queue_status'
            )
            ->index(
                ['sent_at'],
                pgsql: 'galette_mailing_queue_sent_at_idx',
                mysql: 'galette_mailing_queue_sent_at'
            )
            ->unique(
                ['dedup_key'],
                mysql: 'galette_mailing_queue_dedup',
                pgsql: 'galette_mailing_queue_dedup_idx'
            );

        $this->table('reminders')
            ->id('reminder_id')
            ->integer('reminder_type')
            ->reference(
                name: 'reminder_dest',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE,
                nullable: true
            )
            ->datetime('reminder_date')
            ->boolean('reminder_success', default: false)
            ->boolean('reminder_nomail', default: true)
            ->longText('reminder_comment', nullable: true);
    }

    /**
     * Outgoing webhooks, and the queue of their deliveries
     */
    private function describeWebhooks(): void
    {
        $this->table('webhooks')
            ->id('id_webhook')
            ->string('name', 100)
            ->string('url', 2048, binary: true)
            ->string('secret', 255, binary: true)
            ->text('events')
            ->tiny('access_level', default: 2)
            ->boolean('active', default: true)
            ->datetime('creation_date')
            ->datetime('modification_date');

        $this->table('webhooks_deliveries')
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
            );
    }

    /**
     * Access to the API, OAuth and OpenID Connect; only hashes of tokens and codes are stored
     */
    private function describeApi(): void
    {
        //applications members can give an access to the API
        $this->table('oauth_clients')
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
            ->unique(['client_id'], mysql: 'galette_oauth_clients_client_id');

        //personal access tokens
        $this->table('api_tokens')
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
            ->unique(['token_hash'], mysql: 'galette_api_tokens_hash');

        //authorization codes, until they expire
        $this->table('oauth_codes')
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
            ->primary('code_hash');

        //refresh tokens, kept a few seconds without id_token once used
        $this->table('oauth_refresh_tokens')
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
            );

        //what members agreed to give each application
        $this->table('oauth_consents')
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
            ->primary('id_adh', 'id_client');

        //keys OpenID Connect identity tokens are signed with; private ones are encrypted
        $this->table('oauth_keys')
            ->id('id_key')
            ->string('kid', 64, binary: true)
            ->text('public_key', binary: true)
            ->text('private_key', binary: true)
            ->datetime('creation_date')
            ->datetime('retired_date', nullable: true)
            ->unique(['kid'], mysql: 'galette_oauth_keys_kid');
    }

    /**
     * Groups, their managers and their members
     */
    private function describeGroups(): void
    {
        $this->table('groups')
            ->id('id_group')
            ->string('group_name', 250)
            ->datetime('creation_date')
            ->reference(
                name: 'parent_group',
                table: 'groups',
                column: 'id_group',
                nullable: true
            );

        foreach (['groups_managers', 'groups_members'] as $table) {
            $this->table($table)
                ->reference('id_group', 'groups', 'id_group')
                ->reference('id_adh', 'adherents', 'id_adh')
                ->primary('id_group', 'id_adh');
        }
    }

    /**
     * Roles based access control
     */
    private function describeRoles(): void
    {
        $this->table('roles')
            ->id('id_role')
            ->string('role_key', 50, nullable: true)
            ->string('name', 100)
            ->reference(
                name: 'id_parent',
                table: 'roles',
                column: 'id_role',
                on_delete: ReferentialAction::SET_NULL,
                nullable: true
            )
            ->unique(['role_key'])
            ->unique(['name']);

        $this->table('roles_permissions')
            ->reference(
                name: 'id_role',
                table: 'roles',
                column: 'id_role',
                on_delete: ReferentialAction::CASCADE
            )
            ->string('permission', 100)
            ->primary('id_role', 'permission');

        $this->table('members_roles')
            ->id('id_member_role')
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->reference(
                name: 'id_role',
                table: 'roles',
                column: 'id_role',
                on_delete: ReferentialAction::CASCADE
            )
            ->reference(
                name: 'id_group',
                table: 'groups',
                column: 'id_group',
                on_delete: ReferentialAction::CASCADE,
                nullable: true
            )
            ->unique(['id_adh', 'id_role', 'id_group']);

        $this->table('known_permissions')
            ->string('permission', 100)
            ->primary('permission');
    }

    /**
     * Logs, saved searches and documents
     */
    private function describeMiscellaneous(): void
    {
        $this->table('logs')
            ->id('id_log')
            ->datetime('date_log')
            ->string('ip_log', 46, default: '')
            ->string('adh_log', 255, default: '')
            ->longText('text_log', nullable: true)
            ->longText('action_log', nullable: true)
            ->longText('sql_log', nullable: true);

        $this->table('searches')
            ->id('search_id')
            ->string('name', 100, nullable: true)
            ->string('form', 50)
            ->longText('parameters')
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE,
                nullable: true
            )
            ->datetime('creation_date');

        $this->table('documents')
            ->id('id_document')
            ->string('type', 250)
            ->small('visible')
            ->string('filename', 255, nullable: true)
            ->longText('comment', nullable: true)
            ->datetime('creation_date')
            ->index(['type'], pgsql: 'galette_documents_idx');
    }

    /**
     * Differences between MySQL and PostgreSQL databases, not to be extended
     *
     * They come from the scripts written separately for each engine. Removing one
     * requires a database update.
     */
    private function applyEngineDifferences(): void
    {
        if (!$this->postgres) {
            $this->tables['dynamic_fields']->column('field_id')->setDefaultValue(0);
            return;
        }

        $nullable = [
            'adherents'          => ['bool_admin_adh', 'bool_exempt_adh', 'bool_display_info'],
            'field_types'        => ['field_required', 'field_information_above'],
            'fields_config'      => ['id_field_category'],
            'mailing_history'    => ['mailing_sent'],
            'payments_schedules' => ['id_cotis', 'id_paymenttype'],
            'reminders'          => ['reminder_success', 'reminder_nomail']
        ];
        foreach ($nullable as $table => $columns) {
            foreach ($columns as $column) {
                $this->tables[$table]->column($column)->setNotNull(notNull: false);
            }
        }

        $this->tables['mailing_history']->column('mailing_sent')->setDefaultValue(defaultValue: false);
        $this->tables['preferences']->column('val_pref')->setDefaultValue('');
        $this->tables['fields_config']->column('visible')->setTypeName(Types::INTEGER);
        $this->tables['searches']->column('parameters')->setTypeName(Types::JSONB);
    }
}
