--
-- This file is part of Galette (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

-- tables for roles based access control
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

-- table for geographic positions, of members and of plugins objects
CREATE TABLE galette_positions (
  object_type varchar(50) COLLATE utf8mb4_bin NOT NULL,
  object_id int unsigned NOT NULL,
  latitude decimal(9,6) NOT NULL,
  longitude decimal(9,6) NOT NULL,
  PRIMARY KEY (object_type, object_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- adhesion form sentence has been renamed in 1.3.0: models stored before are no longer translated
UPDATE galette_pdfmodels SET model_body = REPLACE(model_body, 'in order to complete your subscription.")', 'in order to complete your membership.")');

-- the "disabled" two-factor policy is gone: "optional" is the lowest one
UPDATE galette_preferences SET val_pref = '1' WHERE nom_pref = 'pref_2fa_mode' AND val_pref IN ('0', '');

-- pictures are stored on disk only; those missing there have been written by the update script
DROP TABLE IF EXISTS galette_pictures;

-- outgoing webhooks and their deliveries queue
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

-- members with the same name, whatever accents or case; filled by the update script
ALTER TABLE galette_adherents ADD dedup_key varchar(255) COLLATE utf8mb4_bin DEFAULT NULL;
ALTER TABLE galette_adherents ADD KEY galette_adherents_dedup_key (dedup_key);

-- members second factor secrets are stored encrypted, which makes them longer
ALTER TABLE galette_twofactor MODIFY COLUMN secret varchar(255) NOT NULL;

-- plugins declare dynamic fields forms of their own, whose names are longer
ALTER TABLE galette_field_types MODIFY field_form varchar(50) NOT NULL;
ALTER TABLE galette_dynamic_fields MODIFY field_form varchar(50) NOT NULL;

-- only customized emails are stored, along with the hash of the default one they come from;
-- those following the default text are removed by the update script
ALTER TABLE galette_texts ADD tdefault_sum varchar(40) DEFAULT NULL;
ALTER TABLE galette_texts DROP COLUMN tcomment;

-- address members have proved to own, and codes sent to check them
ALTER TABLE galette_adherents ADD email_verified varchar(255) DEFAULT NULL;
ALTER TABLE galette_adherents ADD date_email_verified datetime DEFAULT NULL;
CREATE TABLE galette_email_checks (
  id_adh int unsigned NOT NULL,
  email varchar(255) NOT NULL,
  code varchar(255) NOT NULL,
  attempts smallint NOT NULL DEFAULT 0,
  creation_date datetime NOT NULL,
  PRIMARY KEY (id_adh),
  FOREIGN KEY (id_adh) REFERENCES galette_adherents (id_adh) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

-- table for applications members can give an access to the API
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

-- mailings anyone allowed to see the public page can read; existing ones stay private
ALTER TABLE galette_mailing_history ADD COLUMN mailing_public tinyint(1) NOT NULL DEFAULT 0;
