--
-- This file is part of Galette (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

-- Database of Galette 0.70, as updated from 0.60: the oldest one that can be updated

SET FOREIGN_KEY_CHECKS=0;

DROP TABLE IF EXISTS `galette_adherents`;
CREATE TABLE `galette_adherents` (
  `id_adh` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `id_statut` int(10) unsigned NOT NULL DEFAULT 4,
  `nom_adh` varchar(20) NOT NULL DEFAULT '',
  `prenom_adh` varchar(20) DEFAULT NULL,
  `societe_adh` varchar(20) DEFAULT NULL,
  `pseudo_adh` varchar(20) DEFAULT NULL,
  `titre_adh` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `ddn_adh` date DEFAULT NULL,
  `adresse_adh` varchar(150) NOT NULL DEFAULT '',
  `adresse2_adh` varchar(150) DEFAULT NULL,
  `cp_adh` varchar(10) NOT NULL DEFAULT '',
  `ville_adh` varchar(50) NOT NULL DEFAULT '',
  `pays_adh` varchar(50) DEFAULT NULL,
  `tel_adh` varchar(20) DEFAULT NULL,
  `gsm_adh` varchar(20) DEFAULT NULL,
  `email_adh` varchar(150) DEFAULT NULL,
  `url_adh` varchar(200) DEFAULT NULL,
  `icq_adh` varchar(20) DEFAULT NULL,
  `msn_adh` varchar(150) DEFAULT NULL,
  `jabber_adh` varchar(150) DEFAULT NULL,
  `info_adh` text DEFAULT NULL,
  `info_public_adh` text DEFAULT NULL,
  `prof_adh` varchar(150) DEFAULT NULL,
  `login_adh` varchar(20) NOT NULL DEFAULT '',
  `mdp_adh` varchar(40) DEFAULT NULL,
  `date_crea_adh` date NOT NULL DEFAULT '1901-01-01',
  `date_modif_adh` date NOT NULL DEFAULT '1901-01-01',
  `activite_adh` tinyint(1) NOT NULL DEFAULT 0,
  `bool_admin_adh` tinyint(1) NOT NULL DEFAULT 0,
  `bool_exempt_adh` tinyint(1) NOT NULL DEFAULT 0,
  `bool_display_info` tinyint(1) NOT NULL DEFAULT 0,
  `date_echeance` date DEFAULT NULL,
  `pref_lang` varchar(20) DEFAULT 'fr_FR',
  `lieu_naissance` varchar(20) DEFAULT '',
  `gpgid` varchar(8) DEFAULT NULL,
  `fingerprint` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`id_adh`),
  UNIQUE KEY `login_adh` (`login_adh`),
  KEY `id_statut` (`id_statut`),
  CONSTRAINT `galette_adherents_ibfk_1` FOREIGN KEY (`id_statut`) REFERENCES `galette_statuts` (`id_statut`) ON DELETE NO ACTION ON UPDATE NO ACTION
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_cotisations`;
CREATE TABLE `galette_cotisations` (
  `id_cotis` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `id_adh` int(10) unsigned NOT NULL DEFAULT 0,
  `id_type_cotis` int(10) unsigned NOT NULL DEFAULT 0,
  `montant_cotis` decimal(15,2) unsigned DEFAULT 0.00,
  `type_paiement_cotis` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `info_cotis` text DEFAULT NULL,
  `date_enreg` date NOT NULL DEFAULT '1901-01-01',
  `date_debut_cotis` date NOT NULL DEFAULT '1901-01-01',
  `date_fin_cotis` date NOT NULL DEFAULT '1901-01-01',
  `trans_id` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id_cotis`),
  KEY `id_type_cotis` (`id_type_cotis`),
  KEY `id_adh` (`id_adh`),
  CONSTRAINT `galette_cotisations_ibfk_1` FOREIGN KEY (`id_type_cotis`) REFERENCES `galette_types_cotisation` (`id_type_cotis`) ON DELETE NO ACTION ON UPDATE NO ACTION,
  CONSTRAINT `galette_cotisations_ibfk_2` FOREIGN KEY (`id_adh`) REFERENCES `galette_adherents` (`id_adh`) ON DELETE NO ACTION ON UPDATE NO ACTION
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_database`;
CREATE TABLE `galette_database` (
  `version` decimal(4,3) NOT NULL
) ENGINE=MyISAM DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

INSERT INTO `galette_database` VALUES (0.700);

DROP TABLE IF EXISTS `galette_dynamic_fields`;
CREATE TABLE `galette_dynamic_fields` (
  `item_id` int(10) NOT NULL DEFAULT 0,
  `field_id` int(10) unsigned NOT NULL DEFAULT 0,
  `field_form` varchar(10) NOT NULL,
  `val_index` int(10) NOT NULL DEFAULT 0,
  `field_val` text DEFAULT NULL,
  PRIMARY KEY (`item_id`,`field_id`,`field_form`,`val_index`),
  KEY `item_id` (`item_id`),
  KEY `field_id` (`field_id`),
  CONSTRAINT `galette_dynamic_fields_ibfk_1` FOREIGN KEY (`field_id`) REFERENCES `galette_field_types` (`field_id`) ON DELETE NO ACTION ON UPDATE NO ACTION
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_field_types`;
CREATE TABLE `galette_field_types` (
  `field_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `field_form` varchar(10) NOT NULL,
  `field_index` int(10) NOT NULL DEFAULT 0,
  `field_name` varchar(40) NOT NULL DEFAULT '',
  `field_perm` int(10) NOT NULL DEFAULT 0,
  `field_type` int(10) NOT NULL DEFAULT 0,
  `field_required` tinyint(1) NOT NULL DEFAULT 0,
  `field_pos` int(10) NOT NULL DEFAULT 0,
  `field_width` int(10) DEFAULT NULL,
  `field_height` int(10) DEFAULT NULL,
  `field_size` int(10) DEFAULT NULL,
  `field_repeat` int(10) DEFAULT NULL,
  `field_layout` int(10) DEFAULT NULL,
  PRIMARY KEY (`field_id`),
  KEY `field_form` (`field_form`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_fields_categories`;
CREATE TABLE `galette_fields_categories` (
  `id_field_category` int(2) NOT NULL AUTO_INCREMENT,
  `table_name` varchar(30) NOT NULL,
  `category` varchar(50) NOT NULL,
  `position` int(2) NOT NULL,
  PRIMARY KEY (`id_field_category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_fields_config`;
CREATE TABLE `galette_fields_config` (
  `table_name` varchar(30) NOT NULL,
  `field_id` varchar(30) NOT NULL,
  `required` tinyint(1) NOT NULL,
  `visible` tinyint(1) NOT NULL,
  `position` int(2) NOT NULL,
  `id_field_category` int(2) NOT NULL,
  PRIMARY KEY (`table_name`,`field_id`),
  KEY `id_field_category` (`id_field_category`),
  CONSTRAINT `galette_fields_config_ibfk_1` FOREIGN KEY (`id_field_category`) REFERENCES `galette_fields_categories` (`id_field_category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_groups`;
CREATE TABLE `galette_groups` (
  `id_group` int(10) NOT NULL AUTO_INCREMENT,
  `group_name` varchar(50) NOT NULL,
  `creation_date` datetime NOT NULL,
  `parent_group` int(10) DEFAULT NULL,
  PRIMARY KEY (`id_group`),
  UNIQUE KEY `name` (`group_name`),
  KEY `parent_group` (`parent_group`),
  CONSTRAINT `galette_groups_ibfk_1` FOREIGN KEY (`parent_group`) REFERENCES `galette_groups` (`id_group`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_groups_managers`;
CREATE TABLE `galette_groups_managers` (
  `id_group` int(10) NOT NULL,
  `id_adh` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id_group`,`id_adh`),
  KEY `id_adh` (`id_adh`),
  CONSTRAINT `galette_groups_managers_ibfk_1` FOREIGN KEY (`id_adh`) REFERENCES `galette_adherents` (`id_adh`),
  CONSTRAINT `galette_groups_managers_ibfk_2` FOREIGN KEY (`id_group`) REFERENCES `galette_groups` (`id_group`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_groups_members`;
CREATE TABLE `galette_groups_members` (
  `id_group` int(10) NOT NULL,
  `id_adh` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id_group`,`id_adh`),
  KEY `id_adh` (`id_adh`),
  CONSTRAINT `galette_groups_members_ibfk_1` FOREIGN KEY (`id_adh`) REFERENCES `galette_adherents` (`id_adh`),
  CONSTRAINT `galette_groups_members_ibfk_2` FOREIGN KEY (`id_group`) REFERENCES `galette_groups` (`id_group`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_l10n`;
CREATE TABLE `galette_l10n` (
  `text_orig` varchar(40) NOT NULL,
  `text_locale` varchar(15) NOT NULL,
  `text_nref` int(10) NOT NULL DEFAULT 1,
  `text_trans` varchar(100) NOT NULL DEFAULT '',
  PRIMARY KEY (`text_orig`(30),`text_locale`(5))
) ENGINE=MyISAM DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_logs`;
CREATE TABLE `galette_logs` (
  `id_log` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `date_log` datetime NOT NULL,
  `ip_log` varchar(30) NOT NULL DEFAULT '',
  `adh_log` varchar(41) NOT NULL DEFAULT '',
  `text_log` text DEFAULT NULL,
  `action_log` text DEFAULT NULL,
  `sql_log` text DEFAULT NULL,
  PRIMARY KEY (`id_log`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_mailing_history`;
CREATE TABLE `galette_mailing_history` (
  `mailing_id` smallint(6) NOT NULL AUTO_INCREMENT,
  `mailing_sender` int(10) unsigned DEFAULT NULL,
  `mailing_subject` varchar(255) NOT NULL,
  `mailing_body` text NOT NULL,
  `mailing_date` datetime NOT NULL,
  `mailing_recipients` text NOT NULL,
  `mailing_sent` tinyint(1) NOT NULL,
  PRIMARY KEY (`mailing_id`),
  KEY `mailing_sender` (`mailing_sender`),
  CONSTRAINT `galette_mailing_history_ibfk_1` FOREIGN KEY (`mailing_sender`) REFERENCES `galette_adherents` (`id_adh`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_pictures`;
CREATE TABLE `galette_pictures` (
  `id_adh` int(10) unsigned NOT NULL DEFAULT 0,
  `picture` mediumblob NOT NULL,
  `format` varchar(10) NOT NULL DEFAULT '',
  PRIMARY KEY (`id_adh`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_preferences`;
CREATE TABLE `galette_preferences` (
  `id_pref` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `nom_pref` varchar(100) NOT NULL DEFAULT '',
  `val_pref` varchar(200) NOT NULL DEFAULT '',
  PRIMARY KEY (`id_pref`),
  UNIQUE KEY `nom_pref` (`nom_pref`)
) ENGINE=MyISAM AUTO_INCREMENT=8 DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

INSERT INTO `galette_preferences` VALUES (1,'pref_pays','-');
INSERT INTO `galette_preferences` VALUES (2,'pref_website','');
INSERT INTO `galette_preferences` VALUES (3,'pref_mail_method','0');
INSERT INTO `galette_preferences` VALUES (4,'pref_mail_smtp_host','0');
INSERT INTO `galette_preferences` VALUES (5,'pref_membership_ext','12');
INSERT INTO `galette_preferences` VALUES (6,'pref_beg_membership','');
INSERT INTO `galette_preferences` VALUES (7,'pref_email_reply_to','');

DROP TABLE IF EXISTS `galette_required`;
CREATE TABLE `galette_required` (
  `field_id` varchar(15) NOT NULL,
  `required` tinyint(1) NOT NULL,
  PRIMARY KEY (`field_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_statuts`;
CREATE TABLE `galette_statuts` (
  `id_statut` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `libelle_statut` varchar(20) NOT NULL DEFAULT '',
  `priorite_statut` tinyint(4) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id_statut`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

INSERT INTO `galette_statuts` VALUES (1,'Président',0);
INSERT INTO `galette_statuts` VALUES (2,'Trésorier',10);
INSERT INTO `galette_statuts` VALUES (3,'Secrétaire',20);
INSERT INTO `galette_statuts` VALUES (4,'Membre actif',30);
INSERT INTO `galette_statuts` VALUES (5,'Membre bienfaiteur',40);
INSERT INTO `galette_statuts` VALUES (6,'Membre fondateur',50);
INSERT INTO `galette_statuts` VALUES (7,'Ancien',60);
INSERT INTO `galette_statuts` VALUES (8,'Personne morale',70);
INSERT INTO `galette_statuts` VALUES (9,'Non membre',80);
INSERT INTO `galette_statuts` VALUES (10,'Vice-président',5);

DROP TABLE IF EXISTS `galette_texts`;
CREATE TABLE `galette_texts` (
  `tid` smallint(6) NOT NULL AUTO_INCREMENT,
  `tref` varchar(20) NOT NULL,
  `tsubject` varchar(256) NOT NULL,
  `tbody` text NOT NULL,
  `tlang` varchar(16) NOT NULL,
  `tcomment` varchar(64) NOT NULL,
  PRIMARY KEY (`tid`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_tmppasswds`;
CREATE TABLE `galette_tmppasswds` (
  `id_adh` int(10) unsigned NOT NULL,
  `tmp_passwd` varchar(40) NOT NULL,
  `date_crea_tmp_passwd` datetime NOT NULL,
  PRIMARY KEY (`id_adh`),
  CONSTRAINT `galette_tmppasswds_ibfk_1` FOREIGN KEY (`id_adh`) REFERENCES `galette_adherents` (`id_adh`) ON DELETE NO ACTION ON UPDATE NO ACTION
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_transactions`;
CREATE TABLE `galette_transactions` (
  `trans_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `trans_date` date NOT NULL DEFAULT '1901-01-01',
  `trans_amount` decimal(15,2) DEFAULT 0.00,
  `trans_desc` varchar(30) NOT NULL DEFAULT '',
  `id_adh` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`trans_id`),
  KEY `id_adh` (`id_adh`),
  CONSTRAINT `galette_transactions_ibfk_1` FOREIGN KEY (`id_adh`) REFERENCES `galette_adherents` (`id_adh`) ON DELETE NO ACTION ON UPDATE NO ACTION
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

DROP TABLE IF EXISTS `galette_types_cotisation`;
CREATE TABLE `galette_types_cotisation` (
  `id_type_cotis` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `libelle_type_cotis` varchar(30) NOT NULL DEFAULT '',
  `cotis_extension` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id_type_cotis`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

INSERT INTO `galette_types_cotisation` VALUES (1,'Cotisation annuelle normale',1);
INSERT INTO `galette_types_cotisation` VALUES (2,'Cotisation annuelle réduite',1);
INSERT INTO `galette_types_cotisation` VALUES (3,'Cotisation entreprise',1);
INSERT INTO `galette_types_cotisation` VALUES (4,'Donation en nature',0);
INSERT INTO `galette_types_cotisation` VALUES (5,'Donation pécuniaire',0);
INSERT INTO `galette_types_cotisation` VALUES (6,'Partenariat',0);
INSERT INTO `galette_types_cotisation` VALUES (7,'Cotisation annuelle (a payer)',1);

SET FOREIGN_KEY_CHECKS=1;
