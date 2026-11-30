ALTER TABLE whatsapp_accounts
 ADD COLUMN token_status ENUM('unknown','valid','invalid') NOT NULL DEFAULT 'unknown' AFTER status,
 ADD COLUMN last_success_at DATETIME NULL AFTER last_checked_at;
