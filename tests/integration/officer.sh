#!/usr/bin/env bash
# SPEC-032 step 1 against the development ResourceSpace in docker/: the
# privacy officer's page for the library and for a collection, with its
# heading, what is checked and which personal data; every number equals a
# count made here from the plugin's tables (tests/lib/report.sh); no value,
# fingerprint or file name on it; administrators only; read-only; the links
# to it from the report and the setup page.
#
# Usage: tests/integration/officer.sh
# Leaves behind: the uploaded test resources and their rows. The test's
# collection is removed. The plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
# shellcheck source-path=SCRIPTDIR source=../lib/report.sh
. "$root/tests/lib/report.sh"
rs_load_credentials

plugin=c2pa_check
images="$root/tests/fixtures/images"
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
officer_url="$rs_url/plugins/$plugin/pages/officer.php"
collection=""
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ] || { echo "     got: '$1'"; echo "     not: '$2'"; return 1; }; }
has() { grep -qF -- "$2" "$1" || { echo "     not in $(basename "$1"): '$2'"; return 1; }; }
hasnt() { ! grep -qF -- "$2" "$1" || { echo "     in $(basename "$1"): '$2'"; return 1; }; }
not() { ! "$@"; }
hasnt_re() { ! grep -qE -- "$2" "$1" || { echo "     in $(basename "$1"): $(grep -oE -- "$2" "$1" | head -1)"; return 1; }; }

cleanup() {
    if [ -n "$collection" ]; then
        rs_sql "DELETE FROM collection_resource WHERE collection = $collection; DELETE FROM collection WHERE ref = $collection"
    fi
    # General again, as the other tests expect; needs the plugin active
    save c2pa_check_profile=general >/dev/null
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
upload() {
    local ref code
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$1" -o /dev/null -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$1") into $ref returned HTTP $code"
    echo "$ref"
}
get() { curl -s -b "$1" -o "$2" -w '%{http_code}' "$3"; }
# save <field=value>: the setup page's form, as an administrator, with the token
save() {
    curl -s -b "$admin_jar" -o /dev/null -w '%{http_code}' "$rs_url/plugins/$plugin/pages/setup.php" \
        --data-urlencode "$1" --data-urlencode "CSRFToken=$(rs_csrf "$admin_jar" pages/home.php)"
}
levels() { grep -oE 'data-count="level-[a-z]+">[0-9]+' "$1" | tr '\n' ' '; }
tables_sum() {
    # not user: ResourceSpace notes every request there (last_active)
    rs_sql "CHECKSUM TABLE resource, collection, collection_resource, plugins, c2pa_check_verification,
        c2pa_check_privacy, c2pa_check_review, c2pa_check_link" | cut -f2 | tr '\n' ' '
}
# the page's numbers, as JSON: data-count="<key>">n<, also in a <span>
page_counts() {
    python3 -I -c '
import sys, re, json
text = open(sys.argv[1]).read()
print(json.dumps({k: int(v) for k, v in re.findall(r"data-count=\"([^\"]+)\">(\d+)<", text)}, sort_keys=True))' "$1"
}
# what the page should count, from expected (tests/lib/report.sh)
want_counts() {
    python3 -I -c '
import sys, json
e = json.loads(sys.argv[1])
d = {k: e[k] for k in ("in_scope", "checked", "not_checked", "without_file", "map")}
d.update({"kind-" + k: v for k, v in e["kind"].items()})
d.update({"level-" + k: v for k, v in e["level"].items()})
print(json.dumps(d, sort_keys=True))' "$1"
}
# the order of the parts on a page
parts() { grep -oE 'data-c2pa-officer="[a-z]+"' "$1" | sed 's/.*="//; s/"//' | tr '\n' ' ' | sed 's/ $//'; }

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "0.1"
rs_test_user_login "$user_jar"
log_start="$(log_lines)"

r_d="$(upload "$images/D-signed-personal.jpg")"
r_b="$(upload "$images/B-exif-personal.jpg")"
r_a="$(upload "$images/A-plain.jpg")"
sum_before="$(tables_sum)"

# --- AC1: the library ---
check "AC1 the page opens" eq "$(get "$admin_jar" "$tmp/library.html" "$officer_url?language=en")" "200"
check "AC1 the title" has "$tmp/library.html" '<h1>Report for the privacy officer</h1>'
check "AC1 the parts, in order" eq "$(parts "$tmp/library.html")" "heading checked personal"
made="$(grep -oE 'data-c2pa-officer-made>[^<]+' "$tmp/library.html" | sed 's/.*>//')"
check "AC1 made today" eq "${made%% *}" "$(docker exec "$rs_app" date +%Y-%m-%d)"
check "AC1 the scope" has "$tmp/library.html" '<td data-c2pa-officer-scope="library">The library</td>'
check "AC1 the plugin's version" has "$tmp/library.html" \
    "<td data-c2pa-officer-plugin>$(sed -n 's/^version: *//p' "$root/plugin/$plugin/c2pa_check.yaml")</td>"
check "AC1 the verifier's version" has "$tmp/library.html" \
    "<td data-c2pa-officer-verifier>$(rs_locked_verifier_version)</td>"
check "AC1 the profile" has "$tmp/library.html" '<td data-c2pa-officer-profile="general">General</td>'
check "AC1 the numbers equal the tables" eq "$(page_counts "$tmp/library.html")" "$(want_counts "$(expected)")"

