# Avengers Assemble

- **Current release:** v2.2.0 (2026-12-19)
- **Project type:** University Field Training project - multi-community management platform
- **Languages:** English and Arabic (RTL)
- **Stack:** PHP 8.3+, MariaDB/MySQL, HTML5, CSS3, vanilla JavaScript, Apache/XAMPP

Avengers Assemble is a multi-community management platform with a Marvel/Avengers visual identity. It combines a bilingual English/Arabic (RTL) interface with a server-enforced PHP JSON API and a relational MariaDB/MySQL schema.

> **Release status:** Final consolidated release **v2.2.0** (2026-12-19). All automated release suites pass on the packaged tree (see [Running Tests](#running-tests)). The application is functionally ready for handover; public production traffic requires the operational steps in [SECURITY.md](SECURITY.md#production-prerequisites) (HTTPS, real SMTP, least-privilege database account, backups and monitoring). Apache/XAMPP `.htaccess` runtime behavior and SMTP delivery were not exercised in the build environment; see [Known Limitations](#known-limitations).

## Contents

- [Project Overview](#project-overview)
- [Key Features](#key-features)
- [User Roles and Permission System](#user-roles-and-permission-system)
- [Infinity Stones Workflow](#infinity-stones-workflow)
- [Technology Stack](#technology-stack)
- [Architecture Overview](#architecture-overview)
- [Project Structure](#project-structure)
- [Installation](#installation)
- [Database Setup](#database-setup)
- [Running Tests](#running-tests)
- [Security Notes](#security-notes)
- [Current Release](#current-release)
- [Known Limitations](#known-limitations)
- [Documentation](#documentation)
- [License](#license)
- [Credits](#credits)

## Project Overview

Avengers Assemble lets a platform administrator oversee multiple independent communities while each community manages its own members, committees, leadership seats, seasons, tasks, events, announcements and HR evaluations.

Key characteristics:

- **Server-enforced rules:** all authorization, workflow transitions and data isolation are enforced in PHP and backed by database constraints - the browser is never trusted as the security boundary.
- **Multi-community isolation:** each community has its own President, Vice President, committees, membership and audit trail. The platform Super Admin inspects communities **read-only** and gains no community authority from the platform role.
- **Structured leadership pipeline:** community membership, committee joining, nominations, appointments, demotions and presidency transfer follow explicit approval and separation-of-duties rules.
- **Infinity Stones season model:** each season is divided into six sequential, date-driven stages - Power, Space, Reality, Soul, Mind and Time - with committee tasks, submissions and reviews tied to those stages.
- **Bilingual, accessible interface:** 23 HTML pages with English/Arabic switching, RTL layout, light/dark/system themes, responsive styling, keyboard skip links and accessible dialogs/tabs.
- **Clean release hygiene:** private configuration, runtime storage, database dumps, logs, mail files and internal UAT evidence are excluded from the repository and ignored by Git.

## Key Features

- **Platform administration:** Super Admin creates, suspends and deletes communities; reviews community applications; assigns or replaces Presidents; manages account status and Super Admin grants; reads the platform audit trail; and inspects any community **read-only**.
- **Community leadership:** President and Vice President manage membership requests, committees, appointments, nominations, seasons, events, announcements and the community audit trail with server-side separation of duties.
- **Committees and positions:** Head / Vice Head / member seats with one active Head and one active Vice Head per committee; two-stage committee join approval (committee Head/VH first, then a **different** President/VP); nominations and appointments; demotions and append-only position history.
- **Six Infinity Stones:** each season has six sequential, non-overlapping stages - **Power, Space, Reality, Soul, Mind, Time** - with dates set by community leaders. The active stone is derived from the date schedule in the configured timezone.
- **Tasks and submissions:** committee-scoped tasks tied to a stone stage; committee members submit work; only that committee's Head/Vice Head reviews and approves or rejects with feedback.
- **Events and announcements:** community-wide or committee-targeted events with registration, capacity, cancellation, attendance and deletion rules; announcements with targeting, editing and deletion guards.
- **HR evaluations:** Heads/Vice Heads write evaluations for committee members; drafts are author-only; HR reviews evaluations written by non-HR leaders; HR-written evaluations are reviewed by the Head/Vice Head of the evaluated member's committee; full status and history workflow.
- **Authentication and account lifecycle:** separate member and staff login doors, password policy, change password, forgot/reset password with single-use hashed tokens, avatar/profile updates, account deletion with cleanup, rate limits, CSRF and origin checks, session versioning and audit logging.
- **User interface:** 23 HTML pages, light/dark/system theme, English/Arabic with RTL layout, responsive layout, keyboard-accessible skip links, dialogs and tabs.

## User Roles and Permission System

| Level | Role | Summary |
|---|---|---|
| Platform | **Super Admin** | Creates/suspends/deletes communities, assigns/replaces Presidents, manages accounts and Super Admins, reviews community applications, reads the platform audit trail and inspects any community **read-only**. Does not review submissions/evaluations and gains no community power from the platform role. |
| Community | **President** | Runs the community: committees, appointments, membership/join approvals, seasons, Vice President choice, presidency transfer, community deletion and audit. Must hold a committee seat except the initial President bootstrap case for a brand-new community with no committees. |
| Community | **Vice President** | Operational powers of the President except choosing the Vice President, transferring presidency and deleting the community. Must already hold a committee seat. |
| Committee | **Head / Vice Head** | Reviews committee join requests (step 1), nominates, creates tasks, reviews that committee's submissions, posts to their committees and writes evaluations. |
| Committee | **Member** | Requests committees, submits tasks, views own evaluations, registers for events and sees own progress. |
| Special | **HR** (Head/Vice Head of the HR-flagged committee) | Reviews evaluations written by non-HR Heads/Vice Heads; accesses community-wide analytics. An evaluation written by an HR Head/Vice Head is reviewed by the Head/Vice Head of the evaluated member's committee. |

**Permission model**

- The acting user always comes from the PHP session; request bodies never choose the actor, and leadership/committee relationships are derived from stored rows rather than trusted request fields.
- Every mutating request requires a valid session, `POST` with a JSON body, a same-origin check and a CSRF token (`X-CSRF-Token` header or legacy `_csrf` form field; `_csrf` inside a JSON body is not accepted).
- The Executive Board is **only** President + Vice President. Every plain member belongs to at least one committee after joining through the two-stage approval flow.
- Separation of duties is enforced server-side: committee join approval requires two different approvers (committee Head/VH, then President/VP); HR evaluations have independent review routing; the last active Super Admin cannot be suspended, demoted or deleted.
- Community isolation is enforced structurally through composite foreign keys and repeated in PHP by loading rows by ID and deriving their community from the stored record.
- Writes run inside transactions with audit logging; the audit trail uses no cascading foreign keys so it survives community/user deletion.

## Infinity Stones Workflow

The six Infinity Stones are the **six sequential stages of a season**, not skills, task categories or committees. Whether a stone is active is decided only by that season's date schedule and today's date in the configured application timezone - nothing in a profile, avatar, bio or login streak unlocks a stage.

| Order | Stone | Stage schedule |
|---:|---|---|
| 1 | Power | Start/end dates set by community leaders |
| 2 | Space | Starts strictly after Power ends |
| 3 | Reality | Starts strictly after Space ends |
| 4 | Soul | Starts strictly after Reality ends |
| 5 | Mind | Starts strictly after Soul ends |
| 6 | Time | Starts strictly after Mind ends |

**Workflow**

1. The President or Vice President creates a season with exactly six stages in order: **Power -> Space -> Reality -> Soul -> Mind -> Time**. Each stage must have `end >= start`, each stage must start strictly after the previous stage ends, and a season cannot overlap another season of the same community.
2. Community leaders or the committee's Head/Vice Head create committee-scoped tasks tied to a season and stone; the due date must fall inside the selected stage's dates, and assignees are either the whole committee or active plain members of that committee.
3. Assigned committee members submit work only while the task is open and the corresponding stone stage is active today.
4. Only the Head/Vice Head of the task's committee reviews submissions. Rejections require feedback; approved or rejected submissions lock further review; resubmission is allowed after rejection according to the workflow.
5. The `stones` reference table is seeded by the migration with the six stones (Power, Space, Reality, Soul, Mind, Time) in fixed order, and `season_stages` links each season to all six stones by stage number. Schedule validation (six sequential, non-overlapping stages) and task due-date checks are enforced server-side in PHP.

## Technology Stack

| Layer | Technology | Notes |
|---|---|---|
| Front end | HTML5, CSS3, vanilla JavaScript | 23 HTML pages, 40 JavaScript files, no front-end framework or build step |
| Back end | PHP 8.3+ | PDO prepared statements, server sessions, 64 API actions through a single entry point |
| Database | MariaDB 10.2.1+ / MySQL 8.0.16+ | Tested on MariaDB 10.11.19; CHECK constraints and generated columns required |
| Web server | Apache 2.4 (XAMPP) | `AllowOverride` enabled for `.htaccess`; PHP built-in server supported for development/tests |
| Testing | PHP CLI, Node.js 22+, Chrome/Edge | Static checks, API integration, headless browser smoke; optional Python 3 for legacy SQLite logic check |
| Mail | Built-in dev mailer or SMTP | Dev mailer writes `.eml` files and sends nothing; SMTP is configurable |

**Not used:** React, Vue, Vite, Node backend, Supabase, Firebase.

## Architecture Overview

```text
Browser (HTML5 / CSS3 / vanilla JavaScript)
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
- API responses use a consistent envelope (`{"ok": true, ...}` or `{"ok": false, "error": "...", "field": ...}`) with `400`, `401`, `403`, `404`, `405`, `419`, `429`, `500` and `503` status codes. See [docs/API.md](docs/API.md).

## Project Structure

```text
Avengers-Assemble/
├── *.html                     23 application pages (landing, auth, dashboards, management)
├── api.php                    Single HTTP entry point for the PHP API
├── .htaccess                  Web-server deny rules, security headers and CSP
├── .gitignore                 Excludes config, secrets, dumps, logs, storage and local evidence
├── README.md                  Project overview and quick start
├── INSTALLATION.md            Full XAMPP installation, configuration and troubleshooting guide
├── SECURITY.md                Security architecture, production prerequisites and disclosure policy
├── CHANGELOG.md               Release history, consolidated fixes and verification results
├── assets/
│   └── images/                Avatars, brand, portraits, scenes and Infinity Stones artwork
├── css/
│   ├── base.css               Base styles, themes and RTL support
│   └── layout.css             Page layout, components and responsive rules
├── js/
│   ├── api.js                 API client (bootstrap, CSRF, 419 retry, 401 handling)
│   ├── storage.js             Snapshot-backed store facade
│   ├── *-store.js             Domain stores (community, HR, operations, platform, seasons)
│   ├── i18n.js, i18n-ar.js    English/Arabic translation dictionaries
│   ├── permissions.js         Client-side permission helpers (server remains authoritative)
│   ├── stones.js              Infinity Stones metadata and asset helpers
│   ├── pages/                 One page script per HTML page (23 scripts)
│   └── ...                    Avatars, preferences, recovery, UI kit, validators
├── backend/
│   ├── api.php                Backend API dispatcher and route table
│   ├── bootstrap.php          Application bootstrap
│   ├── seed_super_admin.php   CLI-only Super Admin seeder
│   ├── config.example.php     Placeholder configuration template
│   ├── actions/               auth, platform, community, join, seasons, tasks, events, hr
│   ├── lib/                   config loader, DB, HTTP, session, permissions, audit, mailer, snapshot
│   ├── .htaccess              Denies all direct access to backend files
│   └── .gitignore             Ignores local config and runtime storage
├── database/
│   ├── schema.sql             Base schema (22 tables)
│   ├── migrations/
│   │   └── 003_b2_platform.sql  One-shot migration to the final 26-table schema
│   ├── validate_mysql.sql     Constraint validation harness for schema.sql
│   ├── check_schema_sqlite.py Optional SQLite logic sanity check
│   └── B1_MYSQL_SETUP.md      Manual B1 validation walkthrough
├── docs/
│   ├── API.md                 Action reference, envelopes and security rules
│   └── DATABASE.md            Schema overview, migrations, validation and backup guidance
├── platform-admin/
│   └── login.html             Staff/Super Admin sign-in page
└── tests/
    ├── static_checks.php      Static, syntax, security and schema checks
    ├── api_integration.php    End-to-end HTTP API integration suite
    ├── browser_smoke.mjs      Headless browser smoke suite
    └── sections/              API integration test sections (01-08)
```

Private configuration (`backend/config.local.php`, `backend/config.php`), runtime storage (`backend/storage/`), database dumps, logs, development mail files and internal UAT evidence are intentionally not tracked.

## Installation

Full instructions, troubleshooting and the production checklist are in [INSTALLATION.md](INSTALLATION.md).

### Requirements

- **XAMPP** (or equivalent) with **PHP 8.3+** and `pdo_mysql` enabled, plus `curl`, `openssl` and `mbstring` (standard in XAMPP builds).
- **MariaDB 10.2.1+** or **MySQL 8.0.16+** for CHECK constraints and generated columns. Tested on **MariaDB 10.11.19**.
- **Apache 2.4** (XAMPP) with `AllowOverride` enabled for `.htaccess` protection, or an equivalent vhost configuration.
- A modern browser (Chrome, Edge or Firefox).
- Optional for the test suites: Node.js 22+ and an installed Chrome/Edge (browser smoke test); Python 3 is optional for the legacy SQLite logic check.

### Quick Start (XAMPP)

1. Start **Apache** and **MySQL** in the XAMPP Control Panel, then copy this folder to `C:\xampp\htdocs\avengers-assemble`.
2. Create the database `avengers_assemble` and import `database/schema.sql`, then `database/migrations/003_b2_platform.sql` (see [Database Setup](#database-setup)).
3. Copy `backend\config.example.php` to `backend\config.local.php` and set the database credentials, `app.env`, `app.timezone` and `security.base_url` for your machine. The release intentionally does **not** include `backend\config.php` or `backend\config.local.php`; `backend/lib/config_fallback.php` loads the example defaults, overlays `config.local.php`, then applies `AA_*` environment overrides.
4. Create the first Platform Super Admin from the command line. There is **no public Super Admin sign-up**:

   ```powershell
   C:\xampp\php\php.exe backend\seed_super_admin.php --email=admin@example.com --username=admin
   ```

   The script prompts for the password without echoing it (or reads `AA_SEED_PASSWORD`). `--password=...`, `--dob=YYYY-MM-DD` and `--set-password` are also available; see [INSTALLATION.md](INSTALLATION.md#5-create-the-first-platform-super-admin).
5. Open `http://localhost/avengers-assemble/index.html`. Staff sign-in is at `platform-admin/login.html` (also linked as **Staff access** under the member login form).
6. For a local check without Apache, run this from the project root and open `http://127.0.0.1:8080/index.html`:

   ```powershell
   C:\xampp\php\php.exe -S 127.0.0.1:8080 -t .
   ```

Do not open application pages via `file://` - the API and cookies require HTTP. Keep `backend/config.local.php` out of source control and confirm the web server can write `backend/storage/` (created on demand for logs and development mail).

## Database Setup

- `database/schema.sql` - base schema with **22 tables, 44 foreign keys and 8 CHECK constraints**, validated by `database/validate_mysql.sql` with **94 PASS / 0 FAIL** on MariaDB 10.11.19.
- `database/migrations/003_b2_platform.sql` - one-shot migration applied **once after** `schema.sql`. It adds `users.account_type`, `users.session_version`, updates `users.status`, adds `communities.category`, and creates `community_requests`, `community_applications`, `password_resets` and `rate_limits`. Final schema: **26 tables, 51 foreign keys, 8 CHECK constraints**.
- **Never apply the superseded `002_b21_auth.sql`** from an earlier package. `003_b2_platform.sql` replaces `login_attempts` with the hashed-bucket `rate_limits` table; do not apply both.
- Seed data: the six Infinity Stones (Power, Space, Reality, Soul, Mind, Time) are seeded by the migration; no other fixture data is included.

On a **new empty** database (PowerShell):

```powershell
C:\xampp\mysql\bin\mariadb.exe -u root -e "CREATE DATABASE avengers_assemble CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
cmd /c "C:\xampp\mysql\bin\mariadb.exe -u root avengers_assemble < database\schema.sql"
cmd /c "C:\xampp\mysql\bin\mariadb.exe -u root avengers_assemble < database\migrations\003_b2_platform.sql"
C:\xampp\mysql\bin\mariadb.exe -u root -e "SELECT COUNT(*) AS tables_count FROM information_schema.TABLES WHERE TABLE_SCHEMA='avengers_assemble';"
```

The final query must return **26**. If XAMPP's `root` account has a password, add `-p` to each command.

**Database safety**

- Back up any existing database before importing or migrating; never point tests at a database whose data you want to keep.
- Use a dedicated least-privilege database user for the application in production (steps in [INSTALLATION.md](INSTALLATION.md#3-create-the-database)).
- The automated test suites create and drop their own random `aa_test_*` databases and never touch `avengers_assemble` or other existing databases.
- Future schema changes belong in new numbered migrations under `database/migrations/`; do not edit `database/schema.sql` for new features. See [docs/DATABASE.md](docs/DATABASE.md) for the schema overview and validation workflow.

## Running Tests

The release test suites are self-contained: they create and drop random `aa_test_static_*`, `aa_test_it_*` or `aa_test_ui_*` databases/artifacts and never use `avengers_assemble` or other existing databases. They require PHP 8.3 with `pdo_mysql`/`curl` and a local MariaDB/MySQL client (XAMPP defaults: `127.0.0.1`, user `root`, empty password; override with `AA_TEST_MARIADB`, `AA_TEST_PHP`, `AA_TEST_NODE` or `AA_TEST_CHROME`).

From the project root:

| Command | Coverage | Verified result (2026-12-19, packaged tree) |
|---|---|---|
| `C:\xampp\php\php.exe tests\static_checks.php` | PHP syntax, JS syntax, 23 HTML pages (script order, local references, accessibility landmarks, Arabic dictionary), forbidden client-side patterns, 64 API routes / 61 front-end calls, POST+CSRF on mutating handlers, SQL interpolation scan, safety/config files, and schema + migration + `validate_mysql.sql` on a throwaway database | **37 / 37 PASS, 0 FAIL** |
| `C:\xampp\php\php.exe tests\api_integration.php` | End-to-end HTTP API integration across 8 sections (auth/security, community, membership/positions, seasons/tasks, events/announcements, HR/evaluations, platform/Super Admin, account deletion/security) against a throwaway database and `php -S` | **865 / 865 PASS, 0 FAIL** |
| `node tests\browser_smoke.mjs` | Headless Chrome via DevTools Protocol: login, registration, community application, staff login/approval, community setup, page sweeps with zero JS errors, stored-XSS escaping, change password, forgot/reset password through the dev mailer | **65 / 65 PASS, 0 FAIL** |

Additional verification performed during the internal UAT cycle on identical code (reports retained internally; UAT harnesses and fixture files are **not** shipped with the repository because they contain fictional test credentials and local environment evidence): 44/44 acceptance/security cases (1,498 assertions) and 177/177 browser/UI/RTL/theme/responsive/Apache checks. Production and UAT databases were not modified by release verification; the release suites create only throwaway `aa_test_*` databases and drop them.

## Security Notes

See [SECURITY.md](SECURITY.md) for the full architecture, trust boundaries and responsible-disclosure process.

- Passwords use `password_hash()` / `password_verify()`; the browser never hashes or stores passwords. Sessions use `HttpOnly`, `SameSite=Lax` (configurable) and `Secure`-aware cookies, regenerate on login and are invalidated by `session_version` bumps.
- Every mutating API call requires a session, `POST` + JSON body, same-origin check and CSRF token (`X-CSRF-Token` header or legacy `_csrf` form field; `_csrf` inside JSON is not accepted). Under Apache `mod_php`, expired CSRF returns HTTP **419** (not 500).
- Rate limits are stored in `rate_limits` using SHA-256-hashed bucket keys and fail closed with HTTP 503 if the store is unavailable.
- All writes run in transactions with audit logging; server-side authorization and composite foreign keys enforce community isolation and workflow rules.
- No application data is stored in browser `localStorage`/`sessionStorage`; avatars use a fixed allowlist and there are no file uploads.
- The repository excludes `backend/config.local.php`, `backend/config.php`, database dumps, logs, mail files, runtime storage and private evidence. `.gitignore` additionally excludes local config, keys/certificates, dumps/backups, logs, runtime storage, UAT evidence and OS/editor files. The shipped `backend/config.example.php` contains placeholders only.
- **Production prerequisites:** HTTPS/HSTS with `Secure` cookies, `app.env = 'production'`, `security.dev_show_reset_link = false`, real SMTP configured and tested, a least-privilege database user, Apache `.htaccess`/vhost protection confirmed with 403 probes, backups and log/audit monitoring. See the [production checklist](INSTALLATION.md#11-production-checklist).

## Current Release

**v2.2.0** - released **2026-12-19**. This is the final consolidated release: verified application code, UAT/deployment fixes, root documentation and repository hygiene in a clean package.

- **Verified suites:** `tests/static_checks.php` 37/37 PASS, `tests/api_integration.php` 865/865 PASS, `tests/browser_smoke.mjs` 65/65 PASS.
- **No database schema change in this release:** fresh installs use `database/schema.sql` + `database/migrations/003_b2_platform.sql` (26 tables, 51 foreign keys, 8 CHECK constraints, six stone rows).
- **Documentation:** consolidated [README.md](README.md), [INSTALLATION.md](INSTALLATION.md), [SECURITY.md](SECURITY.md) and [CHANGELOG.md](CHANGELOG.md), with [docs/API.md](docs/API.md), [docs/DATABASE.md](docs/DATABASE.md) and [database/B1_MYSQL_SETUP.md](database/B1_MYSQL_SETUP.md).
- **Excluded by design:** `/backend/config.php`, `/backend/config.local.php`, `/backend/storage/`, database dumps/archives, internal UAT harnesses/fixtures/reports and stale milestone documents.
- Full release history, consolidated fixes and verification details are in [CHANGELOG.md](CHANGELOG.md).

## Known Limitations

- Apache/XAMPP vhost and `.htaccess` behavior were prepared but not run in the build environment; the automated suites used PHP's built-in server and MariaDB. Confirm the 403/419/header checks once on your Apache host (steps in [INSTALLATION.md](INSTALLATION.md#10-verify-apache-protection)).
- Real SMTP delivery was not tested. In development the dev mailer writes `.eml` files to `backend/storage/mail/` and sends **no** email; the API states this explicitly. Configure `mail.transport = 'smtp'` and `app.env = 'production'` for real mail.
- `backend/storage/` must be writable by the web server for logs/mail; it is created on demand and is ignored/excluded from the repository.
- Static HTML headers are set by the root `.htaccess`; production HTTPS/HSTS and any proxy/CDN headers must be configured on the server.
- Google Fonts are loaded from the network (cosmetic; system-font fallback works offline). Arabic wording was not reviewed by a native speaker; no formal screen-reader, W3C or real-device audit was run.
- No third-party penetration test or DAST/fuzzing was run. No two-factor authentication, email verification, password history/expiry, or audit retention/pagination is implemented.
- Tests ship with fictional fixture accounts that exist only inside throwaway `aa_test_*` databases and use reserved `.test`/`.invalid` email domains; they are not connected to any real deployment.

## Documentation

| Document | Contents |
|---|---|
| [INSTALLATION.md](INSTALLATION.md) | Step-by-step Windows/XAMPP installation: database creation and migration, `config.local.php`, Super Admin seeding, Apache notes, first-run checks, troubleshooting and production checklist |
| [SECURITY.md](SECURITY.md) | Implemented security architecture, authentication/authorization, CSRF/sessions, password recovery, production prerequisites and responsible disclosure |
| [CHANGELOG.md](CHANGELOG.md) | Release changes, consolidated UAT/deployment fixes, security hardening and verified test results |
| [docs/API.md](docs/API.md) | API envelope, authentication/CSRF/origin rules and every action grouped by module |
| [docs/DATABASE.md](docs/DATABASE.md) | Schema overview, migration lineage (`003_b2_platform.sql`), validation harness and backup guidance |
| [database/B1_MYSQL_SETUP.md](database/B1_MYSQL_SETUP.md) | Manual database validation walkthrough (B1 harness) |

## License

No `LICENSE` file is currently included in this repository. Licensing terms are pending a decision by the repository owner; do not assume permission to reuse or redistribute the code until a license is added.

## Credits

Marvel characters are the property of Marvel. This is a fan-made, non-commercial university project. Parts of the codebase were produced with AI assistance; follow your course's rules on disclosure and make sure every team member can explain and modify each part.
