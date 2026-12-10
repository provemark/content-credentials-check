#!/usr/bin/env bash
# SPEC-006 AC5-AC10 (report) against the development ResourceSpace in docker/:
# the report's numbers equal counts the test computes itself from the
# database; the list and the CSV hold exactly the resources that need
# attention; broken stored rows show as "error"; only administrators get the
# report; the setup page states how many resources are not yet checked; and
# opening the pages changes nothing.
#
# The library also holds resources from earlier tests, so every expected
# number comes from the database, not from the fixtures uploaded here. The
# page lists at most 1000 resources, lowest number first (SPEC-006), so in a
# library with more than that the newest ones, uploaded here, are in the CSV
# only: the page must hold exactly the first 1000, the CSV all of them.
#
# Usage: tests/integration/report.sh
# Leaves behind: the uploaded test resources and their rows. The plugin ends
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
user_jar="$tmp/user.txt"
report_url="$rs_url/plugins/$plugin/pages/report.php"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
not() { ! "$@"; }

cleanup() {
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
# checksum of the tables the report reads, and of the plugin's tables
tables_sum() {
    rs_sql "CHECKSUM TABLE resource, c2pa_check_verification, c2pa_check_privacy" | cut -f2 | tr '\n' ' '
}

# The expected report, computed from the database with this test's own rules
# (SPEC-006 scope; SPEC-005 AC7 map rule). Prints JSON.
expected() {
    local deleted
    deleted="$(docker exec -u www-data "$rs_app" php -r \
        'include "/var/www/html/include/boot.php"; echo (int) $resource_deletion_state;')"
    # NULL as '-'; findings in base64, because batch output escapes backslashes
    rs_sql "SELECT r.ref, IFNULL(r.file_extension, ''), r.archive, IFNULL(v.status, '-'),
                   IFNULL(p.status, '-'), IFNULL(TO_BASE64(p.findings), ''), IFNULL(r.geo_lat, ''),
                   IFNULL(r.geo_long, ''), IFNULL(v.verified_at, '')
            FROM resource r
            LEFT JOIN c2pa_check_verification v ON v.resource = r.ref
            LEFT JOIN c2pa_check_privacy p ON p.resource = r.ref
            WHERE r.ref > 0 ORDER BY r.ref" \
    | python3 -I -c '
import sys, json, base64
deleted = int(sys.argv[1])
cats = ["location", "place", "device_serial", "person_name", "depicted_person", "contact", "rights", "maker_note", "embedded_image",
        "file_name", "identity"]  # rights: SPEC-003 amendment 1; maker_note, embedded_image: SPEC-014; file_name: SPEC-015; place, depicted_person: SPEC-017
places_order = ["file", "manifest", "ingredient_manifest"]
verdicts = ["trusted", "valid", "expired", "invalid", "none", "unsupported", "error"]  # expired: SPEC-013
out = {"in_scope": 0, "checked": 0, "not_checked": 0, "without_file": 0,
       "verdict": {v: 0 for v in verdicts}, "cat": {c: {"file": 0, "credentials": 0} for c in cats},
       "map": 0, "level": {"high": 0, "medium": 0, "low": 0}, "list": []}
# SPEC-019: profile General, highest first
by_level = [("high", {"location", "depicted_person", "contact", "identity"}),
            ("medium", {"place", "device_serial", "person_name", "embedded_image"}),
            ("low", {"rights", "maker_note", "file_name"})]
def num(s):
    try: float(s); return s.strip() != ""
    except ValueError: return False
for line in sys.stdin:
    ref, ext, archive, vs, ps, findings, lat, lon, at = line.rstrip("\n").split("\t")
    if int(archive) == deleted: continue
    out["in_scope"] += 1
    if ext.strip() == "": out["without_file"] += 1; continue
    if vs == "-" or ps == "-": out["not_checked"] += 1; continue
    out["checked"] += 1
    verdict = vs if vs in verdicts else "error"
    out["verdict"][verdict] += 1
    broken = ps not in ("done", "error")
    where = {}
    if ps == "done":
        try:
            data = json.loads(base64.b64decode(findings.replace("\\n", "")).decode())
            if not isinstance(data, list): raise ValueError
        except ValueError:
            data, broken = [], True
        for e in data:
            if isinstance(e, dict) and e.get("category") in cats and e.get("where") in places_order:
                where.setdefault(e["category"], set()).add(e["where"])
    for c, w in where.items():
        if "file" in w: out["cat"][c]["file"] += 1
        if w & {"manifest", "ingredient_manifest"}: out["cat"][c]["credentials"] += 1
    mapped = "file" in where.get("location", set()) and num(lat) and num(lon)
    if mapped: out["map"] += 1
    shown = "error" if broken else verdict
    level = next((n for n, c in by_level if c & set(where)), "")
    if level: out["level"][level] += 1
    if shown in ("invalid", "expired", "error") or where or mapped:
        places = ";".join(c + ":" + "+".join(p for p in places_order if p in where[c]) for c in cats if c in where)
        out["list"].append([ref, shown, places, "yes" if mapped else "no", at, level])
print(json.dumps(out))
' "$deleted"
}

# The report page as JSON: the summary numbers and the listed rows
parse_page() {
    python3 -I - "$1" <<'EOF'
import sys, re, json, html
text = open(sys.argv[1]).read()
counts = {k: int(v) for k, v in re.findall(r'data-count="([^"]+)">(\d+)<', text)}
rows = [[r, v, html.unescape(p), m] for r, v, m, p in
        re.findall(r'<tr data-resource="(\d+)" data-verdict="([^"]+)" data-map="([^"]+)" data-places="([^"]*)">', text)]
total = re.search(r'data-total="(\d+)"', text)
print(json.dumps({"counts": counts, "rows": rows, "total": int(total.group(1)) if total else None}))
EOF
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "0.1"
rs_test_user_login "$user_jar"
log_start="$(log_lines)"

# --- the library: A, B, C, D, an invalid file, a text file; broken rows ---
docker exec -i "$rs_app" exiftool -q -XMP-dc:Title=changed -o - - < "$images/C-signed.jpg" > "$tmp/C-altered.jpg"
printf 'Neutral test text for the c2pa_check report test.\n' > "$tmp/T-text.txt"
r_a="$(upload "$images/A-plain.jpg")"
r_b="$(upload "$images/B-exif-personal.jpg")"
r_c="$(upload "$images/C-signed.jpg")"
r_d="$(upload "$images/D-signed-personal.jpg")"
r_inv="$(upload "$tmp/C-altered.jpg")"
r_txt="$(upload "$tmp/T-text.txt")"
r_badjson="$(upload "$images/C-signed.jpg")"
r_badverdict="$(upload "$images/A-plain.jpg")"
r_low="$(upload "$images/C-signed.jpg")"
rs_sql "UPDATE c2pa_check_privacy SET findings = '{x' WHERE resource = $r_badjson;
        UPDATE c2pa_check_verification SET status = 'maybe' WHERE resource = $r_badverdict;
        UPDATE c2pa_check_privacy SET findings = '[{\"category\":\"rights\",\"where\":\"file\",\"item\":\"x\"}]'
            WHERE resource = $r_low"
# B's GPS became a map position on upload (SPEC-005); D's too
check "B has a map position" not eq "$(rs_sql "SELECT IFNULL(geo_lat, '') FROM resource WHERE ref = $r_b")" ""
check "the invalid file is invalid" eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $r_inv")" "invalid"
check "the text file is unsupported" eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $r_txt")" "unsupported"
# one resource not yet checked
rs_set_plugin "$admin_jar" deactivate "$plugin"
r_new="$(upload "$images/A-plain.jpg")"
rs_set_plugin "$admin_jar" activate "$plugin"

sum_before="$(tables_sum)"

# --- AC5: summary ---
check "AC5 report returns 200 for an administrator" eq "$(get "$admin_jar" "$tmp/report.html" "$report_url")" "200"
exp="$(expected)"
page="$(parse_page "$tmp/report.html")"
compare() {
    python3 -I -c '
import sys, json
e, p = json.loads(sys.argv[1]), json.loads(sys.argv[2])["counts"]
want = {k: e[k] for k in ("in_scope", "checked", "not_checked", "without_file", "map")}
for v, n in e["verdict"].items(): want["verdict-" + v] = n
for v, n in e["level"].items(): want["level-" + v] = n
for c, d in e["cat"].items():
    want[c + "-file"] = d["file"]; want[c + "-credentials"] = d["credentials"]
bad = {k: (want[k], p.get(k)) for k in want if p.get(k) != want[k]}
extra = set(p) - set(want)
if bad or extra: print("expected/got:", bad, "unexpected:", extra); sys.exit(1)
' "$exp" "$page"
}
check "AC5 every summary number equals the database count" compare
check "AC5 at least one resource not yet checked (r_new)" \
    python3 -I -c 'import sys, json; sys.exit(0 if json.loads(sys.argv[1])["not_checked"] >= 1 else 1)' "$exp"

# --- AC6: list ---
listed() { python3 -I -c 'import sys, json; print(json.dumps(json.loads(sys.argv[1])[sys.argv[2]]))' "$1" "$2"; }
exp_rows="$(python3 -I -c 'import sys, json; print(json.dumps([r[:4] for r in json.loads(sys.argv[1])["list"][:1000]]))' "$exp")"
csv_code="$(curl -s -b "$admin_jar" -D "$tmp/csv.headers" -o "$tmp/report.csv" -w '%{http_code}' "$report_url?format=csv")"
check "AC6 the list equals the (first 1000) expected resources" eq "$(listed "$page" rows)" "$exp_rows"
check "AC6 the total equals the expected number" eq "$(listed "$page" total)" \
    "$(python3 -I -c 'import sys, json; print(len(json.loads(sys.argv[1])["list"]))' "$exp")"
# has_row <resource> <verdict> <places> <map>: in the CSV, and on the page if it is among the first 1000
has_row() { python3 -I -c '
import sys, csv, json
row = sys.argv[3:7]
rows = [r[:4] for r in csv.reader(open(sys.argv[2], newline=""))][1:]
on_page = row in json.loads(sys.argv[1])["rows"]
sys.exit(0 if row in rows and on_page == (rows.index(row) < 1000) else 1)' "$page" "$tmp/report.csv" "$@"; }
# not_listed <resource>: neither on the page nor in the CSV
not_listed() { python3 -I -c '
import sys, csv, json
rows = json.loads(sys.argv[1])["rows"] + list(csv.reader(open(sys.argv[2], newline="")))
sys.exit(1 if any(r[0] == sys.argv[3] for r in rows) else 0)' "$page" "$tmp/report.csv" "$1"; }
check "AC6 B listed: findings in the file, map position copied" \
    has_row "$r_b" none "location:file;device_serial:file;person_name:file" yes
check "AC6 D listed: findings in file and Content Credentials" \
    has_row "$r_d" valid "location:file+manifest;device_serial:file+manifest;person_name:file" yes
check "AC6 the invalid file listed" has_row "$r_inv" invalid "" no
check "AC6 A not listed" not_listed "$r_a"
check "AC6 C not listed" not_listed "$r_c"
check "AC6 the text file not listed" not_listed "$r_txt"
check "AC6 the unchecked resource not listed" not_listed "$r_new"
first="$(python3 -I -c 'import sys, json; print(json.loads(sys.argv[1])["list"][0][0])' "$exp")"
check "AC6 each row links to its resource" grep -q "href=\"[^\"]*pages/view.php?ref=$first\"" "$tmp/report.html"
check "AC6 the page links to the CSV" grep -q 'report.php?format=csv' "$tmp/report.html"

# --- AC7: broken stored rows ---
check "AC7 findings that are not JSON: listed as error" has_row "$r_badjson" error "" no
check "AC7 unknown verdict: listed as error" has_row "$r_badverdict" error "" no

# --- AC6: CSV ---
check "AC6 CSV returns 200" eq "$csv_code" "200"
check "AC6 CSV is served as text/csv" grep -qi '^content-type: text/csv' "$tmp/csv.headers"
check "AC6 CSV is a download" grep -qi '^content-disposition: attachment' "$tmp/csv.headers"
csv_ok() {
    python3 -I - "$tmp/report.csv" "$exp" <<'EOF'
import sys, csv, json, re
raw = open(sys.argv[1], newline="").read()
exp = json.loads(sys.argv[2])["list"]
lines = raw.split("\r\n")
assert lines[-1] == "", "ends with CRLF"
rows = list(csv.reader(lines[:-1], strict=True))
assert rows[0] == ["resource", "verdict", "personal_data", "map_position_copied", "checked_at", "level"], rows[0]
assert rows[1:] == exp, "rows differ from the expected list"
for r in rows[1:]:
    assert re.fullmatch(r"\d+", r[0]) and r[3] in ("yes", "no"), r
    assert re.fullmatch(r"(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)?", r[4]), r
    assert all(not c[:1] in "=+-@" or c == "" for c in r), r
EOF
}
check "AC6 CSV is valid, with a header, and holds exactly the expected rows" csv_ok

# --- SPEC-019 AC6 to AC8: one level ---
for level in high medium low bogus; do
    get "$admin_jar" "$tmp/level.html" "$report_url?level=$level" >/dev/null
    get "$admin_jar" "$tmp/level.csv" "$report_url?format=csv&level=$level" >/dev/null
    level_ok() {
        python3 -I - "$(parse_page "$tmp/level.html")" "$page" "$tmp/level.csv" "$exp" "$level" <<'EOF'
import sys, csv, json
got, full = json.loads(sys.argv[1]), json.loads(sys.argv[2])
want = [r for r in json.loads(sys.argv[4])["list"] if sys.argv[5] in (r[5], "bogus")]
assert got["counts"] == full["counts"], "the summary changed"
assert got["total"] == len(want), (got["total"], len(want))
assert got["rows"] == [r[:4] for r in want[:1000]], "rows"
assert list(csv.reader(open(sys.argv[3], newline="")))[1:] == want, "CSV"
EOF
    }
    check "SPEC-019 AC7 level=$level: summary, list, total and CSV" level_ok
done
check "SPEC-019 AC6 each level occurs" \
    python3 -I -c 'import sys, json; sys.exit(0 if all(json.loads(sys.argv[1])["level"].values()) else 1)' "$exp"
check "SPEC-019 AC7 the page offers the levels" grep -q 'report.php?level=high"' "$tmp/report.html"
get "$user_jar" "$tmp/level-user.html" "$report_url?level=high" >/dev/null
check "SPEC-019 AC5 user: no report of a level" not grep -qE 'data-count=|data-resource=' "$tmp/level-user.html"

# --- AC10: no values, names or paths in the report ---
# The plugin's part of the page is one line; ResourceSpace's header has its own
# filestore URL, so only that line is searched.
grep 'BasicsBox c2pa-check-report' "$tmp/report.html" > "$tmp/report-part.html"
check "AC10 the report part of the page was found" test -s "$tmp/report-part.html"
for f in "$tmp/report-part.html" "$tmp/report.csv"; do
    check "AC10 $(basename "$f"): no file name or path" not grep -qE "A-plain|B-exif|C-signed|D-signed|C-altered|T-text|filestore" "$f"
    check "AC10 $(basename "$f"): no serial number or name value" not grep -qiE "SerialNumber|GPSLatitude|Artist" "$f"
done

# --- AC8: administrators only ---
get "$user_jar" "$tmp/report-user.html" "$report_url" >/dev/null
get "$user_jar" "$tmp/report-user.csv" "$report_url?format=csv" >/dev/null
denied="$(docker exec "$rs_app" php -r 'include "/var/www/html/languages/en.php"; echo $lang["error-permissiondenied"];')"
check "AC8 user: permission denied (HTML)" grep -qF "$denied" "$tmp/report-user.html"
check "AC8 user: permission denied (CSV)" grep -qF "$denied" "$tmp/report-user.csv"
check "AC8 user: no report (HTML)" not grep -qE 'data-count=|data-resource=' "$tmp/report-user.html"
check "AC8 user: no report (CSV)" not grep -q 'resource,verdict' "$tmp/report-user.csv"
anon_code="$(curl -s -o "$tmp/report-anon.html" -w '%{http_code}' "$report_url?format=csv")"
check "AC8 no session: not 200 or the login page" \
    bash -c '[ "$1" != 200 ] || grep -qi "login" "$2"' _ "$anon_code" "$tmp/report-anon.html"
check "AC8 no session: no report" not grep -qE 'data-count=|data-resource=|resource,verdict' "$tmp/report-anon.html"

# --- AC9: setup page line ---
not_checked="$(python3 -I -c 'import sys, json; print(json.loads(sys.argv[1])["not_checked"])' "$exp")"
get "$admin_jar" "$tmp/setup.html" "$rs_url/plugins/$plugin/pages/setup.php" >/dev/null
check "AC9 setup page states $not_checked not yet checked" grep -q "data-c2pa-not-checked=\"$not_checked\"" "$tmp/setup.html"
check "AC9 setup page links to the report" grep -q 'href="[^"]*plugins/c2pa_check/pages/report.php"' "$tmp/setup.html"
check "AC9 setup page names the cron job" grep -q 'batch/cron.php' "$tmp/setup.html"

check "AC10 the report and setup page wrote nothing" eq "$(tables_sum)" "$sum_before"

docker exec -u www-data "$rs_app" php /var/www/html/batch/cron.php > "$tmp/cron.out" 2>&1
check "AC9 after cron the unchecked resource has rows" \
    eq "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_privacy WHERE resource = $r_new")" "1"
get "$admin_jar" "$tmp/setup-0.html" "$rs_url/plugins/$plugin/pages/setup.php" >/dev/null
check "AC9 after cron: 0 not yet checked" grep -q 'data-c2pa-not-checked="0"' "$tmp/setup-0.html"
all_checked="$(docker exec "$rs_app" php -r \
    'include "/var/www/html/plugins/c2pa_check/languages/en.php"; echo htmlspecialchars($lang["c2pa_check_scan_all_checked"], ENT_QUOTES);')"
check "AC9 after cron: says all resources are checked" grep -qF "$all_checked" "$tmp/setup-0.html"

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
