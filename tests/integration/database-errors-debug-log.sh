#!/usr/bin/env bash
# SPEC-018, AC10 and AC11, against the development ResourceSpace in docker/:
# database-errors.sh with ResourceSpace's debug log on, and what is in that
# log afterwards.
#
# The debug log is switched on for every user for half an hour, the way
# ResourceSpace's own page does it, and switched off and removed on exit. The
# test starts only when the log is off and there is no log file.
#
# Usage: tests/integration/database-errors-debug-log.sh
# Leaves behind: what database-errors.sh does.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

log=/var/www/html/filestore/tmp/debug.txt
fails=0
check() { local name="$1"; shift; if "$@"; then echo "ok   - $name"; else echo "FAIL - $name"; fails=$((fails + 1)); fi; }
in_log() { docker exec "$rs_app" grep -qE "$1" "$log"; }
not_in_log() { docker exec "$rs_app" test -s "$log" && ! in_log "$1"; }
overrides() { rs_sql "SELECT COUNT(*) FROM sysvars WHERE name LIKE 'debug\\_override\\_%'"; }
rs_php() { docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php'; $1"; }

if docker exec "$rs_app" test -e "$log"; then
    echo "FAIL - there is a debug log; nothing done"; exit 1
fi
if [ "$(overrides)" != 0 ]; then
    echo "FAIL - the debug log is switched on; nothing done"; exit 1
fi

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    rs_sql "DELETE FROM sysvars WHERE name IN ('debug_override_user', 'debug_override_expires')"
    rs_php 'clear_query_cache("sysvars");'
    docker exec "$rs_app" rm -f "$log" # none before this test
}
trap cleanup EXIT

rs_php 'create_debug_log_override(-1, 1800);'
check "AC10 the debug log is switched on" [ "$(overrides)" = 2 ]
check "AC10 all of database-errors.sh passes" bash "$root/tests/integration/database-errors.sh"
check "AC10 the debug log is still on" [ "$(overrides)" = 2 ]
check "AC11 an upload is in the debug log" in_log 'upload_multipart'
check "AC11 ResourceSpace's own queries are in it" in_log 'SQL: .*FROM resource'
check "AC11 no query of the plugin is in it" not_in_log 'c2pa_check_(verification|privacy|review)'

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
