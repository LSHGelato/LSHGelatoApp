#!/usr/bin/env bash
set -euo pipefail
TS=$(date +%F_%H%M%S)
OUT="$HOME/db_backups/gelato_$TS.sql.gz"
mkdir -p "$HOME/db_backups"
mysqldump --single-transaction --routines --triggers \
  -u "$MYSQL_USER" -p"$MYSQL_PASS" "$MYSQL_DB" | gzip > "$OUT"
# keep 7 most recent
ls -1t "$HOME/db_backups"/gelato_*.sql.gz | tail -n +8 | xargs -r rm -f
