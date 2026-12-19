-- account area: self-service deletion (#17) and ticket attachments (#19), see app/Ext/Account, app/Ext/TicketAttachment
-- One row per deletion request. Kept after the account is anonymised (status 1) so admins can see what happened.
-- status: 0 pending (grace period), 1 done (anonymised), 2 cancelled
CREATE TABLE IF NOT EXISTS `v2_account_deletion` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '0',
  `request_ip` varchar(64) DEFAULT NULL,
  `requested_at` int(11) NOT NULL,
  `execute_at` int(11) NOT NULL,
  `cancelled_at` int(11) DEFAULT NULL,
  `cancel_reason` varchar(32) DEFAULT NULL,
  `done_at` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_status` (`user_id`,`status`),
  KEY `idx_status_execute` (`status`,`execute_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Images attached to ticket messages. Files live in storage/app/ext-tickets/<file_name> (not public).
-- message_id is NULL while an upload is staged for the uploader's next message on the ticket.
CREATE TABLE IF NOT EXISTS `v2_ticket_attachment` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ticket_id` int(11) NOT NULL,
  `message_id` int(11) DEFAULT NULL,
  `uploader_id` int(11) NOT NULL,
  `file_name` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `mime` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `size` int(11) NOT NULL,
  `width` int(11) NOT NULL DEFAULT '0',
  `height` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_file_name` (`file_name`),
  KEY `idx_ticket` (`ticket_id`),
  KEY `idx_message` (`message_id`),
  KEY `idx_uploader_ticket` (`uploader_id`,`ticket_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
