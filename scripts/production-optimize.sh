#!/bin/bash
# Run on server as the Plesk site user (not root) after deploy.
set -euo pipefail

BE="${BE:-/var/www/vhosts/frizerino.com/api.frizerino.com}"
PHP="${PHP:-/opt/plesk/php/8.2/bin/php}"

cd "$BE"
[ -x "$PHP" ] || PHP="php"

artisan() {
  "$PHP" artisan "$@"
}

artisan config:clear
artisan cache:clear

set -a
# shellcheck disable=SC1091
source .env
set +a

artisan config:cache
artisan route:cache
artisan view:cache

LEN=$("$PHP" -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo strlen((string) config("app.key"));')
if [ "${LEN:-0}" -lt 10 ]; then
  echo "ERROR: APP_KEY missing after config:cache (len=${LEN})" >&2
  rm -f bootstrap/cache/config.php
  artisan config:clear
  exit 1
fi

if [ -L public/storage ]; then
  echo "storage link OK ($(readlink public/storage))"
elif [ -e public/storage ]; then
  echo "WARNING: public/storage exists and is not a symlink. Images will 404 until it is replaced with storage:link." >&2
else
  artisan storage:link
  echo "storage link created"
fi

echo "Production optimize OK (app.key length=${LEN})"