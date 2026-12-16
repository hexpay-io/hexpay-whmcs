#!/usr/bin/env bash
# Runs the test suite on PHP 8.1 and 8.4 in Docker (official php images + bcmath),
# and lints the entry files on PHP 7.4 to make sure they never break an old WHMCS.
# Usage: bin/test-docker.sh [8.1 8.4 ...]
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
VERSIONS=("$@")
[ ${#VERSIONS[@]} -eq 0 ] && VERSIONS=(8.1 8.4)

ENTRY_FILES="modules/gateways/hexpay.php modules/gateways/callback/hexpay.php includes/hooks/hexpay.php modules/gateways/hexpay/bootstrap.php modules/gateways/hexpay/version.php"

echo "== PHP 7.4: entry files lint"
docker run --rm -v "$ROOT":/app -w /app php:7.4-cli sh -c "for f in $ENTRY_FILES; do php -l \$f || exit 1; done"

if [ ! -f "$ROOT/vendor/autoload.php" ]; then
  echo "== composer install"
  docker run --rm -v "$ROOT":/app -w /app composer:2 install --no-interaction --ignore-platform-req=ext-bcmath
fi

for v in "${VERSIONS[@]}"; do
  echo "== PHP $v: phpunit"
  docker run --rm -v "$ROOT":/app -w /app "php:$v-cli" sh -c \
    "docker-php-ext-install bcmath >/dev/null 2>&1 && php -v | head -1 && vendor/bin/phpunit --no-progress"
done
