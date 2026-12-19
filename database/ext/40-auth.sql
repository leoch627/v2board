-- Two-factor authentication (TOTP), see app/Ext/TwoFactor
-- secret is encrypted with APP_KEY; recovery_codes holds a JSON list of HMAC-SHA256 hashes.
-- last_used_step is the last accepted TOTP time step (codes from that step or earlier are rejected).
CREATE TABLE IF NOT EXISTS `v2_user_two_factor` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `secret` text NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT '0',
  `last_used_step` bigint(20) NOT NULL DEFAULT '0',
  `recovery_codes` text DEFAULT NULL,
  `enabled_at` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_user` (`user_id`),
  CONSTRAINT `fk_v2_user_two_factor_user` FOREIGN KEY (`user_id`) REFERENCES `v2_user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Fallback for installations where the foreign key cannot be created.
CREATE TABLE IF NOT EXISTS `v2_user_two_factor` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `secret` text NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT '0',
  `last_used_step` bigint(20) NOT NULL DEFAULT '0',
  `recovery_codes` text DEFAULT NULL,
  `enabled_at` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
