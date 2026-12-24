#!/usr/bin/env bash
# Runs the kinde-php-sdk Laravel playground for one commit, on http://127.0.0.1:8000 only.
#   playground.sh up <worktree-dir>     start it (stops any running one first)
#   playground.sh down                  stop it
#   playground.sh logs                  show its log
#   playground.sh watch                 until the app stops: list its calls out that stay open 6 seconds or more
# CHECK_PAGE=1 adds the sign-in tests' own page, /sdk-live-check (check-page/), without changing the worktree.
# Kinde credentials come from secrets/kinde.env (never committed, never printed).
# The port is bound to 127.0.0.1, so nothing is reachable from outside this machine.
set -euo pipefail
KIT="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(dirname "$KIT")"
NAME=kinde-cal-playground
IMAGE=kinde-cal-php84

cmd="${1:-}"
case "$cmd" in
  down) docker rm -f "$NAME" >/dev/null 2>&1 || true; exit 0 ;;
  logs) docker logs "$NAME" 2>&1 | tail -n "${2:-80}"; exit 0 ;;
  watch)   # run it beside the tests. States, ports and times only, no addresses. In hex: 01BB is 443, 0035 is 53.
    { docker exec "$NAME" sh -c 'while :; do date -u "+NOW %s %H:%M:%S"; cat /proc/net/tcp /proc/net/tcp6 /proc/net/udp; sleep 2; done' 2>/dev/null || true; } | awk '
      BEGIN { st["01"]="connected, waiting"; st["02"]="connecting"; st["08"]="closed by the other end"; port["01BB"]="Kinde (443)"; port["0035"]="DNS (53)" }
      $1 == "NOW" { now = $2; clock = $3; next }
      { n = split($3, r, ":"); if (!(($4 in st) && (r[n] in port))) next
        k = $2 " " $3   # one connection
        if (k in last && now - last[k] > 5) { show(k); delete first[k] }   # the port was used again later
        if (!(k in first)) { first[k] = now; to[k] = port[r[n]]; how[k] = ""; was[k] = "" }
        if ($4 != was[k]) { how[k] = how[k] (how[k] ? ", then " : "") st[$4] " from " clock; was[k] = $4 }
        last[k] = now }
      function show(k) { if (last[k] - first[k] >= 6) { print "app to " to[k] ", open " last[k] - first[k] "s: " how[k] " UTC"; any = 1 } }
      END { for (k in first) show(k); if (!any) print "no call out stayed open for 6s" }'
    exit 0 ;;
  up) ;;
  *) echo "usage: $0 up <worktree> | down | logs | watch" >&2; exit 2 ;;
esac

WT="$(cd "${2:?worktree dir}" && pwd)"
ENVF="$ROOT/secrets/kinde.env"
[ -f "$ENVF" ] || { echo "missing $ENVF" >&2; exit 3; }
docker image inspect "$IMAGE" >/dev/null 2>&1 || docker build --load -q -t "$IMAGE" -f "$KIT/Dockerfile.php84" "$KIT" >/dev/null
docker rm -f "$NAME" >/dev/null 2>&1 || true

# A fresh read-only Management API token for P6; the M2M secret never enters the container.
RUNENV="$ROOT/secrets/playground.env"
( umask 077; grep -E "^KINDE_[A-Z_]+=" "$ENVF" > "$RUNENV" )
if grep -q "^CAL_M2M_CLIENT_ID=" "$ENVF"; then
  python3 "$KIT/kinde_setup.py" token >/dev/null && cat "$ROOT/secrets/mgmt.env" >> "$RUNENV"
fi

# The tests' page: a copy of this commit's routes plus one more, mounted over the original in the container only.
EXTRA=()
if [ "${CHECK_PAGE:-}" = 1 ]; then
  ROUTES="$ROOT/work/check-page-routes.php"
  mkdir -p "$ROOT/work"
  cp "$WT/playground/laravel/routes/web.php" "$ROUTES"
  printf '\nrequire "/check-page/live-check.php";\n' >> "$ROUTES"
  EXTRA=(-v "$KIT/check-page":/check-page:ro -v "$ROUTES":/sdk/playground/laravel/routes/web.php:ro)
fi

# The container gets the env file read-only; vendor/ and storage live in
# the worktree's own playground folder, so each commit gets its own install.
docker run -d --name "$NAME" -p 127.0.0.1:8000:8000 \
  -v "$WT":/sdk -v "$RUNENV":/run/kinde.env:ro \
  -v kinde-cal-composer-cache:/root/.composer/cache \
  ${EXTRA[@]+"${EXTRA[@]}"} \
  "$IMAGE" bash -lc '
    set -e
    cd /sdk/playground/laravel
    cp .env.example .env
    # Local-only settings: file sessions and cache, no queue worker, http on 127.0.0.1
    {
      echo "APP_URL=http://127.0.0.1:8000"
      echo "SESSION_DRIVER=file"
      echo "CACHE_STORE=file"
      echo "QUEUE_CONNECTION=sync"
      echo "KINDE_REDIRECT_URI=http://127.0.0.1:8000/auth/callback"
      echo "KINDE_LOGOUT_REDIRECT_URI=http://127.0.0.1:8000"
      echo "KINDE_PROTOCOL=http"
      grep -E "^KINDE_[A-Z_]+=" /run/kinde.env
    } >> .env
    composer install --no-progress --prefer-dist -q
    mkdir -p database && touch database/database.sqlite
    php artisan migrate --force -q || true
    php artisan config:clear -q || true
    echo PLAYGROUND_READY
    exec php artisan serve --host=0.0.0.0 --port=8000
  ' >/dev/null

# Six minutes to install. Once the server starts, one more to answer: a PR can leave it running but broken.
end=$((SECONDS + 360)) served=
while [ $SECONDS -lt $end ]; do
  if docker logs "$NAME" 2>&1 | grep PLAYGROUND_READY >/dev/null; then
    [ -n "$served" ] || { served=1; end=$((SECONDS + 60)); }
    if curl -fsS --max-time 20 -o /dev/null http://127.0.0.1:8000/; then
      echo "playground up at http://127.0.0.1:8000 ($(git -C "$WT" rev-parse --short HEAD))"; exit 0
    fi
  fi
  if [ "$(docker inspect -f '{{.State.Running}}' "$NAME" 2>/dev/null)" != "true" ]; then
    echo "playground failed to start:" >&2; docker logs "$NAME" 2>&1 | tail -40 >&2; exit 4
  fi
  sleep 2
done
echo "playground $([ -n "$served" ] && echo "started but its home page didn't load within a minute" || echo "didn't finish installing in 6 minutes")" >&2; docker logs "$NAME" 2>&1 | tail -40 >&2; exit 5
