#!/usr/bin/env python3
"""Copies the text results that are safe to publish from <in> to <out>, with every credential and personal detail removed.
The SDK repo is public, so its run logs and artifacts are too. Only the files named here are copied: never a screenshot.
Exits 1 and leaves <out> empty if anything sensitive is still there, or if it can't tell what to look for.
  scrub.py <secrets dir> <in> <out>
"""
import json, re, shutil, sys
from pathlib import Path
from urllib.parse import quote, urlparse

FILES = ("result.json", "run.log", "p0.log", "p0.exit", "playground.log", "start.log", "waiting.log", "nostart")
PATTERNS = [
    (re.compile(r"eyJ[\w-]{8,}(?:\.[\w-]*){0,2}"), "<token>"),
    (re.compile(r"\b(code|state|nonce|code_challenge|\w*token)=[^&\s\"'<>…]{6,}"), r"\1=<removed>"),
    # The same names in JSON, print_r or var_dump output. Error codes in capitals stay: they say what went wrong.
    (re.compile(r"""(\b(?:\w*token|code|state|nonce|code_verifier)\\*["'\]]{1,2}\s*(?:=>|:)\s*(?:string\(\d+\)\s*)?\\*["']?)(?!string\(|[A-Z_]+\b)[\w.~+/=-]{6,}"""), r"\1<removed>"),
    (re.compile(r"\b(?:kp|org)_[0-9a-f]{8,}\b"), "<kinde id>"),
    (re.compile(r"\bpsid:[\w-]{8,}"), "psid:<removed>"),   # Kinde's page session, in its sign-up and sign-in URLs
    (re.compile(r"[\w.+-]+@[\w-]+\.[\w.-]*\w"), "<email>"),
]

def values(secrets):
    """Every secret value, longest first, as it is and as it looks inside a URL or JSON."""
    out = set()
    for f in ("kinde.env", "mgmt.env"):
        if not (secrets / f).exists(): continue
        for line in (secrets / f).read_text().splitlines():
            v = line.partition("=")[2].strip()
            if len(v) < 6: continue
            out |= {v, quote(v, safe=""), json.dumps(v)[1:-1], v.replace("/", "\\/")}
            if v.startswith("http"): out.add(urlparse(v).netloc)
    return sorted(out, key=len, reverse=True)

def main(secrets, src, dst):
    vals = values(secrets)
    if not vals: return "no secret values found to look for"
    shutil.rmtree(dst, ignore_errors=True); dst.mkdir(parents=True)
    for f in sorted(p for p in src.glob("*/*") if p.name in FILES):
        t = f.read_text(errors="replace")
        for v in vals: t = t.replace(v, "<removed>")
        for rx, to in PATTERNS: t = rx.sub(to, t)
        if any(v in t for v in vals) or any(rx.search(t) for rx, _ in PATTERNS):
            shutil.rmtree(dst); return f"{f.parent.name}/{f.name} still held something sensitive"
        (dst / f.parent.name).mkdir(exist_ok=True); (dst / f.parent.name / f.name).write_text(t)

if __name__ == "__main__":
    err = main(*map(Path, sys.argv[1:4]))
    if err: sys.exit(f"nothing published: {err}")
    print("results scrubbed")
