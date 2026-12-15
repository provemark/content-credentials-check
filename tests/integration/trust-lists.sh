#!/usr/bin/env bash
# SPEC-035 AC1 to AC3 and AC12 against the development ResourceSpace in
# docker/: an administrator adds a trust list on the setup page, as PEM and
# as JSON, sees it there, and removes it; what is not a list is refused and
# not stored; nobody else may, and no request without ResourceSpace's CSRF
# token counts.
#
# The lists are made of this repository's marked test certificates.
#
# Usage: tests/integration/trust-lists.sh
# Leaves behind: the test user, in its old group. Lists that were there stay.
# The plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
setup="$rs_url/plugins/$plugin/pages/setup.php"
trust="$rs_url/plugins/$plugin/pages/trust.php"
ca="$root/tests/fixtures/certs/test-root-ca.pem"
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ] || { echo "       got: $1"; echo "       not: $2"; return 1; }; }
has() { grep -qF -- "$2" "$1"; }
hasnt() { ! has "$@"; }

last=0
lists() { rs_sql "SELECT kind, form, certificates FROM c2pa_check_trust WHERE ref > $last ORDER BY ref" | tr '\t\n' ' ;'; }
log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
cleanup() {
    rs_sql "DELETE FROM c2pa_check_trust WHERE ref > $last" 2>/dev/null
    rs_sql "UPDATE usergroup SET permissions = REPLACE(permissions, ',c2pa_review', '') WHERE ref = 2"
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
rs_test_user_login "$user_jar"
curl -s -b "$admin_jar" -o /dev/null "$setup" # makes the table
last="$(rs_sql "SELECT IFNULL(MAX(ref), 0) FROM c2pa_check_trust")"
trap cleanup EXIT
before="$(rs_sql "SELECT COUNT(*) FROM c2pa_check_trust")"
errors="$(log_lines)"
token="$(rs_csrf "$admin_jar" pages/home.php)"
user_token="$(rs_csrf "$user_jar" pages/home.php)"

# add <jar> <token> <file> <kind>: what the form sends; prints the outcome in the address it is sent to
add() {
    curl -s -b "$1" -o "$tmp/posted.html" -w '%{redirect_url}' "$trust" --form-string "CSRFToken=$2" \
        --form-string action=add --form-string "kind=$4" -F "trust_list=@$3" | sed 's/.*c2pa_check_trust=//'
}
remove() {
    curl -s -b "$1" -o "$tmp/posted.html" -w '%{redirect_url}' "$trust" --form-string "CSRFToken=$2" \
        --form-string action=remove --form-string "list=$3" | sed 's/.*c2pa_check_trust=//'
}
page() { curl -s -b "$admin_jar" -o "$tmp/setup.html" "$setup?language=en&c2pa_check_trust=${1:-}"; }

# the programme's JSON form, with the same certificate
python3 -I - "$ca" "$tmp/list.json" <<'PY'
import json, sys
der = "".join(l.strip() for l in open(sys.argv[1]) if "-----" not in l)
status = "http://c2pa.org/conformance/trust-list/trusted"
json.dump({"LoTE": {
    "ListAndSchemeInformation": {"LoTESequenceNumber": 7, "ListIssueDateTime": "2026-11-26T01:19:43Z"},
    "TrustedEntitiesList": [{"TrustedEntityServices": [{"ServiceInformation": {
        "ServiceDigitalIdentity": {"X509Certificates": [{"val": der}]},
        "ServiceStatus": status, "StatusStartingTime": "2020-01-01T00:00:00Z"}}]}]}}, open(sys.argv[2], "w"))
PY

# --- AC1: adding ---
page
check "AC1 the section is on the setup page" has "$tmp/setup.html" '<h2>Trust lists</h2>'
[ "$before" = 0 ] && check "AC1 there is none" has "$tmp/setup.html" 'data-c2pa-trust-none'
check "AC1 PEM, for signers" eq "$(add "$admin_jar" "$token" "$ca" signers)" added
check "AC1 JSON, for time-stamps" eq "$(add "$admin_jar" "$token" "$tmp/list.json" timestamps)" added
check "AC1 both are stored" eq "$(lists)" "signers pem 1;timestamps lote 1;"
pem="$(rs_sql "SELECT ref FROM c2pa_check_trust WHERE ref > $last AND form = 'pem'")"
json="$(rs_sql "SELECT ref FROM c2pa_check_trust WHERE ref > $last AND form = 'lote'")"
for r in "$pem $ca" "$json $tmp/list.json"; do
    check "AC1 stored as it was uploaded" eq \
        "$(rs_sql "SELECT SHA2(FROM_BASE64(content), 256), sha256 FROM c2pa_check_trust WHERE ref = ${r%% *}" | tr '\t' ' ')" \
        "$(shasum -a 256 "${r#* }" | cut -d' ' -f1) $(shasum -a 256 "${r#* }" | cut -d' ' -f1)"
done
page added
check "AC1 the page says so" has "$tmp/setup.html" 'data-c2pa-trust-outcome="added">The list has been added.'
for part in "data-c2pa-trust=\"$pem\"" "data-c2pa-trust=\"$json\"" '2026-11-26 (7)' \
    "$(shasum -a 256 "$ca" | cut -d' ' -f1)" "$(rs_sql "SELECT fullname FROM user WHERE username = '$username'")"; do
    check "AC1 the page shows ${part:0:24}" has "$tmp/setup.html" "$part"
done

# --- AC12 ---
check "AC12 not old" hasnt "$tmp/setup.html" 'data-c2pa-trust-old'
rs_sql "UPDATE c2pa_check_trust SET added_at = DATE_SUB(added_at, INTERVAL 91 DAY) WHERE ref = $pem"
page
check "AC12 old" has "$tmp/setup.html" "data-c2pa-trust-old=\"$pem\""
check "AC12 only that one" hasnt "$tmp/setup.html" "data-c2pa-trust-old=\"$json\""

# --- AC2: what is refused ---
: > "$tmp/empty.pem"
echo hello > "$tmp/text.pem"
{ cat "$ca"; head -c 1048576 /dev/zero | tr '\0' '#'; } > "$tmp/large.pem"
head -c 3000000 /dev/zero | tr '\0' '#' > "$tmp/larger.pem" # over upload_max_filesize
for _ in $(seq 257); do cat "$ca"; done > "$tmp/many.pem"
{ cat "$ca"; openssl genpkey -algorithm ED25519 2>/dev/null; } > "$tmp/key.pem"
printf -- '-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n' > "$tmp/damaged.pem"
for r in empty:size large:size larger:size text:list damaged:certificate many:many key:key; do
    check "AC2 ${r%:*}" eq "$(add "$admin_jar" "$token" "$tmp/${r%:*}.pem" signers)" "${r#*:}"
done
check "AC2 twice for the same use" eq "$(add "$admin_jar" "$token" "$ca" signers)" there
check "AC2 nothing was stored" eq "$(lists)" "signers pem 1;timestamps lote 1;"
check "AC1 the same list for the other use" eq "$(add "$admin_jar" "$token" "$ca" timestamps)" added
page key
check "AC2 the page says why" has "$tmp/setup.html" 'This file holds a private key. It has not been kept.'

# --- AC3: who may not ---
all="$(lists)"
for p in "" ",c2pa_review"; do
    rs_sql "UPDATE usergroup SET permissions = CONCAT(REPLACE(permissions, ',c2pa_review', ''), '$p') WHERE ref = 2"
    check "AC3 ${p:-no permission}: not added" eq "$(add "$user_jar" "$user_token" "$tmp/list.json" signers)" ""
    check "AC3 ${p:-no permission}: not removed" eq "$(remove "$user_jar" "$user_token" "$pem")" ""
done
add "$admin_jar" "wrong" "$tmp/list.json" signers >/dev/null
remove "$admin_jar" "wrong" "$pem" >/dev/null
curl -s -b "$admin_jar" -o /dev/null "$trust?action=remove&list=$pem"
curl -s -o /dev/null "$trust" --form-string action=remove --form-string "list=$pem"
check "AC3 nothing changed" eq "$(lists)" "$all"

# --- AC1: removing ---
check "AC1 removed" eq "$(remove "$admin_jar" "$token" "$pem")" removed
check "AC1 only that one" eq "$(lists)" "timestamps lote 1;timestamps pem 1;"
page removed
check "AC1 the page says that too" has "$tmp/setup.html" 'The list has been removed.'
check "AC1 and shows it no more" hasnt "$tmp/setup.html" "data-c2pa-trust=\"$pem\""

check "nothing in the error log" eq "$(docker exec "$rs_app" tail -n "+$((errors + 1))" /var/log/apache2/error.log)" ""

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; exit 1; fi
