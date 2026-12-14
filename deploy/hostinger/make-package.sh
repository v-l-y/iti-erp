#!/usr/bin/env bash
# Builds an upload package for Hostinger shared hosting (see DEPLOYMENT.md, section 8).
# Usage: bash deploy/hostinger/make-package.sh <output-dir> https://api.your-domain.tld
# The package holds the production frontend build and the backend only: no tests, no dummy-data loader,
# no node_modules and no .env. The output directory must not exist yet.
set -euo pipefail

OUT="${1:?usage: make-package.sh <output-dir> <api-origin>}"
API_ORIGIN="${2:?usage: make-package.sh <output-dir> <api-origin>}"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
HERE="$ROOT/deploy/hostinger"

[[ "$API_ORIGIN" =~ ^https://[a-z0-9.-]+$ ]] || { echo "API origin must look like https://api.example.in" >&2; exit 2; }
[[ -e "$OUT" ]] && { echo "$OUT already exists; choose a new folder." >&2; exit 2; }

WEB="$OUT/public_html"
API="$WEB/api/public"
INTERNAL="$API/internal"
mkdir -p "$INTERNAL/public" "$INTERNAL/database"
# Absolute paths from here on: the frontend build runs from frontend/, where a relative OUT would point elsewhere.
OUT="$(cd "$OUT" && pwd)"; WEB="$OUT/public_html"; API="$WEB/api/public"; INTERNAL="$API/internal"

(cd "$ROOT/frontend" && VITE_API_BASE_URL="$API_ORIGIN" npx vite build --outDir "$WEB" --emptyOutDir false --logLevel warn)

cp -r "$ROOT/backend/src" "$ROOT/backend/routes" "$ROOT/backend/bin" "$ROOT/backend/templates" "$INTERNAL/"
cp "$ROOT/backend/public/index.php" "$INTERNAL/public/index.php"
cp "$ROOT/backend/database/schema.sql" "$INTERNAL/database/schema.sql"
cp "$ROOT/backend/.env.example" "$INTERNAL/.env.example"
# Composer dependencies (PHPMailer) are needed for SMTP; shared hosting has no build step.
if [ ! -f "$ROOT/backend/composer.lock" ]; then
  echo "backend/composer.lock is missing; it is tracked in git. Restore it before building the package." >&2
  exit 1
fi
cp "$ROOT/backend/composer.json" "$ROOT/backend/composer.lock" "$INTERNAL/"
if [ -d "$ROOT/backend/vendor" ]; then
  cp -r "$ROOT/backend/vendor" "$INTERNAL/vendor"
else
  if ! command -v composer >/dev/null 2>&1; then
    echo "backend/vendor is missing and Composer is not installed; install dependencies before building the package." >&2
    exit 1
  fi
  echo "backend/vendor is missing locally; installing Composer dependencies into the package..."
  composer install --no-dev --no-interaction --no-progress --prefer-dist --working-dir="$INTERNAL"
fi
if [ ! -f "$INTERNAL/vendor/autoload.php" ]; then
  echo "Composer dependencies are missing from the package (vendor/autoload.php). Install them and rebuild." >&2
  exit 1
fi
[[ -d "$INTERNAL/templates/emails" ]] || { echo "Email templates missing from package." >&2; exit 1; }

cp "$HERE/main.htaccess" "$WEB/.htaccess"
cp "$HERE/api.htaccess" "$API/.htaccess"
cp "$HERE/api-root.htaccess" "$WEB/api/.htaccess"
cp "$HERE/api-index.php" "$API/index.php"
cp "$HERE/internal.htaccess" "$INTERNAL/.htaccess"
cp "$HERE/PACKAGE-README.txt" "$OUT/README.txt"
cp "$HERE/deploy-sync.php" "$INTERNAL/deploy-sync.php"

# Nothing from development may slip in.
DEV_FILES="$(find "$OUT" \( -name '.env' -o -name 'router.php' -o -name '*.mjs' -o -name 'node_modules' -o -name 'tests' \) -print)"
if [ -n "$DEV_FILES" ]; then
  echo "Package contains a development file; aborting." >&2
  printf '%s\n' "$DEV_FILES" >&2
  exit 1
fi
# Manifest of every packaged file and its md5, read on the server by internal/deploy-sync.php.
(cd "$WEB" && find . -type f | sed 's#^\./##' | sort | while read -r f; do echo "$(md5sum < "$f" | cut -d' ' -f1)  $f"; done) > "$OUT/deploy-manifest.txt"
mv "$OUT/deploy-manifest.txt" "$INTERNAL/deploy-manifest.txt"
echo "Package written to $OUT ($(wc -l < "$INTERNAL/deploy-manifest.txt") files in the manifest)"
