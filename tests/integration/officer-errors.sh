#!/usr/bin/env bash
# SPEC-032 AC7 against the development ResourceSpace in docker/: with one of
# the plugin's tables, or the user table, unreadable, the parts of the
# privacy officer's page that need it say so, the others are shown, and no
# error reaches the page or the log.
#
# A table of the plugin is set aside under another name and put back. The
# user table cannot be: without it nobody logs in, so the page is never
# reached. For that one the page runs on PHP's command line, and after the
# login a temporary table without the names, which only that connection
# sees, covers the real one. The real user table is not touched.
#
# Usage: tests/integration/officer-errors.sh
# Leaves behind: one test resource with its rows and a mark. The plugin ends
# deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
tables="verification privacy review link"
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
officer_url="$rs_url/plugins/$plugin/pages/officer.php?language=en"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ] || { echo "     got: '$1'"; echo "     not: '$2'"; return 1; }; }
table_there() { [ -n "$(rs_sql "SHOW TABLES LIKE '$1'")" ]; }

for t in $tables; do
    if table_there "c2pa_test_aside_$t"; then
        echo "FAIL - c2pa_test_aside_$t exists, of a run that was cut off; nothing done"; exit 1
    fi
done

put_tables_back() {
    local t
    for t in $tables; do
        if table_there "c2pa_test_aside_$t"; then
            rs_sql "DROP TABLE IF EXISTS c2pa_check_$t; RENAME TABLE c2pa_test_aside_$t TO c2pa_check_$t"
        fi
    done
}
# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    put_tables_back
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
# parts <page> [unreadable]: the parts on it, or those that could not be read
parts() {
    python3 -I - "$1" "${2:-}" <<'PY'
import re, sys
pieces = re.split(r'data-c2pa-officer="([a-z]+)"', open(sys.argv[1]).read())
parts = list(zip(pieces[1::2], pieces[2::2]))
bad = ("data-c2pa-officer-unreadable", 'data-c2pa-same-report="unreadable"')
print(" ".join(n for n, text in parts if not sys.argv[2] or any(b in text for b in bad)))
PY
}
no_error() { ! grep -E 'Sorry, an error has occurred|Fatal error|Warning:|Notice:|SQLSTATE|mysqli' "$1"; }
all="heading checked personal reviewed downloads same limits"

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
    -F "file=@$root/tests/fixtures/images/B-exif-personal.jpg" -o /dev/null
# a mark that counts, so that there is a reviewer whose name is read
rs_sql "INSERT INTO c2pa_check_review (resource, file_sha256, places, map_copied, verdict, reviewed_by, reviewed_at)
    SELECT v.resource, v.file_sha256, 'location:file;device_serial:file;person_name:file;contact:file;rights:file', 1,
        v.status, (SELECT ref FROM user WHERE username = '$username'), NOW()
    FROM c2pa_check_verification v WHERE v.resource = $ref"
counts="$(for t in $tables; do rs_sql "SELECT COUNT(*) FROM c2pa_check_$t"; done | tr '\n' ' ')"
log_start="$(log_lines)"

curl -s -b "$admin_jar" -o "$tmp/whole.html" "$officer_url"
check "with every table: all parts" eq "$(parts "$tmp/whole.html")" "$all"
check "with every table: each can be read" eq "$(parts "$tmp/whole.html" unreadable)" ""

without() { # <table> <the parts that need it>
    rs_sql "RENAME TABLE c2pa_check_$1 TO c2pa_test_aside_$1"
    curl -s -b "$admin_jar" -o "$tmp/$1.html" "$officer_url"
    check "AC7 without $1: a look adds no table" eq "$(rs_sql "SHOW TABLES LIKE 'c2pa_check_$1'")" ""
    put_tables_back
    check "AC7 without $1: all parts are there" eq "$(parts "$tmp/$1.html")" "$all"
    check "AC7 without $1: those that need it say so" eq "$(parts "$tmp/$1.html" unreadable)" "$2"
    check "AC7 without $1: no error on the page" no_error "$tmp/$1.html"
}
without verification "checked personal reviewed downloads"
without privacy "checked personal reviewed downloads"
without review "reviewed downloads"
without link "same"

