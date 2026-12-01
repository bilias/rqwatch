#!/bin/bash

CREATE DATABASE /*!32312 IF NOT EXISTS*/ `rqwatch` /*!40100 DEFAULT CHARACTER SET utf8mb4 */;

USE `rqwatch`;

DROP TABLE IF EXISTS `mail_aliases`;
DROP TABLE IF EXISTS `users`;

CREATE TABLE users (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `username` VARCHAR(100) NOT NULL UNIQUE,
  `email` VARCHAR(255),
  `firstname` VARCHAR(100) DEFAULT NULL,
  `lastname` VARCHAR(100) DEFAULT NULL,
  `disable_notifications` TINYINT(1) DEFAULT NULL,
  `is_admin` TINYINT(1) NOT NULL DEFAULT '0',
  `last_login` datetime DEFAULT NULL,
  `auth_provider` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `password` VARCHAR(255) NOT NULL,
  `session_version` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  KEY `username_index` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE mail_aliases (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED NOT NULL,
  `alias` VARCHAR(255) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY `user_id_index` (`user_id`),
  UNIQUE KEY `user_id_alias_idx` (`user_id`, `alias`),
  CONSTRAINT `fk_aliases_user_id`
    FOREIGN KEY (`user_id`) REFERENCES users(`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `maps_combined`;

CREATE TABLE maps_combined (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  map_name VARCHAR(64) NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  ip VARCHAR(45) DEFAULT NULL,
  mail_from VARCHAR(255) DEFAULT NULL,
  rcpt_to VARCHAR(255) DEFAULT NULL,
  mime_from VARCHAR(255) DEFAULT NULL,
  mime_to VARCHAR(255) DEFAULT NULL,
  disabled TINYINT(1) NOT NULL DEFAULT '0',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY ip_index (ip),
  KEY mail_from_index (mail_from),
  KEY rcpt_to_index (rcpt_to),
  KEY map_name_ip_index (map_name, ip),
  KEY map_name_mail_from_rcpt_to_index (map_name, mail_from, rcpt_to),
  KEY `map_name_updated_at_index` (`map_name`,`updated_at`),
  KEY `user_id_index` (`user_id`),
  CONSTRAINT `fk_maps_combined_user_id`
    FOREIGN KEY (`user_id`) REFERENCES users(`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `map_activity_logs`;

CREATE TABLE `map_activity_logs` (
  `map_name` varchar(255) NOT NULL,
  `last_changed_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`map_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO map_activity_logs (map_name) VALUES
('mail_from_rcpt_to_blacklist'),
('mail_from_rcpt_to_whitelist'),
('mail_from_blacklist'),
('mail_from_whitelist')
ON DUPLICATE KEY UPDATE map_name = map_name;

## deprecated, moved to maps_custom
##DROP TABLE IF EXISTS `maps_generic`;
#CREATE TABLE maps_generic (
#  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
#  map_name VARCHAR(64) NOT NULL,   -- e.g. body_regex, url_regex, subject_regex
#  pattern TEXT NOT NULL,           -- the actual (regex) pattern
#  score int(11) DEFAULT NULL,
#  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
#  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
#
#  -- Indexes:
#  INDEX map_name_index (map_name)
#) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `maps_custom`;

CREATE TABLE maps_custom (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  map_name VARCHAR(64) NOT NULL,   -- e.g. body_regex, url_regex, subject_regex
  pattern TEXT NOT NULL,           -- the actual (regex) pattern
  disabled TINYINT(1) NOT NULL DEFAULT '0',
  score int(11) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  -- Indexes:
  INDEX map_name_index (map_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `custom_map_config`;

CREATE TABLE custom_map_config (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  map_name VARCHAR(64) NOT NULL,   -- e.g. body_regex, url_regex, subject_regex
  map_description VARCHAR(128) NOT NULL, -- map description
  field_name TEXT NOT NULL,        -- field name
  field_label TEXT NOT NULL,       -- field description
  symbols VARCHAR(255) DEFAULT NULL, -- rspamd symbols of the map, comma-separated
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  -- Indexes:
  INDEX map_name_index (map_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

# INSERT INTO `custom_map_config` VALUES
# (1, 'body_email', 'Body Email', 'email', 'Email', NOW(), NOW()),
# (2, 'body_url_host', 'Body URL (host)', 'url', 'URL', NOW(), NOW()),
# (3, 'body_url_full', 'Body URL (full)', 'url', 'URL', NOW(), NOW()),
# (4, 'from_whitelist', 'Mail/MIME From Whitelist', 'from', 'From', NOW(), NOW()),
# (5, 'from_blacklist', 'Mail/MIME From Blacklist', 'from', 'From', NOW(), NOW());

INSERT INTO `custom_map_config`
  (`map_name`, `map_description`, `field_name`, `field_label`, `symbols`) VALUES
  ('rqwatch_virus_no_notify', 'Antivirus No Notification', 'virus', 'Antivirus symbol or virus name', 'RQWATCH_VIRUS_NO_NOTIFY');

DROP TABLE IF EXISTS `mail_log_symbol_hits`;

DROP TABLE IF EXISTS `mail_log_fuzzy_hits`;

DROP TABLE IF EXISTS `mail_log_fuzzy`;

DROP TABLE IF EXISTS `mail_log_tokens`;

DROP TABLE IF EXISTS `mail_log_recipients`;

DROP TABLE IF EXISTS `mail_log_viruses`;

DROP TABLE IF EXISTS `mail_logs`;

CREATE TABLE `mail_logs` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `qid` VARCHAR(30) DEFAULT NULL,
  `server` VARCHAR(10) DEFAULT NULL,
  `subject` VARCHAR(1024) DEFAULT NULL,
  `score` FLOAT(8,2) DEFAULT NULL,
  `action` CHAR(20) DEFAULT NULL,
  `has_virus` TINYINT(1) DEFAULT '0',
  `ip` VARCHAR(50) DEFAULT NULL,
  `mail_from` VARCHAR(255) DEFAULT NULL,
  `mime_from` VARCHAR(255) DEFAULT NULL,
  `rcpt_to` VARCHAR(1024) DEFAULT NULL,
  `mime_to` VARCHAR(1024) DEFAULT NULL,
  `size` bigint(20) DEFAULT NULL,
  `mail_stored` TINYINT(1) NOT NULL DEFAULT '0',
  `ever_stored` TINYINT(1) GENERATED ALWAYS AS (`mail_stored` = 1 or `mail_location` is not null and `mail_location` <> '0') VIRTUAL,
  `mail_location` VARCHAR(255) DEFAULT NULL,
  `notified` TINYINT(1) DEFAULT '0',
  `notify_date` DATETIME(0) DEFAULT NULL,
  `admin_notified` TINYINT(1) DEFAULT NULL,
  `admin_notify_date` DATETIME DEFAULT NULL,
  `released` TINYINT(1) DEFAULT '0',
  `release_date` DATETIME(0) DEFAULT NULL,
  `notification_pending` TINYINT(1) GENERATED ALWAYS AS (`mail_stored` = 1 and `notified` = 0 and `action` in ('discard','reject')) STORED,
  `message_id` VARCHAR(1024) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `created_day` date GENERATED ALWAYS AS (cast(`created_at` as date)) STORED,
  PRIMARY KEY (`id`),
  KEY `created_day_index` (`created_day`),
  KEY `qid_index` (`qid`),
  KEY `action_index` (`action`),
  KEY `mail_from_index` (`mail_from`),
  KEY `mime_from_index` (`mime_from`),
  KEY `mime_to_index` (`mime_to`),
  KEY `has_virus_index` (`has_virus`),
  KEY `notified_index` (`notified`),
  KEY `released_index` (`released`),
  KEY `notification_pending_index` (`notification_pending`),
  KEY `created_day_action_index` (`created_day`,`action`),
  KEY `mail_stored_index` (`mail_stored`),
  KEY `mail_stored_created_day_index` (`mail_stored`,`created_day`),
  KEY `ever_stored_created_day_index` (`ever_stored`,`created_day`),
  KEY `has_virus_created_day_index` (`has_virus`,`created_day`),
  KEY `ip_created_day_index` (`ip`,`created_day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

CREATE TABLE `mail_log_recipients` (
  `mail_log_id` int(10) unsigned NOT NULL,
  `recipient_email` varchar(255) NOT NULL,
  PRIMARY KEY (`mail_log_id`,`recipient_email`),
  KEY `recipient_email_idx` (`recipient_email`),
  KEY `recipient_email_mail_log_id_idx` (`recipient_email`,`mail_log_id`),
  CONSTRAINT `fk_mail`
    FOREIGN KEY (`mail_log_id`)
    REFERENCES `mail_logs` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `mail_log_tokens` (
  `token_hash` char(64) NOT NULL,
  `mail_log_id` int(10) unsigned NOT NULL,
  `recipient_email` varchar(255) NOT NULL,
  PRIMARY KEY (`token_hash`),
  UNIQUE KEY `mail_log_id_recipient_email_idx` (`mail_log_id`,`recipient_email`),
  CONSTRAINT `fk_mail_log_tokens_recipients`
    FOREIGN KEY (`mail_log_id`, `recipient_email`)
    REFERENCES `mail_log_recipients` (`mail_log_id`,`recipient_email`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `mail_log_data`;

CREATE TABLE `mail_log_data` (
  `mail_log_id` int(10) unsigned NOT NULL,
  `headers` longtext DEFAULT NULL,
  `symbols` JSON DEFAULT NULL,
  `fuzzy_hashes` JSON DEFAULT NULL,
  PRIMARY KEY (`mail_log_id`),
  CONSTRAINT `fk_mail_logs_data_mail_logs`
    FOREIGN KEY (`mail_log_id`)
    REFERENCES `mail_logs` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `mail_log_fuzzy` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `mail_log_id` int(10) unsigned DEFAULT NULL,
  `qid` varchar(30) DEFAULT NULL,
  `api_server` varchar(10) NOT NULL,
  `flag` tinyint(3) unsigned NOT NULL,
  `weight` smallint(5) unsigned NOT NULL,
  `hashes` JSON NOT NULL,
  `learned_by` varchar(100) NOT NULL,
  `hits` int(10) unsigned NOT NULL DEFAULT 0,
  `last_hit_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `mail_log_id_idx` (`mail_log_id`),
  CONSTRAINT `fk_mail_log_fuzzy_mail_logs`
    FOREIGN KEY (`mail_log_id`)
    REFERENCES `mail_logs` (`id`)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `mail_log_fuzzy_hits` (
  `fuzzy_id` int(10) unsigned NOT NULL,
  `mail_log_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`fuzzy_id`,`mail_log_id`),
  KEY `mail_log_id_index` (`mail_log_id`),
  CONSTRAINT `fk_mail_log_fuzzy_hits_mail_log_fuzzy`
    FOREIGN KEY (`fuzzy_id`)
    REFERENCES `mail_log_fuzzy` (`id`)
    ON DELETE CASCADE,
  CONSTRAINT `fk_mail_log_fuzzy_hits_mail_logs`
    FOREIGN KEY (`mail_log_id`)
    REFERENCES `mail_logs` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `symbol_names`;

CREATE TABLE `symbol_names` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `name_index` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `mail_log_symbol_hits` (
  `symbol_id` int(10) unsigned NOT NULL,
  `created_day` date NOT NULL,
  `mail_log_id` int(10) unsigned NOT NULL,
  `entry_model` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `entry_id` int(10) unsigned NOT NULL DEFAULT 0,
  `score` double DEFAULT NULL,
  PRIMARY KEY (`symbol_id`,`created_day`,`mail_log_id`,`entry_model`,`entry_id`),
  KEY `mail_log_id_index` (`mail_log_id`),
  KEY `entry_index` (`entry_model`,`entry_id`,`created_day`),
  CONSTRAINT `fk_mail_log_symbol_hits_mail_logs`
    FOREIGN KEY (`mail_log_id`)
    REFERENCES `mail_logs` (`id`)
    ON DELETE CASCADE,
  CONSTRAINT `fk_mail_log_symbol_hits_symbol_names`
    FOREIGN KEY (`symbol_id`)
    REFERENCES `symbol_names` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `mail_log_viruses` (
  `mail_log_id` int(10) unsigned NOT NULL,
  `created_day` date NOT NULL,
  `av` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  PRIMARY KEY (`mail_log_id`,`av`,`name`),
  KEY `name_day_index` (`name`,`created_day`),
  KEY `day_index` (`created_day`),
  CONSTRAINT `fk_mail_log_viruses_mail_logs`
    FOREIGN KEY (`mail_log_id`)
    REFERENCES `mail_logs` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `migrations`;

CREATE TABLE `migrations` (
  `migration` varchar(255) NOT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'pending',
  `status_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`migration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `migrations` VALUES
('20260111_mail_recipients','completed',NOW()),
('20260729_created_day','completed',NOW()),
('20260731_mail_log_data','completed',NOW()),
('20260806_id_action_index','completed',NOW()),
('20260904_mail_log_tokens','completed',NOW()),
('20260906_ip_created_day_index','completed',NOW()),
('20260908_drop_mail_log_columns','completed',NOW()),
('20260911_drop_mail_log_indexes','completed',NOW()),
('20260912_map_user_constraints','completed',NOW()),
('20261005_user_notifications_default','completed',NOW()),
('20261005_admin_notified','completed',NOW()),
('20261007_mail_log_fuzzy','completed',NOW()),
('20261008_mail_log_fuzzy_hits','completed',NOW()),
('20261010_ever_stored','completed',NOW()),
('20261012_session_version','completed',NOW()),
('20261012_virus_skip_map','completed',NOW()),
('20261017_map_hits','completed',NOW()),
('20261020_mail_log_viruses','completed',NOW()),
('20261026_mail_log_fuzzy_hits_mails','completed',NOW());
