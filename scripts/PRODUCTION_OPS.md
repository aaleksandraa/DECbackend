# Produkcija – cron, queue, cache

PHP verzija na serveru: **8.2** (`/opt/plesk/php/8.2/bin/php`) za API, cron i Supervisor queue worker.

## Nakon deploya

```bash
cd /var/www/vhosts/frizerino.com/api.frizerino.com
bash scripts/production-optimize.sh   # kao Plesk site user
```

## Cron (Laravel scheduler)

```bash
# root na serveru
bash /var/www/vhosts/frizerino.com/api.frizerino.com/scripts/install-frizerino-cron.sh
```

Ili ručno: `crontab -u frizerino.com_eb5r1y7whut -e` — linija iz `frizerino-plesk-crontab.txt` / `install-frizerino-cron.sh`.

## Queue (Supervisor)

Referentna konfiguracija: `frizerino-queue.supervisor.conf` → `/etc/supervisor/conf.d/frizerino-queue.conf`

```bash
supervisorctl reread && supervisorctl update frizerino-queue && supervisorctl restart frizerino-queue
php artisan queue:restart
```

## failed_jobs

Prije čišćenja (opcionalno arhivirati):

```bash
php artisan queue:failed > storage/backups/failed-jobs-$(date +%Y%m%d).txt
php artisan queue:flush --no-interaction
```

## Brza provjera

```bash
source .env
php scripts/health-check.php
```

### Mobilni push i podsjetnici (prije store release-a)

- `.env`: `PUSH_NOTIFICATIONS_ENABLED=true`
- Queue worker aktivan (push ide preko `SendPushNotification` joba)
- Cron: `* * * * * php artisan schedule:run` (podsjetnici 18:00 / 08:00 `Europe/Sarajevo`)
- Dry-run podsjetnika:

```bash
php artisan appointments:send-reminders --type=day_before --dry-run
php artisan appointments:send-reminders --type=same_day --dry-run
```

- Deploy backend promjena za mobilnu sesiju: `SANCTUM_EXPIRATION` ne postavljati (mobilni token bez globalnog isteka); web koristi `SANCTUM_WEB_TOKEN_EXPIRATION_MINUTES=10080`