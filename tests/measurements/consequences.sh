#!/usr/bin/env bash
# Measure what ResourceSpace does to files with and without Content
# Credentials: the four consequences in PROPOSAL.md section 3.
#
# Runs against the development environment in docker/ (must be installed and
# running). Uploads the fixtures through the API (upload_multipart, which
# calls upload_file() like the web upload), downloads the originals through
# pages/download.php under several configurations, and inspects downloads,
# previews and the database.
#
# Usage: tests/measurements/consequences.sh [output-dir]
# Env:   C2PA_VERIFY  command for provemark/c2pa-verifier (optional)
#        RS_URL       default http://localhost:8080
#
# Changes only include/config.php inside the container, temporarily, and
# restores it on exit. Never changes the fixtures.

# shellcheck disable=SC2016 # single-quoted '$exiftool_...' strings are PHP code for config.php

# The credentials come from two files that are not in the repository.
# shellcheck disable=SC1091,SC2154

set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
fixtures="$root/tests/fixtures/images"
inspect="$root/tests/measurements/inspect.py"
out="${1:-$(mktemp -d)}"
mkdir -p "$out"
url="${RS_URL:-http://localhost:8080}"
app=c2pa-rs-app
db=c2pa-rs-db
verify="${C2PA_VERIFY:-}"

# --- Credentials from the untracked local files ---
set -a
. "$root/docker/admin.local"     # username, password
. "$root/docker/db.env"          # MYSQL_*
set +a