# --- the user table: the page on the command line, its names covered ---
run_page() { # <cover the user table: 1 or 0> <output file>
    # shellcheck disable=SC2016 # PHP code
    docker exec -i -u www-data -w "/var/www/html/plugins/$plugin/pages" "$rs_app" php -d display_errors=1 \
        -d error_log=/dev/stderr -- "$1" "$username" > "$2" 2> "$2.err" <<'PHP'
<?php
// the administrator, by name: no password or session is needed or read
function HookC2pa_checkAllProvideusercredentials()
{
    $GLOBALS['user_select_sql'] = new PreparedStatementQuery('u.username = ?', ['s', $GLOBALS['argv'][2]]);
    return true;
}
// ResourceSpace calls this at the start of its header: after the login, before the page reads anything
function HookC2pa_checkAllPreheaderoutput()
{
    if ($GLOBALS['argv'][1] === '1') {
        ps_query('CREATE TEMPORARY TABLE c2pa_test_user LIKE user', [], '', -1, false);
        ps_query('ALTER TABLE c2pa_test_user DROP COLUMN fullname, RENAME TO user', [], '', -1, false);
    }
}
$root = '/var/www/html';
$_SERVER += ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost:8080', 'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_USER_AGENT' => 'c2pa_check test', 'REQUEST_URI' => '/plugins/c2pa_check/pages/officer.php'];
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/plugins/c2pa_check/pages/officer.php';
$_GET['language'] = 'en';
include "$root/plugins/c2pa_check/pages/officer.php";
PHP
}

# the reviewed part of a page, without tags
reviewed() {
    python3 -I - "$1" <<'PY'
import re, sys
text = open(sys.argv[1]).read()
part = re.search(r'data-c2pa-officer="reviewed">(.*?)</div>', text, re.S)
print(re.sub(r"<[^>]+>", " ", part.group(1)) if part else "")
PY
}
name="$(rs_sql "SELECT fullname FROM user WHERE username = '$username'")"
users_before="$(rs_sql "SELECT COUNT(*), COUNT(fullname) FROM user")"
run_page 0 "$tmp/cli.html"
check "the page on the command line: all parts" eq "$(parts "$tmp/cli.html")" "$all"
check "... each can be read" eq "$(parts "$tmp/cli.html" unreadable)" ""
check "... with the reviewer's name" grep -qF "$name" <<< "$(reviewed "$tmp/cli.html")"
run_page 1 "$tmp/user.html"
check "AC7 without the users' names: all parts are there" eq "$(parts "$tmp/user.html")" "$all"
check "AC7 without the users' names: who reviewed says so" eq "$(parts "$tmp/user.html" unreadable)" "reviewed"
check "AC7 ... in its sentence" grep -qF 'Who reviewed could not be read.' "$tmp/user.html"
check "AC7 ... with the numbers still there" grep -qE 'data-count="reviewed">[1-9]' "$tmp/user.html"
check "AC7 without the users' names: no error on the page" no_error "$tmp/user.html"
check "AC7 without the users' names: no more on the error output" eq \
    "$(grep -c . "$tmp/user.html.err")" "$(grep -c . "$tmp/cli.html.err")"
check "the real user table is as it was" eq "$(rs_sql "SELECT COUNT(*), COUNT(fullname) FROM user")" "$users_before"

# --- afterwards ---
check "the tables are back, with their rows" eq \
    "$(for t in $tables; do rs_sql "SELECT COUNT(*) FROM c2pa_check_$t"; done | tr '\n' ' ')" "$counts"
new_log="$(new_log_lines "$log_start")"
check "AC7 nothing in the error log" eq "$new_log" ""

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
