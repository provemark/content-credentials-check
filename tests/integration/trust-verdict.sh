#!/usr/bin/env bash
# SPEC-035 AC4 to AC7, AC9, AC11 and AC13 against the development
# ResourceSpace in docker/: a file is checked with the trust lists that are
# there, on upload and by cron; after a list is added or removed cron checks
# the resources with Content Credentials again, once; a mark as reviewed
# stays; and with a damaged list nothing is trusted and uploading goes on.
#
# The development library has thousands of signed test files. So that cron
# does not check them all again, their rows are given the identity of the
# lists in use, and at the end NULL, which counts as checked without.
#
# Usage: tests/integration/trust-verdict.sh
# Leaves behind: five resources. The plugin ends deactivated, without lists.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
pages="$rs_url/plugins/$plugin/pages"
images="$root/tests/fixtures/images"
certs="$root/tests/fixtures/certs"
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
refs=0
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ] || { echo "       got: $1"; echo "       not: $2"; return 1; }; }
has() { grep -qF -- "$2" "$1"; }
hasnt() { ! has "$@"; }
sha() { shasum -a 256 "$1" | cut -d' ' -f1; }

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
curl -s -b "$admin_jar" -o /dev/null "$pages/setup.php" # makes the table and the column
if [ "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_trust")" != 0 ]; then
    echo "there are trust lists already: remove them first"
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    exit 2
fi
cleanup() {
    rs_sql "DELETE FROM c2pa_check_trust; UPDATE c2pa_check_verification SET trust_lists = NULL"
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT
log_start="$(docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log')"
token="$(rs_csrf "$admin_jar" pages/home.php)"

upload() {
    local ref
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" -F "file=@$images/$1" -o /dev/null
    echo "$ref"
}
add() {
    curl -s -b "$admin_jar" -o /dev/null "$pages/trust.php" --form-string "CSRFToken=$token" \
        --form-string action=add --form-string "kind=$2" -F "trust_list=@$certs/$1.pem"
}
remove() {
    curl -s -b "$admin_jar" -o /dev/null "$pages/trust.php" --form-string "CSRFToken=$token" \
        --form-string action=remove --form-string "list=$(rs_sql "SELECT ref FROM c2pa_check_trust WHERE sha256 = '$(sha "$certs/$1.pem")'")"
}
# identity <name:use>...: of these lists together, as the plugin makes it
identity() {
    local l lines=""
    for l in "$@"; do lines+="${l#*:}:$(sha "$certs/${l%%:*}.pem")"$'\n'; done
    [ -n "$lines" ] || return 0
    lines="$(printf '%s' "$lines" | LC_ALL=C sort)"
    printf '%s%s' "${lines:0:1}" "$(printf '%s' "$lines" | shasum -a 256 | cut -d' ' -f1)"
}
# others <identity>: every row but those of this test was checked with these
others() { rs_sql "UPDATE c2pa_check_verification SET trust_lists = '$1' WHERE resource NOT IN ($refs)"; }
verdict() { rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $1"; }
verdicts() { rs_sql "SELECT status FROM c2pa_check_verification WHERE resource IN ($refs) ORDER BY resource" | paste -sd' ' -; }
lists_of() { rs_sql "SELECT DISTINCT IFNULL(trust_lists, 'NULL') FROM c2pa_check_verification WHERE resource IN ($1)"; }
left() {
    curl -s -b "$admin_jar" -o "$tmp/setup.html" "$pages/setup.php?language=en"
    grep -oE 'data-c2pa-trust-outdated="[^"]*"' "$tmp/setup.html" | tr -dc '0-9a-z-' | sed 's/data-c2pa-trust-outdated//'
}
cron_run() { docker exec -u www-data "$rs_app" php /var/www/html/batch/cron.php > "$tmp/cron.out" 2>&1; }
checked_at() { rs_sql "SELECT verified_at FROM c2pa_check_verification WHERE resource = $1"; }

# --- AC13: without lists ---
cron_run # what earlier runs left behind
r_c="$(upload C-signed.jpg)"
r_d="$(upload D-signed-personal.jpg)"
r_e="$(upload E-signed-changed.tif)"
r_m="$(upload M-signed-expired-timestamp.jpg)"
r_a="$(upload B-exif-personal.jpg)"
refs="$r_c,$r_d,$r_e,$r_m,$r_a"
check "AC13 the verdicts as before" eq "$(verdicts)" "valid valid invalid expired none"
check "AC13 checked without lists" eq "$(lists_of "$refs")" ""
check "AC13 nothing to check again" eq "$(left)" ""

# a mark on D, as the button on its page sends it
curl -s -b "$admin_jar" -o "$tmp/view.html" "$rs_url/pages/view.php?ref=$r_d&language=en"
shown="$(grep -oE 'name="shown" value="[0-9a-f]{64}"' "$tmp/view.html" | head -1 | grep -oE '[0-9a-f]{64}')"
curl -s -b "$admin_jar" -o /dev/null "$pages/review.php" --data-urlencode "CSRFToken=$token" \
    --data-urlencode "ref=$r_d" --data-urlencode action=mark --data-urlencode "shown=$shown"
reviewed() {
    curl -s -b "$admin_jar" -o "$tmp/view.html" "$rs_url/pages/view.php?ref=$r_d&language=en"
    has "$tmp/view.html" 'Reviewed by '
}
check "AC9 marked" reviewed

# --- AC4 to AC7: a list for signers ---
add test-root-ca signers
id="$(identity test-root-ca:signers)"
others "$id"
check "AC7 the page counts those with Content Credentials" eq "$(left)" 4
check "AC7 the old verdicts stay until then" eq "$(verdicts)" "valid valid invalid expired none"
before_a="$(checked_at "$r_a")"
sleep 1
cron_run
check "AC4, AC5 cron checked them again" eq "$(verdicts)" "trusted trusted invalid expired none"
check "AC7 with this list" eq "$(lists_of "$r_c,$r_d,$r_e,$r_m")" "$id"
check "AC7 not the one without Content Credentials" eq "$(checked_at "$r_a")" "$before_a"
says() { # what the panel of a resource says, to everyone alike
    curl -s -b "$admin_jar" "$rs_url/pages/view.php?ref=$1&language=en" | grep -oE 'The signer is not (checked against|on) a trust list|signer is on a trust list' | head -1
}
confirmed() { curl -s -b "$admin_jar" "$rs_url/pages/view.php?ref=$1&language=en" | grep -oE 'name has not been confirmed|vouches for this name' | head -1; }
check "SPEC-016 amendment 2: trusted, so vouched for" eq "$(confirmed "$r_c")" 'vouches for this name'
check "AC8 the panel: trusted" eq "$(says "$r_c")" 'signer is on a trust list'
check "AC7 none is left" eq "$(left)" ""
check "AC9 the mark stays" reviewed
again="$(checked_at "$r_c")"
sleep 1
cron_run
check "AC7 the next run checks none of them" eq "$(checked_at "$r_c")" "$again"

# --- AC6: the time-stamp ---
add test-timestamp-root-ca timestamps
add test-m-root-ca signers
id="$(identity test-root-ca:signers test-timestamp-root-ca:timestamps test-m-root-ca:signers)"
others "$id"
rs_api "function=upload_multipart&param1=$r_m&param2=0&param3=0" \
    -F "file=@$images/M-signed-expired-timestamp.jpg" -o /dev/null
check "AC6 on upload: expired, but trusted with the time-stamp" eq "$(verdict "$r_m")" trusted
check "AC7 with the three lists" eq "$(lists_of "$r_m")" "$id"
remove test-m-root-ca
id="$(identity test-root-ca:signers test-timestamp-root-ca:timestamps)"
others "$id"
cron_run
check "AC6 without its signer's list: valid" eq "$(verdict "$r_m")" valid

check "SPEC-016 amendment 2: not on a list, so not confirmed" eq "$(confirmed "$r_m")" 'name has not been confirmed'
check "AC8 the panel: valid, and not on a list" eq "$(says "$r_m")" 'The signer is not on a trust list'

# --- AC11: a damaged list ---
rs_sql "UPDATE c2pa_check_trust SET content = TO_BASE64('changed') WHERE kind = 'timestamps'"
left >/dev/null
check "AC11 the setup page says so" has "$tmp/setup.html" 'data-c2pa-trust-unusable'
check "AC11 and counts nothing" hasnt "$tmp/setup.html" 'data-c2pa-trust-outdated'
r_x="$(upload C-signed.jpg)"
check "AC11 uploading goes on, and nothing is trusted" eq "$(verdict "$r_x") $(lists_of "$r_x")" "valid "
check "AC8 the panel: valid, and not checked against a list" eq "$(says "$r_x")" 'The signer is not checked against a trust list'
refs="$refs,$r_x"

# --- removing the last list ---
remove test-timestamp-root-ca
remove test-root-ca
others ""
cron_run
check "AC7 without lists again: as at the start" eq "$(verdicts)" "valid valid invalid expired none valid"
check "AC9 the mark stays then too" reviewed
check "AC13 nothing is left" eq "$(left)" ""

check "no PHP error from cron" eq "$(grep -iE 'fatal|warning:|notice:|deprecated:' "$tmp/cron.out")" ""
# ImageMagick does not know the TIFF tag for Content Credentials, and says so at every preview
check "nothing else in the error log" eq "$(docker exec "$rs_app" tail -n "+$((log_start + 1))" /var/log/apache2/error.log \
    | grep -v 'Unknown field with tag 52545')" ""

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; exit 1; fi
