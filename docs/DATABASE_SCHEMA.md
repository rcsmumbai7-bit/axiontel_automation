# Database

InnoDB, utf8mb4, UTC. Source of truth: `database/migrations`. `schema.sql` is the same content for one-time import. Add changes as a new numbered file and run `php backend/bin/migrate.php`.

Every business table has `workspace_id`. Deleting a contact deletes its conversations and messages.

| Table | Columns |
|---|---|
| activity_logs | id, workspace_id, user_id, action, entity, entity_id, detail, ip, created_at |
| api_credentials | id, workspace_id, whatsapp_account_id, ciphertext, expires_at, created_at, updated_at |
| automation_actions | id, workspace_id, rule_id, position, type, config |
| automation_executions | id, workspace_id, rule_id, contact_id, event_key, status, detail, created_at, updated_at |
| automation_rules | id, workspace_id, name, trigger_type, trigger_config, conditions, is_active, priority, next_run_at, created_at, updated_at |
| campaigns | id, workspace_id, name, number_id, template_id, audience, variables, status, pause_reason, scheduled_at, started_at, completed_at, created_by, created_at, updated_at |
| campaign_recipients | id, workspace_id, campaign_id, contact_id, message_id, status, error, created_at, updated_at |
| contacts | id, workspace_id, name, phone, bsuid, email, company, source, opt_in_status, opt_in_at, opt_out_at, created_at, updated_at |
| contact_consents | id, workspace_id, contact_id, status, source, user_id, created_at |
| contact_tags | id, workspace_id, name, color, created_at, updated_at |
| contact_tag_assignments | contact_id, tag_id, workspace_id, created_at |
| conversations | id, workspace_id, contact_id, number_id, status, assigned_user_id, unread_count, last_message_at, last_inbound_at, last_preview, created_at, updated_at |
| conversation_assignments | id, workspace_id, conversation_id, user_id, assigned_by, created_at |
| conversation_notes | id, workspace_id, conversation_id, user_id, body, created_at |
| messages | id, workspace_id, conversation_id, contact_id, number_id, direction, type, body, payload, wamid, status, error_code, error_message, sent_by, campaign_id, automation_rule_id, idempotency_key, sent_at, delivered_at, read_at, created_at, updated_at |
| message_queue | id, workspace_id, job_type, payload, idempotency_key, status, priority, retry_count, max_retries, next_attempt_at, locked_at, locked_by, last_error, created_at, updated_at |
| message_templates | id, workspace_id, whatsapp_account_id, meta_id, name, language, category, status, parameter_format, rejected_reason, components, created_at, updated_at |
| migrations | name, applied_at |
| notifications | id, workspace_id, user_id, type, body, link, read_at, created_at |
| password_resets | id, user_id, kind, token_hash, expires_at, used_at, created_at |
| rate_limits | bucket, hits, expires_at |
| sessions | id, token_hash, user_id, workspace_id, csrf_token, ip, user_agent, last_seen_at, expires_at, created_at |
| subscriptions | id, workspace_id, plan, status, message_limit, contact_limit, member_limit, period_ends_at, created_at, updated_at |
| users | id, name, email, password_hash, is_super_admin, email_verified_at, status, notification_prefs, created_at, updated_at |
| webhook_events | id, event_hash, payload, status, error, processed_at, created_at, updated_at |
| whatsapp_accounts | id, workspace_id, waba_id, name, status, token_status, last_error, last_checked_at, last_success_at, templates_synced_at, created_at, updated_at |
| whatsapp_numbers | id, workspace_id, whatsapp_account_id, phone_number_id, display_number, verified_name, quality_rating, messaging_limit, status, created_at, updated_at |
| workspaces | id, name, industry, website, email, phone, address, timezone, default_country_code, business_hours, status, created_at, updated_at |
| workspace_invitations | id, workspace_id, email, role, token_hash, invited_by, expires_at, accepted_at, created_at, updated_at |
| workspace_members | id, workspace_id, user_id, role, created_at, updated_at |
