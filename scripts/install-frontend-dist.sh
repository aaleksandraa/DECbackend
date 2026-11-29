#!/bin/bash
set -euo pipefail
SRC=/tmp/fe-dist
DST=/var/www/vhosts/frizerino.com/httpdocs/dist
rm -rf "$SRC"
mkdir -p "$SRC"
tar -xzf /tmp/frizerino-frontend-dist.tgz -C "$SRC"
cp -a "$SRC/index.html" "$SRC/widget.js" "$SRC/robots.txt" "$SRC/manifest.json" "$DST/"
mkdir -p "$DST/assets"
cp -a "$SRC/assets/." "$DST/assets/"
chown -R frizerino.com_eb5r1y7whut:psaserv "$DST"
rm -rf "$SRC" /tmp/frizerino-frontend-dist.tgz
grep -o 'assets/index-[^"]*' "$DST/index.html"
