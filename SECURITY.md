# Security Policy and Architecture

This document describes the security controls that are actually implemented in the PHP backend, Apache rules and front end of Avengers Assemble, how they were verified, and what must be done before public production traffic. Browser permission checks are a **UI mirror only**; the server re-checks every rule.

## Security architecture and trust boundaries

- **Single API entry point:** all backend traffic goes through root `api.php` (`api.php?action=...`), which requires `backend/bootstrap.php` and the action files under `backend/actions/`. The acting user always comes from the PHP session, never from request data.
- **Deny-by-default web server rules:** `backend/.htaccess` denies all direct HTTP access to backend source/config/storage for Apache 2.4 (`Require all denied`) and 2.2 (`Deny from all`). The root `.htaccess` disables directory indexes, denies `backend/`, `database/`, `tests/`, `docs/`, dotfiles and sensitive extensions (`.sql`, `.md`, `.log`, `.eml`, `.ini`, `.env`, backups, temp/editor files), unsets `X-Powered-By`, and adds security headers/CSP to static HTML and assets.
- **Configuration outside the release:** the public archive contains only placeholder `backend/config.example.php` and `backend/lib/config_fallback.php`; `backend/config.php`, `backend/config.local.php`, runtime storage, logs, mail and evidence are excluded and ignored by `.gitignore`. For production, keep `config.local.php` readable only by the web-server user and deny access in the vhost if `.htaccess` cannot be used.
- **Data layer:** PDO with `ATTR_EMULATE_PREPARES => false` and bound parameters; transactions/savepoints for multi-row writes; composite foreign keys for community isolation; `audit_log` has no cascading FKs so audit history survives account/community deletion.
- **Client storage:** no application data or sessions are kept in `localStorage`/`sessionStorage`; only display preferences (`aa_pref_*`), active community context (`aa_ctx_*`) and a storage probe remain. No client-side password hashing or offline auth fallback exists.

## Authentication and sessions

- **Password storage:** PHP `password_hash($password, PASSWORD_DEFAULT)` and `password_verify()`. No password or client-side hash is ever stored by the browser. Password rule (server + UI): at least 8 characters with upper and lower case letters and a number; change-password rejects reusing the current password.
- **Session cookie:** `AA_SESSION` (configurable via `security.session_name`), `HttpOnly=true`, `SameSite=Lax` (configurable), and `Secure` automatically when HTTPS is detected or forced with `security.cookie_secure=true`. Session id is regenerated with `session_regenerate_id(true)` on login; logout destroys the session and expires the cookie.
- **Session versioning:** `users.session_version` is included in the session check. Changing a password, resetting a password, suspending/deleting an account or promoting an account bumps it, invalidating all existing sessions for that user (the current session is re-established after an intentional password change).
- **Idle timeout:** sessions expire after `security.session_lifetime` (default 8 hours).
- **Login separation:** the member login refuses Super Admin accounts and the staff login (`platform-admin/login.html`, `audience: "admin"`) refuses everyone else, both with the same generic invalid-credentials response. This is enforced by the API, not just by which page is open.
- **Public registration** can never create a Super Admin or grant a platform role. Super Admins are created/promoted only with the CLI seeder `backend/seed_super_admin.php` (hidden password prompt / `AA_SEED_PASSWORD` / explicit `--password`) or by an existing Super Admin.
- **Last-Super-Admin protection:** the last active Super Admin cannot be suspended, demoted or deleted. Account deletion is additionally blocked while the account is an active community President that must be transferred first.

## CSRF, origin and request safety

