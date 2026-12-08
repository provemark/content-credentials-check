#!/usr/bin/env python3
"""Print the results of consequences.sh as Markdown tables.

Usage: summarise.py <output-dir>
"""
import json
import pathlib
import sys


def yn(v):
    return {True: "yes", False: "no", None: "—"}.get(v, str(v))


def c2p(c):
    s = c.get("state")
    f = [x for x in c.get("failure", []) if x != "signingCredential.untrusted"]
    return s + (" (" + ", ".join(f) + ")" if f else "")


def ver(v):
    if not v:
        return "—"
    if v.get("has_manifest") is False:
        return "no manifest"
    f = [x for x in v.get("failure", []) if x != "signingCredential.untrusted"]
    return str(v.get("state")) + (" (" + ", ".join(f) + ")" if f else "")


def meta(e):
    return " ".join(k for k in ("gps", "serial", "artist") if e[k]) or "none"


def main():
    d = pathlib.Path(sys.argv[1])
    print((d / "environment.txt").read_text())

    print("## Downloads of the original (consequences 1 and 2)\n")
    print("| Scenario | Config | File | HTTP | Bytes identical | c2patool | verifier | JUMBF | EXIF assertion in manifest | Personal EXIF in file |")
    print("|---|---|---|---|---|---|---|---|---|---|")
    for line in (d / "c1-c2-downloads.jsonl").read_text().splitlines():
        j = json.loads(line)
        r, e = j["result"], j["result"]["exiftool"]
        print(f"| {j['scenario']} | `{j['config'] or 'defaults'}` | {r['file']} | {j['http']} | "
              f"{yn(r['identical'])} | {c2p(r['c2patool'])} | {ver(r.get('verifier'))} | "
              f"{yn(e['jumbf'])} | {yn(e['manifest_exif'])} | {meta(e)} |")

    print("\n## Previews and other sizes (consequence 3)\n")
    print("| File | Bytes | c2patool | verifier | JUMBF | Personal EXIF | Groups |")
    print("|---|---|---|---|---|---|---|")
    for line in (d / "c3-previews.jsonl").read_text().splitlines():
        r = json.loads(line)
        e = r["exiftool"]
        print(f"| {r['file']} | {r['bytes']} | {c2p(r['c2patool'])} | {ver(r.get('verifier'))} | "
              f"{yn(e['jumbf'])} | {meta(e)} | {', '.join(e['groups']) or '—'} |")

    print("\n## Database (consequence 4)\n")
    rows = [l.split("\t") for l in (d / "c4-database-gps.tsv").read_text().splitlines()]
    print("| " + " | ".join(rows[0]) + " |")
    print("|" + "---|" * len(rows[0]))
    for row in rows[1:]:
        print("| " + " | ".join(row) + " |")
    print("\nUploads: " + "; ".join((d / "uploads.txt").read_text().split("\n")).strip("; "))


if __name__ == "__main__":
    main()
