#!/usr/bin/env bash
# SPEC-033 step 1 against the development ResourceSpace in docker/: several
# resources get a mark in one go under the rules of SPEC-022, all or none
# when the database refuses; undoing takes away the marks of that go only; a
# table from before this spec gets its column. Called in PHP, as the page
# will call it; the page itself is tested by its own script.
#
# Usage: tests/integration/review-many-store.sh
# Leaves behind: four test resources. The plugin ends deactivated.

# shellcheck disable=SC2016 # PHP code, with the shell's values put between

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
eq() { [ "$1" = "$2" ] || { echo "       got: $1"; echo "       not: $2"; return 1; }; }

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    rs_sql "ALTER TABLE c2pa_check_review DROP CONSTRAINT IF EXISTS c2pa_test_refuse"
    [ -z "$(rs_sql "SHOW COLUMNS FROM c2pa_check_review LIKE 'together'")" ] \
        && rs_sql "ALTER TABLE c2pa_check_review ADD together int(11) NOT NULL DEFAULT 1"
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

upload() {
    local ref code
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" -F "file=@$1" -o /dev/null -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$1") returned HTTP $code"
    echo "$ref"
}
# in_php <code>: runs it in ResourceSpace as an administrator, with the plugin's functions
in_php() {
    docker exec -u www-data "$rs_app" php -r '
        include "/var/www/html/include/boot.php";
        require_once "/var/www/html/plugins/c2pa_check/include/database.php";
        require_once "/var/www/html/plugins/c2pa_check/include/review.php";
        require_once "/var/www/html/plugins/c2pa_check/include/review_data.php";
        require_once "/var/www/html/plugins/c2pa_check/include/review_many_data.php";
        $userref = 1; $usergroup = 3; $userpermissions = ["a", "g", "s", "v"];
        $k = ""; $usersearchfilter = "";
        '"$1"
}
# boxes <resource>...: what the page has for them, one per line
boxes() {
    local refs; refs="$(IFS=,; echo "$*")"
    in_php '
        foreach (c2pa_check_with_exceptions(fn () => c2pa_check_review_rows(['"$refs"'])) as $row) {
            $state = c2pa_check_review_state($row);
            if ($state !== null) { echo $row["ref"], "-", c2pa_check_review_token($state), "\n"; }
        }'
}
# mark <user> <box>...: the answer, as "outcome marked refused...|at"
mark() {
    local user="$1" list; shift
    list="$(printf '"%s",' "$@")"
    in_php '$r = c2pa_check_review_many_post(true, "POST", ["action" => "mark", "ticked" => ['"$list"']], '"$user"');
        echo $r === null ? "refused" : implode(" ", [$r["outcome"], $r["marked"], ...$r["refused"]]) . "|" . $r["at"];'
}
undo() { # <user> <at> <marked>
    in_php '$r = c2pa_check_review_many_post(true, "POST",
        ["action" => "undo", "at" => "'"$2"'", "marked" => "'"$3"'"], '"$1"');
        echo $r === null ? "refused" : $r["outcome"] . " " . $r["marked"];'
}
marks() { # the marks of the four resources, as "resource user together"
    rs_sql "SELECT resource, reviewed_by, together FROM c2pa_check_review WHERE resource IN ($a, $b, $c, $d)
        ORDER BY resource" | tr '\t\n' ' ;'
}
# everything that must not change: the resources, their fields and files, the plugin's other tables
others() {
    rs_sql "CHECKSUM TABLE resource, resource_node, resource_log, collection_resource, c2pa_check_verification,
        c2pa_check_privacy, c2pa_check_link"
    rs_sql "SELECT resource, reviewed_by, reviewed_at, places, verdict FROM c2pa_check_review
        WHERE resource NOT IN ($a, $b, $c, $d) ORDER BY resource" | shasum
    docker exec "$rs_app" sh -c "sha256sum $files"
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
a="$(upload "$images/B-exif-personal.jpg")"
b="$(upload "$images/D-signed-personal.jpg")"
c="$(upload "$images/B-exif-personal.jpg")"
d="$(upload "$images/B-exif-personal.jpg")"
files="$(in_php 'foreach (['"$a,$b,$c,$d"'] as $r) { echo get_resource_path($r, true, "", false, "jpg"), " "; }')"
log_start="$(docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log')"

# --- a table from before this spec, with a mark in it ---
rs_sql "ALTER TABLE c2pa_check_review DROP COLUMN together"
in_php 'echo c2pa_check_review_post(true, "POST", ["ref" => "'"$d"'", "action" => "mark",
    "shown" => substr("'"$(boxes "$d")"'", strlen("'"$d"'-"))], 1)["outcome"];' > "$tmp/one.txt"
