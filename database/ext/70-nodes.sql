-- Area "nodes": offline/recovery + load alerts state, load samples, per-user per-node traffic.
-- Per-node alert state and per-node settings (mute, threshold overrides).
CREATE TABLE IF NOT EXISTS `v2_ext_node_state` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `server_type` varchar(16) NOT NULL,
  `server_id` int(11) NOT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '0 unknown 1 online 2 offline',
  `last_seen_at` int(11) DEFAULT NULL COMMENT 'last contact seen from the node',
  `status_changed_at` int(11) DEFAULT NULL,
  `offline_notified` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'the current offline period was notified',
  `offline_alert_at` int(11) DEFAULT NULL COMMENT 'last offline alert sent (quiet period)',
  `load_status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '0 normal 1 over threshold',
  `load_reason` varchar(255) DEFAULT NULL,
  `load_notified` tinyint(1) NOT NULL DEFAULT '0',
  `load_alert_at` int(11) DEFAULT NULL,
  `muted` tinyint(1) NOT NULL DEFAULT '0',
  `mute_until` int(11) DEFAULT NULL COMMENT 'NULL = muted until unmuted',
  `cpu_threshold` int(11) DEFAULT NULL COMMENT 'NULL = global setting',
  `mem_threshold` int(11) DEFAULT NULL,
  `disk_threshold` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `server_type_server_id` (`server_type`,`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Load samples reported by nodes (UniProxy status), at most one per node per sample interval.
CREATE TABLE IF NOT EXISTS `v2_ext_node_load` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `server_type` varchar(16) NOT NULL,
  `server_id` int(11) NOT NULL,
  `cpu` decimal(5,2) NOT NULL DEFAULT '0.00',
  `mem_total` bigint(20) NOT NULL DEFAULT '0',
  `mem_used` bigint(20) NOT NULL DEFAULT '0',
  `swap_total` bigint(20) NOT NULL DEFAULT '0',
  `swap_used` bigint(20) NOT NULL DEFAULT '0',
  `disk_total` bigint(20) NOT NULL DEFAULT '0',
  `disk_used` bigint(20) NOT NULL DEFAULT '0',
  `online` int(11) DEFAULT NULL,
  `recorded_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `server_recorded` (`server_type`,`server_id`,`recorded_at`),
  KEY `recorded_at` (`recorded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Daily traffic per user per node (raw u/d as reported, rate kept to compute charged traffic).
CREATE TABLE IF NOT EXISTS `v2_ext_stat_user_node` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `server_type` varchar(16) NOT NULL,
  `server_id` int(11) NOT NULL,
  `server_rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `u` bigint(20) NOT NULL DEFAULT '0',
  `d` bigint(20) NOT NULL DEFAULT '0',
  `record_at` int(11) NOT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_node_rate_day` (`user_id`,`record_at`,`server_type`,`server_id`,`server_rate`),
  KEY `node_day` (`server_type`,`server_id`,`record_at`),
  KEY `record_at` (`record_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