- Every state-changing action is `POST` with a JSON body; the two read actions (`bootstrap`, `platform_inspect`) are `GET` only and reject `POST`.
- CSRF token is stored in the session and returned by `bootstrap`; each mutating action calls `aa_require_csrf()`, which accepts the `X-CSRF-Token` request header or the legacy `_csrf` form field in `$_POST` (not `_csrf` inside a JSON body). The token is rotated on login and after a 419 refresh.
- `aa_check_origin()` compares the `Origin` host/port to `HTTP_HOST` and rejects mismatches; a missing `Origin` (e.g. non-browser clients) is allowed, but CSRF still applies.
- The front-end client (`js/api.js`) retries once on HTTP 419 after refreshing the bootstrap token and dispatches `aa-session-expired` on 401 to redirect to the correct login door.
- Request bodies are read as JSON with a size limit and strict type helpers (`aa_int`, `aa_str`, `aa_raw_str`, etc.). Non-string/array inputs for query parameters (`action[]=...`) or raw string fields (`password`, `decision`, `status`, flags) are rejected or coerced safely without PHP array-to-string warnings. Unknown/extra fields are ignored, and ids are always re-loaded from the database before permission checks.
- **SQL injection:** all database access uses PDO prepared statements with bound parameters. The only identifier interpolation is an internal closure in `backend/lib/bootstrap_data.php` whose table/order arguments are literal call sites; `tests/static_checks.php` checks that no other SQL string carries PHP variables.
- **HTTP 419 under Apache:** `aa_json()` explicitly emits `HTTP/1.1 419 Page Expired` so Apache `mod_php` does not convert the non-standard status 419 into HTTP 500; browsers can refresh the CSRF token and retry.
- **Rate limiting:** fixed windows stored in `rate_limits` with SHA-256-hashed bucket keys (no raw emails/usernames), using `INSERT ... ON DUPLICATE KEY UPDATE`:
  - `register`: 8/hour per IP
  - `login`: 10/15 min per IP + identifier
  - `forgot_password`: 5/hour per IP
  - `reset_password`: 10/hour per IP
  - Fail-closed: if the rate-limit store is unavailable, the request is refused with HTTP 503 `Service temporarily unavailable. Please try again shortly.` and the error is logged (never silently unlimited).

## Authorization and business-rule enforcement (server-side)

Authorization lives in `backend/lib/permissions.php` and the action handlers, using an actor built from the **session user** plus database rows (`memberships`, `committee_members`, `communities`).

- **Platform Super Admin is read-only inside communities:** can create/manage communities, accounts, Super Admins and applications, and read `platform_inspect`, but gains no review/appointment/task/event/HR power from the platform role. A Super Admin who joins a community has only the powers of that membership.
- **Community isolation / IDOR:** every write loads the target row, derives `community_id` from the stored row, and checks the actor's permission in that community. Cross-community ids (committee, task, submission, event, evaluation, nomination, target lists) are rejected; composite foreign keys in the schema add a second structural layer.
- **President / Vice President authority:** only President/VP appoint, promote or demote (Heads/VHs only nominate); only the President chooses the VP, transfers presidency or deletes the community. A Vice President must already hold a committee seat; the initial President of a brand-new community is the documented bootstrap exception. An appointment referencing a `nominationId` locks that nomination row, verifies it matches the community/committee/nominee/position and is still pending, and consumes it in the same transaction (no replay/mismatch). A removed member cannot be appointed; reactivating a former member through a community request resets their role to plain `member`, while approving a **stale** request for an already-active membership (e.g. active Vice President) never demotes that member.
- **Committee last-seat and leadership rules:** removing/leaving a committee is refused when it would leave an active member with zero committees (with a leader-specific message requiring the President/VP to keep an active committee seat). Every Head/Vice Head, Vice President and staying/demoted President must hold an active committee seat. Removing a member who holds a committee leadership seat succeeds transactionally and records the lost seat in `position_history`.
- **Two-stage committee join:** the Head/Vice Head of the target committee approves first; a President/VP who is a **different person** gives final approval. The database `ck_jr_two_people` constraint and PHP both enforce the difference. Community membership and committee membership are separate; no committee access exists before final approval. Removed members cannot rejoin; pending join requests are cancelled on removal.
- **Committee Head/Vice Head only review submissions** of their own committee; rejection requires feedback; closed/approved/locked states are enforced; assignees must be committee members and cannot be removed after submitting.
- **Six Infinity Stones:** exactly six sequential stages in the order Power, Space, Reality, Soul, Mind, Time, with non-overlapping leader-set dates per season; the active stage is computed from the configured timezone's today, never from profile/login activity. Task due dates must fall inside the stage; submissions are accepted only while the stage is active; season overlap/order/duplicate-name checks are server-side.
- **Events/announcements:** scope to whole community or selected committees is derived from stored rows; leaders manage all, Heads/VHs only committees they lead; event times use a consistent timezone; registration, capacity, visibility, cancellation and attendance rules are enforced. Attendance can only be marked after event start, uses strict booleans, and cannot be marked or cleared on a cancelled event. Cancelling a registration/event releases event capacity as defined by the workflow.
- **HR evaluation workflow:** Head/VH writes for a member of their committee; drafts are author-only; submit moves to review; rejection/revise requires history; author and subject can never review. Non-HR-written evaluations are reviewed by the HR Head/VH; **HR-written evaluations are reviewed by the Head/Vice Head of the evaluated member's committee** (no generic `evaluations.review` permission required); members can view their own non-draft evaluations; approved evaluations are visible to President/VP; Super Admin sees all read-only.
- **Snapshot scoping:** `bootstrap` narrows rows to what the caller may read. HR Head/Vice Head status covers evaluations only and does not grant visibility of every task, submission, event, registration or announcement in the community. Community-wide visibility is limited to President/VP (and Super Admin read-only); regular members see their own rows and rows for committees they lead. Deleted accounts are excluded from the snapshot users list.
- **Account deletion cleanup:** deletion anonymises the account and transactionally cancels memberships, committee seats, join requests, community requests/applications, active event registrations and pending nominations where the user is the nominee, releasing any held event seat. Deleted accounts cannot sign in, reactivate, be promoted or be re-added through removed-member paths.
- **Audit logging:** every mutation writes `audit_log` (actor, community, target, action, detail/changes) inside the transaction, including profile/avatar updates and evaluation edits. Leaders see their community's audit; Super Admin sees the platform trail.
- **Transactions:** multi-row writes use `aa_tx()` with PDO transactions and nested savepoints; failures roll back cleanly, including member removal/committee cleanup, community/join/platform/season/task/event/HR mutations, account deletion, profile/avatar updates and password resets.