# --- Config handling: save once, restore on exit ---
docker exec "$app" sh -c 'cp /var/www/html/include/config.php /tmp/config.base.php'
restore() { docker exec "$app" sh -c 'cat /tmp/config.base.php > /var/www/html/include/config.php'; }
sql() { docker exec "$db" mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" -B -e "$1"; }
# Field 8 (title) is "Read-only metadata field (ie. will not write back on
# Download)" in a fresh 11.0 install; some scenarios lift that flag.
cleanup() { restore; sql 'UPDATE resource_type_field SET read_only=1 WHERE ref=8'; }
trap cleanup EXIT

set_config() {   # $1: PHP lines appended to the base config (same inode: bind mount)
    restore
    docker exec -i "$app" sh -c 'cat >> /var/www/html/include/config.php' <<EOF

// --- measurement overrides (temporary) ---
$1
EOF
}

# --- API (user key signing, see include/api_functions.php check_api_key()) ---
scramble="$(docker exec "$app" php -r 'include "/var/www/html/include/config.php"; echo $api_scramble_key;')"
apikey="$(printf '%s' "$username$scramble" | shasum -a 256 | cut -d' ' -f1)"

api() {   # $1 query (without user), extra curl args follow
    local q="user=$username&$1"; shift
    local sign; sign="$(printf '%s' "$apikey$q" | shasum -a 256 | cut -d' ' -f1)"
    curl -s -X POST "$url/api/" --form-string "user=$username" --form-string "query=$q" --form-string "sign=$sign" "$@"
}

# --- Web session for downloads ---
jar="$out/cookies.txt"
curl -s -c "$jar" -b "$jar" -o /dev/null "$url/login.php"
curl -s -c "$jar" -b "$jar" -o /dev/null "$url/login.php" \
    --data-urlencode "username=$username" --data-urlencode "password=$password" \
    --data-urlencode "Submit=Log in"

{
    echo "# Environment"
    echo "date: $(date -u +%Y-%m-%dT%H:%M:%SZ)"
    echo "resourcespace: $(docker exec "$app" svn info --show-item url /var/www/html) r$(docker exec "$app" svn info --show-item revision /var/www/html)"
    echo "exiftool (container): $(docker exec "$app" exiftool -ver)"
    echo "imagemagick (container): $(docker exec "$app" convert -version | head -1)"
    echo "exiftool (inspection): $(exiftool -ver)"
    echo "c2patool (inspection): $(c2patool --version)"
} > "$out/environment.txt"

# --- Upload with default configuration ---
set_config ''
: > "$out/uploads.txt"
for f in A-plain B-exif-personal C-signed D-signed-personal; do
    r="$(api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    [[ "$r" =~ ^[0-9]+$ ]] || { echo "create_resource failed: $r" >&2; exit 1; }
    resp="$(api "function=upload_multipart&param1=$r&param2=0&param3=0" -F "file=@$fixtures/$f.jpg;type=image/jpeg")"
    echo "uploaded $f as resource $r ${resp:+(response: $resp)}" >> "$out/uploads.txt"
done
cat "$out/uploads.txt"
refof() { awk -v f="$1" '$2 == f { print $5 }' "$out/uploads.txt"; }

# --- Consequence 4: embedded GPS copied into the database ---
ids="$(refof A-plain),$(refof B-exif-personal),$(refof C-signed),$(refof D-signed-personal)"
sql "SELECT ref, file_extension, geo_lat, geo_long FROM resource WHERE ref IN ($ids) ORDER BY ref" \
    > "$out/c4-database-gps.tsv"
sql "SELECT read_only, COUNT(*) AS mapped_fields FROM resource_type_field WHERE exiftool_field<>'' GROUP BY read_only" \
    > "$out/c1-read-only-fields.tsv"

# --- Consequence 3: previews and other sizes in the filestore ---
: > "$out/c3-previews.jsonl"
for f in C-signed D-signed-personal; do
    r="$(refof "$f")"
    mkdir -p "$out/c3/$f"
    for p in $(docker exec "$app" find /var/www/html/filestore -type f -regextype posix-extended \
                 -regex ".*/${r}[a-z]*_[0-9a-f]+\.(jpg|jpeg)"); do
        docker cp -q "$app:$p" "$out/c3/$f/"
        python3 -I "$inspect" "$out/c3/$f/$(basename "$p")" - "$verify" >> "$out/c3-previews.jsonl"
    done
done

# --- Consequences 1 and 2: downloads of the original under each configuration ---
download_all() {   # $1 scenario name, $2 PHP config lines
    local name="$1" php="$2" f dl code
    set_config "$php"
    mkdir -p "$out/$name"
    for f in B-exif-personal C-signed D-signed-personal; do
        dl="$out/$name/$f.jpg"
        code="$(curl -s -b "$jar" -o "$dl" -w '%{http_code}' \
            "$url/pages/download.php?ref=$(refof "$f")&size=&ext=jpg")"
        printf '{"scenario":"%s","config":"%s","http":%s,"result":%s}\n' \
            "$name" "$php" "$code" "$(python3 -I "$inspect" "$dl" "$fixtures/$f.jpg" "$verify")" \
            >> "$out/c1-c2-downloads.jsonl"
    done
}

write_on='$exiftool_write = true; $exiftool_write_option = true;'
: > "$out/c1-c2-downloads.jsonl"

# Metadata as extracted on upload, not edited in ResourceSpace
download_all M0-defaults ''
download_all M1-write "$write_on"
download_all M2-write-and-remove "$write_on \$exiftool_remove_existing = true;"
download_all M3-remove-without-write '$exiftool_write = false; $exiftool_remove_existing = true;'
download_all M4-remove-with-default-write '$exiftool_remove_existing = true;'

# An editor changes the title (field 8, mapped to IPTC:ObjectName and XMP:title)
for f in B-exif-personal C-signed D-signed-personal; do
    resp="$(api "function=update_field&param1=$(refof "$f")&param2=8&param3=Test+title+edited+in+ResourceSpace")"
    echo "edited title of $f: $resp" >> "$out/uploads.txt"
done
download_all M5-defaults-after-edit ''
download_all M6-write-after-edit "$write_on"

# The administrator makes the title field writable (field setup, "Read-only metadata field" off)
sql 'UPDATE resource_type_field SET read_only=0 WHERE ref=8'
download_all M7-defaults-after-edit-field-writable ''
download_all M8-write-after-edit-field-writable "$write_on"
download_all M9-write-and-remove-after-edit-field-writable "$write_on \$exiftool_remove_existing = true;"
sql 'UPDATE resource_type_field SET read_only=1 WHERE ref=8'

# --- Originals, for comparison ---
: > "$out/fixtures.jsonl"
for f in A-plain B-exif-personal C-signed D-signed-personal; do
    python3 -I "$inspect" "$fixtures/$f.jpg" - "$verify" >> "$out/fixtures.jsonl"
done

echo "results in $out"
