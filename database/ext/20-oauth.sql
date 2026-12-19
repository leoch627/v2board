-- Third-party login bindings (GitHub / Google / Telegram), see app/Ext/OAuth
-- Bindings are removed together with their user through the foreign key.
CREATE TABLE IF NOT EXISTS `v2_user_oauth` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `provider` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `provider_user_id` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `provider_username` varchar(128) DEFAULT NULL,
  `provider_email` varchar(128) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_provider_user` (`provider`,`provider_user_id`),
  UNIQUE KEY `uniq_user_provider` (`user_id`,`provider`),
  CONSTRAINT `fk_v2_user_oauth_user` FOREIGN KEY (`user_id`) REFERENCES `v2_user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Fallback for installations where the foreign key cannot be created (the statement
-- above then fails and is skipped). Orphaned rows are also cleaned up in code.
CREATE TABLE IF NOT EXISTS `v2_user_oauth` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `provider` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `provider_user_id` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `provider_username` varchar(128) DEFAULT NULL,
  `provider_email` varchar(128) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_provider_user` (`provider`,`provider_user_id`),
  UNIQUE KEY `uniq_user_provider` (`user_id`,`provider`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
