#!/usr/bin/env bash
# M for SPEC-035 AC6: a signed JPEG whose signer certificate has expired and
# whose time-stamp shows that it was signed while the certificate was valid.
# Made from B, so that it has marked fictitious personal data to review.
#
# Apart from make-fixtures.sh, which replaces every other file. The
# time-stamp authority is our own: openssl behind a web server on this
# computer only, for as long as this script runs. Its root, the signer's
# root and the signer are new; the names are marked, and the private keys are
# deleted when the script ends.
#
# Requires: c2patool, openssl, python3. Takes about a minute.
# Usage: tests/fixtures/make-timestamp-fixture.sh

set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
work="$(mktemp -d)"
server=""
trap '[ -n "$server" ] && kill "$server" 2>/dev/null; rm -rf "$work"' EXIT
cd "$work"

org="C2PA_ResourceSpace TEST"
cat > ext.cnf <<'CNF'
[root]
basicConstraints = critical, CA:TRUE
keyUsage = critical, keyCertSign, cRLSign
subjectKeyIdentifier = hash
[signer]
basicConstraints = critical, CA:FALSE
keyUsage = critical, digitalSignature
extendedKeyUsage = emailProtection
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid:always
[tsa]
basicConstraints = critical, CA:FALSE
keyUsage = critical, digitalSignature
extendedKeyUsage = critical, timeStamping
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid:always
CNF

# issue <name> <common name> <section> <issuer, or itself> [openssl x509 options]
issue() {
    local name="$1" cn="$2" section="$3" issuer="$4"; shift 4
    openssl ecparam -name prime256v1 -genkey -noout | openssl pkcs8 -topk8 -nocrypt -out "$name.key"
    openssl req -new -key "$name.key" -subj "/O=$org/CN=$cn" -out "$name.csr"
    if [ "$issuer" = "$name" ]; then
        openssl x509 -req -in "$name.csr" -signkey "$name.key" -extfile ext.cnf -extensions "$section" \
            -sha256 -out "$name.pem" "$@" 2>/dev/null
    else
        openssl x509 -req -in "$name.csr" -CA "$issuer.pem" -CAkey "$issuer.key" -CAcreateserial \
            -extfile ext.cnf -extensions "$section" -sha256 -out "$name.pem" "$@" 2>/dev/null
    fi
}
utc() { date -u -r "$1" +%Y%m%d%H%M%SZ 2>/dev/null || date -u -d "@$1" +%Y%m%d%H%M%SZ; }

issue root "TEST Root CA for M - not trusted" root root -days 3650
issue tsaroot "TEST Time-stamp Root CA - not trusted" root tsaroot -days 3650
issue tsa "TEST Time-stamp Authority - not trusted" tsa tsaroot -days 3650
until=$(( $(date +%s) + 30 ))
issue signer "TEST Expired Signer for M - not trusted" signer root \
    -not_before "$(utc $(( until - 120 )))" -not_after "$(utc "$until")"
cat signer.pem root.pem > chain.pem

cat > ts.cnf <<'CNF'
[tsa]
default_tsa = t
[t]
serial = serial
signer_cert = tsa.pem
signer_key = tsa.key
signer_digest = sha256
default_policy = 1.2.3.4.1
digests = sha256, sha384, sha512
accuracy = secs:1
ess_cert_id_alg = sha256
CNF
echo 01 > serial
cat > server.py <<'PY'
import http.server
import subprocess


class Handler(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        with open("query.tsq", "wb") as f:
            f.write(self.rfile.read(int(self.headers["Content-Length"])))
        subprocess.run(["openssl", "ts", "-reply", "-config", "ts.cnf", "-queryfile", "query.tsq",
                        "-out", "reply.tsr"], check=True, capture_output=True)
        with open("reply.tsr", "rb") as f:
            reply = f.read()
        self.send_response(200)
        self.send_header("Content-Type", "application/timestamp-reply")
        self.send_header("Content-Length", str(len(reply)))
        self.end_headers()
        self.wfile.write(reply)

    def log_message(self, *args):
        pass


server = http.server.HTTPServer(("127.0.0.1", 0), Handler)
with open("port", "w") as f:
    f.write(str(server.server_port))
server.serve_forever()
PY
python3 -I server.py &
server=$!
disown
for _ in $(seq 50); do [ -s port ] && break; sleep 0.1; done

cat > manifest.json <<JSON
{
    "alg": "es256",
    "private_key": "$work/signer.key",
    "sign_cert": "$work/chain.pem",
    "ta_url": "http://127.0.0.1:$(cat port)/",
    "claim_generator_info": [{"name": "C2PA_ResourceSpace test fixtures", "version": "1"}],
    "title": "M-signed-expired-timestamp.jpg",
    "assertions": [{"label": "c2pa.actions.v2", "data": {"actions": [{"action": "c2pa.created",
        "digitalSourceType": "http://cv.iptc.org/newscodes/digitalsourcetype/digitalCreation"}]}}]
}
JSON
c2patool "$here/images/B-exif-personal.jpg" -m manifest.json -o "$here/images/M-signed-expired-timestamp.jpg" -f >/dev/null
cp root.pem "$here/certs/test-m-root-ca.pem"
cp tsaroot.pem "$here/certs/test-timestamp-root-ca.pem"
while [ "$(date +%s)" -le "$until" ]; do sleep 1; done
echo "M written; tools: $(c2patool --version), $(openssl version | awk '{print $1, $2}')"
