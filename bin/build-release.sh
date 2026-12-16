#!/usr/bin/env bash
# Builds dist/hexpay-whmcs-<version>.zip: the files to unpack into the WHMCS root.
# Requires `composer install` first (for the bundled sodium_compat).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

VERSION="$(php -r 'echo require "modules/gateways/hexpay/version.php";')"
STAGE="$(mktemp -d)"
OUT="$ROOT/dist/hexpay-whmcs-$VERSION.zip"
trap 'rm -rf "$STAGE"' EXIT

if [ ! -d vendor/paragonie/sodium_compat ]; then
  echo "vendor/paragonie/sodium_compat missing: run composer install" >&2
  exit 1
fi

mkdir -p "$STAGE/modules/gateways/callback" "$STAGE/includes/hooks"
cp modules/gateways/hexpay.php "$STAGE/modules/gateways/"
cp modules/gateways/callback/hexpay.php "$STAGE/modules/gateways/callback/"
cp includes/hooks/hexpay.php "$STAGE/includes/hooks/"
rsync -a --exclude vendor --exclude .DS_Store modules/gateways/hexpay/ "$STAGE/modules/gateways/hexpay/"

# Bundle sodium_compat for servers without ext-sodium (only runtime files).
SC="$STAGE/modules/gateways/hexpay/vendor/sodium_compat"
mkdir -p "$SC"
cp -R vendor/paragonie/sodium_compat/{autoload.php,autoload-php7.php,LICENSE,src,lib} "$SC/" 2>/dev/null || \
  cp -R vendor/paragonie/sodium_compat/{autoload.php,LICENSE,src,lib} "$SC/"
[ -d vendor/paragonie/sodium_compat/namespaced ] && cp -R vendor/paragonie/sodium_compat/namespaced "$SC/"

cp README.md LICENSE "$STAGE/modules/gateways/hexpay/"

# Syntax check every PHP file that ships.
find "$STAGE" -name '*.php' -not -path '*/sodium_compat/*' -print0 | xargs -0 -n1 php -l >/dev/null

mkdir -p dist
rm -f "$OUT"
(cd "$STAGE" && zip -qr -X "$OUT" .)
echo "$OUT"
