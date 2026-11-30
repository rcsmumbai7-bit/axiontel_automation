# Testing

## Frontend
`cd frontend`, then `npm test`, `npx eslint src`, `npm run build`. The lint warnings about `window.location.assign` are intentional: a full load clears one workspace's data before the next.

## Backend
The suite starts the real API and a mock Meta server and uses a real database. It **drops and recreates** its database and refuses any name not ending in `_test`. No message can reach Meta.

1. Copy `config.example.php` elsewhere with: `env` local, a database ending in `_test`, `mail.driver` log, `allowed_origins` without evil.example, `meta` = app_id `111`, app_secret `shh`, verify_token `vt`, graph_base `http://127.0.0.1:8098`, and `worker_seconds` 0.
2. `AXIONTEL_CONFIG=/path/to/config.php php backend/tests/run.php`

Ports 8097 and 8098 must be free; the suite refuses to start otherwise. Test mail and logs go to the system temp folder.

Covers sign-in, CSRF, SQL injection, tenant isolation, roles, import and export, account connection, webhook signature and replay, sending, retries, crash recovery, consent, automations, campaigns, analytics and admin.

Syntax: `find backend database -name '*.php' -exec php -l {} \;`

## Demo data
`run-local.cmd -Demo` (separate database). The seeder refuses to run unless `env` is local.
