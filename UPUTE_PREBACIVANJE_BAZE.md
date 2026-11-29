# Prilagodba baze novom kodu

Ove korake radi na kopiji produkcijske baze (lokalno ili na probe poddomeni). Živu bazu `frizerinodb` na `frizerino.com` ne dirati dok probe ne radi i dok prebacivanje nije posebno odobreno.

Prije svega uzeti backup te kopije (`pg_dump`). Ako nešto pođe po zlu, vraća se dump, ne živa baza.

## Redoslijed

1. Provjera da li je migracija za email već upisana.
2. `php artisan migrate`
3. Provjera praznih polja, bez upisa.
4. `php artisan appointments:audit-booking-safety`
5. `php artisan appointments:audit-booking-safety --fix` tek kad brojevi odgovaraju provjeri.

Naredbe se pokreću iz backend foldera, na mašini koja je spojena na tu kopiju baze.

## 1. Email obavijesti prije migrate

Migracija `2024_12_25_000000_add_email_notifications_enabled_to_salons` svim salonima uključi email obavijesti, pa i onima kojima su bile ugašene, ako taj red još nije u tabeli `migrations`.

```sql
SELECT migration, batch
FROM migrations
WHERE migration = '2024_12_25_000000_add_email_notifications_enabled_to_salons';

SELECT id, email_notifications_enabled
FROM salons;
```

Ako migracija nije u ledgeru, a neki salon ima `email_notifications_enabled = false`, zabilježiti te ID-eve prije `migrate` i poslije ih vratiti ako trebaju ostati ugašeni.

## 2. Migracije

```bash
php artisan migrate
```

Ovo dodaje šemu za novi kod. Ne kopira stare ID-eve usluga u postojeće termine.

Dodaje se, između ostalog:

- `appointments.service_ids` (prazan JSON) i `service_id` smije biti prazan
- `appointments.idempotency_key` i `appointments.review_request_sent_at`
- `salons.chatbot_enabled` i `salons.social_integrations_enabled`
- `staff.calendar_feed_token`
- tabele `device_tokens` i kolona `users.notification_preferences`
- trigram indeksi za pretragu

Ako kolona već postoji, većina ovih migracija je preskoči. Trigram indeks (`pg_trgm`) na serveru traži pravo za `CREATE EXTENSION`. Ako padne, pretraga i dalje radi preko `ILIKE`, samo bez tog indeksa.

Ručna migracija `appointments_no_overlap` nije dio `php artisan migrate`. Ne pokretati je u ovom koraku.

## 3. Provjera praznih polja

`appointments:audit-booking-safety` bez `--fix` ne ispiše koliko `service_ids` treba dopuniti. Taj broj se vidi ovim upitom:

```sql
SELECT
  count(*) FILTER (
    WHERE service_ids IS NULL OR service_ids::text IN ('[]', 'null')
  ) AS empty_service_ids,
  count(*) FILTER (
    WHERE booking_source IS NULL OR booking_source = ''
  ) AS blank_booking_source,
  count(*) FILTER (
    WHERE end_time IS NULL
  ) AS blank_end_time
FROM appointments
WHERE deleted_at IS NULL;
```

Očekivano na kopiji produkcije prije dopune: `empty_service_ids` je veliki broj (svi stari termini), `blank_booking_source` i `blank_end_time` su nula ili mali broj. Ako je `blank_end_time` veliki, `--fix` će ga puniti iz trajanja usluge samo tamo gdje trajanje postoji.

## 4. Audit, pa dopuna

```bash
php artisan appointments:audit-booking-safety
php artisan appointments:audit-booking-safety --fix
```

Prva naredba ne piše u bazu. Javi preklapanja aktivnih termina. Druga piše samo prazna polja:

- prazan `service_ids` postaje niz sa jednim brojem, kopija `service_id`
- prazan `booking_source` postaje vrijednost iz `source`, ili `legacy` ako ni toga nema
- prazan `end_time` se računa iz trajanja usluge

Ne dira termin koji već ima te vrijednosti. Ne spaja više usluga i ne briše duplikate.

Isti upis radi admin ruta `POST /booking-safety/backfill` uz `confirm=true`. Za ovaj prelazak koristiti Artisan naredbu.

Poslije `--fix` ponoviti SQL iz koraka 3. `empty_service_ids` među živim terminima (`deleted_at` prazan) treba pasti na nulu, osim reda koji nema ni `service_id`. Naredba obrisane termine ne vidi i ne dira.

## Šta ne pokretati

Ovo nije dio prilagodbe baze:

- `php artisan appointments:resolve-overlap-conflicts --apply` otkazuje noviji od dva preklapajuća termina
- `php artisan appointments:enable-overlap-constraint` uključuje zabranu preklapanja u PostgreSQL-u i stane dok preklapanja postoje
- `php artisan staff:activate-all` sve frizere stavlja na javno i aktivno

`staff:generate-slugs` puniti samo ako upit pokaže prazan slug. Na lokalnoj kopiji produkcije nijedan nije bio prazan.

```sql
SELECT id, name FROM staff WHERE slug IS NULL OR slug = '';
```

## Lokalna kopija, 28.11.2026.

Na bazi `frizerinosalon` odrađeno je ovo:

- `php artisan migrate` — ništa novo, šema je već bila primijenjena
- `php artisan appointments:audit-booking-safety` — bez upisa; 0 termina bez izračunljivog `end_time`; 1 aktivni preklop (frizer 3, 30.12.2025., termini 284 i 2271)
- `php artisan appointments:audit-booking-safety --fix` — upisao 0 redova

Svi živi termini već imaju `service_ids`, `booking_source` i `end_time`. Jedini prazan `service_ids` je termin 2242, a on je obrisan (`deleted_at` popunjen), pa ga naredba ne dira. Preklop nije otkazan. `staff:activate-all` i constraint nisu pokretani.
