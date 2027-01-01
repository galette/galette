--
-- This file is part of Galette (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

-- Database of Galette 0.70, as updated from 0.60: the oldest one that can be updated

CREATE SEQUENCE adherents_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    MAXVALUE 2147483647
    CACHE 1;

CREATE SEQUENCE cotisations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    MAXVALUE 2147483647
    CACHE 1;

CREATE TABLE galette_adherents (
    id_adh integer DEFAULT nextval(('adherents_id_seq'::text)::regclass) NOT NULL,
    id_statut integer DEFAULT 4 NOT NULL,
    nom_adh character varying(20) DEFAULT ''::character varying NOT NULL,
    prenom_adh character varying(20) DEFAULT NULL::character varying,
    pseudo_adh character varying(20) DEFAULT NULL::character varying,
    titre_adh smallint DEFAULT '0'::smallint NOT NULL,
    ddn_adh date DEFAULT '1901-01-01'::date,
    adresse_adh character varying(150) DEFAULT ''::character varying NOT NULL,
    adresse2_adh character varying(150) DEFAULT NULL::character varying,
    cp_adh character varying(10) DEFAULT ''::character varying NOT NULL,
    ville_adh character varying(50) DEFAULT ''::character varying NOT NULL,
    pays_adh character varying(50) DEFAULT NULL::character varying,
    tel_adh character varying(20),
    gsm_adh character varying(20),
    email_adh character varying(150),
    url_adh character varying(200),
    icq_adh character varying(20),
    msn_adh character varying(150),
    jabber_adh character varying(150),
    info_adh text,
    info_public_adh text,
    prof_adh character varying(150),
    login_adh character varying(20) DEFAULT ''::character varying NOT NULL,
    date_crea_adh date DEFAULT '1901-01-01'::date NOT NULL,
    activite_adh boolean DEFAULT false NOT NULL,
    bool_admin_adh boolean DEFAULT false,
    bool_exempt_adh boolean DEFAULT false,
    bool_display_info boolean DEFAULT false,
    date_echeance date,
    pref_lang character varying(20) DEFAULT 'fr_FR'::character varying,
    lieu_naissance character varying(20) DEFAULT ''::character varying,
    gpgid character varying(8),
    fingerprint character varying(50),
    mdp_adh character varying(40),
    societe_adh character varying(20) DEFAULT NULL::character varying,
    date_modif_adh date DEFAULT '1901-01-01'::date NOT NULL
);

CREATE TABLE galette_cotisations (
    id_cotis integer DEFAULT nextval(('cotisations_id_seq'::text)::regclass) NOT NULL,
    id_adh integer DEFAULT 0 NOT NULL,
    id_type_cotis integer DEFAULT 0 NOT NULL,
    montant_cotis real DEFAULT '0'::real,
    info_cotis text,
    date_enreg date DEFAULT '1901-01-01'::date NOT NULL,
    date_debut_cotis date DEFAULT '1901-01-01'::date NOT NULL,
    date_fin_cotis date DEFAULT '1901-01-01'::date NOT NULL,
    trans_id integer,
    type_paiement_cotis smallint DEFAULT '0'::smallint NOT NULL
);

CREATE TABLE galette_database (
    version numeric NOT NULL
);

CREATE TABLE galette_dynamic_fields (
    item_id integer DEFAULT 0 NOT NULL,
    field_id integer DEFAULT 0 NOT NULL,
    field_form character varying(10) NOT NULL,
    val_index integer DEFAULT 0 NOT NULL,
    field_val text DEFAULT ''::text
);

CREATE TABLE galette_field_types (
    field_id integer DEFAULT nextval(('galette_field_types_id_seq'::text)::regclass) NOT NULL,
    field_form character varying(10) NOT NULL,
    field_index integer DEFAULT 0 NOT NULL,
    field_name character varying(40) DEFAULT ''::character varying NOT NULL,
    field_perm integer DEFAULT 0 NOT NULL,
    field_type integer DEFAULT 0 NOT NULL,
    field_required boolean DEFAULT false,
    field_pos integer DEFAULT 0 NOT NULL,
    field_width integer,
    field_height integer,
    field_size integer,
    field_repeat boolean DEFAULT false,
    field_layout integer
);

CREATE SEQUENCE galette_field_types_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    MAXVALUE 2147483647
    CACHE 1;

CREATE TABLE galette_fields_categories (
    id_field_category integer DEFAULT nextval(('galette_fields_categories_id_seq'::text)::regclass) NOT NULL,
    table_name character varying(30) NOT NULL,
    category character varying(50) NOT NULL,
    "position" integer NOT NULL
);

CREATE TABLE galette_fields_config (
    table_name character varying(30) NOT NULL,
    field_id character varying(30) NOT NULL,
    required boolean NOT NULL,
    visible boolean NOT NULL,
    "position" integer NOT NULL,
    id_field_category integer
);

CREATE TABLE galette_groups (
    id_group integer DEFAULT nextval(('galette_groups_id_seq'::text)::regclass) NOT NULL,
    group_name character varying(50) NOT NULL,
    creation_date timestamp without time zone NOT NULL,
    parent_group integer
);

CREATE SEQUENCE galette_groups_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    MAXVALUE 2147483647
    CACHE 1;

CREATE TABLE galette_groups_managers (
    id_group integer NOT NULL,
    id_adh integer NOT NULL
);

CREATE TABLE galette_groups_members (
    id_group integer NOT NULL,
    id_adh integer NOT NULL
);

CREATE TABLE galette_l10n (
    text_orig character varying(40) NOT NULL,
    text_locale character varying(15) NOT NULL,
    text_nref integer DEFAULT 1 NOT NULL,
    text_trans character varying(40) DEFAULT ''::character varying NOT NULL
);

CREATE TABLE galette_logs (
    id_log integer DEFAULT nextval(('logs_id_seq'::text)::regclass) NOT NULL,
    date_log timestamp without time zone NOT NULL,
    ip_log character varying(30) DEFAULT ''::character varying NOT NULL,
    adh_log character varying(41) DEFAULT ''::character varying NOT NULL,
    text_log text,
    action_log text,
    sql_log text
);

CREATE TABLE galette_mailing_history (
    mailing_id integer DEFAULT nextval(('galette_mailing_history_id_seq'::text)::regclass) NOT NULL,
    mailing_sender integer,
    mailing_subject character varying(255) NOT NULL,
    mailing_body text NOT NULL,
    mailing_date timestamp without time zone NOT NULL,
    mailing_recipients text NOT NULL,
    mailing_sent boolean DEFAULT false
);

CREATE SEQUENCE galette_mailing_history_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    MAXVALUE 2147483647
    CACHE 1;

CREATE TABLE galette_pictures (
    id_adh integer DEFAULT 0 NOT NULL,
    picture bytea NOT NULL,
    format character varying(30) DEFAULT ''::character varying NOT NULL
);

CREATE TABLE galette_preferences (
    id_pref integer DEFAULT nextval(('galette_preferences_id_seq'::text)::regclass) NOT NULL,
    nom_pref character varying(100) DEFAULT ''::character varying NOT NULL,
    val_pref character varying(200) DEFAULT ''::character varying NOT NULL
);

CREATE SEQUENCE galette_preferences_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    MAXVALUE 2147483647
    CACHE 1;

CREATE TABLE galette_required (
    field_id character varying(20) NOT NULL,
    required boolean DEFAULT false NOT NULL
);

CREATE TABLE galette_statuts (
    id_statut integer DEFAULT nextval(('galette_statuts_id_seq'::text)::regclass) NOT NULL,
    libelle_statut character varying(20) DEFAULT ''::character varying NOT NULL,
    priorite_statut smallint DEFAULT '0'::smallint NOT NULL
);

CREATE SEQUENCE galette_statuts_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    MAXVALUE 2147483647
    CACHE 1;

CREATE TABLE galette_texts (
    tid integer DEFAULT nextval(('galette_texts_id_seq'::text)::regclass) NOT NULL,
    tref character varying(20) NOT NULL,
    tsubject character varying(256) NOT NULL,
    tbody text NOT NULL,
    tlang character varying(16) NOT NULL,
    tcomment character varying(64) NOT NULL
);

CREATE TABLE galette_tmppasswds (
    id_adh integer NOT NULL,
    tmp_passwd character varying(40) NOT NULL,
    date_crea_tmp_passwd timestamp without time zone NOT NULL
);

CREATE TABLE galette_transactions (
    trans_id integer DEFAULT nextval(('galette_transactions_id_seq'::text)::regclass) NOT NULL,
    trans_date date DEFAULT '1901-01-01'::date NOT NULL,
    trans_amount real DEFAULT '0'::real,
    trans_desc character varying(30) DEFAULT ''::character varying NOT NULL,
    id_adh integer
);

CREATE SEQUENCE galette_transactions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    MAXVALUE 2147483647
    CACHE 1;

CREATE TABLE galette_types_cotisation (
    id_type_cotis integer DEFAULT nextval(('galette_types_cotisation_id_seq'::text)::regclass) NOT NULL,
    libelle_type_cotis character varying(30) DEFAULT ''::character varying NOT NULL,
    cotis_extension boolean DEFAULT false
);

CREATE SEQUENCE galette_types_cotisation_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    MAXVALUE 2147483647
    CACHE 1;

CREATE SEQUENCE logs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    MAXVALUE 2147483647
    CACHE 1;

INSERT INTO galette_database VALUES (0.700);

INSERT INTO galette_preferences VALUES (1, 'pref_pays', '-');
INSERT INTO galette_preferences VALUES (2, 'pref_website', '');
INSERT INTO galette_preferences VALUES (3, 'pref_mail_method', '0');
INSERT INTO galette_preferences VALUES (5, 'pref_membership_ext', '12');
INSERT INTO galette_preferences VALUES (6, 'pref_beg_membership', '');
INSERT INTO galette_preferences VALUES (7, 'pref_email_reply_to', '');
INSERT INTO galette_preferences VALUES (4, 'pref_mail_smtp_host', '0');

INSERT INTO galette_statuts VALUES (1, 'Président', 0);
INSERT INTO galette_statuts VALUES (2, 'Trésorier', 10);
INSERT INTO galette_statuts VALUES (4, 'Membre actif', 30);
INSERT INTO galette_statuts VALUES (5, 'Membre bienfaiteur', 40);
INSERT INTO galette_statuts VALUES (6, 'Membre fondateur', 50);
INSERT INTO galette_statuts VALUES (3, 'Secrétaire', 20);
INSERT INTO galette_statuts VALUES (7, 'Ancien', 60);
INSERT INTO galette_statuts VALUES (8, 'Personne morale', 70);
INSERT INTO galette_statuts VALUES (9, 'Non membre', 80);
INSERT INTO galette_statuts VALUES (10, 'Vice-président', 5);

INSERT INTO galette_types_cotisation VALUES (4, 'Donation en nature', false);
INSERT INTO galette_types_cotisation VALUES (5, 'Donation pécuniaire', false);
INSERT INTO galette_types_cotisation VALUES (6, 'Partenariat', false);
INSERT INTO galette_types_cotisation VALUES (1, 'Cotisation annuelle normale', true);
INSERT INTO galette_types_cotisation VALUES (2, 'Cotisation annuelle réduite', true);
INSERT INTO galette_types_cotisation VALUES (3, 'Cotisation entreprise', true);
INSERT INTO galette_types_cotisation VALUES (7, 'Cotisation annuelle (a payer)', true);

SELECT pg_catalog.setval('adherents_id_seq', 1, false);

SELECT pg_catalog.setval('cotisations_id_seq', 1, false);

SELECT pg_catalog.setval('galette_field_types_id_seq', 1, false);

SELECT pg_catalog.setval('galette_groups_id_seq', 1, false);

SELECT pg_catalog.setval('galette_mailing_history_id_seq', 1, false);

SELECT pg_catalog.setval('galette_preferences_id_seq', 7, true);

SELECT pg_catalog.setval('galette_statuts_id_seq', 10, true);

SELECT pg_catalog.setval('galette_transactions_id_seq', 1, false);

SELECT pg_catalog.setval('galette_types_cotisation_id_seq', 7, true);

SELECT pg_catalog.setval('logs_id_seq', 1, false);

ALTER TABLE ONLY galette_adherents
    ADD CONSTRAINT galette_adherents_pkey PRIMARY KEY (id_adh);

ALTER TABLE ONLY galette_cotisations
    ADD CONSTRAINT galette_cotisation_pkey PRIMARY KEY (id_cotis);

ALTER TABLE ONLY galette_dynamic_fields
    ADD CONSTRAINT galette_dynamic_fields_pkey PRIMARY KEY (item_id, field_id, field_form, val_index);

ALTER TABLE ONLY galette_field_types
    ADD CONSTRAINT galette_field_types_pkey PRIMARY KEY (field_id);

ALTER TABLE ONLY galette_fields_categories
    ADD CONSTRAINT galette_fields_categories_pkey PRIMARY KEY (id_field_category);

ALTER TABLE ONLY galette_fields_config
    ADD CONSTRAINT galette_fields_config_pkey PRIMARY KEY (table_name, field_id);

ALTER TABLE ONLY galette_groups_managers
    ADD CONSTRAINT galette_groups_managers_pkey PRIMARY KEY (id_group, id_adh);

ALTER TABLE ONLY galette_groups_members
    ADD CONSTRAINT galette_groups_members_pkey PRIMARY KEY (id_group, id_adh);

ALTER TABLE ONLY galette_groups
    ADD CONSTRAINT galette_groups_pkey PRIMARY KEY (id_group);

ALTER TABLE ONLY galette_l10n
    ADD CONSTRAINT galette_l10n_pkey PRIMARY KEY (text_orig, text_locale);

ALTER TABLE ONLY galette_logs
    ADD CONSTRAINT galette_logs_pkey PRIMARY KEY (id_log);

ALTER TABLE ONLY galette_mailing_history
    ADD CONSTRAINT galette_mailing_history_pkey PRIMARY KEY (mailing_id);

ALTER TABLE ONLY galette_pictures
    ADD CONSTRAINT galette_pictures_pkey PRIMARY KEY (id_adh);

ALTER TABLE ONLY galette_preferences
    ADD CONSTRAINT galette_preferences_pkey PRIMARY KEY (id_pref);

ALTER TABLE ONLY galette_required
    ADD CONSTRAINT galette_required_pkey PRIMARY KEY (field_id);

ALTER TABLE ONLY galette_statuts
    ADD CONSTRAINT galette_statuts_pkey PRIMARY KEY (id_statut);

ALTER TABLE ONLY galette_texts
    ADD CONSTRAINT galette_texts_pkey PRIMARY KEY (tid);

ALTER TABLE ONLY galette_tmppasswds
    ADD CONSTRAINT galette_tmppasswds_pkey PRIMARY KEY (id_adh);

ALTER TABLE ONLY galette_transactions
    ADD CONSTRAINT galette_transactions_pkey PRIMARY KEY (trans_id);

ALTER TABLE ONLY galette_types_cotisation
    ADD CONSTRAINT galette_types_cotisation_pkey PRIMARY KEY (id_type_cotis);

ALTER TABLE ONLY galette_groups
    ADD CONSTRAINT name UNIQUE (group_name);

CREATE UNIQUE INDEX galette_adherents_idx ON galette_adherents USING btree (id_adh);

CREATE UNIQUE INDEX galette_cotisations_idx ON galette_cotisations USING btree (id_cotis);

CREATE INDEX galette_dynamic_fields_item_idx ON galette_dynamic_fields USING btree (item_id);

CREATE INDEX galette_field_types_form_idx ON galette_field_types USING btree (field_form);

CREATE UNIQUE INDEX galette_field_types_idx ON galette_field_types USING btree (field_id);

CREATE UNIQUE INDEX galette_l10n_idx ON galette_l10n USING btree (text_orig, text_locale);

CREATE UNIQUE INDEX galette_login_idx ON galette_adherents USING btree (login_adh);

CREATE UNIQUE INDEX galette_logs_idx ON galette_logs USING btree (id_log);

CREATE UNIQUE INDEX galette_preferences_idx ON galette_preferences USING btree (id_pref);

CREATE UNIQUE INDEX galette_preferences_name ON galette_preferences USING btree (nom_pref);

CREATE UNIQUE INDEX galette_statuts_idx ON galette_statuts USING btree (id_statut);

CREATE UNIQUE INDEX galette_tmppasswds_idx ON galette_tmppasswds USING btree (id_adh);

CREATE UNIQUE INDEX galette_transactions_idx ON galette_transactions USING btree (trans_id);

CREATE UNIQUE INDEX galette_types_cotisation_idx ON galette_types_cotisation USING btree (id_type_cotis);

ALTER TABLE ONLY galette_adherents
    ADD CONSTRAINT galette_adherents_id_statut_fkey FOREIGN KEY (id_statut) REFERENCES galette_statuts(id_statut);

ALTER TABLE ONLY galette_fields_config
    ADD CONSTRAINT galette_fields_config_id_field_category_fkey FOREIGN KEY (id_field_category) REFERENCES galette_fields_categories(id_field_category) ON UPDATE CASCADE ON DELETE RESTRICT;

ALTER TABLE ONLY galette_groups_managers
    ADD CONSTRAINT galette_groups_managers_id_adh_fkey FOREIGN KEY (id_adh) REFERENCES galette_adherents(id_adh) ON UPDATE CASCADE ON DELETE RESTRICT;

ALTER TABLE ONLY galette_groups_managers
    ADD CONSTRAINT galette_groups_managers_id_group_fkey FOREIGN KEY (id_group) REFERENCES galette_groups(id_group) ON UPDATE CASCADE ON DELETE RESTRICT;

ALTER TABLE ONLY galette_groups_members
    ADD CONSTRAINT galette_groups_members_id_adh_fkey FOREIGN KEY (id_adh) REFERENCES galette_adherents(id_adh) ON UPDATE CASCADE ON DELETE RESTRICT;

ALTER TABLE ONLY galette_groups_members
    ADD CONSTRAINT galette_groups_members_id_group_fkey FOREIGN KEY (id_group) REFERENCES galette_groups(id_group) ON UPDATE CASCADE ON DELETE RESTRICT;

ALTER TABLE ONLY galette_groups
    ADD CONSTRAINT galette_groups_parent_group_fkey FOREIGN KEY (parent_group) REFERENCES galette_groups(id_group) ON UPDATE CASCADE ON DELETE RESTRICT;

ALTER TABLE ONLY galette_mailing_history
    ADD CONSTRAINT galette_mailing_history_mailing_sender_fkey FOREIGN KEY (mailing_sender) REFERENCES galette_adherents(id_adh) ON UPDATE CASCADE ON DELETE RESTRICT;

