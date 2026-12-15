#!/usr/bin/env bash
# SPEC-018, AC1, AC2, AC3, AC5, AC7 and AC8, against the development
# ResourceSpace in docker/: while a column of the plugin is missing and
# cannot be added, uploads succeed, also with ResourceSpace's update lock in
# place, and the plugin sets no such lock itself; once the column can be
# added, cron adds it and checks what was skipped; missing tables are added
# by an upload, and no other table changes.
#
# The test takes the ALTER right on the development database from
# ResourceSpace's database user, and gives it back on exit. It starts only
# when that user has all rights and there is no update lock.
#
# Usage: tests/integration/database-errors.sh
# Leaves behind: the uploaded test resources and their rows. The plugin
# ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
images="$root/tests/fixtures/images"
lock=/var/www/html/filestore/tmp/process_locks/database_update_in_progress
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
has() { grep -qF -- "$2" "$1"; }
hasnt() { ! grep -qF -- "$2" "$1"; }
hasnt_re() { ! grep -qiE -- "$2" "$1"; }

# SQL as the database's root; the password stays inside the container
root_sql() {
    # shellcheck disable=SC2016 # expanded in the container
    docker exec "$rs_db" sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" -B -N -e "$1"' _ "$1"
}
grants() { rs_sql 'SHOW GRANTS' | grep -F "\`$MYSQL_DATABASE\`"; }
take_alter() { root_sql "REVOKE ALTER ON \`$MYSQL_DATABASE\`.* FROM '$MYSQL_USER'@'%'"; }
give_back() { root_sql "GRANT ALL PRIVILEGES ON \`$MYSQL_DATABASE\`.* TO '$MYSQL_USER'@'%'"; }
lock_there() { docker exec "$rs_app" test -e "$lock"; }
no_lock() { ! lock_there; }
table_there() { [ -n "$(rs_sql "SHOW TABLES LIKE '$1'")" ]; }
# the tables as they were, if they are still set aside
put_tables_back() {
    local t
    for t in verification privacy review; do
        if table_there "c2pa_test_aside_$t"; then
            rs_sql "DROP TABLE IF EXISTS c2pa_check_$t; RENAME TABLE c2pa_test_aside_$t TO c2pa_check_$t"
        fi
    done
}

if [[ "$(grants)" != "GRANT ALL PRIVILEGES"* ]]; then
    echo "FAIL - the database user does not have all rights; nothing done"; exit 1
fi
if lock_there; then
    echo "FAIL - ResourceSpace's update lock is in place; nothing done"; exit 1
fi
for t in verification privacy review; do
    if table_there "c2pa_test_aside_$t"; then
        echo "FAIL - c2pa_test_aside_$t exists, of a run that was cut off; nothing done"; exit 1
    fi
