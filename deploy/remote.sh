#!/usr/bin/env bash
# Runs on the BigRock server, started by the deploy workflow. Arguments: document root of the app, PHP command.
set -euo pipefail
umask 022
DOCROOT="$1"; PHP="$2"
UP="$HOME/axiontel_upload.tgz"; PRIV="$HOME/axiontel_private"; NEW="$HOME/axiontel_new"; BAK="$HOME/axiontel_backup"
fail() { echo "DEPLOY STOPPED: $1"; exit 1; }
trap 'rm -rf "$NEW" "$UP"' EXIT

# The folder must already carry our marker, so a wrong path can never overwrite the axiontel.co website.
[ -d "$DOCROOT" ] || fail "the document root does not exist"
[ -f "$DOCROOT/.axiontel-app" ] || fail "no .axiontel-app marker in the document root; see docs/BIGROCK_DEPLOYMENT.md"
case "$(cd "$DOCROOT" && pwd -P)" in "$(cd "$HOME" && pwd -P)"/*) ;; *) fail "the document root is outside this account" ;; esac
case "$(cd "$PRIV" 2>/dev/null && pwd -P)/" in "$(cd "$DOCROOT" && pwd -P)"/*) fail "axiontel_private is inside the document root" ;; esac
[ -f "$PRIV/config/config.php" ] || fail "axiontel_private/config/config.php is missing"
"$PHP" -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);' || fail "PHP 8.2 or newer is required; set BIGROCK_PHP"
for e in curl pdo_mysql mbstring openssl fileinfo; do "$PHP" -r "exit(extension_loaded('$e') ? 0 : 1);" || fail "PHP extension $e is missing"; done

rm -rf "$NEW"; mkdir "$NEW"; tar -xzf "$UP" -C "$NEW"
[ -f "$NEW/public_html/index.html" ] && [ -f "$NEW/axiontel_private/app/bootstrap.php" ] || fail "the upload is incomplete"

# Previous version, for a manual rollback. Configuration and storage stay where they are.
rm -rf "$BAK"; mkdir -m 700 "$BAK"
tar -czf "$BAK/private.tgz" -C "$PRIV" --exclude=./storage --exclude=./config .
tar -czf "$BAK/web.tgz" -C "$DOCROOT" --exclude=./cgi-bin .

# Migrations are additive, so they run from the new copy before any new code goes live.
AXIONTEL_CONFIG="$PRIV/config/config.php" "$PHP" "$NEW/axiontel_private/bin/migrate.php" || fail "database migration failed; the old version is still live"

for d in app routes cron bin database; do rm -rf "$PRIV/$d.new"; cp -R "$NEW/axiontel_private/$d" "$PRIV/$d.new"; done
for d in app routes cron bin database; do rm -rf "$PRIV/$d.old"; [ ! -e "$PRIV/$d" ] || mv "$PRIV/$d" "$PRIV/$d.old"; mv "$PRIV/$d.new" "$PRIV/$d"; rm -rf "$PRIV/$d.old"; done
cp "$NEW/axiontel_private/.htaccess" "$PRIV/.htaccess"
cp "$NEW/axiontel_private/config/config.example.php" "$NEW/axiontel_private/config/.env.example" "$PRIV/config/"
mkdir -p "$PRIV/storage/logs" "$PRIV/storage/mail" "$PRIV/storage/tmp"
chmod 700 "$PRIV"; chmod 600 "$PRIV/config/config.php"; [ ! -f "$PRIV/config/.env" ] || chmod 600 "$PRIV/config/.env"

# Old hashed assets stay, so pages already open in a browser keep working.
cp -R "$NEW/public_html/." "$DOCROOT/"
[ -f "$DOCROOT/api/backend-path.php" ] || printf "<?php\nreturn '%s';\n" "$PRIV" > "$DOCROOT/api/backend-path.php"
echo "DEPLOYED"
