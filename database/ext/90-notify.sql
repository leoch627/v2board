-- notify area: notification preferences, Telegram check-in, outgoing webhooks
-- per-user notification channel preferences (email flags stay in v2_user.remind_expire / remind_traffic)
CREATE TABLE IF NOT EXISTS `v2_notify_pref` (
  `user_id` int(11) NOT NULL,
  `remind_expire_telegram` tinyint(1) NOT NULL DEFAULT '0',
  `remind_traffic_telegram` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- daily check-in (Telegram /checkin); one row per user per day
CREATE TABLE IF NOT EXISTS `v2_checkin_log` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `day` int(11) NOT NULL,
  `reward_type` varchar(16) NOT NULL,
  `amount` bigint(20) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_user_day` (`user_id`,`day`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- outgoing webhook endpoints managed by the admin
CREATE TABLE IF NOT EXISTS `v2_webhook_endpoint` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(64) NOT NULL DEFAULT '',
  `url` varchar(1024) NOT NULL,
  `secret` varchar(255) NOT NULL,
  `events` text NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- one row per delivery (a redeliver creates a new row); status 0 pending, 1 success, 2 failed
CREATE TABLE IF NOT EXISTS `v2_webhook_delivery` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `endpoint_id` int(11) NOT NULL,
  `event` varchar(64) NOT NULL,
  `payload` mediumtext NOT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '0',
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `response_code` smallint(5) unsigned NOT NULL DEFAULT '0',
  `response_body` text,
  `error` varchar(255) DEFAULT NULL,
  `duration_ms` int(11) NOT NULL DEFAULT '0',
  `next_retry_at` int(11) DEFAULT NULL,
  `redelivery_of` bigint(20) unsigned DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_endpoint_created` (`endpoint_id`,`created_at`),
  KEY `idx_event` (`event`),
  KEY `idx_status` (`status`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
