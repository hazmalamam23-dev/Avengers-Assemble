# Changelog

All notable changes to Avengers Assemble are recorded here. This release consolidates the verified application code, UAT/deployment fixes and release documentation into a clean source package.

## [2.2.0] - 2026-12-19

### Release packaging and repository hygiene

- Added a root `.gitignore` covering local/private configuration (`backend/config.local.php`, `backend/config.php`, `.env*`), keys/certificates, database dumps/backups, logs/temp/editor/backup files, runtime storage and session files, dev mail, UAT evidence/snapshots, `node_modules/`, `vendor/`, archives and OS/editor metadata.
- Added final documentation: [README.md](README.md), [INSTALLATION.md](INSTALLATION.md), [SECURITY.md](SECURITY.md) and this changelog.
- Updated `docs/API.md` (CSRF/419 behavior and action reference) and `docs/DATABASE.md`; updated `database/B1_MYSQL_SETUP.md` to link to the consolidated install guide.
- Removed stale milestone reports and obsolete `docs/SECURITY.md` / `docs/XAMPP_INSTALL.md` from the public package (their verified content is consolidated into the root documents).
- **Excluded from the public release:** `backend/config.php`, `backend/config.local.php`, `backend/storage/` runtime files, database dumps/archives, internal UAT harnesses/fixture definitions (`tests/uat.php`, `tests/uat_browser.mjs`, `tests/uat_cases/`) and internal UAT/production-readiness reports. Those files contained fictional test credentials, local environment paths and private verification evidence; they remain in the maintainers' internal workspace. The release ships only placeholder `backend/config.example.php`, the self-contained `aa_test_*` automated suites and the corrected code.
- No database schema change was introduced in this release: fresh installs use `database/schema.sql` + `database/migrations/003_b2_platform.sql` (26 tables, 51 foreign keys, 8 CHECK constraints, 115 indexes, six stone rows). The superseded `002_b21_auth.sql` is not shipped.

### Consolidated product fixes (UAT cycle 2026-12-18)

- **Member removal with leadership seat (BUG-01):** removing a member who held a committee Head/Vice Head seat no longer fails with HTTP 500. The transaction closure now captures the authenticated actor so `position_history.decided_by` satisfies its foreign key; membership, committee seats, pending joins, position history and audit rows are updated atomically.
- **Stale community request approval (BUG-02):** approving an old pending community request no longer resets an already-active membership (for example an active Vice President or committee Head) to plain `member`. Already-active memberships are left untouched; rejoining a previously left membership still starts as plain member; removed members still cannot rejoin.
- **Attendance on cancelled events (BUG-03):** `mark_attendance` now rejects marking or clearing attendance for registrations on a cancelled event, leaving registrations unchanged. The attendance UI no longer offers a Mark/Clear button for cancelled events.
- **Account deletion cleanup (BUG-04):** deleting an account now cancels its active `event_registrations` (releasing held event seats) and declines pending `nominations` where the user is the nominee, in addition to anonymising the account and closing memberships/seats/requests/applications.
- **Array query parameter hardening (BUG-05):** non-string `action` query values (e.g. `api.php?action[]=bootstrap`) return the normal JSON 404 "Unknown API action." response instead of PHP warnings or non-JSON output.
- **Array input hardening (BUG-06):** added `aa_raw_str()` and replaced direct `(string)` casts on raw request fields (passwords, flags, statuses, decisions, etc.) across auth/events/hr/platform/tasks so array payloads are rejected cleanly without PHP array-to-string warnings or log pollution.
- **Apache 419 handling (BUG-07):** `aa_json()` now emits the explicit `HTTP/1.1 419 Page Expired` status line so Apache `mod_php` forwards HTTP 419 (CSRF expired) instead of converting it to HTTP 500, allowing the client to refresh its CSRF token and retry.
- **Documentation correction (DOC-01):** clarified that CSRF is accepted via the `X-CSRF-Token` header or legacy `_csrf` form field, never `_csrf` inside a JSON body; refreshed action and test references.
- Internal-only test tooling fix (BUG-08): the non-public UAT harness now marks a case PASS only when assertions actually ran. Not shipped in the public package.

### Security controls consolidated and verified

