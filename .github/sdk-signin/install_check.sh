#!/usr/bin/env bash
# P0: the package installs with Composer and its main classes autoload, as an app that requires it would see.
#   install_check.sh <commit>     exit 0 = pass. The commit's files (git archive, no playground) go into the
#   playground image on stdin; nothing is mounted from the host except the Composer cache.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
git -C "$ROOT/sdk" archive --format=tar "${1:?commit}" -- . ':!playground' |
docker run --rm -i -v kinde-cal-composer-cache:/root/.composer/cache kinde-cal-php84 bash -c '
  set -e; mkdir -p /pkg /app && tar -x -C /pkg && cd /app
  cat > composer.json <<J
{"repositories":[{"type":"path","url":"/pkg","options":{"symlink":false}}],
 "require":{"kinde-oss/kinde-auth-php":"*"}}
J
  composer install --no-interaction --no-progress --no-dev -q 2>&1 | tail -15
  php -r "require \"vendor/autoload.php\";
    foreach ([\"Kinde\\\\KindeSDK\\\\KindeClientSDK\", \"Kinde\\\\KindeSDK\\\\KindeManagementClient\", \"Kinde\\\\KindeSDK\\\\Webhooks\\\\WebhookEventType\"] as \$c)
      if (!class_exists(\$c)) { fwrite(STDERR, \"P0 FAIL: \$c does not autoload\n\"); exit(1); }
    echo \"P0 PASS: installs and autoloads\n\";"
'
