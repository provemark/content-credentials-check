#!/usr/bin/env bash
# SPEC-012 AC1: the release archive installs and works in a ResourceSpace
# that has never seen the plugin.
#
# Builds the archive from a temporary tag in a temporary clone of HEAD,
# starts a fresh ResourceSpace from docker/ as a separate Compose project
# ("c2pa-release", own containers and volumes, port 127.0.0.1:8081, no
# plugin mount), installs it, unpacks the archive into plugins/, activates
# the plugin, uploads fixture D, opens the plugin's pages, and compares D's
# stored rows with those in the development installation (which must be
# running and hold D, as
# tests/integration/verify-on-upload.sh leaves it).
#
# Usage: tests/release/install-archive.sh   (or: tools/check.sh --release)
# Leaves behind: nothing but the Docker image; the project's containers and
# volumes are removed at the end.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"

project=c2pa-release
port=8081
tmp="$(mktemp -d)"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
compose() { docker compose -p "$project" -f "$tmp/compose.yaml" "$@"; }
cleanup() {
    compose down -v >/dev/null 2>&1
    chmod -R u+w "$tmp" 2>/dev/null
    rm -rf "$tmp"
}
trap cleanup EXIT

# --- Reference: D's rows in the development installation ---
rs_load_credentials
d="$root/tests/fixtures/images/D-signed-personal.jpg"
d_sha="$(shasum -a 256 "$d" | cut -d' ' -f1)"
locked="$(rs_locked_verifier_version)"
row_sql="SELECT v.status, v.has_manifest, v.format, IFNULL(v.failure_codes,''), IFNULL(v.error,''),
    v.file_sha256, v.file_size, v.verifier_version, p.status, IFNULL(p.findings,''),
    p.manifest_scanned, IFNULL(p.error,''), p.exiftool_version
    FROM c2pa_check_verification v JOIN c2pa_check_privacy p USING (resource)
    WHERE v.file_sha256 = '$d_sha' AND v.verifier_version = '$locked'
    ORDER BY v.resource DESC LIMIT 1"
expected="$(rs_sql "$row_sql" 2>/dev/null)"
if [ -z "$expected" ]; then
    echo "FAIL - no row for fixture D with verifier $locked in the development installation;"
    echo "       start docker/ and run tests/integration/verify-on-upload.sh first"
    exit 1
fi

# --- The archive, from a temporary tag ---
# A clone of HEAD, with the working tree's build script and prune step, so
# the test runs the code under development.
git clone -q "$root" "$tmp/repo"
cp "$root/tools/build-release.sh" "$root/tools/prune-vendor.php" "$tmp/repo/tools/"
version="$(sed -n 's/^version: *//p' "$tmp/repo/plugin/c2pa_check/c2pa_check.yaml")"
git -C "$tmp/repo" tag "v$version"
mkdir "$tmp/out"
(cd "$tmp/repo" && bash tools/build-release.sh "v$version" "$tmp/out") >/dev/null 2>"$tmp/build.log" \
    || { echo "FAIL - the archive could not be built:"; cat "$tmp/build.log"; exit 1; }
zip="$tmp/out/c2pa_check-$version.zip"
check "the checksum file accepts the archive" \
    bash -c "cd '$tmp/out' && shasum -a 256 -c 'c2pa_check-$version.zip.sha256' >/dev/null"

# --- A fresh ResourceSpace ---
(umask 077
 printf 'MYSQL_ROOT_PASSWORD=%s\nMYSQL_DATABASE=resourcespace\nMYSQL_USER=resourcespace\nMYSQL_PASSWORD=%s\n' \
     "$(openssl rand -hex 16)" "$(openssl rand -hex 16)" > "$tmp/db.env"
 printf 'username=admin\npassword=Ts-%s-Aa9!\n' "$(openssl rand -hex 10)" > "$tmp/admin.local")
cat > "$tmp/compose.yaml" <<YAML
# SPEC-012 AC1: a fresh ResourceSpace from docker/, without the plugin mount.
services:
  resourcespace:
    build: $root/docker
    container_name: $project-app
    depends_on: [mariadb]
    volumes: [filestore:/var/www/html/filestore]
    networks: [frontend, backend]
    ports: ["127.0.0.1:$port:8080"]
  mariadb:
    image: mariadb:11.4
    container_name: $project-db
    env_file: [db.env]
    volumes: [mariadb:/var/lib/mysql]
    networks: [backend]
networks: {frontend: {}, backend: {}}
volumes: {mariadb: {}, filestore: {}}
YAML
compose down -v >/dev/null 2>&1
compose up -d --build >"$tmp/compose.log" 2>&1 \
    || { echo "FAIL - the fresh ResourceSpace did not start:"; tail -5 "$tmp/compose.log"; exit 1; }

# From here on, every helper talks to the fresh installation.
rs_app=$project-app
rs_db=$project-db
rs_url="http://localhost:$port"
set -a
# shellcheck source=/dev/null # generated above
. "$tmp/db.env"
# shellcheck source=/dev/null # generated above
. "$tmp/admin.local"
set +a
for _ in $(seq 1 90); do
    curl -s -o /dev/null "$rs_url/license.txt" \
        && docker exec "$rs_db" mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" -e 'SELECT 1' "$MYSQL_DATABASE" >/dev/null 2>&1 \
        && break
    sleep 2
