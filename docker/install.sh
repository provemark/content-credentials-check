#!/usr/bin/env bash
# Install ResourceSpace in the development containers without the browser:
# posts the same form as http://localhost:8080/pages/setup.php.
#
# Usage: docker/install.sh [--reset]
#   --reset  remove the containers and their volumes first (all test data)
#
# Reads db.env; creates admin.local (username and a random password) if it
# does not exist. Both files are untracked. Test placeholders only: no real
# e-mail addresses.

set -euo pipefail
cd "$(dirname "$0")"
url=http://localhost:8080

[ -f db.env ] || { echo "db.env missing: copy db.env.example and set passwords" >&2; exit 1; }
if [ ! -f admin.local ]; then
    (umask 077; printf 'username=admin\npassword=Ts-%s-Aa9!\n' "$(openssl rand -hex 10)" > admin.local)
fi
set -a
# shellcheck source-path=SCRIPTDIR source=db.env.example
. ./db.env
# shellcheck source=/dev/null # untracked; defines username and password
. ./admin.local
set +a
: "${username:?admin.local has no username}" "${password:?admin.local has no password}"

if [ "${1:-}" = "--reset" ]; then
    docker compose down -v
fi
: > config.php
chmod 666 config.php
docker compose up -d --build

for _ in $(seq 1 60); do
    curl -s -o /dev/null "$url/license.txt" \
        && docker exec c2pa-rs-db mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" -e 'SELECT 1' "$MYSQL_DATABASE" >/dev/null 2>&1 \
        && break
    sleep 2
done

page="$(curl -s "$url/pages/setup.php" \
    --data-urlencode "applicationname=C2PA test (local)" \
    --data-urlencode "baseurl=$url" \
    --data-urlencode "defaultlanguage=en" \
    --data-urlencode "mysql_server=mariadb" \
    --data-urlencode "mysql_db=$MYSQL_DATABASE" \
    --data-urlencode "mysql_username=$MYSQL_USER" \
    --data-urlencode "mysql_password=$MYSQL_PASSWORD" \
    --data-urlencode "read_only_db_username=" \
    --data-urlencode "read_only_db_password=" \
    --data-urlencode "mysql_bin_path=" \
    --data-urlencode "admin_fullname=Test Administrator" \
    --data-urlencode "admin_email=admin@example.test" \
    --data-urlencode "admin_username=$username" \
    --data-urlencode "admin_password=$password" \
    --data-urlencode "email_from=noreply@example.test" \
    --data-urlencode "imagemagick_path=/usr/bin" \
    --data-urlencode "ghostscript_path=/usr/bin" \
    --data-urlencode "ffmpeg_path=/usr/bin" \
    --data-urlencode "exiftool_path=/usr/bin" \
    --data-urlencode "pdftotext_path=/usr/bin" \
    --data-urlencode "submit=Begin installation")"

if grep -q "Congratulations" <<< "$page"; then
    echo "installed: $url (login in admin.local)"
else
    grep -oE 'class="(erroritem|warnitem)"[^<]*' <<< "$page" >&2 || true
    echo "installation failed" >&2
    exit 1
fi
