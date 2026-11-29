#!/bin/bash
set -euo pipefail
CRON_USER="${CRON_USER:-frizerino.com_eb5r1y7whut}"
TMP="$(mktemp)"
cat >"$TMP" <<'EOF'
MAILTO=""
SHELL="/opt/psa/bin/chrootsh"
*	*	*	*	*	/opt/plesk/php/8.2/bin/php '/var/www/vhosts/frizerino.com/api.frizerino.com/artisan' 'schedule:run'
EOF
crontab -u "$CRON_USER" "$TMP"
rm -f "$TMP"
echo "Installed crontab for $CRON_USER:"
crontab -u "$CRON_USER" -l