done
# The installer checks the base URL from inside the container, where Apache
# listens on 8080; from the host the installation is on $port.
installed="$(curl -s "$rs_url/pages/setup.php" \
    --data-urlencode "applicationname=C2PA release test (local)" \
    --data-urlencode "baseurl=http://localhost:8080" \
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
grep -q "Congratulations" <<< "$installed" || { echo "FAIL - the ResourceSpace installer did not finish"; exit 1; }
check "the fresh installation has no plugin c2pa_check" \
    docker exec "$rs_app" test ! -e /var/www/html/plugins/c2pa_check
# shellcheck disable=SC2016 # PHP code
scramble="$(docker exec "$rs_app" php -r 'include "/var/www/html/include/config.php"; echo $api_scramble_key;')"
rs_apikey="$(printf '%s' "$username$scramble" | shasum -a 256 | cut -d' ' -f1)"

# --- AC1: unpack, activate, check ---
mkdir "$tmp/unpacked"
unzip -q "$zip" -d "$tmp/unpacked"
docker cp -q "$tmp/unpacked/c2pa_check" "$rs_app:/var/www/html/plugins/c2pa_check"
jar="$tmp/jar.txt"
rs_login "$jar" "$username" "$password"
check "AC1 the Plugins page lists the plugin" \
    grep -q "Content Credentials check" <(curl -s -b "$jar" "$rs_url/pages/team/team_plugins.php")
rs_set_plugin "$jar" activate c2pa_check
check "AC1 the plugin is activated" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name='c2pa_check'")" "$version"
curl -s -b "$jar" -o "$tmp/setup.html" "$rs_url/plugins/c2pa_check/pages/setup.php"
check "AC1 the setup page says the plugin is operational" grep -q 'data-operational="yes"' "$tmp/setup.html"
check "AC1 with the verifier version of the tag's composer.lock ($locked)" grep -qF ">$locked<" "$tmp/setup.html"

ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" -F "file=@$d" -o /dev/null
actual="$(rs_sql "${row_sql/ORDER BY v.resource DESC LIMIT 1/AND v.resource = $ref}")"
check "AC1 an upload of D gives the same stored rows as in the development installation" eq "$actual" "$expected"

# --- the pages, with what the upload gave ---
status="${actual%%$'\t'*}"
curl -s -b "$jar" -o "$tmp/view.html" "$rs_url/pages/view.php?ref=$ref"
check "the resource page shows the verdict ($status)" grep -qF "data-c2pa-status=\"$status\"" "$tmp/view.html"
check "the resource page shows a finding and its level" \
    grep -qE '<li data-category="location">.*data-c2pa-level="high"' "$tmp/view.html"
report_url="$rs_url/plugins/c2pa_check/pages/report.php"
curl -s -b "$jar" -o "$tmp/report.html" "$report_url"
curl -s -b "$jar" -o "$tmp/report.csv" "$report_url?format=csv"
check "the report lists the resource" grep -qF "data-resource=\"$ref\" data-verdict=\"$status\"" "$tmp/report.html"
check "the CSV lists the resource" grep -qE "^$ref,$status,location:" "$tmp/report.csv"
curl -s -b "$jar" -o "$tmp/officer.html" "$rs_url/plugins/c2pa_check/pages/officer.php"
check "the privacy officer's page has its seven parts" \
    eq "$(grep -oE 'data-c2pa-officer="[a-z]+"' "$tmp/officer.html" | wc -l | tr -d ' ')" 7
check "... and counts the resource's GPS location" grep -qF 'data-count="kind-location">1<' "$tmp/officer.html"
check "... and its print style sheet is in the archive" \
    eq "$(curl -s -o /dev/null -w '%{http_code}' "$rs_url/plugins/c2pa_check/css/print.css")" 200
# reviewing together, permissions and trust lists (SPEC-033 to SPEC-035)
curl -s -b "$jar" -o "$tmp/many.html" "$rs_url/plugins/c2pa_check/pages/review_many.php"
check "reviewing together has the resource" grep -qF 'data-count="many-total">1<' "$tmp/many.html"
curl -s -b "$jar" -o "$tmp/permissions.html" "$rs_url/pages/admin/admin_group_permissions.php?ref=1"
check "the permissions manager has the plugin's two" \
    eq "$(grep -oE 'Content Credentials and personal data|never values|full access to' "$tmp/permissions.html" | sort -u | wc -l | tr -d ' ')" 3
curl -s -b "$jar" -o /dev/null "$rs_url/plugins/c2pa_check/pages/trust.php" \
    --form-string "CSRFToken=$(rs_csrf "$jar" pages/home.php)" --form-string action=add --form-string kind=signers \
    -F "trust_list=@$root/tests/fixtures/certs/test-root-ca.pem"
trusted="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
rs_api "function=upload_multipart&param1=$trusted&param2=0&param3=0" -F "file=@$d" -o /dev/null
check "with a trust list, a new upload of D is trusted" \
    eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $trusted")" trusted
check "no page shows an error" \
    bash -c "! grep -lE 'Sorry, an error has occurred|Fatal error|Warning:|Notice:' '$tmp'/{setup,view,report,officer,many,permissions}.html '$tmp/report.csv'"
check "AC1 no PHP message in the error log" \
    eq "$(docker exec "$rs_app" sh -c 'grep -cE "PHP|c2pa" /var/log/apache2/error.log')" 0

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
