#!/usr/bin/env bash
# SPEC-029 AC2 against the development ResourceSpace in docker/: c2patool is
# in the image; the setup page shows, read-only, whether signing works with
# the paths in include/config.php, and when it does not, the first check
# that fails; it shows the version, the certificate's organisation, name and
# end date, and never a path or anything of the key; a test signature leaves
# nothing behind.
#
# Test signers are made on the host (the image's OpenSSL 3.0 cannot date a
# certificate in the future), their names marked, and copied into the
# container outside the web folder. Configurations are temporary marked
# lines in docker/config.php.
#
# Usage: tests/integration/signing-setup.sh
# Leaves behind: nothing. Restores config.php. The plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
config="$root/docker/config.php"
marker='// c2pa_check integration test SPEC-029'
keys=/tmp/c2pa-test-sign        # in the container, outside the web folder
web_key=/var/www/html/filestore/c2pa-test-sign.key
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
not() { ! "$@"; }
has() { grep -qF -- "$2" "$1"; }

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

cleanup() {
    set_config ""
    docker exec "$rs_app" rm -rf "$keys" "$web_key"
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
leftovers() { docker exec "$rs_app" sh -c 'ls /var/www/html/filestore/tmp 2>/dev/null | grep -c "^c2pa_check_sign" || true'; }

# signer <name> <extendedKeyUsage> [not_before not_after]: a test CA and signer in $tmp/keys
signer() {
    local name="$1" eku="$2" dir="$tmp/keys"
    mkdir -p "$dir"
    printf '[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nO=C2PA_ResourceSpace TEST\nCN=%s\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n[leaf]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=%s\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always\n' \
        "TEST $name - not trusted" "$eku" > "$dir/$name.cnf"
    local dates=(-days 2)
    [ $# -ge 4 ] && dates=(-not_before "$3" -not_after "$4")
    (
        cd "$dir" || exit 1
        openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out "$name-ca.key"
        openssl req -new -x509 -key "$name-ca.key" -config "$name.cnf" -extensions ca -days 30 -out "$name-ca.pem"
        openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out "$name.key"
        openssl req -new -key "$name.key" -config "$name.cnf" -out "$name.csr"
        openssl x509 -req -in "$name.csr" -CA "$name-ca.pem" -CAkey "$name-ca.key" -CAcreateserial \
            -extfile "$name.cnf" -extensions leaf "${dates[@]}" -out "$name.pem"
        cat "$name.pem" "$name-ca.pem" > "$name-chain.pem"
    ) >/dev/null 2>&1
}
signer org '1.3.6.1.4.1.62558.2.1,emailProtection'
signer other '1.3.6.1.4.1.62558.2.1'
signer old 'emailProtection' 20250101000000Z 20250201000000Z
signer stamp 'timeStamping'
docker exec "$rs_app" sh -c "rm -rf $keys && mkdir -p $keys"
for f in org.key org-chain.pem other.key old.key old-chain.pem stamp.key stamp-chain.pem; do
    docker cp -q "$tmp/keys/$f" "$rs_app:$keys/$f"
done
docker exec "$rs_app" sh -c "chown -R www-data:www-data $keys && chmod 700 $keys && chmod 600 $keys/*.key"

# configure <c2patool> <chain> <key>: the three paths, or nothing with no arguments
configure() {
    if [ $# -eq 0 ]; then set_config ""; return; fi
    set_config "\$c2pa_check_c2patool = '$1'; \$c2pa_check_sign_chain = '$keys/$2'; \$c2pa_check_sign_key = '$3'"
}
page() { curl -s -b "$admin_jar" -o "$tmp/$1" "$rs_url/plugins/$plugin/pages/setup.php?language=${2:-en}"; }
signing() { grep -oE '<p data-signing="[a-z]+"( data-reason="[a-z_]+")?' "$tmp/$1" | head -1; }
no_secrets() {
    local file="$1" body
    body="$(grep -v -- '-----' "$tmp/keys/org.key" | tr -d '\n' | cut -c1-24)"
    not grep -qE "$keys|c2pa-test-sign|PRIVATE KEY" "$file" && not grep -qF -- "$body" "$file"
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"
before="$(leftovers)"
tool=/usr/local/bin/c2patool

check "c2patool is in the image" eq "$(docker exec "$rs_app" "$tool" --version)" "c2patool 0.29.0"

# --- nothing set up ---
configure
page off.html
check "AC2 not set up: says so" eq "$(signing off.html)" '<p data-signing="off"'
check "AC2 not set up: no table" not grep -q '<tr data-signing=' "$tmp/off.html"

# --- working ---
configure "$tool" org-chain.pem "$keys/org.key"
page ok.html
page ok-nl.html nl
check "AC2 working: says so" eq "$(signing ok.html)" '<p data-signing="ok"'
check "AC2 working: the version" has "$tmp/ok.html" '<tr data-signing="version"><td>c2patool</td><td>0.29.0</td></tr>'
check "AC2 working: the organisation" has "$tmp/ok.html" '<td>C2PA_ResourceSpace TEST</td>'
check "AC2 working: the name" has "$tmp/ok.html" '<td>TEST org - not trusted</td>'
check "AC2 working: the end date" grep -qE '<tr data-signing="until"><td>[^<]+</td><td>[0-9]{4}-[0-9]{2}-[0-9]{2}</td>' "$tmp/ok.html"
check "AC2 working: who sees the name" has "$tmp/ok.html" 'Everyone who receives a signed copy sees this organisation and name.'
check "AC2 working, in Dutch" has "$tmp/ok-nl.html" 'Iedereen die een ondertekende kopie ontvangt, ziet deze organisatie en naam.'
check "AC2 working: no path and nothing of the key" no_secrets "$tmp/ok.html"
check "AC2 working: the test signature left nothing" eq "$(leftovers)" "$before"

# --- each failure, named ---
failing() { # <name> <reason> <c2patool> <chain> <key>
    configure "$3" "$4" "$5"
    page "$1.html"
    check "AC2 $1: $2" eq "$(signing "$1.html")" "<p data-signing=\"no\" data-reason=\"$2\""
    check "AC2 $1: no path and nothing of the key" no_secrets "$tmp/$1.html"
}
failing tool tool_not_working /usr/local/bin/no-such-c2patool org-chain.pem "$keys/org.key"
failing chain chain_unreadable "$tool" missing-chain.pem "$keys/org.key"
failing expired certificate_expired "$tool" old-chain.pem "$keys/old.key"
failing purpose certificate_purpose "$tool" stamp-chain.pem "$keys/stamp.key"
docker exec "$rs_app" sh -c "cp $keys/org.key $web_key && chown www-data:www-data $web_key && chmod 600 $web_key"
failing web key_in_web_folder "$tool" org-chain.pem "$web_key"
docker exec "$rs_app" rm -f "$web_key"
failing missing key_unreadable "$tool" org-chain.pem "$keys/missing.key"
docker exec "$rs_app" chmod 644 "$keys/org.key"
failing readable key_readable_by_all "$tool" org-chain.pem "$keys/org.key"
docker exec "$rs_app" chmod 600 "$keys/org.key"
failing other test_signature "$tool" org-chain.pem "$keys/other.key"
check "AC2 a failed test signature left nothing" eq "$(leftovers)" "$before"

new_log="$(new_log_lines "$log_start")"
check "AC2 no PHP message in the error log" eq "$(printf '%s' "$new_log" | grep -cE 'PHP|c2pa')" 0

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
