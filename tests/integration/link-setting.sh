#!/usr/bin/env bash
# SPEC-030 AC1 against the development ResourceSpace in docker/: the setting
# "link to the original" is offered, saved and kept only with clean and sign
# while signing works; with another choice, or when signing stops working,
# it is shown disabled and its stored value is kept; the setup page names
# what every recipient of a linked copy can read, in English and Dutch.
#
# The test signer is made on the host, its names marked TEST, and copied
# into the container outside the web folder; the paths are temporary marked
# lines in docker/config.php.
#
# Usage: tests/integration/link-setting.sh
# Leaves behind: nothing. Restores config.php and the settings (profile
# General, unchanged downloads off, downloads off, link off). The plugin
# ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
config="$root/docker/config.php"
marker='// c2pa_check integration test SPEC-030 step 2'
keys=/tmp/c2pa-test-link-setting   # in the container, outside the web folder
tool=/usr/local/bin/c2patool
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
setup_url="$rs_url/plugins/$plugin/pages/setup.php"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ] || { echo "     got: '$1'"; return 1; }; }
has() { grep -qF -- "$2" "$1"; }
lacks() { ! grep -qF -- "$2" "$1"; }

# set_config "<PHP lines>": replace the marked lines; prints nothing of config.php
set_config() {
    python3 -I - "$config" "$marker" "$1" <<'EOF'
import sys
path, marker, php = sys.argv[1:4]
text = open(path).read()
kept = "".join(l for l in text.splitlines(True) if marker not in l)
if php:
    kept = kept.rstrip("\n") + "\n" + "".join(f"{s.strip()}; {marker}\n" for s in php.split(";") if s.strip())
open(path, "w").write(kept)
EOF
    sleep 3  # opcache.revalidate_freq is 2 s in the image: let Apache see the change
}

# save <field=value>...: the setup form as the administrator, with the token; prints the HTTP code
save() {
    local token args=()
    token="$(rs_csrf "$admin_jar" pages/home.php)"
    for field in "$@"; do args+=(--data-urlencode "$field"); done
    curl -s -b "$admin_jar" -o "$tmp/saved.html" -w '%{http_code}' "$setup_url" "${args[@]}" \
        --data-urlencode "CSRFToken=$token"
}
stored() { rs_sql "SELECT IFNULL(JSON_UNQUOTE(JSON_EXTRACT(config_json, '$.$1')), 'none') FROM plugins WHERE name = '$plugin'"; }
settings() { echo "$(stored c2pa_check_guard) $(stored c2pa_check_link)"; }
page() { curl -s -b "$admin_jar" -o "$tmp/$1" "$setup_url?language=${2:-en}"; }
log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }

box='<input type="checkbox" id="c2pa_check_link" name="c2pa_check_link" value="on"'
hidden='<input type="hidden" name="c2pa_check_link" value="off">'
does_en="With Link to the original, a signed copy refers to the original&#039;s Content Credentials, with everything removed that can be removed. Everyone who receives it can still read the organisation and name of each earlier signer and each earlier title. Files in which the plugin finds anything else get a copy without the link."
does_nl="Met Koppelen aan het origineel verwijst een ondertekende kopie naar de Content Credentials van het origineel, met alles verwijderd wat verwijderd kan worden."

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    docker exec "$rs_app" chmod 600 "$keys/org.key" 2>/dev/null
    rs_set_plugin "$admin_jar" activate "$plugin"
    save c2pa_check_guard=clean_sign c2pa_check_link=off >/dev/null
    save c2pa_check_profile=general c2pa_check_unchanged=off c2pa_check_guard=off >/dev/null
    set_config ""
    docker exec "$rs_app" rm -rf "$keys"
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

