--
-- This file is part of Galette (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

-- CREATE DATABASE `galette` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

SET FOREIGN_KEY_CHECKS=0;

DROP TABLE IF EXISTS galette_adherents;
CREATE TABLE galette_adherents (
  id_adh int unsigned NOT NULL auto_increment,
  id_statut int unsigned NOT NULL,
  nom_adh varchar(255) NOT NULL default '',
  prenom_adh varchar(255) NOT NULL default '',
  pseudo_adh varchar(255) NOT NULL default '',
  societe_adh varchar(200) default NULL,
  titre_adh int unsigned default NULL,
  ddn_adh date,
  sexe_adh smallint NOT NULL,
  adresse_adh LONGTEXT NOT NULL,
  cp_adh varchar(10) NOT NULL default '',
  ville_adh varchar(200) NOT NULL default '',
  region_adh varchar(200) NOT NULL default '',
  pays_adh varchar(200) default NULL,
  tel_adh varchar(50) default NULL,
  gsm_adh varchar(50) default NULL,
  email_adh varchar(255) default NULL,
  info_adh longtext,
  info_public_adh longtext,
  prof_adh varchar(150) default NULL,
  login_adh varchar(255) NOT NULL default '',
  mdp_adh varchar(255) NOT NULL default '',
  date_crea_adh date NOT NULL,
  date_modif_adh date NOT NULL,
  activite_adh tinyint(1) NOT NULL default 0,
  bool_admin_adh tinyint(1) NOT NULL default 0,
  bool_exempt_adh tinyint(1) NOT NULL default 0,
  bool_display_info tinyint(1) NOT NULL default 0,
  date_echeance date default NULL,
  pref_lang varchar(20),
  lieu_naissance varchar(255),
  gpgid longtext DEFAULT NULL,
  fingerprint varchar(255) DEFAULT NULL,
  parent_id int unsigned DEFAULT NULL,
  num_adh varchar(255) DEFAULT NULL,
  dedup_key varchar(255) COLLATE utf8mb4_bin DEFAULT NULL,
  email_verified varchar(255) DEFAULT NULL,
  date_email_verified datetime DEFAULT NULL,
  PRIMARY KEY (id_adh),
  UNIQUE (login_adh),
  KEY galette_adherents_dedup_key (dedup_key),
  FOREIGN KEY (id_statut) REFERENCES galette_statuts (id_statut) ON DELETE RESTRICT ON UPDATE CASCADE,
  FOREIGN KEY (titre_adh) REFERENCES galette_titles (id_title) ON DELETE RESTRICT ON UPDATE CASCADE,
  FOREIGN KEY (parent_id) REFERENCES galette_adherents (id_adh) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_cotisations;
CREATE TABLE galette_cotisations (
  id_cotis int unsigned NOT NULL auto_increment,
  id_adh int unsigned NOT NULL,
  id_type_cotis int unsigned NOT NULL,
  montant_cotis decimal(15, 2) NOT NULL,
  type_paiement_cotis int unsigned NOT NULL,
  info_cotis longtext,
  date_enreg date NOT NULL,
  date_debut_cotis date NOT NULL,
  date_fin_cotis date,
  trans_id int unsigned default NULL,
  PRIMARY KEY (id_cotis),
  FOREIGN KEY (id_type_cotis) REFERENCES galette_types_cotisation (id_type_cotis) ON DELETE RESTRICT ON UPDATE CASCADE,
  FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE RESTRICT ON UPDATE CASCADE,
  FOREIGN KEY (trans_id) REFERENCES galette_transactions (trans_id) ON DELETE RESTRICT ON UPDATE CASCADE,
  FOREIGN KEY (type_paiement_cotis) REFERENCES galette_paymenttypes (type_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_transactions;
CREATE TABLE galette_transactions (
  trans_id int unsigned NOT NULL auto_increment,
  trans_date date NOT NULL,
  trans_amount decimal(15, 2) NOT NULL,
  trans_desc varchar(255) NOT NULL default '',
  id_adh int unsigned default NULL,
  type_paiement_trans int unsigned DEFAULT NULL,
  PRIMARY KEY (trans_id),
  FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE RESTRICT ON UPDATE CASCADE,
  FOREIGN KEY (type_paiement_trans) REFERENCES galette_paymenttypes (type_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_statuts;
CREATE TABLE galette_statuts (
  id_statut int unsigned NOT NULL auto_increment,
  libelle_statut varchar(255) NOT NULL default '',
  priorite_statut smallint NOT NULL default 0,
  PRIMARY KEY (id_statut)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_titles;
CREATE TABLE galette_titles (
  id_title int unsigned NOT NULL auto_increment,
  short_label varchar(10) NOT NULL default '',
  long_label varchar(100) default '',
  PRIMARY KEY (id_title)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_types_cotisation;
CREATE TABLE galette_types_cotisation (
  id_type_cotis int unsigned NOT NULL auto_increment,
  libelle_type_cotis varchar(255) NOT NULL default '',
  description longtext NOT NULL,
  amount decimal(15,2) DEFAULT NULL,
  cotis_extension smallint NOT NULL default 0,
  PRIMARY KEY (id_type_cotis)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_preferences;
CREATE TABLE galette_preferences (
  id_pref int unsigned NOT NULL auto_increment,
  nom_pref varchar(100) NOT NULL default '',
  val_pref text NOT NULL,
  PRIMARY KEY (id_pref),
  UNIQUE (nom_pref)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_logs;
CREATE TABLE galette_logs (
  id_log int unsigned NOT NULL auto_increment,
  date_log datetime NOT NULL,
  ip_log varchar(46) NOT NULL default '',
  adh_log varchar(255) NOT NULL default '', -- see galette_adherents.login_adh
  text_log longtext,
  action_log longtext,
  sql_log longtext,
  PRIMARY KEY (id_log)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

-- Table for dynamic fields description;
DROP TABLE IF EXISTS galette_field_types;
CREATE TABLE galette_field_types (
    field_id int unsigned NOT NULL auto_increment,
    field_form varchar(50) NOT NULL,
    field_index int NOT NULL default 0,
    field_name varchar(255) NOT NULL default '',
    field_perm int NOT NULL default 1,
    field_type int NOT NULL default 0,
    field_required tinyint(1) NOT NULL default 0,
    field_pos int NOT NULL default 0,
    field_width int default NULL,
    field_height int default NULL,
    field_min_size int default NULL,
    field_size int default NULL,
    field_repeat int default NULL,
    field_information longtext default NULL,
    field_width_in_forms smallint NOT NULL default 1,
    field_information_above tinyint(1) NOT NULL default 0,
    field_specifications json default NULL,
    PRIMARY KEY (field_id),
    INDEX (field_form)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

-- Table for dynamic fields data;
DROP TABLE IF EXISTS galette_dynamic_fields;
CREATE TABLE galette_dynamic_fields (
    item_id int NOT NULL default 0,
    field_id int unsigned NOT NULL default 0,
    field_form varchar(50) NOT NULL,
    val_index int NOT NULL default 0,
    field_val longtext,
    PRIMARY KEY (item_id, field_id, field_form, val_index),
    FOREIGN KEY (field_id) REFERENCES galette_field_types (field_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

-- Table for dynamic translation of strings;
DROP TABLE IF EXISTS galette_l10n;
CREATE TABLE galette_l10n (
    text_orig varchar(255) NOT NULL,
    text_orig_sum varchar(40) NOT NULL,
    text_locale varchar(15) NOT NULL,
    text_nref int NOT NULL default 1,
    text_trans varchar(255) NOT NULL default '',
    PRIMARY KEY (text_orig_sum, text_locale)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

-- new table for temporary passwords 2006-02-18;
DROP TABLE IF EXISTS galette_tmppasswds;
CREATE TABLE galette_tmppasswds (
    id_adh int unsigned NOT NULL,
    tmp_passwd varchar(250) NOT NULL,
    date_crea_tmp_passwd datetime NOT NULL,
    PRIMARY KEY (id_adh),
    FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

-- codes sent to check email addresses
DROP TABLE IF EXISTS galette_email_checks;
CREATE TABLE galette_email_checks (
  id_adh int unsigned NOT NULL,
  email varchar(255) NOT NULL,
  code varchar(255) NOT NULL,
  attempts smallint NOT NULL DEFAULT 0,
  creation_date datetime NOT NULL,
  PRIMARY KEY (id_adh),
  FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- tables for two-factor authentication
DROP TABLE IF EXISTS galette_twofactor_codes;
DROP TABLE IF EXISTS galette_twofactor;
CREATE TABLE galette_twofactor (
    id_adh int unsigned NOT NULL,
    secret varchar(255) NOT NULL,
    enabled tinyint(1) NOT NULL DEFAULT 0,
    date_crea datetime NOT NULL,
    date_confirm datetime NULL DEFAULT NULL,
    last_timeslice bigint NULL DEFAULT NULL,
    PRIMARY KEY (id_adh),
    FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

CREATE TABLE galette_twofactor_codes (
    id_code int unsigned NOT NULL auto_increment,
    id_adh int unsigned NOT NULL,
    code varchar(255) NOT NULL,
    date_used datetime NULL DEFAULT NULL,
    PRIMARY KEY (id_code),
    KEY galette_twofactor_codes_adh (id_adh),
    FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

-- Add new table for customized automatic mails; others are default ones, translated
DROP TABLE IF EXISTS galette_texts;
CREATE TABLE galette_texts (
  tid int unsigned NOT NULL auto_increment,
  tref varchar(20) NOT NULL,
  tsubject varchar(256) NOT NULL,
  tbody longtext NOT NULL,
  tlang varchar(16) NOT NULL,
  tdefault_sum varchar(40) DEFAULT NULL,
  PRIMARY KEY (tid),
  UNIQUE KEY `localizedtxt` (tref, tlang)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_fields_categories;
CREATE TABLE galette_fields_categories (
  id_field_category int unsigned NOT NULL AUTO_INCREMENT,
  table_name varchar(30) NOT NULL,
  category varchar(100) COLLATE utf8mb4_unicode_520_ci NOT NULL,
  position smallint NOT NULL,
  PRIMARY KEY (id_field_category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_fields_config;
CREATE TABLE galette_fields_config (
  table_name varchar(30) COLLATE utf8mb4_unicode_520_ci NOT NULL,
  field_id varchar(30) COLLATE utf8mb4_unicode_520_ci NOT NULL,
  required tinyint(1) NOT NULL,
  visible tinyint(1) NOT NULL,
  position smallint NOT NULL,
  id_field_category int unsigned NOT NULL,
  list_visible tinyint(1) NOT NULL,
  list_position smallint NOT NULL,
  width_in_forms smallint NOT NULL DEFAULT 1,
  PRIMARY KEY (table_name, field_id),
  FOREIGN KEY (id_field_category) REFERENCES galette_fields_categories (id_field_category) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- Table for mailing history storage;
DROP TABLE IF EXISTS galette_mailing_history;
CREATE TABLE galette_mailing_history (
  mailing_id int unsigned NOT NULL auto_increment,
  mailing_sender int unsigned,
  mailing_subject varchar(255) COLLATE utf8mb4_unicode_520_ci NOT NULL,
  mailing_body longtext NOT NULL,
  mailing_date datetime NOT NULL,
  mailing_recipients longtext NOT NULL,
  mailing_sent tinyint(1) NOT NULL,
  mailing_sender_name varchar(255) DEFAULT NULL,
  mailing_sender_address varchar(255) DEFAULT NULL,
  mailing_public tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (mailing_id),
  FOREIGN KEY (mailing_sender) REFERENCES galette_adherents (id_adh) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_mailing_queue;
CREATE TABLE galette_mailing_queue (
  mailing_queue_id int unsigned NOT NULL auto_increment,
  kind tinyint(1) NOT NULL DEFAULT 0,
  mailing_id int unsigned DEFAULT NULL,
  reminder_type int DEFAULT NULL,
  recipient_id int unsigned DEFAULT NULL,
  recipient_email varchar(255) COLLATE utf8mb4_unicode_520_ci NOT NULL,
  recipient_name varchar(255) COLLATE utf8mb4_unicode_520_ci NOT NULL,
  status tinyint(1) NOT NULL DEFAULT 0,
  attempts int unsigned NOT NULL DEFAULT 0,
  last_error longtext,
  scheduled_at datetime DEFAULT NULL,
  claimed_at datetime DEFAULT NULL,
  sent_at datetime DEFAULT NULL,
  dedup_key varchar(64) COLLATE utf8mb4_unicode_520_ci DEFAULT NULL,
  PRIMARY KEY (mailing_queue_id),
  KEY galette_mailing_queue_status (status, scheduled_at),
  KEY galette_mailing_queue_sent_at (sent_at),
  UNIQUE KEY galette_mailing_queue_dedup (dedup_key),
  FOREIGN KEY (mailing_id) REFERENCES galette_mailing_history (mailing_id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for outgoing webhooks and their deliveries queue
DROP TABLE IF EXISTS galette_webhooks;
CREATE TABLE galette_webhooks (
  id_webhook int unsigned NOT NULL auto_increment,
  name varchar(100) COLLATE utf8mb4_unicode_520_ci NOT NULL,
  url varchar(2048) COLLATE utf8mb4_bin NOT NULL,
  secret varchar(255) COLLATE utf8mb4_bin NOT NULL,
  events text COLLATE utf8mb4_unicode_520_ci NOT NULL,
  access_level tinyint NOT NULL DEFAULT 2,
  active tinyint(1) NOT NULL DEFAULT 1,
  creation_date datetime NOT NULL,
  modification_date datetime NOT NULL,
  PRIMARY KEY (id_webhook)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_webhooks_deliveries;
CREATE TABLE galette_webhooks_deliveries (
  id_delivery int unsigned NOT NULL auto_increment,
  id_webhook int unsigned NOT NULL,
  message_id varchar(64) COLLATE utf8mb4_unicode_520_ci NOT NULL,
  event_type varchar(100) COLLATE utf8mb4_unicode_520_ci NOT NULL,
  payload longtext COLLATE utf8mb4_unicode_520_ci NOT NULL,
  access_level tinyint NOT NULL,
  status tinyint(1) NOT NULL DEFAULT 0,
  attempts int unsigned NOT NULL DEFAULT 0,
  next_attempt_at datetime DEFAULT NULL,
  claimed_at datetime DEFAULT NULL,
  delivered_at datetime DEFAULT NULL,
  last_attempt_at datetime DEFAULT NULL,
  response_code smallint DEFAULT NULL,
  last_error text COLLATE utf8mb4_unicode_520_ci,
  creation_date datetime NOT NULL,
  PRIMARY KEY (id_delivery),
  UNIQUE KEY galette_webhooks_deliveries_message (id_webhook, message_id),
  KEY galette_webhooks_deliveries_status (status, next_attempt_at),
  KEY galette_webhooks_deliveries_last_attempt (last_attempt_at),
  FOREIGN KEY (id_webhook) REFERENCES galette_webhooks (id_webhook) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for applications members can give an access to the API
DROP TABLE IF EXISTS galette_oauth_clients;
CREATE TABLE galette_oauth_clients (
  id_client int unsigned NOT NULL auto_increment,
  name varchar(100) COLLATE utf8mb4_unicode_520_ci NOT NULL,
  client_id varchar(64) COLLATE utf8mb4_bin NOT NULL,
  secret_hash char(64) COLLATE utf8mb4_bin DEFAULT NULL,
  redirect_uris text COLLATE utf8mb4_bin NOT NULL,
  scopes varchar(255) COLLATE utf8mb4_bin NOT NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  trusted tinyint(1) NOT NULL DEFAULT 0,
  access_level varchar(20) COLLATE utf8mb4_bin NOT NULL DEFAULT 'active',
  logout_uris text COLLATE utf8mb4_bin DEFAULT NULL,
  creation_date datetime NOT NULL,
  PRIMARY KEY (id_client),
  UNIQUE KEY galette_oauth_clients_client_id (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- Galette mobile application; a public one, it has no secret
INSERT INTO galette_oauth_clients (name, client_id, redirect_uris, scopes, active, creation_date)
  VALUES ('Galette Mobile', 'galette-mobile', 'eu.galette:/oauth', 'read', 1, CURRENT_TIMESTAMP);

-- table for API personal access tokens; only a hash of the token is stored
DROP TABLE IF EXISTS galette_api_tokens;
CREATE TABLE galette_api_tokens (
  id_token int unsigned NOT NULL auto_increment,
  id_adh int unsigned NOT NULL,
  id_client int unsigned DEFAULT NULL,
  name varchar(100) COLLATE utf8mb4_unicode_520_ci NOT NULL,
  token_hash char(64) COLLATE utf8mb4_bin NOT NULL,
  scopes varchar(255) COLLATE utf8mb4_bin NOT NULL,
  allowed_addresses text COLLATE utf8mb4_bin DEFAULT NULL,
  creation_date datetime NOT NULL,
  last_used_date datetime DEFAULT NULL,
  expiration_date datetime DEFAULT NULL,
  PRIMARY KEY (id_token),
  UNIQUE KEY galette_api_tokens_hash (token_hash),
  FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE CASCADE ON UPDATE CASCADE,
  FOREIGN KEY (id_client) REFERENCES galette_oauth_clients (id_client) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for OAuth authorization codes, until they expire; only a hash is stored
DROP TABLE IF EXISTS galette_oauth_codes;
CREATE TABLE galette_oauth_codes (
  code_hash char(64) COLLATE utf8mb4_bin NOT NULL,
  id_client int unsigned NOT NULL,
  id_adh int unsigned NOT NULL,
  expiration_date datetime NOT NULL,
  nonce varchar(255) COLLATE utf8mb4_bin DEFAULT NULL,
  auth_time bigint DEFAULT NULL,
  family char(32) COLLATE utf8mb4_bin DEFAULT NULL,
  used_date datetime DEFAULT NULL,
  PRIMARY KEY (code_hash),
  FOREIGN KEY (id_client) REFERENCES galette_oauth_clients (id_client) ON DELETE CASCADE ON UPDATE CASCADE,
  FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for OAuth refresh tokens; only a hash is stored, kept a few seconds without id_token once used
DROP TABLE IF EXISTS galette_oauth_refresh_tokens;
CREATE TABLE galette_oauth_refresh_tokens (
  token_hash char(64) COLLATE utf8mb4_bin NOT NULL,
  family char(32) COLLATE utf8mb4_bin NOT NULL,
  id_token int unsigned DEFAULT NULL,
  expiration_date datetime NOT NULL,
  PRIMARY KEY (token_hash),
  KEY galette_oauth_refresh_tokens_family (family),
  FOREIGN KEY (id_token) REFERENCES galette_api_tokens (id_token) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for what members agreed to give each application
DROP TABLE IF EXISTS galette_oauth_consents;
CREATE TABLE galette_oauth_consents (
  id_adh int unsigned NOT NULL,
  id_client int unsigned NOT NULL,
  scopes varchar(255) COLLATE utf8mb4_bin NOT NULL,
  consent_date datetime NOT NULL,
  PRIMARY KEY (id_adh, id_client),
  FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE CASCADE ON UPDATE CASCADE,
  FOREIGN KEY (id_client) REFERENCES galette_oauth_clients (id_client) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for the keys OpenID Connect identity tokens are signed with; private ones are encrypted
DROP TABLE IF EXISTS galette_oauth_keys;
CREATE TABLE galette_oauth_keys (
  id_key int unsigned NOT NULL auto_increment,
  kid varchar(64) COLLATE utf8mb4_bin NOT NULL,
  public_key text COLLATE utf8mb4_bin NOT NULL,
  private_key text COLLATE utf8mb4_bin NOT NULL,
  creation_date datetime NOT NULL,
  retired_date datetime DEFAULT NULL,
  PRIMARY KEY (id_key),
  UNIQUE KEY galette_oauth_keys_kid (kid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for groups
DROP TABLE IF EXISTS galette_groups;
CREATE TABLE galette_groups (
  id_group int unsigned NOT NULL AUTO_INCREMENT,
  group_name varchar(250) COLLATE utf8mb4_unicode_520_ci NOT NULL,
  creation_date datetime NOT NULL,
  parent_group int unsigned DEFAULT NULL,
  PRIMARY KEY (id_group),
  FOREIGN KEY (parent_group) REFERENCES galette_groups (id_group) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for groups managers
DROP TABLE IF EXISTS galette_groups_managers;
CREATE TABLE galette_groups_managers (
  id_group int unsigned NOT NULL,
  id_adh int unsigned NOT NULL,
  PRIMARY KEY (id_group,id_adh),
  FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE RESTRICT ON UPDATE CASCADE,
  FOREIGN KEY (id_group) REFERENCES galette_groups (id_group) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for groups member
DROP TABLE IF EXISTS galette_groups_members;
CREATE TABLE galette_groups_members (
  id_group int unsigned NOT NULL,
  id_adh int unsigned NOT NULL,
  PRIMARY KEY (id_group,id_adh),
  FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE RESTRICT ON UPDATE CASCADE,
  FOREIGN KEY (id_group) REFERENCES galette_groups (id_group) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- tables for roles based access control
DROP TABLE IF EXISTS galette_known_permissions;
DROP TABLE IF EXISTS galette_members_roles;
DROP TABLE IF EXISTS galette_roles_permissions;
DROP TABLE IF EXISTS galette_roles;
CREATE TABLE galette_roles (
  id_role int unsigned NOT NULL auto_increment,
  role_key varchar(50) NULL DEFAULT NULL,
  name varchar(100) NOT NULL,
  id_parent int unsigned NULL DEFAULT NULL,
  PRIMARY KEY (id_role),
  UNIQUE KEY (role_key),
  UNIQUE KEY (name),
  FOREIGN KEY (id_parent) REFERENCES galette_roles (id_role) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

CREATE TABLE galette_roles_permissions (
  id_role int unsigned NOT NULL,
  permission varchar(100) NOT NULL,
  PRIMARY KEY (id_role, permission),
  FOREIGN KEY (id_role) REFERENCES galette_roles (id_role) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

CREATE TABLE galette_members_roles (
  id_member_role int unsigned NOT NULL auto_increment,
  id_adh int unsigned NOT NULL,
  id_role int unsigned NOT NULL,
  id_group int unsigned NULL DEFAULT NULL,
  PRIMARY KEY (id_member_role),
  UNIQUE KEY (id_adh, id_role, id_group),
  FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE CASCADE ON UPDATE CASCADE,
  FOREIGN KEY (id_role) REFERENCES galette_roles (id_role) ON DELETE CASCADE ON UPDATE CASCADE,
  FOREIGN KEY (id_group) REFERENCES galette_groups (id_group) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

CREATE TABLE galette_known_permissions (
  permission varchar(100) NOT NULL,
  PRIMARY KEY (permission)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- Table for reminders
DROP TABLE IF EXISTS galette_reminders;
CREATE TABLE galette_reminders (
  reminder_id int unsigned NOT NULL auto_increment,
  reminder_type int NOT NULL,
  reminder_dest int unsigned,
  reminder_date datetime NOT NULL,
  reminder_success tinyint(1) NOT NULL DEFAULT 0,
  reminder_nomail tinyint(1) NOT NULL DEFAULT 1,
  reminder_comment longtext,
  PRIMARY KEY (reminder_id),
  FOREIGN KEY (reminder_dest) REFERENCES galette_adherents (id_adh) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- Table for PDF models
DROP TABLE IF EXISTS galette_pdfmodels;
CREATE TABLE galette_pdfmodels (
  model_id int unsigned NOT NULL auto_increment,
  model_name varchar(50) NOT NULL,
  model_type smallint NOT NULL,
  model_header longtext,
  model_footer longtext,
  model_body longtext,
  model_styles longtext,
  model_title varchar(250),
  model_subtitle varchar(250),
  model_parent int unsigned DEFAULT NULL REFERENCES galette_pdfmodels (model_id) ON DELETE RESTRICT ON UPDATE CASCADE,
  PRIMARY KEY (model_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

-- Table for import models
DROP TABLE IF EXISTS galette_import_model;
CREATE TABLE galette_import_model (
  model_id int unsigned NOT NULL auto_increment,
  model_fields longtext,
  model_creation_date datetime NOT NULL,
  PRIMARY KEY (model_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- Table for payment types
DROP TABLE IF EXISTS galette_paymenttypes;
CREATE TABLE galette_paymenttypes (
  type_id int unsigned NOT NULL auto_increment,
  type_name varchar(255) NOT NULL,
  PRIMARY KEY (type_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for saved searches
DROP TABLE IF EXISTS galette_searches;
CREATE TABLE galette_searches (
  search_id int unsigned NOT NULL auto_increment,
  name varchar(100) DEFAULT NULL,
  form varchar(50) NOT NULL,
  parameters longtext NOT NULL,
  id_adh int unsigned,
  creation_date datetime NOT NULL,
  PRIMARY KEY (search_id),
  FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- new table for temporary links
DROP TABLE IF EXISTS galette_tmplinks;
CREATE TABLE galette_tmplinks (
  hash varchar(250) NOT NULL,
  target smallint NOT NULL,
  id int unsigned,
  creation_date datetime NOT NULL,
  PRIMARY KEY (target, id)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

-- table for social networks
DROP TABLE IF EXISTS galette_socials;
CREATE TABLE galette_socials (
  id_social int unsigned NOT NULL auto_increment,
  id_adh int unsigned DEFAULT NULL,
  type varchar(250) NOT NULL,
  url varchar(255) DEFAULT NULL,
  PRIMARY KEY (id_social),
  KEY (type),
  FOREIGN KEY (id_adh) REFERENCES  galette_adherents (id_adh) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

-- table for documents
DROP TABLE IF EXISTS galette_documents;
CREATE TABLE galette_documents (
  id_document int unsigned NOT NULL auto_increment,
  type varchar(250) NOT NULL,
  visible smallint NOT NULL,
  filename varchar(255) DEFAULT NULL,
  comment longtext,
  creation_date datetime NOT NULL,
  PRIMARY KEY (id_document),
  KEY (type)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

-- table for payments schedules
DROP TABLE IF EXISTS galette_payments_schedules;
CREATE TABLE galette_payments_schedules (
  id_schedule int unsigned NOT NULL auto_increment,
  id_cotis int unsigned NOT NULL,
  id_paymenttype int unsigned NOT NULL,
  creation_date date NOT NULL,
  scheduled_date date NOT NULL,
  amount decimal(15, 2) NOT NULL,
  paid tinyint(1) DEFAULT FALSE,
  comment longtext,
  PRIMARY KEY (id_schedule),
  FOREIGN KEY (id_cotis) REFERENCES galette_cotisations (id_cotis) ON DELETE CASCADE ON UPDATE CASCADE,
  FOREIGN KEY (id_paymenttype) REFERENCES galette_paymenttypes (type_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;

-- table for plugins
DROP TABLE IF EXISTS galette_plugins;
CREATE TABLE galette_plugins (
  plugin_id varchar(100) NOT NULL,
  version DECIMAL(4,3) NULL DEFAULT NULL,
  PRIMARY KEY (plugin_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for authentication attempts throttling
DROP TABLE IF EXISTS galette_auth_attempts;
CREATE TABLE galette_auth_attempts (
  id_attempt int unsigned NOT NULL auto_increment,
  scope varchar(64) NOT NULL,
  identifier varchar(255) NOT NULL,
  failures int NOT NULL DEFAULT 0,
  first_failure datetime NULL DEFAULT NULL,
  last_failure datetime NULL DEFAULT NULL,
  locked_until datetime NULL DEFAULT NULL,
  PRIMARY KEY (id_attempt),
  UNIQUE KEY galette_auth_attempts_scope (scope, identifier)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for geographic positions, of members and of plugins objects
DROP TABLE IF EXISTS galette_positions;
CREATE TABLE galette_positions (
  object_type varchar(50) COLLATE utf8mb4_bin NOT NULL,
  object_id int unsigned NOT NULL,
  latitude decimal(9,6) NOT NULL,
  longitude decimal(9,6) NOT NULL,
  PRIMARY KEY (object_type, object_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for database version
DROP TABLE IF EXISTS galette_database;
CREATE TABLE galette_database (
  version DECIMAL(4,3) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

INSERT INTO galette_database(version) VALUES(2.000);


SET FOREIGN_KEY_CHECKS=1;
