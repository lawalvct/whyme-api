# WHY ME API: project rules

These rules come from the project owner and apply to every change. Keep them outside the
`<laravel-boost-guidelines>` block below, because `php artisan boost:install` rewrites that block.
`CLAUDE.md` and `AGENTS.md` hold the same rules: when you change one, change the other.

Background: `README.md` (layout, everyday commands) and `../docs/01-architecture.md`.
The website and mobile apps are in `../whyme-apps`.

## Migrations: edit, don't append

- The project is new and has no production data. To add, change or remove a column or index,
  edit the migration that creates the table, including its `down()`. Don't add a migration file
  that alters an existing table.
- A new migration file is only for a brand-new table.
- After editing a migration, rebuild with `php artisan migrate:fresh --seed`. Then update whatever
  depends on the columns: the model (`$fillable`, casts), factories, seeders, form requests and API
  resources.
- This rule ends when the owner says the app is live or the data must be kept. From then on,
  schema changes go in new migrations.

## Databases

- Tests run on MySQL `whyme_testing` by default (set in `phpunit.xml`): `php artisan test`.
- SQLite in memory is also allowed (`DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test`
  in bash), but the migrations fail on SQLite today: the search and profile tables create FULLTEXT
  indexes, and keyword search uses MySQL `MATCH ... AGAINST`. Use MySQL unless those parts have been
  made SQLite-safe.
- Wiping and reseeding the local Laragon databases (`whyme`, `whyme_testing`) is allowed:
  `migrate:fresh`, `db:wipe`, `RefreshDatabase`. When the owner says a database's data must be kept,
  don't run anything that drops, truncates or reseeds it without asking first.
- Never run destructive commands against any database other than the local Laragon ones.

## Before you call a change done

- `vendor/bin/pint` (CI runs `pint --test` and fails on style).
- `php artisan test`, or at least the affected `tests/Feature/<Module>` folder.
- If routes, form requests or API resources changed: `php artisan scramble:export --path=api.json`
  (CI fails when `api.json` is stale), then `pnpm api:generate` in `../whyme-apps`.
- Code must run on PHP 8.3 (Laragon and CI) as well as 8.4 (production). Don't use 8.4-only syntax
  such as property hooks, asymmetric visibility or `new Foo()->bar()` without parentheses.

## Code conventions

- Code lives in modules under `app/Modules/<Module>` (Actions, Http, Models, Services, `routes.php`).
  A module's routes are required from `routes/api.php`; its service provider, if it has one, is listed
  in `bootstrap/providers.php`.
- A module writes only its own tables. Other modules call its Actions.
- Errors: throw `ApiException` with a stable code; it renders as `{ code, message, fields, retryable }`.
  Add the English message for each new code to `lang/en/errors.php`.
- Text users see (errors, SMS, email) goes in `lang/en`, never hard-coded. Igbo (`lang/ig`) falls
  back to English: add Igbo strings only when the owner supplies reviewed translations.
- Writes that offline clients retry must be safe with `Idempotency-Key`. Editable records carry
  `version`, and a stale edit returns 409 with the current record.
- Staff actions that change data are recorded with `Audit::record()`.
- Read `env()` only in config files (`config/whyme.php` for app settings). Add every new env variable
  to `.env.example` with a comment, and never put real keys or passwords there.

## Tests

- Every change comes with feature tests in `tests/Feature/<Module>` that use `RefreshDatabase`.
- Never send real SMS or email from tests or manual checks. Tests bind `ArraySmsGateway` and use
  `MAIL_MAILER=array`. Run `php artisan whyme:sms-check --send=...` only when the owner asks, because
  each Termii SMS costs money.

## Frontend: one tap, one request

Applies to `../whyme-apps` (web and mobile) and the Filament staff console.

- Every button that sends a write, whether a form submit or an action button (save, publish, delete,
  contact, pay), sends exactly one request per user intent. A double click, a double tap or Enter
  pressed while the request is in flight must not send a second one.
- While the request runs, disable every button that starts the same write (for example both Publish
  and Save on one form) and show the loading label. Use `isSubmitting` for `useZodForm` forms,
  `isPending` for TanStack Query mutations, or a busy state for action buttons.
- Where a handler can run twice before the disabled state renders (mobile `Pressable`, handlers outside
  react-hook-form), also guard with a ref that is set before the request starts and cleared when it ends.
- After a success that navigates away, keep the button disabled until the new screen shows.
- As a server-side backstop, writes that create something (orders, payments, listings, messages) send an
  `Idempotency-Key` created once when the user taps and reused on every retry, so a duplicate that slips
  through is applied once. `@whyme/sync` does this for outbox writes. `auth/*` routes skip idempotency
  because their responses carry tokens, so for sign-in and sign-up the button lock is the only guard.
- In Filament, use its form and modal actions, which already disable themselves while the request runs.
  A custom Livewire button needs `wire:loading.attr="disabled"`.

<laravel-boost-guidelines>
# Laravel Application

This repository contains a Laravel application. Complete the following setup before working on the user's request.

## Prerequisites

Verify that PHP and Composer are available:

```sh
php -v
composer -V
```

If either command is unavailable, detect the user's operating system and install the prerequisites with the appropriate command:

macOS:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/mac/8.5)"
```

Windows PowerShell:

```powershell
Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.5'))
```

Linux:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/linux/8.5)"
```

After installation, ask the user to restart their terminal. If the agent needs the restarted shell to continue, ask the user to reopen their terminal and rerun their original prompt.

## Agent Setup

Install Laravel Boost from the application root before making application changes:

```sh
composer require laravel/boost --dev
php artisan boost:install
```

Boost replaces these bootstrap instructions with guidelines tailored to the application. After installation, read `AGENTS.md` again and continue with the user's original request using the generated guidelines.
</laravel-boost-guidelines>