## Password recovery and the development mailer (honesty)

- `forgot_password` returns the same generic message and response shape so account existence is not revealed: unknown, suspended and active emails receive identical status, message and `mail` metadata (in dev mode). Only an active account whose reset-link echo is enabled **outside production** adds `dev_reset_link` + `dev_expires_at`. For active accounts it creates a random single-use token (64 hex chars from `random_bytes(32)`): only its SHA-256 hash is stored in `password_resets`, it expires after 1 hour, and previous unused tokens for the user are marked used. All sessions for the user are invalidated on reset (`session_version` increment).
- A reset token is validated and consumed atomically when `reset_password` is submitted: the row is selected `FOR UPDATE` inside a transaction, a conditional `UPDATE ... WHERE used_at IS NULL` must affect exactly one row, remaining tokens are marked used, the password hash is updated and the reset is audited. Invalid/expired links are rejected with a generic message.
- **No email is actually sent in development.** `mail.transport = 'dev'` writes the complete message to `backend/storage/mail/mail-*.eml` and returns `sent: false, transport: 'dev'`; the API text explicitly says **"No email was sent."** Testers read the `.eml` file or enable the dev reset link only in development. In SMTP mode the API returns only the generic `{ok, message}` (no delivery-result reflection that could reveal account existence); failures are logged to `backend/storage/logs/mail.log`.
- `security.dev_show_reset_link` / `AA_DEV_SHOW_RESET_LINK=1` adds `dev_reset_link` + `dev_expires_at` only for active accounts and **only when `app.env !== 'production'`**. Set `app.env = 'production'`, `mail.transport = 'smtp'` and real SMTP credentials for production. SMTP delivery itself was not verified in the build environment.

## Output escaping, error handling and hardening

- User-controlled text rendered by page scripts goes through `Kit.esc` / `UI.escapeHtml` before `innerHTML` (audited by code review and static usage scan plus a stored-XSS browser regression test; no dedicated XSS fuzzing was performed).
- API errors return only safe human-readable messages (`{ok:false, error, field}`); uncaught exceptions are logged server-side and answered with `A server error occurred. Please try again.` Error responses do not leak stack traces or SQL errors.
- `display_errors` is off in `backend/bootstrap.php`; `backend/.htaccess` denies direct HTTP access to PHP source, config, storage and logs.
- JSON API responses (`aa_json()`) send `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, `Cache-Control: no-store`, `Permissions-Policy: geolocation=(), microphone=(), camera=()`, and `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'`.
- The root `.htaccess` adds equivalent headers/CSP for static HTML pages (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, `Content-Security-Policy`) and content-type/referrer headers for static assets, and unsets `X-Powered-By`.
- **No file uploads:** there is no upload endpoint. Avatars are selected from a fixed server-side slug allowlist (`AA_AVATARS`) mapped to static files under `assets/`; profile/community images are not accepted as files or paths.
- `.gitignore` excludes `backend/config.local.php`, `backend/config.php`, `.env`/secret env files, database dumps/backups, logs/temp files, runtime storage/sessions, mail files, UAT evidence, dependencies and OS/editor files.

## Production prerequisites

Complete these before exposing the app to untrusted/public traffic:

