#!/usr/bin/env bash
# SPEC-008 AC4 against the development ResourceSpace in docker/: with the
# language set to Dutch, the setup page, the panel on the resource
# page and the report show the plugin's Dutch strings; with English, the
# English ones. ResourceSpace takes the language from ?language=, a POST
# field or the "language" cookie (include/language_functions.php
# setLanguage()); the test uses the parameter (curl does not combine a
# cookie string with a cookie jar).
#
# Usage: tests/integration/dutch-strings.sh
# Leaves behind: one uploaded test resource and its rows. The plugin ends
# deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
images="$root/tests/fixtures/images"
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
not() { ! "$@"; }

cleanup() {
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
# string <language> <key>: the plugin's string as it appears on a page (escaped)
string() {
    # shellcheck disable=SC2016 # PHP code
    docker exec "$rs_app" php -r '
        $lang = [];
        include "/var/www/html/plugins/c2pa_check/languages/" . $argv[1] . ".php";
        echo htmlspecialchars($lang[$argv[2]], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");' "$1" "$2"
}
page() {  # page <language> <path> <file>
    local sep="?"
    [ "${2#*\?}" != "$2" ] && sep="&"
    curl -s -b "$admin_jar" -o "$3" "$rs_url/$2${sep}language=$1"
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"

ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" -F "file=@$images/D-signed-personal.jpg" -o /dev/null
check "D is valid" test "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $ref")" = "valid"

for code in nl en; do
    other="$([ "$code" = nl ] && echo en || echo nl)"
    page "$code" "plugins/$plugin/pages/setup.php" "$tmp/setup-$code.html"
    page "$code" "pages/view.php?ref=$ref" "$tmp/view-$code.html"
    page "$code" "plugins/$plugin/pages/report.php" "$tmp/report-$code.html"
    for spec in "setup c2pa_check_title" "setup c2pa_check_operational" "setup c2pa_check_scan_title" \
                "view c2pa_check_status_valid" "view c2pa_check_privacy_title" "view c2pa_check_privacy_warning" \
                "report c2pa_check_report_title" "report c2pa_check_report_list_title"; do
        where="${spec% *}"; key="${spec#* }"
        check "AC4 $code: $where shows $key" grep -qF "$(string "$code" "$key")" "$tmp/$where-$code.html"
        check "AC4 $code: $where does not show the $other text of $key" \
            not grep -qF "$(string "$other" "$key")" "$tmp/$where-$code.html"
    done
done

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" test -z "$new_log"
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
