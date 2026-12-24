#!/usr/bin/env python3
"""Compares the scrubbed results of the base and the PR, and reports only the checks the PR newly breaks.
When a check fails, the workflow restarts the app and runs that side's tests once more (<side>-retry). A check counts as
broken only if it failed every time it ran. One that failed once and passed once is unsteady: it is shown, never blamed on the PR.
  report.py <results dir>     writes the job summary to $GITHUB_STEP_SUMMARY and prints the warnings
"""
import json, os, sys
from pathlib import Path

R = Path(sys.argv[1])
WHAT = {"P0": "the package installs with Composer and autoloads", "RUN": "the test run itself didn't finish",
        "START": "the playground app doesn't start, so P1-P11 couldn't run"}
order = lambda s: sorted(s, key=lambda c: (c[0] != "P", int(c[1:]) if c[1:].isdigit() else 0))

def attempt(d):
    """{check: {"pass", "what", "note", ...}} for one run of the tests."""
    if (d / "nostart").exists():
        log = d / "playground.log"
        tail = [l for l in log.read_text(errors="replace").splitlines() if l.strip()][-3:] if log.exists() else []
        return {"START": {"pass": False, "note": " / ".join(tail)[:300]}}
    try: tests = json.loads((d / "result.json").read_text())["results"]
    except Exception: return {"START": {"pass": True}, "RUN": {"pass": False}}
    return {"START": {"pass": True}, "RUN": {"pass": True}, **tests}

class Side:
    def __init__(self, name):
        runs = [attempt(R / d) for d in (name, name + "-retry") if (R / d).is_dir()] or [{"RUN": {"pass": False}}]
        p0 = R / name / "p0.exit"
        runs[0]["P0"] = {"pass": p0.exists() and p0.read_text().strip() == "0"}
        self.checks, self.failed, self.not_run, self.unsteady = {}, set(), set(), {}
        for c in {c for r in runs for c in r}:
            ran = [r[c] for r in runs if c in r and not r[c].get("not_run")]
            good, bad = [x for x in ran if x["pass"]], [x for x in ran if not x["pass"]]
            self.checks[c] = (good or bad or [r[c] for r in runs if c in r])[-1]
            if not ran: self.not_run.add(c)
            elif not good: self.failed.add(c)
            elif bad: self.unsteady[c] = bad[0]
        self.known = {c: x["known"] for c, x in self.checks.items() if x.get("known")}
    def passes(self, c): return c in self.checks and c not in self.failed and c not in self.not_run
    def note(self, c): return self.checks.get(c, {}).get("note") or ""

base, head = Side("base"), Side("head")
what = lambda c: WHAT.get(c) or next((s.checks[c]["what"] for s in (head, base) if s.checks.get(c, {}).get("what")), "")
# A fault already in the SDK that a check allows. A PR that brings one back counts as breaking the check.
back = {c for c in head.known if c not in base.known and base.passes(c)}
# A check that couldn't run (no second user, no write access) is neither a pass nor the PR's fault.
# Nor is one that's missing from a side because its app didn't start or its test run didn't finish.
new = order({c for c in head.failed if base.passes(c)} | back)
fixed = order({c for c in base.failed if head.passes(c)} | {c for c in base.known if c not in head.known and head.passes(c)})
unsure = order((head.failed ^ base.failed) - set(new) - set(fixed))
both, still, skipped = order(head.failed & base.failed), order(set(head.known) & set(base.known)), order(base.not_run | head.not_run)

lines = ["## Sign-in check (advisory)", ""]
if new:
    lines += [f"**This PR breaks {len(new)} check(s) that pass on its base:**", ""]
    for c in new:
        note = head.known[c] if c in back else head.note(c)
        lines.append(f"- {c}: {what(c)}" + (f" ({note})" if note else ""))
else:
    lines += ["No check that passes on the base fails on this PR."]
if both:  lines += ["", "Already failing on the base too: " + ", ".join(both)]
untested = [name for s, name in ((head, "the PR"), (base, "its base")) if s.failed & {"START", "RUN"}]
if untested: lines += ["", f"**The sign-in tests didn't run to the end on {' or '.join(untested)}, so this isn't a full result.**"]
if fixed: lines += ["", "Fixed by this PR: " + ", ".join(fixed)]
if still: lines += ["", "Known SDK fault, there before this PR:", ""] + [f"- {c}: {head.known[c]}" for c in still]
if head.unsteady or base.unsteady:
    lines += ["", "Unsteady: failed once and passed once on the same code, so not counted against this PR:", ""]
    for s, name in ((head, "the PR"), (base, "its base")):
        lines += [f"- {c} on {name}: {s.unsteady[c].get('note') or what(c)}" for c in order(s.unsteady)]
if unsure: lines += ["", "Failed on one side and couldn't run on the other, so check by hand: " + ", ".join(unsure)]
if skipped:
    lines += ["", f"**Not run: {', '.join(skipped)}. These are not passes.**", ""]
    for c in skipped:
        s, name = (head, "the PR") if c in head.not_run else (base, "its base")
        lines.append(f"- {c} on {name}: {s.note(c)}")
lines += ["", "Logs are in the `signin-results` artifact. This repo is public, so screenshots aren't kept."]
text = "\n".join(lines) + "\n"
if os.environ.get("GITHUB_STEP_SUMMARY"):
    with open(os.environ["GITHUB_STEP_SUMMARY"], "a") as f: f.write(text)
print(text)
if skipped: print(f"::warning title=Sign-in check::Not run: {', '.join(skipped)}. See the job summary")
if untested: print(f"::warning title=Sign-in check::The sign-in tests didn't run to the end on {' or '.join(untested)}. See the job summary")
for c in order(set(head.unsteady) | set(base.unsteady)): print(f"::notice title=Sign-in check::{c} failed once and passed once on the same code, so it isn't counted")
for c in new: print(f"::warning title=Sign-in check::This PR breaks {c}, which passes on its base")
