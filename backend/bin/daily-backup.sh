#!/bin/bash
# Daily database backup for shared hosting (hPanel cron, see DEPLOYMENT.md section 8):
#   bash <internal>/bin/daily-backup.sh
# Writes ~/backups/iti-erp/iti-erp-YYYY-MM-DD.sql.gz and keeps 30 days. The database login is read from
# ~/.my.cnf (mode 600); if that file is missing it is created once from the live .env, so no password
# ever appears in the cron line or its output.
set -euo pipefail
umask 077
ENV_FILE="$(cd "$(dirname "$0")/.." && pwd)/.env"
val() { sed -n "s/^$1=//p" "$ENV_FILE" | tail -n 1; }
DB_NAME="$(val DB_NAME)"
[ -n "$DB_NAME" ] || { echo "backup: DB_NAME missing in .env" >&2; exit 1; }
if [ ! -s "$HOME/.my.cnf" ]; then
  [ -n "$(val DB_PASSWORD)" ] || { echo "backup: DB_PASSWORD missing in .env" >&2; exit 1; }
  printf '[client]\nuser=%s\npassword="%s"\n' "$(val DB_USER)" "$(val DB_PASSWORD)" > "$HOME/.my.cnf"
fi
DIR="$HOME/backups/iti-erp"
OUT="$DIR/iti-erp-$(date +%F).sql.gz"
mkdir -p "$DIR"
mysqldump --defaults-extra-file="$HOME/.my.cnf" --single-transaction --routines --triggers --no-tablespaces "$DB_NAME" \
  | gzip > "$OUT.part"
mv "$OUT.part" "$OUT"
# Write a checksum beside the dump so a downloaded copy can be verified before a restore.
if command -v sha256sum >/dev/null 2>&1; then
  (cd "$DIR" && sha256sum "$(basename "$OUT")" > "$(basename "$OUT").sha256")
fi
find "$DIR" -name 'iti-erp-*.sql.gz*' -mtime +30 -delete
echo "backup: $OUT $(wc -c < "$OUT") bytes"
