#!/bin/bash
set -euo pipefail
BE="/var/www/vhosts/frizerino.com/api.frizerino.com"
cd "$BE"

if [ -L public/storage ]; then
  echo "already_symlink=$(readlink public/storage)"
else
  if [ -d public/storage ]; then
    count=$(find public/storage -mindepth 1 | wc -l)
    echo "public_storage_entries=$count"
    if [ "$count" -ne 0 ]; then
      echo "public/storage is not empty; refusing to replace" >&2
      exit 1
    fi
    rmdir public/storage
  fi
  su - frizerino.com_eb5r1y7whut -s /bin/bash -c "cd '$BE' && /opt/plesk/php/8.2/bin/php artisan storage:link"
fi

ls -ld public/storage
ls -la public/storage/salons/5
