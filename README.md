# whyme-api

WHY ME backend: REST API for the website and mobile apps, plus the Filament staff
console. Laravel modular monolith on MySQL. Architecture: `../docs/01-architecture.md`.

## Layout

| Path | What |
|---|---|
| `app/Modules/Platform` | Error format, idempotency, request IDs, locale, app-version gate, settings, feature flags, languages, audit log |
| `app/Modules/Identity` | Phone + OTP signup, login (new devices need a code), recovery, tokens per device, capabilities, staff accounts |
| `app/Filament` | Staff console (guard `admin`, TOTP MFA, roles and permissions) |
| `lang/en`, `lang/ig` | Server messages; Igbo falls back to English until reviewed |
| `api.json` | OpenAPI spec consumed by `whyme-apps` (`pnpm api:generate`) |

## First run (Laragon)

```bash
composer install
cp .env.example .env && php artisan key:generate
# create MySQL databases `whyme` and `whyme_testing` (utf8mb4_0900_ai_ci)
# set ADMIN_EMAIL / ADMIN_PASSWORD in .env for the first super-admin
php artisan migrate --seed
php artisan serve            # API at http://localhost:8000/api/v1, staff console at /admin
```

With `SMS_DRIVER=log`, OTP codes are written to `storage/logs/laravel.log`.

### Local test accounts

`php artisan migrate:fresh --seed` (local environment only) recreates these accounts, all with password `12345678`:

| Phone | Who | For testing |
|---|---|---|
| 08132712715 | Lawal (owner) | Phone and email confirmed, selling and services on: the seller centre opens straight away |
| 08000000201 | Bisi Buyer | Phone confirmed, nothing turned on: "Start selling", buying |
| 08000000202 | Ezinne Okeke | Signed up by email, phone not confirmed: the "Confirm your phone number" step |

The seeder is `database/seeders/LocalTestUsersSeeder.php`. For the demo sellers with listings and photos (password `password`), also run:

```bash
php artisan db:seed --class=DemoCatalogueSeeder
```

## Everyday commands

```bash
php artisan test                         # feature tests (MySQL whyme_testing)
php artisan scramble:export --path=api.json   # after API changes, then `pnpm api:generate` in whyme-apps
php artisan model:prune                  # schedule daily: old idempotency keys and OTPs
php artisan telescope:prune              # clear old Telescope entries (local only)
php artisan queue:work --queue=default,media   # live chat updates (Pusher) and photo processing
php artisan queue:restart                # after changing .env: workers keep the old settings until restarted
php artisan whyme:payments-reconcile     # re-check open payments with Paystack (scheduled every 5 minutes)
```

Protected checkout uses Paystack **test** keys locally (`PAYSTACK_SECRET_KEY`, `PAYSTACK_PUBLIC_KEY` in `.env`).
On Paystack's test checkout page, choose **Success**, **Bank Authentication** or **Declined** to try each outcome;
no real money moves. Paystack can't send webhooks to localhost, so the order page asks the API to check the
payment when the buyer comes back, and `whyme:payments-reconcile` catches anything left open. To receive
webhooks on a server, set `https://<api-domain>/api/webhooks/paystack` in the Paystack dashboard.

Live chat updates go through Pusher (`BROADCAST_CONNECTION=pusher` and the `PUSHER_*` keys in `.env`; the
website needs `NEXT_PUBLIC_PUSHER_KEY` and `NEXT_PUBLIC_PUSHER_CLUSTER`). Watch them arrive in the Pusher
dashboard's Debug Console.

Telescope (requests, queries, jobs, mail, exceptions) is at http://localhost:8000/telescope.
It's a dev dependency and loads only when `APP_ENV=local`; production uses Sentry and Pulse.

## Rules

- A module writes only its own tables; other modules call its Actions.
- Every API error is `{ code, message, fields, retryable }` (throw `ApiException`).
- Writes that offline clients retry must be safe with `Idempotency-Key`.
- Editable records carry `version`; stale edits return 409 with the current record.
- Staff actions that change data are recorded with `Audit::record()`.
