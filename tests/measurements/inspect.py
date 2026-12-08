#!/usr/bin/env python3
"""Inspect one image file and print a one-line JSON summary.

Usage: inspect.py <file> <reference-file-or-"-"> [c2pa-verify command]

Reports: size, whether the bytes equal the reference, c2patool's validation
state and failure codes, the provemark verifier's result (if a command is
given), and which metadata groups ExifTool finds. Values are not printed,
only presence, except for the fictitious test values that identify a group.
"""
import hashlib
import json
import shlex
import subprocess
import sys


def sha256(path):
    with open(path, "rb") as f:
        return hashlib.sha256(f.read()).hexdigest()


def run(cmd):
    p = subprocess.run(cmd, capture_output=True, text=True)
    return p.returncode, p.stdout, p.stderr


def c2patool(path):
    code, out, err = run(["c2patool", path])
    try:
        j = json.loads(out)
    except ValueError:
        msg = (err or out).strip().splitlines()
        return {"state": "no manifest" if "No claim found" in (err + out) else "error",
                "detail": msg[-1][:120] if msg else ""}
    res = j.get("validation_results", {}).get("activeManifest", {})
    return {"state": j.get("validation_state"),
            "failure": [x["code"] for x in res.get("failure", [])]}


def verifier(path, command):
    code, out, err = run(shlex.split(command) + [path])
    try:
        j = json.loads(out)
    except ValueError:
        return {"state": "error", "detail": (err or out).strip()[:120]}
    res = j.get("validation_results", {}).get("activeManifest", {})
    return {"has_manifest": j.get("has_manifest"),
            "state": j.get("validation_state"),
            "failure": [x["code"] for x in res.get("failure", [])]}


def exif_groups(path):
    code, out, err = run(["exiftool", "-j", "-a", "-G1", "-n", path])
    tags = json.loads(out)[0] if out.strip() else {}
    groups = sorted({k.split(":", 1)[0] for k in tags if ":" in k} -
                    {"System", "File", "Composite", "ExifTool", "JFIF"})
    return {
        "groups": groups,
        "gps": any(k.startswith("GPS:") for k in tags),
        "serial": any(k.endswith(":SerialNumber") for k in tags),
        "artist": any(k.endswith(":Artist") for k in tags),
        "jumbf": any(k.startswith("JUMBF:") for k in tags),
        "manifest_exif": any(k.startswith("JSON:Exif") for k in tags),
    }


def main():
    path, ref = sys.argv[1], sys.argv[2]
    out = {"file": path.rsplit("/", 1)[-1]}
    with open(path, "rb") as f:
        out["bytes"] = len(f.read())
    out["identical"] = None if ref == "-" else sha256(path) == sha256(ref)
    out["c2patool"] = c2patool(path)
    if len(sys.argv) > 3 and sys.argv[3]:
        out["verifier"] = verifier(path, sys.argv[3])
    out["exiftool"] = exif_groups(path)
    print(json.dumps(out))


if __name__ == "__main__":
    main()
