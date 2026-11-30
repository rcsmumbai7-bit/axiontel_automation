# Automatic deployment to BigRock

Merging to `main` runs all tests and then uploads the site over SSH. It stays off until `DEPLOY_ENABLED` is `true`. Nothing here has been run on your BigRock account yet.

## Ask BigRock first
BigRock's help pages could not be read, so confirm with support that your plan has: SSH with keys, PHP 8.2 or newer on the command line with curl, pdo_mysql, mbstring, openssl and fileinfo, cron every minute (and the longest allowed run time), MySQL 8 or MariaDB 10.6 or newer, and `bash` and `tar`. If SSH is not available, this workflow cannot be used.

## Once, on the server
1. Create the subdomain `app.axiontel.co` with **its own folder** and SSL. Do not use the folder of axiontel.co.
2. In that folder create an empty file named `.axiontel-app`. Deployment refuses any folder without it, so a wrong path cannot overwrite your main website.
3. In your home folder create `axiontel_private/config/`. Put `config.php` there, made from `backend/config/config.example.php`, and optionally `.env` from `.env.example`. Set both to permission 600. Generate `app_key` as described in the example file and back it up.
4. Create the database and user in the control panel and enter them in `config.php`.
5. Create a key pair **only for deployment** and add the public key in the control panel under SSH Access: `ssh-keygen -t ed25519 -f axiontel_deploy -C axiontel-deploy`
6. Add the cron jobs from `HOSTINGER_DEPLOYMENT.md` with your own paths. Set `worker_seconds` below the plan's time limit.

## Once, on GitHub
Settings > Environments > `production`: allow only the `main` branch, then add

| Kind | Name | Value |
|---|---|---|
| Secret | `BIGROCK_SSH_KEY` | the private key file |
| Secret | `BIGROCK_KNOWN_HOSTS` | output of `ssh-keyscan -p PORT HOST`, after comparing its fingerprint with BigRock's |

Settings > Secrets and variables > Actions > Variables: `BIGROCK_HOST`, `BIGROCK_PORT`, `BIGROCK_USER`, `BIGROCK_DOCROOT` (absolute path), `BIGROCK_PHP` (for example `/usr/local/bin/php`), and last `DEPLOY_ENABLED` = `true`.

## Every change
`.\ship.cmd "what changed"` checks for secrets, commits, opens a pull request, waits for the tests, merges and so deploys. A failed test stops it before merging.

## If something goes wrong
A failed migration leaves the old version live. The previous version is in `~/axiontel_backup`; restore with
`tar -xzf ~/axiontel_backup/private.tgz -C ~/axiontel_private && tar -xzf ~/axiontel_backup/web.tgz -C DOCROOT`. **The database is not backed up by this process; turn on daily backups at BigRock.**
