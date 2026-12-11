#!/usr/bin/env bash
# What the report should say and what it says, for the tests of the report
# (SPEC-006, SPEC-020). Source this file after resourcespace.sh; it defines
# functions only.
# shellcheck disable=SC2154 # rs_app comes from resourcespace.sh

# The expected report, computed from the database with this test's own rules
# (SPEC-006 scope; SPEC-005 AC7 map rule). Prints JSON.
# expected [SQL condition on r.ref]: only those resources (SPEC-020).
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
            WHERE r.ref > 0 ${1:+AND $1} ORDER BY r.ref" \
    | python3 -I -c '
import sys, json, base64
deleted = int(sys.argv[1])
cats = ["location", "place", "device_serial", "person_name", "depicted_person", "contact", "rights", "maker_note", "embedded_image",
        "after_image", "file_name", "identity"]  # rights: SPEC-003 amendment 1; maker_note, embedded_image: SPEC-014; file_name: SPEC-015; place, depicted_person: SPEC-017; after_image: SPEC-021
places_order = ["file", "manifest", "ingredient_manifest"]
verdicts = ["trusted", "valid", "expired", "invalid", "none", "unsupported", "error"]  # expired: SPEC-013
out = {"in_scope": 0, "checked": 0, "not_checked": 0, "without_file": 0,
       "verdict": {v: 0 for v in verdicts}, "cat": {c: {"file": 0, "credentials": 0} for c in cats},
       "map": 0, "level": {"high": 0, "medium": 0, "low": 0}, "list": []}
# SPEC-019: profile General, highest first
by_level = [("high", {"location", "depicted_person", "contact", "identity"}),
            ("medium", {"place", "device_serial", "person_name", "embedded_image", "after_image"}),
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
