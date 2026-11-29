# Deploy mobilnog backend-a preko SSH (Plesk)

Server: **root@mail.frizerino.com** (hostname `mail.wizionar.com`)  
API root: `/var/www/vhosts/frizerino.com/api.frizerino.com`  
PHP: `/opt/plesk/php/8.2/bin/php`  
Plesk korisnik: `frizerino.com_eb5r1y7whut`  
Git remote: `https://github.com/aaleksandraa/DECbackend.git`

---

## Šta još nije na produkciji (provjereno)

- Mobilna sesija u `AuthController` (`createMobileAccessToken`) — **nije deployano**
- Supervisor queue `frizerino-queue` — **ne radi** (`ERROR (no such process)`)
- Migracije `device_tokens` — **već primijenjene** (OK)

Bez queue workera **push notifikacije neće stizati**, čak i kad app radi.

---

## Korak 0 — Tvoj računar (prije SSH)

U folderu `backend/` commitaj i pushaj promjene za mobilni auth + Sanctum na GitHub:

```powershell
cd C:\Users\aleks\Desktop\Projekti\frizerino-test-2026\backend
git status
git add app/Http/Controllers/Api/AuthController.php config/sanctum.php .env.example
git add app/Services/PushNotificationService.php app/Http/Controllers/Api/DeviceTokenController.php
git add app/Jobs/SendPushNotification.php routes/console.php tests/Feature/PushNotificationTest.php
# + ostale fajlove koje želiš na produkciji
git commit -m "feat: mobilna sesija i push API"
git push origin main
```

Ako ne želiš sve lokalne izmjene, pushaj samo ono što treba za mobile (Auth + sanctum + push).

---

## Korak 1 — SSH na server

```powershell
ssh root@mail.frizerino.com
```

---

## Korak 2 — Povuci kod (kao site user)

```bash
cd /var/www/vhosts/frizerino.com/api.frizerino.com
sudo -u frizerino.com_eb5r1y7whut git fetch origin
sudo -u frizerino.com_eb5r1y7whut git status
```

Ako server ima lokalne izmjene koje se bore s `pull`:

```bash
# samo ako znaš da server nema važnih ručnih editova:
sudo -u frizerino.com_eb5r1y7whut git stash push -m "pre-mobile-deploy"
sudo -u frizerino.com_eb5r1y7whut git pull origin main
```

---

## Korak 3 — `.env` (jednom, ručno)

```bash
nano /var/www/vhosts/frizerino.com/api.frizerino.com/.env
```

Dodaj ili provjeri:

```env
PUSH_NOTIFICATIONS_ENABLED=true
SANCTUM_WEB_TOKEN_EXPIRATION_MINUTES=10080
```

**Ne postavljaj** `SANCTUM_EXPIRATION=` (ostavi nepostojeće ili zakomentirano) — mobilni tokeni ne smiju globalno isticati nakon 7 dana.

`FIREBASE_CREDENTIALS` **nije potreban** za Expo push (Android app).

---

## Korak 4 — Migracije i cache

```bash
cd /var/www/vhosts/frizerino.com/api.frizerino.com
sudo -u frizerino.com_eb5r1y7whut bash scripts/production-optimize.sh
```

Ako `production-optimize.sh` ne postoji na serveru nakon pull-a:

```bash
sudo -u frizerino.com_eb5r1y7whut /opt/plesk/php/8.2/bin/php artisan migrate --force
sudo -u frizerino.com_eb5r1y7whut /opt/plesk/php/8.2/bin/php artisan config:cache
sudo -u frizerino.com_eb5r1y7whut /opt/plesk/php/8.2/bin/php artisan route:cache
```

---

## Korak 5 — Queue worker (root, obavezno za push)

```bash
# ako conf još nije instaliran:
cp /var/www/vhosts/frizerino.com/api.frizerino.com/scripts/frizerino-queue.supervisor.conf /etc/supervisor/conf.d/frizerino-queue.conf
supervisorctl reread && supervisorctl update frizerino-queue && supervisorctl start frizerino-queue
supervisorctl status frizerino-queue
```

U API rootu:

```bash
cd /var/www/vhosts/frizerino.com/api.frizerino.com
sudo -u frizerino.com_eb5r1y7whut /opt/plesk/php/8.2/bin/php artisan queue:restart
```

Očekivano: `frizerino-queue RUNNING`

---

## Korak 6 — Cron / scheduler (podsjetnici 08:00 i 18:00)

```bash
bash /var/www/vhosts/frizerino.com/api.frizerino.com/scripts/install-frizerino-cron.sh
```

Ili provjeri:

```bash
crontab -u frizerino.com_eb5r1y7whut -l | grep schedule:run
```

---

## Korak 7 — Provjera

```bash
cd /var/www/vhosts/frizerino.com/api.frizerino.com
sudo -u frizerino.com_eb5r1y7whut /opt/plesk/php/8.2/bin/php artisan appointments:send-reminders --dry-run
grep -c createMobileAccessToken app/Http/Controllers/Api/AuthController.php
# mora biti > 0 nakon deploya
```

Sa telefona: login u APK → u bazi treba red u `device_tokens`.

---

## Jedna sesija (copy-paste redoslijed)

```bash
ssh root@mail.frizerino.com
cd /var/www/vhosts/frizerino.com/api.frizerino.com
sudo -u frizerino.com_eb5r1y7whut git pull origin main
# uredi .env ako treba
sudo -u frizerino.com_eb5r1y7whut bash scripts/production-optimize.sh
supervisorctl restart frizerino-queue || (supervisorctl reread && supervisorctl update frizerino-queue && supervisorctl start frizerino-queue)
sudo -u frizerino.com_eb5r1y7whut /opt/plesk/php/8.2/bin/php artisan queue:restart
sudo -u frizerino.com_eb5r1y7whut /opt/plesk/php/8.2/bin/php artisan appointments:send-reminders --dry-run
```

---

## Mobilna app (nije na serveru)

Android APK, Firebase i Expo FCM rade lokalno / na Expo — vidi `mobile/FIREBASE_UPUTSTVO.md`. Backend samo prima API pozive na `https://api.frizerino.com/api/v1`.