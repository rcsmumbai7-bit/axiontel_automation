-- Generated: concatenation of database/migrations/*.sql. Fresh installs only; prefer: php backend/bin/migrate.php
-- All timestamps are UTC. Compatible with MySQL 8 and MariaDB 10.6+.
CREATE TABLE users (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL, is_super_admin TINYINT(1) NOT NULL DEFAULT 0, email_verified_at DATETIME NULL,
 status ENUM('active','disabled') NOT NULL DEFAULT 'active', notification_prefs TEXT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE workspaces (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, industry VARCHAR(80) NULL, website VARCHAR(255) NULL,
 email VARCHAR(190) NULL, phone VARCHAR(32) NULL, address VARCHAR(255) NULL, timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Kolkata',
 default_country_code VARCHAR(4) NOT NULL DEFAULT '91', business_hours TEXT NULL, status ENUM('active','suspended') NOT NULL DEFAULT 'active',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE workspace_members (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
 role ENUM('owner','admin','manager','agent') NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_member (workspace_id,user_id), KEY ix_member_user (user_id),
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE workspace_invitations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, email VARCHAR(190) NOT NULL,
 role ENUM('admin','manager','agent') NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, invited_by BIGINT UNSIGNED NULL,
 expires_at DATETIME NOT NULL, accepted_at DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_invite (workspace_id,email),
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (invited_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE subscriptions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL UNIQUE, plan VARCHAR(40) NOT NULL DEFAULT 'trial',
 status ENUM('trialing','active','past_due','cancelled') NOT NULL DEFAULT 'trialing', message_limit INT UNSIGNED NOT NULL DEFAULT 1000,
 contact_limit INT UNSIGNED NOT NULL DEFAULT 1000, member_limit INT UNSIGNED NOT NULL DEFAULT 5, period_ends_at DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE sessions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, token_hash CHAR(64) NOT NULL UNIQUE, user_id BIGINT UNSIGNED NOT NULL,
 workspace_id BIGINT UNSIGNED NULL, csrf_token CHAR(64) NOT NULL, ip VARCHAR(45) NOT NULL, user_agent VARCHAR(255) NOT NULL DEFAULT '',
 last_seen_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY ix_sess_user (user_id), KEY ix_sess_exp (expires_at),
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE password_resets (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL, kind ENUM('reset','verify') NOT NULL,
 token_hash CHAR(64) NOT NULL UNIQUE, expires_at DATETIME NOT NULL, used_at DATETIME NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE rate_limits (
 bucket CHAR(64) NOT NULL PRIMARY KEY, hits INT UNSIGNED NOT NULL, expires_at DATETIME NOT NULL, KEY ix_rl (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE whatsapp_accounts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, waba_id VARCHAR(40) NOT NULL UNIQUE,
 name VARCHAR(190) NULL, status ENUM('connected','error','disconnected') NOT NULL DEFAULT 'connected', last_error VARCHAR(500) NULL,
 last_checked_at DATETIME NULL, templates_synced_at DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY ix_wa_ws (workspace_id), FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE api_credentials (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, whatsapp_account_id BIGINT UNSIGNED NOT NULL UNIQUE,
 ciphertext TEXT NOT NULL, expires_at DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (whatsapp_account_id) REFERENCES whatsapp_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE whatsapp_numbers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, whatsapp_account_id BIGINT UNSIGNED NOT NULL,
 phone_number_id VARCHAR(40) NOT NULL UNIQUE, display_number VARCHAR(40) NULL, verified_name VARCHAR(190) NULL,
 quality_rating VARCHAR(20) NULL, messaging_limit INT NULL COMMENT 'recipients per 24h; NULL unknown; -1 unlimited', status VARCHAR(40) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY ix_num_ws (workspace_id), FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
 FOREIGN KEY (whatsapp_account_id) REFERENCES whatsapp_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE contacts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL DEFAULT '',
 phone VARCHAR(20) NULL COMMENT 'digits only, E.164 without +', bsuid VARCHAR(160) NULL COMMENT 'Meta business-scoped user id',
 email VARCHAR(190) NULL, company VARCHAR(190) NULL, source VARCHAR(40) NOT NULL DEFAULT 'manual',
 opt_in_status ENUM('unknown','opted_in','opted_out') NOT NULL DEFAULT 'unknown', opt_in_at DATETIME NULL, opt_out_at DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_contact_phone (workspace_id,phone), UNIQUE KEY uq_contact_bsuid (workspace_id,bsuid), KEY ix_contact_name (workspace_id,name),
 KEY ix_contact_created (workspace_id,created_at), FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE contact_consents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, contact_id BIGINT UNSIGNED NOT NULL,
 status ENUM('opted_in','opted_out') NOT NULL, source VARCHAR(190) NOT NULL, user_id BIGINT UNSIGNED NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY ix_consent (contact_id),
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE,
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE contact_tags (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, name VARCHAR(60) NOT NULL, color VARCHAR(7) NOT NULL DEFAULT '#223CFF',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_tag (workspace_id,name), FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE contact_tag_assignments (
 contact_id BIGINT UNSIGNED NOT NULL, tag_id BIGINT UNSIGNED NOT NULL, workspace_id BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (contact_id,tag_id), KEY ix_cta_tag (tag_id),
 FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE, FOREIGN KEY (tag_id) REFERENCES contact_tags(id) ON DELETE CASCADE,
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE conversations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, contact_id BIGINT UNSIGNED NOT NULL, number_id BIGINT UNSIGNED NOT NULL,
 status ENUM('open','pending','closed') NOT NULL DEFAULT 'open', assigned_user_id BIGINT UNSIGNED NULL, unread_count INT UNSIGNED NOT NULL DEFAULT 0,
 last_message_at DATETIME NULL, last_inbound_at DATETIME NULL, last_preview VARCHAR(190) NOT NULL DEFAULT '',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_conv (contact_id,number_id), KEY ix_conv_list (workspace_id,last_message_at), KEY ix_conv_assign (workspace_id,assigned_user_id),
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE,
 FOREIGN KEY (number_id) REFERENCES whatsapp_numbers(id) ON DELETE CASCADE, FOREIGN KEY (assigned_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE conversation_assignments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, conversation_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NULL, assigned_by BIGINT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE,
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL, FOREIGN KEY (assigned_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE conversation_notes (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, conversation_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NULL, body TEXT NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE,
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE message_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, whatsapp_account_id BIGINT UNSIGNED NOT NULL,
 meta_id VARCHAR(40) NOT NULL, name VARCHAR(512) NOT NULL, language VARCHAR(20) NOT NULL, category VARCHAR(30) NOT NULL, status VARCHAR(40) NOT NULL,
 parameter_format VARCHAR(20) NOT NULL DEFAULT 'POSITIONAL', rejected_reason VARCHAR(255) NULL, components MEDIUMTEXT NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_tpl (whatsapp_account_id,meta_id), KEY ix_tpl_ws (workspace_id,status),
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (whatsapp_account_id) REFERENCES whatsapp_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE campaigns (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, number_id BIGINT UNSIGNED NOT NULL,
 template_id BIGINT UNSIGNED NOT NULL, audience TEXT NOT NULL, variables TEXT NOT NULL,
 status ENUM('draft','scheduled','running','paused','cancelled','completed') NOT NULL DEFAULT 'draft', pause_reason VARCHAR(190) NULL,
 scheduled_at DATETIME NULL, started_at DATETIME NULL, completed_at DATETIME NULL, created_by BIGINT UNSIGNED NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY ix_camp_ws (workspace_id,created_at), KEY ix_camp_due (status,scheduled_at),
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (number_id) REFERENCES whatsapp_numbers(id),
 FOREIGN KEY (template_id) REFERENCES message_templates(id), FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE automation_rules (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL,
 trigger_type ENUM('incoming_message','new_contact','keyword','tag_added','scheduled') NOT NULL, trigger_config TEXT NOT NULL, conditions TEXT NOT NULL,
 is_active TINYINT(1) NOT NULL DEFAULT 0, priority INT NOT NULL DEFAULT 0, next_run_at DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY ix_rule (workspace_id,trigger_type,is_active), KEY ix_rule_due (is_active,next_run_at), FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE automation_actions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, rule_id BIGINT UNSIGNED NOT NULL, position INT NOT NULL,
 type ENUM('send_template','send_text','assign','add_tag','update_status','notify') NOT NULL, config TEXT NOT NULL,
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (rule_id) REFERENCES automation_rules(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE automation_executions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, rule_id BIGINT UNSIGNED NOT NULL, contact_id BIGINT UNSIGNED NULL,
 event_key VARCHAR(190) NOT NULL, status ENUM('running','success','partial','failed') NOT NULL, detail TEXT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_exec (rule_id,event_key), KEY ix_exec_ws (workspace_id,created_at),
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (rule_id) REFERENCES automation_rules(id) ON DELETE CASCADE,
 FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE messages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, conversation_id BIGINT UNSIGNED NOT NULL,
 contact_id BIGINT UNSIGNED NOT NULL, number_id BIGINT UNSIGNED NOT NULL, direction ENUM('in','out') NOT NULL, type VARCHAR(30) NOT NULL,
 body TEXT NULL, payload TEXT NULL COMMENT 'media metadata or outgoing template payload', wamid VARCHAR(190) NULL UNIQUE,
 status ENUM('received','queued','sent','delivered','read','failed','cancelled') NOT NULL, error_code INT NULL, error_message VARCHAR(500) NULL,
 sent_by BIGINT UNSIGNED NULL, campaign_id BIGINT UNSIGNED NULL, automation_rule_id BIGINT UNSIGNED NULL, idempotency_key VARCHAR(190) NULL,
 sent_at DATETIME NULL, delivered_at DATETIME NULL, read_at DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_msg_idem (workspace_id,idempotency_key), KEY ix_msg_conv (conversation_id,id), KEY ix_msg_stats (workspace_id,created_at,direction,status),
 KEY ix_msg_limit (number_id,type,sent_at), FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
 FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE, FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE,
 FOREIGN KEY (number_id) REFERENCES whatsapp_numbers(id) ON DELETE CASCADE, FOREIGN KEY (sent_by) REFERENCES users(id) ON DELETE SET NULL,
 FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE SET NULL, FOREIGN KEY (automation_rule_id) REFERENCES automation_rules(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE campaign_recipients (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, campaign_id BIGINT UNSIGNED NOT NULL, contact_id BIGINT UNSIGNED NOT NULL,
 message_id BIGINT UNSIGNED NULL, status ENUM('pending','queued','skipped','cancelled') NOT NULL DEFAULT 'pending', error VARCHAR(255) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_recipient (campaign_id,contact_id), KEY ix_recipient (campaign_id,status),
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
 FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE, FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE message_queue (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NULL, job_type VARCHAR(30) NOT NULL, payload TEXT NOT NULL,
 idempotency_key VARCHAR(190) NOT NULL UNIQUE, status ENUM('pending','processing','done','failed','cancelled') NOT NULL DEFAULT 'pending',
 priority TINYINT NOT NULL DEFAULT 5, retry_count INT UNSIGNED NOT NULL DEFAULT 0, max_retries INT UNSIGNED NOT NULL DEFAULT 5,
 next_attempt_at DATETIME NOT NULL, locked_at DATETIME NULL, locked_by CHAR(32) NULL, last_error VARCHAR(500) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY ix_q_due (status,next_attempt_at,priority), KEY ix_q_lock (locked_by), FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE webhook_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, event_hash CHAR(64) NOT NULL UNIQUE, payload MEDIUMTEXT NULL,
 status ENUM('pending','processed','failed') NOT NULL DEFAULT 'pending', error VARCHAR(500) NULL, processed_at DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, KEY ix_wh (status,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE notifications (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, type VARCHAR(40) NOT NULL,
 body VARCHAR(255) NOT NULL, link VARCHAR(190) NULL, read_at DATETIME NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY ix_notif (user_id,workspace_id,id), FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE activity_logs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workspace_id BIGINT UNSIGNED NULL, user_id BIGINT UNSIGNED NULL, action VARCHAR(60) NOT NULL,
 entity VARCHAR(40) NULL, entity_id BIGINT UNSIGNED NULL, detail VARCHAR(255) NULL, ip VARCHAR(45) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY ix_act (workspace_id,id), KEY ix_act_ent (workspace_id,entity,entity_id),
 FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE whatsapp_accounts
 ADD COLUMN token_status ENUM('unknown','valid','invalid') NOT NULL DEFAULT 'unknown' AFTER status,
 ADD COLUMN last_success_at DATETIME NULL AFTER last_checked_at;
CREATE TABLE migrations (name VARCHAR(190) PRIMARY KEY, applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB;
INSERT INTO migrations (name) VALUES ('001_initial.sql'),('002_account_health.sql');