check "AC8 a resource's own page marks without the column too" eq "$(cat "$tmp/one.txt")" "done"
shown=()
while IFS= read -r line; do shown+=("$line"); done < <(boxes "$a" "$b" "$c")
check "setup: three boxes" eq "${#shown[@]}" 3
before="$(others)"
answer="$(mark 1 "${shown[@]}")"
at="${answer#*|}"
check "AC3 the column is added and three are marked" eq "${answer%|*}" "done 3"
check "AC3 and AC8 their number; the mark from before counts as one" eq "$(marks)" "$a 1 3;$b 1 3;$c 1 3;$d 1 1;"
check "AC3 one date and time" eq \
    "$(rs_sql "SELECT DISTINCT reviewed_at FROM c2pa_check_review WHERE resource IN ($a, $b, $c)")" "$at"
check "AC3 the same mark as on a resource's own page" eq \
    "$(rs_sql "SELECT file_sha256, places, map_copied, verdict FROM c2pa_check_review WHERE resource = $a")" \
    "$(rs_sql "SELECT file_sha256, places, map_copied, verdict FROM c2pa_check_review WHERE resource = $d")"
check "AC9 nothing else changed" eq "$(others)" "$before"

# --- AC7: undoing ---
check "AC7 someone else's undo takes nothing away" eq "$(undo 2 "$at" 3)" "undone 0"
check "AC7 nor does another number" eq "$(undo 1 "$at" 2)" "undone 0"
mark 2 "${shown[0]}" >/dev/null # a colleague marks the first again
check "AC7 undone, without the colleague's" eq "$(undo 1 "$at" 3)" "undone 2"
check "AC7 the colleague's mark and the earlier one stay" eq "$(marks)" "$a 2 1;$d 1 1;"

# --- AC4: something changed ---
findings="$(rs_sql "SELECT findings FROM c2pa_check_privacy WHERE resource = $b")"
rs_sql "UPDATE c2pa_check_privacy SET findings = '[{\"category\":\"contact\",\"where\":\"file\",\"item\":\"x\"}]'
    WHERE resource = $b"
answer="$(mark 1 "${shown[@]}")"
check "AC4 the changed one is refused, the others marked" eq "${answer%|*}" "done 2 $b"
check "AC4 and the number is of those marked" eq "$(marks)" "$a 1 2;$c 1 2;$d 1 1;"
rs_sql "UPDATE c2pa_check_privacy SET findings = '${findings//\\/\\\\}' WHERE resource = $b"
rs_sql "DELETE FROM c2pa_check_review WHERE resource IN ($a, $c)"

# --- AC4: one that may not be opened ---
rs_sql "UPDATE resource SET access = 2 WHERE ref = $c"
list="$(printf '"%s",' "${shown[@]}")"
answer="$(in_php '$userpermissions = ["a", "g", "s"];
    $r = c2pa_check_review_many_post(true, "POST", ["action" => "mark", "ticked" => ['"$list"']], 1);
    echo implode(" ", [$r["outcome"], $r["marked"], ...$r["refused"]]);')"
check "AC4 a confidential resource is refused" eq "$answer" "done 2 $c"
rs_sql "UPDATE resource SET access = 0 WHERE ref = $c; DELETE FROM c2pa_check_review WHERE resource IN ($a, $b)"

# --- AC5 ---
check "AC5 one bad entry: refused" eq "$(mark 1 "${shown[0]}" "$b-x")" "refused"
check "AC5 and nothing is stored" eq "$(marks)" "$d 1 1;"
new="$(docker exec "$rs_app" sh -c "tail -n +$(( log_start + 1 )) /var/log/apache2/error.log")"
check "AC9 nothing in the error log" eq "$new" ""

# --- AC6: the database refuses the last of three ---
rs_sql "ALTER TABLE c2pa_check_review ADD CONSTRAINT c2pa_test_refuse CHECK (resource <> $c)"
mark 1 "${shown[0]}" >/dev/null
rs_sql "UPDATE c2pa_check_review SET reviewed_by = 2 WHERE resource = $a"
answer="$(mark 1 "${shown[@]}")"
check "AC6 it says so" eq "${answer%|*}" "failed 0"
check "AC6 none is stored, and a mark that was there is as it was" eq "$(marks)" "$a 2 1;$d 1 1;"

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
