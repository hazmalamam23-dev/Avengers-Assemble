# Avengers Assemble

A multi-community management platform with a Marvel/Avengers visual identity, built as a university Field Training project. It combines a bilingual English/Arabic (RTL) interface with a server-enforced PHP API and a relational MariaDB/MySQL schema.

**Stack:** HTML5, CSS3 and vanilla JavaScript front end; PHP 8.3+ back end (PDO prepared statements, server sessions); MariaDB 10.2.1+ / MySQL 8.0.16+; Apache 2.4 / XAMPP-compatible. **Not used:** React, Vue, Vite, Node backend, Supabase, Firebase.

> **Status:** Final consolidated release **v2.2.0** (2026-12-19). All automated release suites pass on the packaged tree (see [Tests](#tests-actually-run)). The app is functionally ready for handover; public production traffic requires the operational steps in [SECURITY.md](SECURITY.md#production-prerequisites) (HTTPS, real SMTP, least-privilege database account, backups, monitoring). Apache/XAMPP deployment and SMTP delivery were not exercised in the build environment; see [Known limitations](#known-limitations).

## Features

- **Platform administration:** Super Admin creates/suspends/deletes communities, reviews community applications, assigns/replaces Presidents, manages account status and Super Admin grants, reads the platform audit trail, and inspects any community **read-only**.
- **Community leadership:** President and Vice President manage community membership requests, committees, appointments, nominations, seasons, events, announcements and the community audit trail, with server-side separation of duties.
- **Committees and positions:** Head / Vice Head / member seats with one active Head and one active Vice Head per committee; two-stage committee join approval (committee Head/VH first, then a **different** President/VP); nominations, appointments, demotions and append-only position history.
- **Six Infinity Stones:** Each season has six sequential, non-overlapping stages — **Power, Space, Reality, Soul, Mind, Time** — with dates set by community leaders. The active stone is derived from the date schedule in the configured timezone.
- **Tasks and submissions:** Committee-scoped tasks tied to a stone stage; committee members submit work; only that committee's Head/Vice Head reviews and approves or rejects with feedback.
- **Events and announcements:** Community-wide or committee-targeted events with registration, capacity, cancellation, attendance and deletion rules; announcements with targeting, editing and deletion guards.
- **HR evaluations:** Heads/Vice Heads write evaluations for committee members; drafts are author-only; HR reviews evaluations written by non-HR leaders; HR-written evaluations are reviewed by the Head/Vice Head of the evaluated member's committee; full status/history workflow.
- **Authentication and account lifecycle:** Separate member and staff login doors, password policy, change password, forgot/reset password with single-use hashed tokens, avatar/profile updates, account deletion with cleanup, rate limits, CSRF and origin checks, session versioning and audit logging.
- **UI:** 23 HTML pages, light/dark/system theme, English/Arabic with RTL layout, responsive layout, keyboard-accessible skip links, dialogs and tabs.

## Roles at a glance

| Level | Role | Summary |
|---|---|---|
| Platform | Super Admin | Creates/suspends/deletes communities, assigns/replaces Presidents, manages accounts and Super Admins, reviews community applications, reads the platform audit trail, inspects any community **read-only**. Does not review submissions/evaluations and gains no community power from the platform role. |
| Community | President | Runs the community: committees, appointments, membership/join approvals, seasons, VP choice, presidency transfer, community deletion, audit. Must hold a committee seat except the initial President bootstrap case for a brand-new community with no committees. |
| Community | Vice President | Operational powers of the President except choosing the VP, transferring presidency and deleting the community. Must already hold a committee seat. |
| Committee | Head / Vice Head | Reviews committee join requests (step 1), nominates, creates tasks, reviews that committee's submissions, posts to their committees and writes evaluations. |
| Committee | Member | Requests committees, submits tasks, views own evaluations, registers for events and sees own progress. |
| Special | HR (Head/Vice Head of the HR-flagged committee) | Reviews evaluations written by non-HR Heads/Vice Heads; community-wide analytics. An evaluation written by an HR Head/Vice Head is reviewed by the Head/Vice Head of the evaluated member's committee. |

The Executive Board is **only** President + Vice President. Every plain member belongs to at least one committee after joining through the two-stage approval flow.

## Architecture

```text
Browser (HTML5/CSS3/vanilla JS)
  js/api.js           synchronous bootstrap snapshot + async JSON POST client (CSRF, 419 retry, 401 event)
  js/storage.js       Store facade (session, snapshot-backed reads; no app data in localStorage)
  js/*-store.js       domain stores: reads from the snapshot, writes through Api.post + refresh
  js/pages/*.js       one page script per page
          |
          v   api.php?action=...  (JSON over HTTP)
PHP 8.3+ (backend/)
  api.php             route table (64 actions) + JSON error envelope
  actions/*.php       auth, platform, community, join, seasons, tasks, events, hr
  lib/*.php           config loader, PDO/db, HTTP/input/origin, session/CSRF/rate-limit,
                      permissions, audit, mailer, bootstrap snapshot
          |
          v   PDO prepared statements, transactions, savepoints
MariaDB / MySQL
  database/schema.sql (22 tables, 44 FKs, 8 CHECK constraints)
  + database/migrations/003_b2_platform.sql (final: 26 tables, 51 FKs, 8 CHECK constraints)
```

- `api.php` at the project root is the only HTTP entry point into PHP backend code; no URL rewriting is required.
- `backend/.htaccess` denies direct HTTP access to backend source/config/storage; the root `.htaccess` denies `backend/`, `database/`, `tests/`, `docs/`, dotfiles and sensitive extensions, and sets security headers for static assets and HTML.
- The front end uses relative paths, so it works at a domain root or under `/avengers-assemble/`.
- Schema changes live in numbered migrations (`database/migrations/`), not in `database/schema.sql`.

## Requirements

- **XAMPP** (or equivalent) with **PHP 8.3+** and `pdo_mysql` enabled, plus `curl`/`openssl`/`mbstring` (standard in XAMPP builds).
- **MariaDB 10.2.1+** or **MySQL 8.0.16+** for CHECK constraints and generated columns. Tested on **MariaDB 10.11.19**.
- **Apache 2.4** (XAMPP) with `AllowOverride` enabled for `.htaccess` protection, or an equivalent vhost configuration.
- A modern browser (Chrome, Edge or Firefox).
- Optional for the test suites: Node.js 22+ and an installed Chrome/Edge (browser smoke test). Python 3 is optional for the legacy SQLite logic check.

## Documentation

| Document | Contents |
|---|---|
| [INSTALLATION.md](INSTALLATION.md) | Step-by-step Windows/XAMPP installation: database creation and migration, `config.local.php`, Super Admin seeding, Apache notes, first-run checks, troubleshooting and production checklist |
| [SECURITY.md](SECURITY.md) | Implemented security architecture, authentication/authorization, CSRF/sessions, password recovery, production prerequisites and responsible disclosure |
| [CHANGELOG.md](CHANGELOG.md) | Release changes, consolidated UAT/deployment fixes, security hardening and verified test results |
| [docs/API.md](docs/API.md) | API envelope, authentication/CSRF/origin rules and every action grouped by module |
| [docs/DATABASE.md](docs/DATABASE.md) | Schema overview, migration lineage (`003_b2_platform.sql`), validation harness and backup guidance |
| [database/B1_MYSQL_SETUP.md](database/B1_MYSQL_SETUP.md) | Manual database validation walkthrough (B1 harness) |

## Quick start (XAMPP)

Full detail, troubleshooting and production checks: [INSTALLATION.md](INSTALLATION.md).

1. Start **Apache** and **MySQL** in the XAMPP Control Panel, then copy this folder to `C:\xampp\htdocs\avengers-assemble`.
2. Create the database and import the schema followed by the numbered migration:
   ```powershell
   C:\xampp\mysql\bin\mariadb.exe -u root -e "CREATE DATABASE avengers_assemble CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   cmd /c "C:\xampp\mysql\bin\mariadb.exe -u root avengers_assemble < database\schema.sql"
   cmd /c "C:\xampp\mysql\bin\mariadb.exe -u root avengers_assemble < database\migrations\003_b2_platform.sql"
   ```
   Expected result: **26 tables** (from 22 after `schema.sql` plus the 4 tables and column additions in migration 003). The old `002_b21_auth.sql` from an earlier package is superseded — do **not** apply both.
3. Copy `backend/config.example.php` to `backend/config.local.php` and set the database name, user, password, `app.env`, `app.timezone` and `security.base_url` for your machine. The release intentionally does **not** include `backend/config.php` or `backend/config.local.php`; `backend/lib/config_fallback.php` loads the example defaults, overlays `config.local.php`, then applies `AA_*` environment overrides.
4. Create the first Platform Super Admin from the command line. There is **no public Super Admin sign-up**:
   ```powershell
   C:\xampp\php\php.exe backend\seed_super_admin.php --email=admin@example.com --username=admin
   ```
   The script prompts for the password without echoing it (or reads `AA_SEED_PASSWORD`). You can also pass `--password=...`, `--dob=YYYY-MM-DD` or `--set-password` when promoting an existing account; see [INSTALLATION.md](INSTALLATION.md#5-create-the-first-platform-super-admin).
5. Open `http://localhost/avengers-assemble/index.html`. Staff sign-in is at `platform-admin/login.html` (also linked as **Staff access** under the member login form).

For a quick local check without Apache (from the project root):

```powershell
C:\xampp\php\php.exe -S 127.0.0.1:8080 -t .
```

## Database setup and migrations

- `database/schema.sql` — base schema (22 tables, 44 foreign keys, 8 CHECK constraints), validated by `database/validate_mysql.sql` with **94 PASS / 0 FAIL** on MariaDB 10.11.19.
- `database/migrations/003_b2_platform.sql` — one-shot migration applied after `schema.sql`: adds `users.account_type`, `users.session_version`, updates `users.status`, adds `communities.category`, and creates `community_requests`, `community_applications`, `password_resets`, `rate_limits`. Final schema: **26 tables, 51 foreign keys, 8 CHECK constraints**.
- **Never apply an old `002_b21_auth.sql`** — it is superseded by `003_b2_platform.sql` (which replaces `login_attempts` with the hashed-bucket `rate_limits` table).
- Back up any existing database before migrating; never point tests at a database whose data you want to keep. Automated suites create and drop their own random `aa_test_*` databases and never use `avengers_assemble`.
- Seed data: the six Infinity Stones (Power, Space, Reality, Soul, Mind, Time) are seeded by the migration; no other fixture data is included.

## Create the first Super Admin securely

- Run the seeder **on the server** from the project root with the same configuration the app uses (`backend/config.local.php` or `AA_*` environment variables).
- Prefer the hidden interactive prompt or `AA_SEED_PASSWORD` over `--password=...` on shared machines so the password does not remain in shell history. The script refuses to echo a password when it cannot hide input.
- Password rule: at least 8 characters with upper and lower case letters and a number.
- If the email/username already belongs to an active account, the seeder promotes it to Super Admin and reactivates it. It does not overwrite the password unless `--set-password` is supplied. Deleted accounts cannot be promoted.
- Super Admin creation, promotion and every other mutation are written to `audit_log`.
- The last active Super Admin cannot be suspended, demoted or deleted.

## Tests (actually run)

The release test suites are self-contained: they create and drop random `aa_test_static_*`, `aa_test_it_*` or `aa_test_ui_*` databases/artifacts and never touch `avengers_assemble` or other existing databases. They require PHP 8.3 with `pdo_mysql`/`curl` and a local MariaDB/MySQL client (XAMPP defaults: `127.0.0.1`, root, empty password; override with `AA_TEST_MARIADB`, `AA_TEST_PHP`, `AA_TEST_NODE`, `AA_TEST_CHROME`).

| Command (from project root) | Coverage | Latest result |
|---|---|---|
| `C:\xampp\php\php.exe tests\static_checks.php` | PHP syntax, JS syntax, 23 HTML pages (script order, local refs, accessibility landmarks, Arabic dictionary), forbidden client-side patterns, 64 API routes / 61 front-end calls, POST+CSRF on mutating handlers, SQL interpolation scan, safety/config files, and schema + migration + `validate_mysql.sql` on a throwaway database | **37 / 37 passed, 0 failed** (2026-12-19, packaged tree) |
| `C:\xampp\php\php.exe tests\api_integration.php` | End-to-end HTTP API integration across 8 sections (auth/security, community, membership/positions, seasons/tasks, events/announcements, HR/evaluations, platform/Super Admin, account deletion/security) against a throwaway database and `php -S` | **865 / 865 passed, 0 failed** (2026-12-19, packaged tree) |
| `node tests\browser_smoke.mjs` | Headless Chrome via DevTools Protocol: login, registration, community application, staff login/approval, community setup, page sweeps with zero JS errors, stored-XSS escaping, change password, forgot/reset password through the dev mailer | **65 / 65 passed, 0 failed** (2026-12-19, packaged tree) |

Additional verification performed during the internal UAT cycle on identical code (reports retained internally; UAT harnesses and fixture files are **not** shipped publicly because they contain fictional test credentials and local environment evidence): 44/44 acceptance/security cases (1,498 assertions) and 177/177 browser/UI/RTL/theme/responsive/Apache checks. Production/UAT databases were not modified by the release verification; test suites create only throwaway `aa_test_*` databases and drop them.

## Security notes

See [SECURITY.md](SECURITY.md) for full detail. Key points:

- Passwords use `password_hash()` / `password_verify()`; the browser never hashes or stores passwords. Sessions use `HttpOnly`, `SameSite=Lax` (configurable) and `Secure`-aware cookies, regenerate on login and are invalidated by `session_version` bumps.
- Every mutating API call requires a session, `POST` + JSON body, same-origin check and CSRF token (`X-CSRF-Token` header or legacy `_csrf` form field; `_csrf` inside JSON is not accepted). Under Apache `mod_php`, expired CSRF returns HTTP **419** (not 500).
- Rate limits are stored in `rate_limits` using SHA-256-hashed bucket keys and fail closed with HTTP 503 if the store is unavailable.
- All writes run in transactions with audit logging; server-side authorization and composite foreign keys enforce community isolation and workflow rules.
- The release excludes `backend/config.php`, `backend/config.local.php`, database dumps, logs, mail files, session/runtime storage and private evidence. `.gitignore` additionally excludes local config, secrets, dumps, logs, runtime storage, UAT evidence and OS/editor files.
- **Production prerequisites:** HTTPS/HSTS with `Secure` cookies, `app.env = 'production'`, `security.dev_show_reset_link = false`, real SMTP configured and tested, least-privilege database user, Apache `.htaccess`/vhost protection confirmed with 403 probes, backups and log/audit monitoring.

## Known limitations

- Apache/XAMPP vhost and `.htaccess` behavior were prepared but not run in the build environment; the automated suites used PHP's built-in server and MariaDB. Confirm the 403/419/header checks once on your Apache host (steps in [INSTALLATION.md](INSTALLATION.md#10-verify-apache-protection)).
- Real SMTP delivery was not tested. In development the dev mailer writes `.eml` files to `backend/storage/mail/` and sends **no** email; the API states this explicitly. Configure `mail.transport = 'smtp'` and `app.env = 'production'` for real mail.
- `backend/storage/` must be writable by the web server for logs/mail; it is created on demand and is ignored/excluded from releases.
- Static HTML headers are set by the root `.htaccess`; production HTTPS/HSTS and any proxy/CDN headers must be configured on the server.
- Google Fonts are loaded from the network (cosmetic; system-font fallback works offline). Arabic wording was not reviewed by a native speaker; no formal screen-reader, W3C or real-device audit was run.
- No third-party penetration test or DAST/fuzzing was run. No two-factor authentication, email verification, password history/expiry, audit retention/pagination is implemented.
- Tests ship with fictional fixture accounts that exist only inside throwaway `aa_test_*` databases and use reserved `.test`/`.invalid` email domains; they are not connected to any real deployment.

## Credits

Marvel characters are the property of Marvel. This is a fan-made, non-commercial university project. Parts of the codebase were produced with AI assistance; follow your course's rules on disclosure and make sure every team member can explain and modify each part.