# a test CA and signer in $tmp/keys
mkdir -p "$tmp/keys"
printf '[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nO=C2PA_ResourceSpace TEST\nCN=TEST link setting - not trusted\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n[leaf]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=1.3.6.1.4.1.62558.2.1,emailProtection\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always\n' > "$tmp/keys/org.cnf"
(
    cd "$tmp/keys" || exit 1
    openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out ca.key
    openssl req -new -x509 -key ca.key -config org.cnf -extensions ca -days 30 -out ca.pem
    openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out org.key
    openssl req -new -key org.key -config org.cnf -out org.csr
    openssl x509 -req -in org.csr -CA ca.pem -CAkey ca.key -CAcreateserial -extfile org.cnf -extensions leaf \
        -days 2 -out org.pem
    cat org.pem ca.pem > org-chain.pem
) >/dev/null 2>&1
docker exec "$rs_app" sh -c "rm -rf $keys && mkdir -p $keys"
for f in org.key org-chain.pem; do docker cp -q "$tmp/keys/$f" "$rs_app:$keys/$f"; done
docker exec "$rs_app" sh -c "chown -R www-data:www-data $keys && chmod 700 $keys && chmod 600 $keys/org.key"

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"

# --- not set up: offered disabled, the text shown ---
save c2pa_check_profile=general c2pa_check_unchanged=off c2pa_check_guard=off >/dev/null
page off.html
check "AC1 not set up: the setting is shown disabled" has "$tmp/off.html" "$box disabled>"
check "AC1 ... and not sent" lacks "$tmp/off.html" "$hidden"
check "AC1 ... with its label" has "$tmp/off.html" '<label for="c2pa_check_link">Link to the original</label>'
check "AC1 ... the page names what recipients can read" has "$tmp/off.html" "<p data-c2pa-link-does>$does_en</p>"
page off-nl.html nl
check "AC1 ... in Dutch" has "$tmp/off-nl.html" "<p data-c2pa-link-does>$does_nl"
check "AC1 ... the label in Dutch" has "$tmp/off-nl.html" '<label for="c2pa_check_link">Koppelen aan het origineel</label>'

# --- signing works ---
set_config "\$c2pa_check_c2patool = '$tool'; \$c2pa_check_sign_chain = '$keys/org-chain.pem'; \$c2pa_check_sign_key = '$keys/org.key'"
check "AC1 clean, signing works: the link is not saved" eq "$(save c2pa_check_guard=clean c2pa_check_link=on) $(settings)" "200 clean off"
check "AC1 ... shown disabled" has "$tmp/saved.html" "$box disabled>"
check "AC1 clean and sign: offered" eq "$(save c2pa_check_guard=clean_sign) $(settings)" "200 clean_sign off"
check "AC1 ... enabled, with the hidden off" has "$tmp/saved.html" "$hidden$box>"
check "AC1 ... saved on" eq "$(save c2pa_check_link=off c2pa_check_link=on) $(settings)" "200 clean_sign on"
check "AC1 ... shown checked" has "$tmp/saved.html" "$hidden$box checked>"
check "AC1 ... kept when other settings are saved" eq "$(save c2pa_check_unchanged=on) $(settings)" "200 clean_sign on"
check "AC1 ... saved off" eq "$(save c2pa_check_link=off) $(settings)" "200 clean_sign off"
save c2pa_check_link=off c2pa_check_link=on >/dev/null
check "AC1 another choice: the stored value is kept" eq "$(save c2pa_check_guard=clean c2pa_check_link=off) $(settings)" "200 clean on"
check "AC1 ... shown disabled and checked" has "$tmp/saved.html" "$box checked disabled>"
check "AC1 back to clean and sign: on again" eq "$(save c2pa_check_guard=clean_sign) $(settings)" "200 clean_sign on"

# --- signing stops working ---
docker exec "$rs_app" chmod 644 "$keys/org.key"
check "AC1 signing broken: the stored value is kept" eq "$(save c2pa_check_link=off c2pa_check_unchanged=off) $(settings)" "200 clean_sign on"
check "AC1 ... shown disabled and checked" has "$tmp/saved.html" "$box checked disabled>"
docker exec "$rs_app" chmod 600 "$keys/org.key"

new_log="$(new_log_lines "$log_start")"
check "AC1 no PHP message in the error log" eq "$(printf '%s' "$new_log" | grep -cE 'PHP|c2pa')" 0

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