# --- AC1: no value, no fingerprint, no file name ---
for value in TEST-BODY-0001 TEST-LENS-0001 "$(rs_sql "SELECT hash FROM c2pa_check_link WHERE resource = $r_d LIMIT 1")" \
    D-signed-personal B-exif-personal A-plain; do
    check "AC1 not on the page: $value" hasnt "$tmp/library.html" "$value"
done

# --- AC1: the chosen profile ---
check "AC1 Source protection chosen" eq "$(save c2pa_check_profile=source)" "200"
get "$admin_jar" "$tmp/source.html" "$officer_url?language=en" >/dev/null
get "$admin_jar" "$tmp/report-source.html" "$rs_url/plugins/$plugin/pages/report.php?language=en" >/dev/null
check "AC1 Source protection: in the heading" has "$tmp/source.html" \
    '<td data-c2pa-officer-profile="source">Source protection</td>'
check "AC1 Source protection: the levels that the report gives" eq "$(levels "$tmp/source.html")" \
    "$(levels "$tmp/report-source.html")"
check "AC1 ... which are not those of General" not eq "$(levels "$tmp/source.html")" "$(levels "$tmp/library.html")"
check "AC1 General again" eq "$(save c2pa_check_profile=general)" "200"

# --- AC2: a collection ---
rs_sql "INSERT INTO collection (name, user, created) SELECT 'C2PA officer test', ref, NOW() FROM user WHERE username = '$username'"
collection="$(rs_sql "SELECT MAX(ref) FROM collection WHERE name = 'C2PA officer test'")"
rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r_d), ($collection, $r_a)"
sum_before="$(tables_sum)"
get "$admin_jar" "$tmp/collection.html" "$officer_url?collection=$collection&language=en" >/dev/null
check "AC2 the heading names it" has "$tmp/collection.html" \
    "<td data-c2pa-officer-scope=\"$collection\">Collection: C2PA officer test</td>"
check "AC2 the numbers of the collection only" eq "$(page_counts "$tmp/collection.html")" \
    "$(want_counts "$(expected "r.ref IN ($r_d, $r_a)")")"
check "AC2 two resources" has "$tmp/collection.html" '<td data-count="in_scope">2</td>'
missing="$(( $(rs_sql "SELECT MAX(ref) FROM collection") + 1000 ))"
for q in "collection=$missing" "collection=abc" "collection=0" "collection="; do
    get "$admin_jar" "$tmp/wrong.html" "$officer_url?$q&language=en" >/dev/null
    check "AC2 $q: the sentence" has "$tmp/wrong.html" 'This collection does not exist, or you may not open it.'
    check "AC2 $q: none of the report" hasnt_re "$tmp/wrong.html" 'data-count=|data-c2pa-officer='
done
get "$admin_jar" "$tmp/library-nl.html" "$officer_url?language=nl" >/dev/null
check "AC9 in Dutch" has "$tmp/library-nl.html" '<h1>Rapport voor de privacyfunctionaris</h1>'

# --- AC6: not for others ---
get "$user_jar" "$tmp/user.html" "$officer_url" >/dev/null
check "AC6 user: refused" hasnt_re "$tmp/user.html" 'data-count=|data-c2pa-officer'
check "AC6 user: ResourceSpace's refusal" has "$tmp/user.html" 'Permission denied'
code="$(get /dev/null "$tmp/anon.html" "$officer_url")"
check "AC6 no session: none of it" hasnt_re "$tmp/anon.html" 'data-count=|data-c2pa-officer'
check "AC6 no session: sent to the login page" eq "$code" "302"
# shellcheck disable=SC2016 # PHP code
share_key="$(docker exec -u www-data "$rs_app" php -r '
    include "/var/www/html/include/boot.php";
    $userref = 1; $usergroup = 3; // generate_resource_access_key() reads these globals
    echo generate_resource_access_key((int) $argv[1], 1, 0, "", "share@example.test");' "$r_d")"
get /dev/null "$tmp/share.html" "$officer_url?k=$share_key&ref=$r_d" >/dev/null
check "AC6 share link: none of it" hasnt_re "$tmp/share.html" 'data-count=|data-c2pa-officer'

# --- AC9: the links ---
get "$admin_jar" "$tmp/report.html" "$rs_url/plugins/$plugin/pages/report.php?language=en" >/dev/null
check "AC9 the report links to it" has "$tmp/report.html" \
    '<p data-c2pa-officer-link><a href="/plugins/c2pa_check/pages/officer.php">Report for the privacy officer</a></p>'
get "$admin_jar" "$tmp/report-c.html" "$rs_url/plugins/$plugin/pages/report.php?collection=$collection&language=en" >/dev/null
check "AC9 ... with its collection" has "$tmp/report-c.html" \
    "<a href=\"/plugins/c2pa_check/pages/officer.php?collection=$collection\">Report for the privacy officer</a>"
get "$admin_jar" "$tmp/setup.html" "$rs_url/plugins/$plugin/pages/setup.php?language=en" >/dev/null
check "AC9 the setup page links to it" has "$tmp/setup.html" \
    '<a href="/plugins/c2pa_check/pages/officer.php">Report for the privacy officer</a>'
for f in library library-nl collection report setup; do
    check "$f shows no error" hasnt_re "$tmp/$f.html" "Sorry, an error has occurred|Fatal error|Warning:|Notice:"
done

# --- AC8: read-only ---
check "AC8 nothing was written" eq "$(tables_sum)" "$sum_before"
new_log="$(new_log_lines "$log_start")"
check "AC8 no PHP message or plugin line in the error log" eq "$(grep -cE 'PHP|c2pa|officer' <<< "$new_log")" "0"

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
