# Deploying to Hostinger

Nothing here has been run on your Hostinger account yet. Steps marked **check** depend on your plan.

## Before you start
- PHP 8.2 or newer with `curl`, `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`. **Check** in hPanel > PHP Configuration.
- A MySQL database and user (hPanel > Databases).
- The subdomain `automation.axiontel.co` with SSL on. **Check its document root.** It must be its own folder. If hPanel puts it inside the marketing site's `public_html`, upload only into that subfolder and never touch the files around it.
- SSH access makes this easier. **Check** that your plan includes it.

## 1. Build (on your PC)
```
cd frontend
npm ci
npm test
npm run build
node ../deploy/package.mjs
```
This creates `deploy/build/public_html` and `deploy/build/axiontel_private`. Always upload the packaged folder, not `frontend/out`: packaging repairs file names that Next.js writes differently on Windows.

## 2. Upload
- Contents of `deploy/build/public_html` go into the document root of `automation.axiontel.co`, including `.htaccess`.
- `deploy/build/axiontel_private` goes in your home folder, **outside every document root**, for example `/home/uXXXXXXXX/axiontel_private`.
- Edit `api/backend-path.php` in the document root so it returns that absolute path.

## 3. Configure
Copy `axiontel_private/config/config.example.php` to `config/config.php`, fill it in and set its permissions to 600. Generate the app key with:
```
php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
```
Back this key up somewhere safe. If it is lost, every connected WhatsApp account must be reconnected.

## 4. Database
With SSH: `php ~/axiontel_private/bin/migrate.php`. Without SSH: import `database/schema.sql` in phpMyAdmin once, into an empty database.

## 5. Cron jobs (hPanel > Advanced > Cron Jobs)
**Check** the PHP path; on Hostinger it is usually `/usr/bin/php`.

| Schedule | Command |
|---|---|
| Every minute `* * * * *` | `/usr/bin/php /home/uXXXXXXXX/axiontel_private/cron/process_queue.php` |
| Hourly `17 * * * *` | `/usr/bin/php /home/uXXXXXXXX/axiontel_private/cron/maintenance.php` |

`process_queue.php` already runs scheduled campaigns and automations, so `scheduled_campaigns.php` is not needed. Each run polls for up to `worker_seconds` (50) and a database lock stops runs overlapping. If your plan limits long processes, set `worker_seconds` to 0 and replies go out once per minute. If only a 5 minute interval is available, automatic replies can take 5 minutes.

## 6. Email
Create the mailbox `no-reply@axiontel.co` and set up SPF and DKIM for the domain. Put its password in `config.php` under `mail` and run `php ~/axiontel_private/bin/test_mail.php you@example.com`. Emails are queued, so cron must be running. Register a test account and confirm the email arrives. **Registration cannot be completed without working email.**

## 7. First administrator
Register and verify an account, then: `php ~/axiontel_private/bin/make_admin.php you@example.com`

## 8. Check
- `https://automation.axiontel.co/login/` loads, and refreshing `/inbox/` works.
- `https://automation.axiontel.co/api/v1/auth/me` returns JSON.
- `https://automation.axiontel.co/api/backend-path.php` and `/.htaccess` are refused.
- `https://axiontel.co` is unchanged.
- Then follow `META_WHATSAPP_SETUP.md` and `WEBHOOK_SETUP.md`.

Never upload `database/seeders`, `.local`, `run-local.*` or `deploy/local-router.php`. The package leaves them out.

## Updating
Upload and migration belong together: the settings page fails if new code runs on the old database.

Back up the database, upload the new build over the old one (keep `config/config.php` and `api/backend-path.php`), then run `bin/migrate.php`.

## Moving to a VPS later
The same code runs unchanged. Run `process_queue.php` from systemd with a larger `worker_seconds`.