- Single JSON API entry point (`api.php`) with 64 registered routes; two read-only `GET` actions (`bootstrap`, `platform_inspect`) and `POST` + JSON + same-origin + CSRF for all mutations; safe generic errors, no stack-trace leakage.
- Password hashing with `password_hash()`/`password_verify()`; password policy (8+ chars, mixed case and number) and reuse rejection on change; session regeneration on login; `HttpOnly`/`SameSite`/`Secure`-aware `AA_SESSION` cookie; `users.session_version` invalidation on password change/reset, suspension, deletion and promotion; 8-hour idle timeout.
- Separate member and staff login doors with identical generic failure responses; no public Super Admin registration; CLI-only Super Admin seeder with hidden-prompt/`AA_SEED_PASSWORD` support and refusal when input cannot be hidden; last-active-Super-Admin protection; President transfer/deletion blockers.
- CSRF token rotation and single retry on 419; 401 session-expired event; strict typed input helpers; prepared statements everywhere; array-input and array-action hardening.
- Fixed-window rate limits stored as SHA-256-hashed bucket keys (`register` 8/hour/IP, `login` 10/15 min/IP+identifier, `forgot_password` 5/hour/IP, `reset_password` 10/hour/IP) with fail-closed HTTP 503 if the store is unavailable.
- Server-side RBAC and workflow enforcement: read-only platform Super Admin; community/committee isolation via composite FKs and stored-row derivation; two-stage committee join with two different approvers; nomination matching/consumption; leadership last-seat guards; six sequential Infinity Stones (Power, Space, Reality, Soul, Mind, Time) with timezone-based stage schedule and task/submission gating; event scheduling/targeting/capacity/visibility/cancellation/attendance rules; HR evaluation workflow with HR override review by the evaluated member's committee Head/VH; read-scoped bootstrap snapshots; transaction-wrapped mutations with audit logging.
- Password recovery: non-enumerating responses, SHA-256-hashed single-use 1-hour tokens, `FOR UPDATE` + conditional consumption, full session invalidation on reset/change; development mailer writes `.eml` without sending and reports `sent: false`; dev reset-link echo gated off when `app.env === 'production'`; SMTP failure logging; secrets excluded from config shipped in the release.
- Web server hardening: root `.htaccess` denies backend/database/tests/docs, dotfiles and sensitive extensions and sets security headers/CSP; `backend/.htaccess` denies all direct backend access (Apache 2.4 and 2.2); JSON responses send frame denial, nosniff, no-store, no-referrer, restrictive CSP and Permissions-Policy; no file uploads (fixed avatar allowlist); no application data in browser local/session storage.
- Six Infinity Stones, community/committee/membership/task/evaluation/event workflows, bilingual English/Arabic RTL UI and theme/responsive pages verified together through API, browser and internal UAT suites.

### Verification results

| Suite | Command | Result | Date / tree |
|---|---|---|---|
| Static checks | `C:\xampp\php\php.exe tests\static_checks.php` | **37 / 37 PASS, 0 FAIL** | 2026-12-19, packaged release tree (PHP 8.3.37, MariaDB 10.11.19) |
| API integration | `C:\xampp\php\php.exe tests\api_integration.php` | **865 / 865 PASS, 0 FAIL** | 2026-12-19, packaged release tree |
| Browser smoke | `node tests\browser_smoke.mjs` | **65 / 65 PASS, 0 FAIL** | 2026-12-19, packaged release tree |
| Static checks (internal UAT cycle) | `tests/static_checks.php` | 37 / 37 PASS | 2026-12-18 |
| API integration (internal UAT cycle) | `tests/api_integration.php` | 865 / 865 PASS | 2026-12-18 |
| Browser smoke (internal UAT cycle) | `tests/browser_smoke.mjs` | 65 / 65 PASS | 2026-12-18 |
| UAT acceptance + security (internal, not shipped) | `tests/uat.php` (isolated `avengers_assemble_uat`) | 44 / 44 cases PASS; 1,498 / 1,498 assertions PASS | 2026-12-18 |
| UAT browser + Apache checks (internal, not shipped) | `tests/uat_browser.mjs` | 177 / 177 PASS | 2026-12-18 |

The public release suites create and drop their own throwaway `aa_test_static_*`, `aa_test_it_*` and `aa_test_ui_*` databases and never touch `avengers_assemble`. Internal UAT ran against a dedicated `avengers_assemble_uat` database; the production database and unrelated databases were left untouched, and the UAT database was retained by maintainers after verification.

### Upgrade / installation notes

- Copy `backend/config.example.php` to `backend/config.local.php` and set real database/SMTP values; never commit or ship it.
- Apply `database/schema.sql` then `database/migrations/003_b2_platform.sql` **once** on a new database and verify 26 tables. If you already have the 26-table schema, no schema change is required by this release.
- Keep the root `.htaccess` and `backend/.htaccess` in place and confirm `AllowOverride` is enabled (403 probes in [INSTALLATION.md](INSTALLATION.md#10-verify-apache-protection)).
- Back up any existing database before future migrations. Do not apply the obsolete `002_b21_auth.sql`.
- For production, complete the hardening checklist in [SECURITY.md](SECURITY.md#production-prerequisites) and [INSTALLATION.md](INSTALLATION.md#11-production-checklist).

### Known limitations

- Apache/XAMPP vhost behavior and real SMTP delivery were not exercised in the build environment; verify on the target host.
- No third-party penetration test/DAST/fuzzing, formal W3C/accessibility/screen-reader audit, native Arabic proofreading or real mobile-device testing was performed.
- No two-factor authentication, email verification, password history/expiry, or audit retention/pagination is implemented.
