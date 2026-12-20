#!/usr/bin/env bash
# Builds an upload package for Hostinger shared hosting (see DEPLOYMENT.md, section 8).
# Usage: bash deploy/hostinger/make-package.sh <output-dir> https://api.your-domain.tld
# The package holds the production frontend build and the backend only: no tests, no dummy-data loader,
# no node_modules and no .env. The output directory must not exist yet.
#
# Layout (both folders are siblings; the backend is outside the main web root):
#   public_html/        frontend build + .htaccess
#   api/                backend code, bin/, vendor/, .env (outside the API document root)
#   api/public/         API subdomain document root: index.php + .htaccess
set -euo pipefail

OUT="${1:?usage: make-package.sh <output-dir> <api-origin>}"
API_ORIGIN="${2:?usage: make-package.sh <output-dir> <api-origin>}"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
HERE="$ROOT/deploy/hostinger"

[[ "$API_ORIGIN" =~ ^https://[a-z0-9.-]+$ ]] || { echo "API origin must look like https://api.example.in" >&2; exit 2; }
[[ -e "$OUT" ]] && { echo "$OUT already exists; choose a new folder." >&2; exit 2; }

mkdir -p "$OUT/public_html" "$OUT/api/public" "$OUT/api/database"
# Absolute paths from here on: the frontend build runs from frontend/, where a relative OUT would point elsewhere.
OUT="$(cd "$OUT" && pwd)"; WEB="$OUT/public_html"; API="$OUT/api"

(cd "$ROOT/frontend" && VITE_API_BASE_URL="$API_ORIGIN" npx vite build --outDir "$WEB" --emptyOutDir false --logLevel warn)

cp -r "$ROOT/backend/src" "$ROOT/backend/routes" "$ROOT/backend/bin" "$ROOT/backend/templates" "$API/"
cp "$ROOT/backend/public/index.php" "$API/public/index.php"
cp "$ROOT/backend/database/schema.sql" "$ROOT/backend/database/baseline.sql" "$API/database/"
cp -r "$ROOT/backend/database/migrations" "$API/database/"
cp "$ROOT/backend/.env.example" "$API/.env.example"
# Composer dependencies (PHPMailer) are needed for SMTP; shared hosting has no build step.
if [ ! -f "$ROOT/backend/composer.lock" ]; then
  echo "backend/composer.lock is missing; it is tracked in git. Restore it before building the package." >&2
  exit 1
fi
cp "$ROOT/backend/composer.json" "$ROOT/backend/composer.lock" "$API/"
if [ -d "$ROOT/backend/vendor" ]; then
  cp -r "$ROOT/backend/vendor" "$API/vendor"
else
  if ! command -v composer >/dev/null 2>&1; then
    echo "backend/vendor is missing and Composer is not installed; install dependencies before building the package." >&2
    exit 1
  fi
  echo "backend/vendor is missing locally; installing Composer dependencies into the package..."
  composer install --no-dev --no-interaction --no-progress --prefer-dist --working-dir="$API"
fi
if [ ! -f "$API/vendor/autoload.php" ]; then
  echo "Composer dependencies are missing from the package (vendor/autoload.php). Install them and rebuild." >&2
  exit 1
fi
[[ -d "$API/templates/emails" ]] || { echo "Email templates missing from package." >&2; exit 1; }

# The API origin is placed in the frontend Content-Security-Policy connect-src list.
sed "s#__API_ORIGIN__#${API_ORIGIN}#g" "$HERE/main.htaccess" > "$WEB/.htaccess"
cp "$HERE/api.htaccess" "$API/public/.htaccess"
# Second layer: if the subdomain document root is set to api/ instead of api/public, only public/index.php runs.
cp "$HERE/api-root.htaccess" "$API/.htaccess"
cp "$HERE/PACKAGE-README.txt" "$OUT/README.txt"
cp "$HERE/deploy-sync.php" "$API/deploy-sync.php"

# Nothing from development may slip in.
DEV_FILES="$(find "$OUT" \( -name '.env' -o -name '.env.*' ! -name '.env.example' -o -name 'router.php' -o -name '*.mjs' -o -name 'node_modules' -o -name 'tests' \) -print)"
if [ -n "$DEV_FILES" ]; then
  echo "Package contains a development file; aborting." >&2
  printf '%s\n' "$DEV_FILES" >&2
  exit 1
fi
# Manifest of every packaged file and its md5, read on the server by api/deploy-sync.php.
(cd "$OUT" && find public_html api -type f ! -path 'api/deploy-manifest.txt' | sed 's#^\./##' | sort | while read -r f; do echo "$(md5sum < "$f" | cut -d' ' -f1)  $f"; done) > "$API/deploy-manifest.txt"
echo "Package written to $OUT ($(wc -l < "$API/deploy-manifest.txt") files in the manifest)"
