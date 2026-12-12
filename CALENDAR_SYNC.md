# Calendar sync (Frizerino → Google / Apple)

Jednosmjerna sinhronizacija termina frizera u lični Google ili Apple kalendar.

## Šta radi

- **Google Calendar (OAuth push):** termini se kreiraju/ažuriraju/otkazuju skoro odmah u Google kalendaru frizera.
- **Apple / iOS (webcal ICS):** frizer se pretplati na staff ICS feed (`webcal://...`). Apple nema server API za pisanje događaja.
- **Outlook / Google pretplata:** isti ICS feed kao rezervni način (Google pretplata može kasniti satima).

## Google Cloud setup

1. Otvorite [Google Cloud Console](https://console.cloud.google.com/).
2. Kreirajte OAuth 2.0 Client ID (Web application).
3. Authorized redirect URI:

```text
https://YOUR_API_HOST/api/v1/public/calendar/google/callback
```

Za lokalni razvoj:

```text
http://localhost:8000/api/v1/public/calendar/google/callback
```

4. U `.env` dodajte:

```env
GOOGLE_CALENDAR_CLIENT_ID=
GOOGLE_CALENDAR_CLIENT_SECRET=
GOOGLE_CALENDAR_REDIRECT_URI="${APP_URL}/api/v1/public/calendar/google/callback"
```

5. OAuth consent screen treba uključiti scope:
   - `https://www.googleapis.com/auth/calendar.events`
   - `openid`, `email`, `profile`

6. Pokrenite migracije i queue workera:

```bash
php artisan migrate
php artisan queue:work
```

Bez queue workera sync jobovi neće ići u Google.

## API (staff / frizer)

| Method | Path | Opis |
|--------|------|------|
| GET | `/api/v1/staff/me/calendar/google/connect?response=json` | Vrati `auth_url` |
| GET | `/api/v1/public/calendar/google/callback` | OAuth callback |
| GET | `/api/v1/staff/me/calendar/google/status` | Status konekcije |
| POST | `/api/v1/staff/me/calendar/google/disconnect` | Odspoji (+ obriši evente) |
| POST | `/api/v1/staff/me/calendar/google/sync-now` | Backfill sada |
| GET | `/api/v1/staff/me/calendar-links` | ICS / webcal linkovi |
| GET | `/api/v1/public/calendar/staff/{token}.ics` | Public ICS feed |

## UI

- Web: Frizer → Podešavanja → termini / kalendari
- Mobile: Meni → Kalendar sync (Google/Apple)

## Privacy

Pri brisanju staff profila ili disconnectu, Google refresh/access tokeni se revoke-uju, lokalna mapiranja se brišu, a remote eventovi se pokušaju obrisati.
