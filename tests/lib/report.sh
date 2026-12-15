#!/usr/bin/env bash
# What the report should say and what it says, for the tests of the report
# (SPEC-006, SPEC-020). Source this file after resourcespace.sh; it defines
# functions only.
# shellcheck disable=SC2154 # rs_app comes from resourcespace.sh

# The expected report, computed from the database with this test's own rules
# (SPEC-006 scope; SPEC-005 AC7 map rule). Prints JSON.
# expected [SQL condition on r.ref] [all|reviewed]: only those resources
# (SPEC-020); all listed or the reviewed ones, instead of those to review
# (SPEC-022).
expected() {
    local deleted
    deleted="$(docker exec -u www-data "$rs_app" php -r \
        'include "/var/www/html/include/boot.php"; echo (int) $resource_deletion_state;')"
    # NULL as '-'; findings in base64, because batch output escapes backslashes
    rs_sql "SELECT r.ref, IFNULL(r.file_extension, ''), r.archive, IFNULL(v.status, '-'),
                   IFNULL(p.status, '-'), IFNULL(TO_BASE64(p.findings), ''), IFNULL(r.geo_lat, ''),
                   IFNULL(r.geo_long, ''), IFNULL(v.verified_at, ''), IFNULL(v.file_sha256, ''),
                   IFNULL(m.file_sha256, '-'), IFNULL(m.places, ''), IFNULL(m.map_copied, 0),
                   IFNULL(m.verdict, ''), IFNULL(m.reviewed_at, ''), IFNULL(m.reviewed_by, ''),
                   IFNULL(m.together, 1), IFNULL(v.without_lists, '')
            FROM resource r
            LEFT JOIN c2pa_check_verification v ON v.resource = r.ref
            LEFT JOIN c2pa_check_privacy p ON p.resource = r.ref
            LEFT JOIN c2pa_check_review m ON m.resource = r.ref
            WHERE r.ref > 0 ${1:+AND $1} ORDER BY r.ref" \
    | python3 -I -c '
import sys, json, base64, re
deleted = int(sys.argv[1])
choice = sys.argv[2]
pairs = lambda text: {(c, p) for part in text.split(";") if part for c, w in [part.split(":")] for p in w.split("+")}
cats = ["location", "place", "device_serial", "person_name", "depicted_person", "contact", "rights", "maker_note", "embedded_image",
        "after_image", "file_name", "identity", "earlier_signer", "action_text"]  # rights: SPEC-003 amendment 1; maker_note, embedded_image: SPEC-014; file_name: SPEC-015; place, depicted_person: SPEC-017; after_image: SPEC-021; earlier_signer, action_text: SPEC-028
places_order = ["file", "manifest", "ingredient_manifest"]
verdicts = ["trusted", "valid", "expired", "invalid", "none", "unsupported", "error"]  # expired: SPEC-013
out = {"in_scope": 0, "checked": 0, "not_checked": 0, "without_file": 0,
       "verdict": {v: 0 for v in verdicts}, "cat": {c: {"file": 0, "credentials": 0} for c in cats},
       "map": 0, "level": {"high": 0, "medium": 0, "low": 0}, "list": [],
       "kind": {c: 0 for c in cats},  # SPEC-032: resources per kind, wherever it is
       "to_review": 0, "reviewed": 0, "reviewer": {},  # SPEC-032 AC3, SPEC-033 AC8: per reviewer [count, with others, first day, last day]
       "guard": []}  # SPEC-032 AC4: [state, extension, link prediction] of each resource the download setting acts on
# SPEC-030 AC8: whether a download could be linked to the original
def prediction(vs, data, wl):
    if vs in ("none", "unsupported"): return "no_credentials"
    if vs not in ("valid", "trusted") or data is None: return "not_valid"
    if wl not in ("", "valid"): return "expired"  # SPEC-035 AC10: valid only by a trust list
    if any(isinstance(e, dict) and e.get("category") == "action_text" and e.get("where") in ("manifest", "ingredient_manifest")
           for e in data): return "action_text"
    return "linked"
# SPEC-019: profile General, highest first
by_level = [("high", {"location", "depicted_person", "contact", "identity"}),
            ("medium", {"place", "device_serial", "person_name", "embedded_image", "after_image", "earlier_signer"}),
            ("low", {"rights", "maker_note", "file_name", "action_text"})]
def num(s):
    try: float(s); return s.strip() != ""
    except ValueError: return False
for line in sys.stdin:
    ref, ext, archive, vs, ps, findings, lat, lon, at, sha, msha, mplaces, mmap, mverdict, mat, mby, mtog, wl = line.rstrip("\n").split("\t")
    if int(archive) == deleted: continue
    out["in_scope"] += 1
    if ext.strip() == "": out["without_file"] += 1; continue
    if vs == "-" or ps == "-":
        out["not_checked"] += 1
        state = "not_checked"
        if ps == "done":  # checked for personal data, not verified: SPEC-026 goes by the first
            try:
                found = json.loads(base64.b64decode(findings.replace("\\n", "")).decode())
                if not isinstance(found, list): raise ValueError
                high = {e.get("category") for e in found if isinstance(e, dict) and e.get("where") in places_order} & by_level[0][1]
                state = "to_review" if high else ""
            except ValueError:
                pass
        if state: out["guard"].append([state, ext.strip().lower(), "not_valid"])
        continue
    out["checked"] += 1
    verdict = vs if vs in verdicts else "error"
    out["verdict"][verdict] += 1
    broken = ps not in ("done", "error")
    where, data = {}, None
    if ps == "done":
        try:
            data = json.loads(base64.b64decode(findings.replace("\\n", "")).decode())
            if not isinstance(data, list): raise ValueError
        except ValueError:
            data, broken = None, True
        for e in data or []:
            if isinstance(e, dict) and e.get("category") in cats and e.get("where") in places_order:
                where.setdefault(e["category"], set()).add(e["where"])
    for c, w in where.items():
        out["kind"][c] += 1
        if "file" in w: out["cat"][c]["file"] += 1
        if w & {"manifest", "ingredient_manifest"}: out["cat"][c]["credentials"] += 1
    mapped = "file" in where.get("location", set()) and num(lat) and num(lon)
    if mapped: out["map"] += 1
    shown = "error" if broken else verdict
    level = next((n for n, c in by_level if c & set(where)), "")
    if level: out["level"][level] += 1
    # SPEC-026: findings not known; level High and no mark that counts
    if ps != "done" or broken: out["guard"].append(["not_checked", ext.strip().lower(), prediction(vs, data, wl)])
    if shown in ("invalid", "expired", "error") or where or mapped:
        places = ";".join(c + ":" + "+".join(p for p in places_order if p in where[c]) for c in cats if c in where)
        # SPEC-022 AC3: the same file, and nothing that was not there at the review
        counts = re.fullmatch("[0-9a-f]{64}", sha) and sha == msha and pairs(places) <= pairs(mplaces) \
            and (not mapped or mmap == "1") and (shown not in ("invalid", "error") or shown == mverdict)
        out["reviewed" if counts else "to_review"] += 1
        if level == "high" and not counts and ps == "done" and not broken:
            out["guard"].append(["to_review", ext.strip().lower(), prediction(vs, data, wl)])
        if counts:
            day = mat[:10]
            r = out["reviewer"].setdefault(mby, [0, 0, day, day])
            r[0] += 1; r[1] += int(mtog) > 1; r[2] = min(r[2], day); r[3] = max(r[3], day)
        if choice in ("all", "reviewed" if counts else "open"):
            out["list"].append([ref, shown, places, "yes" if mapped else "no", at, level, mat if counts else ""])
print(json.dumps(out))
' "$deleted" "${2:-open}"
}

# The report page as JSON: the summary numbers and the listed rows
parse_page() {
    python3 -I - "$1" <<'EOF'
import sys, re, json, html
text = open(sys.argv[1]).read()
# without SPEC-031's numbers (data-count="same-..."): tests/integration/link-report.sh tests those
counts = {k: int(v) for k, v in re.findall(r'data-count="([^"]+)">(\d+)<', text) if not k.startswith("same-")}
rows = [[r, v, html.unescape(p), m] for r, v, m, p in
        re.findall(r'<tr data-resource="(\d+)" data-verdict="([^"]+)" data-map="([^"]+)" data-places="([^"]*)">', text)]
total = re.search(r'data-total="(\d+)"', text)
print(json.dumps({"counts": counts, "rows": rows, "total": int(total.group(1)) if total else None}))
EOF
}
