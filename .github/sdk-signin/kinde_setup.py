#!/usr/bin/env python3
"""Kinde test business helper. Never prints a secret.
  kinde_setup.py user    create the calibration test user (once) and record it in secrets/kinde.env
  kinde_setup.py second  create organisation B and User 2, who is only in it, for P10 and P11 (once)
  kinde_setup.py access  list the Management API scopes P10's set-up and P11 need, and which are missing
  kinde_setup.py token   write a read-only Management API token to secrets/mgmt.env for the playground
"""
import json, os, secrets as rnd, subprocess, sys, urllib.error, urllib.parse, urllib.request
from pathlib import Path
SEC = Path(__file__).resolve().parent.parent / "secrets"
ENV = SEC / "kinde.env"
READ = ("read:users read:organizations read:applications read:roles read:permissions read:environments "
        "read:environment_feature_flags read:businesses read:timezones read:industries read:properties "
        "read:property_categories read:apis read:webhooks read:subscribers")

# What P11 changes in Kinde during a run. Only the test runner uses these; the playground's token stays read-only.
LIVE = ("read:environment_feature_flags create:feature_flags delete:feature_flags update:organization_feature_flags "
        "read:permissions create:permissions delete:permissions read:roles create:roles delete:roles "
        "create:organization_user_permissions delete:organization_user_permissions "
        "create:organization_user_roles delete:organization_user_roles")
SECOND = "read:organizations create:organizations read:users create:users update:user_passwords"
ORG_B = "SDK test organisation B"

def env():
    return dict(l.split("=", 1) for l in ENV.read_text().splitlines() if "=" in l and not l.startswith("#"))

def write(path, text):
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as f: f.write(text)

def call(url, data=None, method="GET", headers=None):
    req = urllib.request.Request(url, data=data, method=method, headers={"Accept": "application/json", "User-Agent": "calibration", **(headers or {})})
    try:
        with urllib.request.urlopen(req, timeout=30) as r: return r.status, json.loads(r.read() or b"{}")
    except urllib.error.HTTPError as e: return e.code, {"error_body": e.read()[:400].decode("utf8", "replace")}

def token(scope):
    e = env()
    body = {"grant_type": "client_credentials", "client_id": e["CAL_M2M_CLIENT_ID"], "client_secret": e["CAL_M2M_CLIENT_SECRET"],
            "audience": e["KINDE_DOMAIN"] + "/api", "scope": scope}
    st, j = call(e["KINDE_DOMAIN"] + "/oauth2/token", urllib.parse.urlencode(body).encode(), "POST", {"Content-Type": "application/x-www-form-urlencoded"})
    if st != 200: raise SystemExit(f"M2M token refused: HTTP {st} {j}")
    return j["access_token"], j.get("scope", ""), j.get("expires_in")

def create_user(e, H, given, email, org=None):
    pw = "Cal-" + rnd.token_urlsafe(18) + "9!"
    h = subprocess.run(["docker", "run", "--rm", "-i", "kinde-cal-php84", "php", "-r", "echo password_hash(stream_get_contents(STDIN), PASSWORD_BCRYPT);"],
                       input=pw, text=True, capture_output=True, check=True).stdout.strip().replace("$2y$", "$2b$", 1)
    body = {"profile": {"given_name": given, "family_name": "Tester"},
            "identities": [{"type": "email", "is_verified": True, "details": {"email": email}}]}
    if org: body["organization_code"] = org
    st, j = call(e["KINDE_DOMAIN"] + "/api/v1/user", json.dumps(body).encode(), "POST", H)
    if st not in (200, 201) or not j.get("id"): raise SystemExit(f"create user: HTTP {st} {j}")
    st2, j2 = call(f"{e['KINDE_DOMAIN']}/api/v1/users/{j['id']}/password", json.dumps({"hashed_password": h, "hashing_method": "bcrypt"}).encode(), "PUT", H)
    if st2 not in (200, 201, 204): raise SystemExit(f"set password: HTTP {st2} {j2}")
    return j["id"], pw

def missing():
    out = []
    for s in sorted(set((LIVE + " " + SECOND).split())):
        try: token(s)
        except SystemExit: out.append(s)
    return out

cmd = sys.argv[1]
if cmd == "token":
    t, sc, exp = token(READ)
    write(SEC / "mgmt.env", f"KINDE_MANAGEMENT_ACCESS_TOKEN={t}\n")
    print(f"read-only token written, {len(sc.split())} scopes, expires in {exp}s, write scopes: {[s for s in sc.split() if not s.startswith('read:')] or 'none'}")
elif cmd == "user":
    e = env()
    if e.get("CAL_TEST_EMAIL"): raise SystemExit("test user already recorded")
    t, sc, _ = token("create:users update:user_passwords read:users")
    H = {"Authorization": "Bearer " + t, "Content-Type": "application/json"}
    email = "sdk-calibration@example.com"
    _, pw = create_user(e, H, "Calibration", email)
    write(ENV, ENV.read_text().rstrip() + f"\nCAL_TEST_EMAIL={email}\nCAL_TEST_PASSWORD={pw}\n")
    print(f"test user {email} created and password set")
elif cmd == "second":
    e = env()
    if e.get("CAL_TEST2_EMAIL"): raise SystemExit("User 2 already recorded")
    t, _, _ = token(SECOND)
    H = {"Authorization": "Bearer " + t, "Content-Type": "application/json"}
    api = e["KINDE_DOMAIN"] + "/api/v1/"
    orgs = {o["name"]: o["code"] for o in call(api + "organizations?page_size=100", headers=H)[1].get("organizations") or []}
    org = orgs.get(ORG_B)
    if not org:
        st, j = call(api + "organization", json.dumps({"name": ORG_B}).encode(), "POST", H)
        org = (j.get("organization") or {}).get("code")
        if st not in (200, 201) or not org: raise SystemExit(f"create organisation: HTTP {st} {j}")
    email = "sdk-calibration-2@example.com"
    uid, pw = create_user(e, H, "Second", email, org)
    write(ENV, ENV.read_text().rstrip() + f"\nCAL_TEST2_EMAIL={email}\nCAL_TEST2_PASSWORD={pw}\n")
    got = (call(api + "users?expand=organizations&email=" + urllib.parse.quote(email), headers=H)[1].get("users") or [{}])[0].get("organizations")
    print(f"User 2 {email} created; only in organisation B: {'yes' if got == [org] else f'NO, in {len(got or [])}: fix this in Kinde before using P10'}")
elif cmd == "access":
    m = missing()
    print("missing scopes:\n  " + "\n  ".join(m) if m else "every scope P10's set-up and P11 need is there")
    sys.exit(1 if m else 0)