done
grants_before="$(grants)"

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    give_back
    docker exec "$rs_app" rm -f "$lock" # none before this test
    put_tables_back
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
# upload <file>: the resource in $ref, the HTTP status in $code
upload() {
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$1" -o "$tmp/upload.out" -w '%{http_code}')"
}
rows() {
    rs_sql "SELECT (SELECT COUNT(*) FROM c2pa_check_verification WHERE resource = $1)
        + (SELECT COUNT(*) FROM c2pa_check_privacy WHERE resource = $1)"
}
has_column() { [ -n "$(rs_sql "SHOW COLUMNS FROM c2pa_check_verification LIKE 'signed_at'")" ]; }
no_column() { ! has_column; }
# every column of every table but the plugin's own
other_columns() {
    rs_sql "SELECT table_name, column_name, column_type FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name NOT LIKE 'c2pa\\_%' ORDER BY 1, 2" | shasum -a 256
}
cron_run() {
    docker exec -u www-data "$rs_app" php /var/www/html/batch/cron.php > "$tmp/cron-$1.out" 2>&1
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"
others="$(other_columns)"

# --- AC3: missing tables are added by an upload ---
for t in verification privacy review; do rs_sql "RENAME TABLE c2pa_check_$t TO c2pa_test_aside_$t"; done
upload "$images/C-signed.jpg"
check "AC3 without the tables: the upload succeeds" eq "$code" "204"
check "AC3 all three tables are there" eq "$(rs_sql "SHOW TABLES LIKE 'c2pa\\_check\\_%'" | grep -cE '^c2pa_check_(verification|privacy|review)$')" "3"
check "AC3 both rows are stored" eq "$(rows "$ref")" "2"
put_tables_back
check "AC3 no other table changed" eq "$(other_columns)" "$others"

# --- AC3: a missing column is added by an upload ---
rs_sql "ALTER TABLE c2pa_check_verification DROP COLUMN IF EXISTS signed_at, ALGORITHM=COPY"
upload "$images/C-signed.jpg"
check "AC3 without a column: the upload succeeds" eq "$code" "204"
check "AC3 the column is there" has_column
check "AC3 both rows are stored (column)" eq "$(rows "$ref")" "2"
check "AC3 no lock left" no_lock

# --- AC1: a column that cannot be added, and the lock in place ---
cron_run settle # whatever earlier tests left, so that AC8 is reached within one run
rs_sql "ALTER TABLE c2pa_check_verification DROP COLUMN IF EXISTS signed_at, ALGORITHM=COPY"
take_alter
docker exec -u www-data "$rs_app" sh -c "date +%s > $lock"
lock_before="$(docker exec "$rs_app" cat "$lock")"
upload "$images/C-signed.jpg"
r_lock="$ref"
check "AC1 the upload succeeds with the lock in place" eq "$code" "204"
check "AC1 the plugin stored nothing" eq "$(rows "$r_lock")" "0"
check "AC1 the lock is as it was" eq "$(docker exec "$rs_app" cat "$lock")" "$lock_before"

# --- AC2, AC7: without the lock, nothing of the plugin sets it ---
docker exec "$rs_app" rm -f "$lock"
upload "$images/D-signed-personal.jpg"
r_nolock="$ref"
check "AC2 the upload succeeds without the lock" eq "$code" "204"
check "AC2 no lock after the upload" no_lock
check "AC2 the plugin stored nothing" eq "$(rows "$r_nolock")" "0"
curl -s -b "$admin_jar" -o "$tmp/view.html" "$rs_url/pages/view.php?ref=$r_lock&language=en"
check "AC2 no lock after the resource page" no_lock
check "AC7 the resource page is whole" has "$tmp/view.html" 'id="previewimage"'
check "AC7 the resource page shows no panel" hasnt "$tmp/view.html" 'data-c2pa-status'
curl -s -b "$admin_jar" -o "$tmp/report.html" "$rs_url/plugins/$plugin/pages/report.php?language=en"
check "AC2 no lock after the report" no_lock
curl -s -b "$admin_jar" -o "$tmp/setup.html" "$rs_url/plugins/$plugin/pages/setup.php?language=en"
check "AC2 no lock after the setup page" no_lock
check "AC2 the setup page is whole" has "$tmp/setup.html" 'data-check="exiftool"'
curl -s -b "$admin_jar" -o "$tmp/setup-nl.html" "$rs_url/plugins/$plugin/pages/setup.php?language=nl"
check "AC5 the setup page fails the requirement" has "$tmp/setup.html" 'data-check="tables" data-ok="no"'
check "AC5 it is not operational" has "$tmp/setup.html" 'data-operational="no"'
check "AC5 it says so in English" has "$tmp/setup.html" 'A table or column is missing and could not be added'
check "AC5 it says so in Dutch" has "$tmp/setup-nl.html" 'Een tabel of kolom ontbreekt en kon niet worden toegevoegd'
check "AC5 it shows no SQL or database error" hasnt_re "$tmp/setup.html" "alter table|alter command denied|signed_at|unknown column"
for f in view report setup setup-nl; do
    check "AC7 $f page shows no error" hasnt_re "$tmp/$f.html" "Sorry, an error has occurred|Fatal error|Warning:|Notice:|Upgrade in progress"
done
cron_run blocked
check "AC2 cron completed" grep -q "All tasks complete" "$tmp/cron-blocked.out"
check "AC2 no PHP error in the cron output" hasnt_re "$tmp/cron-blocked.out" "fatal|warning:|notice:|deprecated:"
check "AC2 no lock after cron" no_lock
check "AC1 the column is still missing" no_column

# --- AC8: when it can be added again ---
give_back
check "AC8 the rights are as they were" eq "$(grants)" "$grants_before"
cron_run again
check "AC8 cron completed" grep -q "All tasks complete" "$tmp/cron-again.out"
check "AC8 cron added the column" has_column
check "AC8 the skipped resources are checked" eq "$(rows "$r_lock")/$(rows "$r_nolock")" "2/2"
check "AC8 no lock left" no_lock
rs_sql "ALTER TABLE c2pa_check_verification DROP COLUMN signed_at, ALGORITHM=COPY"
curl -s -b "$admin_jar" -o "$tmp/setup-again.html" "$rs_url/plugins/$plugin/pages/setup.php?language=en"
check "AC5 the setup page passes the requirement" has "$tmp/setup-again.html" 'data-check="tables" data-ok="yes"'
check "AC5 the setup page says the plugin is operational" has "$tmp/setup-again.html" 'data-operational="yes"'
check "AC3 the setup page added the column" has_column
check "AC5 no lock left" no_lock
check "AC3 no other table changed in the end" eq "$(other_columns)" "$others"

check "no PHP message in the error log" \
    eq "$(new_log_lines "$log_start" | grep -cE 'PHP|c2pa')" 0

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
