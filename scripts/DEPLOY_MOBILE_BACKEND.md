# Deploy backend-a za mobilnu app (sesija + push)

Pokreni na **produkcijskom serveru** kao Plesk site user (`frizerino.com_eb5r1y7whut`), u API rootu:

```
/var/www/vhosts/frizerino.com/api.frizerino.com
```

## 1. Prenesi kod

Ovisno kako deployaš (Git pull, Plesk Git, FTP):

- `app/Http/Controllers/Api/AuthController.php`
- `config/sanctum.php`
- push / device token fajlovi ako još nisu na serveru
- migracije `2026_06_29_*` ako nisu primijenjene

## 2. Env (jednom)

U `.env` na serveru:

```env
PUSH_NOTIFICATIONS_ENABLED=true
# Nemoj postavljati SANCTUM_EXPIRATION — mobilni token bez globalnog isteka
SANCTUM_WEB_TOKEN_EXPIRATION_MINUTES=10080
```

## 3. Migracije i cache

```bash
cd /var/www/vhosts/frizerino.com/api.frizerino.com
/opt/plesk/php/8.2/bin/php artisan migrate --force
bash scripts/production-optimize.sh
```

## 4. Queue i cron (mora raditi za push)

```bash
supervisorctl status frizerino-queue
# crontab mora imati schedule:run — vidi scripts/install-frizerino-cron.sh
```

## 5. Provjera

```bash
source .env 2>/dev/null || true
/opt/plesk/php/8.2/bin/php scripts/health-check.php
/opt/plesk/php/8.2/bin/php artisan appointments:send-reminders --dry-run
```

Očekivano: `push_notifications_enabled=1`, `device_tokens` tabela postoji.

## Lokalno (prije uploada)

```bash
php artisan test --filter=PushNotificationTest
```