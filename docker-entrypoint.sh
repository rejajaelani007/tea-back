#!/bin/sh
# Applies pending database migrations, then starts the API server.
# --isolated takes a cache lock (CACHE_STORE=database), so containers starting together do not migrate twice.
# DB_MIGRATE_URL may point to a session (direct) connection for DDL; otherwise the runtime DB_URL is used.
set -u
if [ "${SKIP_MIGRATIONS:-0}" != "1" ]; then
  if DB_URL="${DB_MIGRATE_URL:-${DB_URL:-}}" php artisan migrate --force --isolated --no-interaction; then
    echo "Migrasi database selesai."
  else
    # Keep serving: a failed migration is logged loudly instead of taking the whole API down.
    echo "PERINGATAN: migrasi database gagal. Jalankan 'php artisan migrate --force' secara manual." >&2
  fi
fi
exec frankenphp run --config /etc/caddy/Caddyfile
