-- finance area: balance ledger, order refunds, coupon rules / usage
CREATE TABLE IF NOT EXISTS `v2_balance_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `delta` int(11) NOT NULL,
  `balance_after` int(11) DEFAULT NULL,
  `reason` varchar(32) NOT NULL,
  `ref_type` varchar(32) DEFAULT NULL,
  `ref_id` varchar(64) DEFAULT NULL,
  `operator_id` int(11) DEFAULT NULL,
  `remark` varchar(255) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`,`id`),
  KEY `idx_reason` (`reason`),
  KEY `idx_ref` (`ref_type`,`ref_id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_order_refund` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `trade_no` varchar(36) NOT NULL,
  `user_id` int(11) NOT NULL,
  `amount` int(11) NOT NULL,
  `method` varchar(16) NOT NULL,
  `plan_revoked` tinyint(1) NOT NULL DEFAULT '0',
  `commission_reduced` int(11) NOT NULL DEFAULT '0',
  `commission_target` int(11) NOT NULL DEFAULT '0',
  `commission_clawback` int(11) NOT NULL DEFAULT '0',
  `clawback_detail` text,
  `balance_deducted` int(11) NOT NULL DEFAULT '0',
  `operator_id` int(11) DEFAULT NULL,
  `remark` varchar(255) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_order_id` (`order_id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `v2_order` ADD `refunded_total` int(11) NOT NULL DEFAULT '0' COMMENT '已退款金额(ext finance)';

CREATE TABLE IF NOT EXISTS `v2_coupon_rule` (
  `coupon_id` int(11) NOT NULL,
  `new_user_only` tinyint(1) NOT NULL DEFAULT '0',
  `first_order_only` tinyint(1) NOT NULL DEFAULT '0',
  `payment_ids` varchar(255) DEFAULT NULL,
  `allow_vip_stack` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`coupon_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_coupon_usage` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `coupon_id` int(11) NOT NULL,
  `trade_no` varchar(36) NOT NULL,
  `user_id` int(11) NOT NULL,
  `discount_amount` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_trade_no` (`trade_no`),
  KEY `idx_coupon_id` (`coupon_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
