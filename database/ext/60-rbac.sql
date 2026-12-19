-- rbac area: admin roles & permissions, bulk user operations
-- A user with is_admin=1 and NO row in v2_admin_role_user is a super admin (unchanged behaviour).
-- A user with is_admin=1 and a row here is a role-limited ("staff") admin.
CREATE TABLE IF NOT EXISTS `v2_admin_role` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(64) DEFAULT NULL,
  `name` varchar(64) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `permissions` text NOT NULL,
  `is_preset` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_admin_role_user` (
  `user_id` int(11) NOT NULL,
  `role_id` int(11) unsigned NOT NULL,
  `assigned_by` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`user_id`),
  KEY `idx_role_id` (`role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `v2_admin_role` (`slug`, `name`, `description`, `permissions`, `is_preset`, `created_at`, `updated_at`) VALUES ('support', '客服', '内置预设：处理工单、查看用户', '["ticket.*","user.read"]', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

INSERT IGNORE INTO `v2_admin_role` (`slug`, `name`, `description`, `permissions`, `is_preset`, `created_at`, `updated_at`) VALUES ('finance', '财务', '内置预设：查看订单、统计与财务数据', '["order.read","stat.read","ext.finance.read"]', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

CREATE TABLE IF NOT EXISTS `v2_ext_bulk_job` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL DEFAULT '0',
  `admin_email` varchar(64) NOT NULL DEFAULT '',
  `action` varchar(32) NOT NULL,
  `filter` text,
  `params` text,
  `matched` int(11) NOT NULL DEFAULT '0',
  `succeeded` int(11) NOT NULL DEFAULT '0',
  `skipped` int(11) NOT NULL DEFAULT '0',
  `failed` int(11) NOT NULL DEFAULT '0',
  `status` varchar(16) NOT NULL DEFAULT 'running',
  `summary` mediumtext,
  `created_at` int(11) NOT NULL,
  `finished_at` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