1. **HTTPS/TLS:** install a valid certificate; redirect HTTP → HTTPS; add HSTS; set `security.cookie_secure = true` (or leave `null` so HTTPS detection sets it); verify the session cookie has `Secure`, `HttpOnly` and `SameSite`.
2. **Production environment flags:** set `app.env = 'production'`, `security.dev_show_reset_link = false`, do not set `AA_DEV_SHOW_RESET_LINK`; set `app.timezone` and `security.base_url` to the public HTTPS URL.
3. **Database account:** create a dedicated least-privilege MariaDB/MySQL user with a strong password for `avengers_assemble`; update `backend/config.local.php`; ensure it is readable only by the web-server user and not served publicly (verify 403); bind the database to localhost.
4. **Real SMTP:** configure `mail.transport = 'smtp'` and SMTP host/port/user/password/secure/from; test forgot-password end-to-end and verify reset works; confirm failures log safely without revealing tokens; remove dev mail artifacts.
5. **Web server hardening:** keep root `.htaccess` and `backend/.htaccess` active (`AllowOverride All`) or replicate their deny rules in the vhost; confirm 403 probes for `/backend`, `/database`, `/tests`, `/docs`, dotfiles and sensitive extensions; consider removing `tests/`, `docs/` and `*.md` from the public web root; keep `backend/config.php` and `backend/config.local.php` non-public and never commit them.
6. **Runtime storage:** make `backend/storage/` writable by the Apache/PHP user (created on demand for logs/mail), outside public access; set retention/monitoring for error logs, `mail.log`, `audit_log` and `rate_limits`.
7. **Backups/recovery:** take a verified backup of the production database before future migrations/updates and confirm restore; keep `database/schema.sql` + `database/migrations/003_b2_platform.sql` alongside backups. Migration files are one-shot — do not re-apply `003_b2_platform.sql` or the superseded `002_b21_auth.sql`.
8. **Operational hygiene:** preserve existing production Super Admin credentials; create additional Super Admins only with operational need; do not run internal UAT/test harnesses against production data; review the [go-live checklist](INSTALLATION.md#11-production-checklist).

## Verification performed

On the packaged release tree (2026-12-19):

- `tests/static_checks.php`: **37/37** — PHP/JS syntax, HTML scripts/assets/landmarks/Arabic dictionary, forbidden client-side patterns, routes vs front-end calls, POST+CSRF checks on mutating handlers, SQL interpolation scan, security files, and schema/migration/`validate_mysql.sql` on a throwaway database.
- `tests/api_integration.php`: **865/865** — unauthenticated/wrong-role/IDOR access, CSRF missing/stale/rotation, cross-origin rejection, suspended accounts, login doors, last-Super-Admin guards, President transfer/deletion blockers, two-approver rule, nomination matching/consumption, leader last-seat rules, removed-member appointment block and former-VP role reset, HR snapshot scoping, evaluation reviewer rules including HR override and own-evaluation visibility, workflow transitions, rate limits, safe errors, forgot-password non-enumeration and production dev-link gate, reset token single-use/expiry/session invalidation, deleted-account seat release and snapshot exclusion, seeder hidden-prompt refusal, security headers, session cookie flags, schema/migration and audit assertions.
- `tests/browser_smoke.mjs`: **65/65** — real headless Chrome over HTTP with zero console/page errors across auth, admin, community pages, stored-XSS bio escaping, change-password and reset flows.
- Internal UAT (not shipped publicly): 44/44 acceptance/security cases (1,498 assertions) and 177/177 browser/UI/RTL/theme/responsive/Apache checks passed on identical code, including Apache 419 behavior and production non-interference checks.

## Known limitations / out of scope

- Apache/XAMPP vhost and `.htaccess` behavior were prepared but not exercised in the build environment; PHP's built-in server + MariaDB were used for automated suites. Confirm Section 10 of [INSTALLATION.md](INSTALLATION.md) on your Apache host.
- Real SMTP delivery, bounce handling and inbox reset flow were not tested; HTTPS/HSTS, WAF/CDN and OS/network hardening were not tested.
- No third-party penetration test, DAST or fuzzing was run. Output escaping was audited by code review and one stored-XSS browser regression test.
- No two-factor authentication, email verification, password history/expiry, or audit retention/pagination.
- Google Fonts are requested from the network (cosmetic; fallback works offline). Native Arabic wording review, W3C/accessibility/screen-reader audit and real mobile device testing were not performed.
- Failure-injection for rate-limit store 503 and SMTP outage logging was verified by code inspection, not fault injection.

## Responsible disclosure

Please **do not** open a public issue for a suspected security vulnerability. Report it privately to the project maintainers (the repository owner or the course/team supervisor) with:

- the affected page/action or file path,
- steps to reproduce on a test/staging instance (never against real user data),
- expected vs actual behavior, and any relevant logs **without** passwords, tokens, session cookies or personal data.

Allow maintainers time to confirm and fix the issue before any public disclosure. Do not access, modify or exfiltrate data that does not belong to you. This is a student/fan project provided without a commercial support or bug-bounty program.
