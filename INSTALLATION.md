# Installation Guide

Install Avengers Assemble on Windows with **XAMPP** (Apache 2.4 + PHP 8.3+ + MariaDB/MySQL). The same steps apply to WAMP/LAMP with path adjustments. For a concise overview see [README.md](README.md); for security controls and the production checklist see [SECURITY.md](SECURITY.md).

> **What was verified:** PHP 8.3.37 CLI / built-in server + MariaDB 10.11.19 running all automated suites (see [CHANGELOG.md](CHANGELOG.md)). Apache vhost / `.htaccess` behavior and real SMTP delivery were not exercised in the build environment; after installing, confirm the Apache checks in [Section 10](#10-verify-apache-protection) on your machine.

## 1. Requirements

- **XAMPP** with **PHP 8.3 or newer** (`pdo_mysql` enabled; also `curl`, `mbstring`, `openssl`).
- **MariaDB 10.2.1+** or **MySQL 8.0.16+** (required for CHECK constraints and generated columns). MariaDB 10.11 was used for testing.
- Windows, macOS or Linux with Apache 2.4 (`AllowOverride` enabled for `.htaccess`), or another web server configured with the equivalent access rules.
- A modern browser (Chrome/Edge/Firefox).
- Optional for tests: Node.js 22+ with an installed Chrome/Edge (browser smoke test).

Verify from PowerShell:

```powershell
C:\xampp\php\php.exe -v
C:\xampp\php\php.exe -m | findstr /I "pdo_mysql curl"
C:\xampp\mysql\bin\mariadb.exe -u root -e "SELECT VERSION();"
```

Start **Apache** and **MySQL** in the XAMPP Control Panel and confirm both show running.

## 2. Copy the release

Extract the release ZIP so the project root is:

```text
C:\xampp\htdocs\avengers-assemble
```

The archive intentionally **does not contain**:

- `backend/config.php` or `backend/config.local.php` (local/private configuration)
- `backend/storage/` runtime files (logs, mail, sessions)
- database dumps, logs, test evidence or `.git`

It **does contain** `backend/config.example.php`, `backend/lib/config_fallback.php`, `backend/.htaccess`, the root `.htaccess`, `database/schema.sql`, `database/migrations/003_b2_platform.sql`, tests and documentation.

## 3. Create the database

The schema and the numbered migration are separate:

1. `database/schema.sql` — 22 tables, 44 foreign keys, 8 CHECK constraints.
2. `database/migrations/003_b2_platform.sql` — adds `users.account_type`, `users.session_version`, updates `users.status`, adds `communities.category`, and creates `community_requests`, `community_applications`, `password_resets`, `rate_limits`. Final schema: **26 tables, 51 foreign keys, 8 CHECK constraints**.

> **Important:** `003_b2_platform.sql` is a one-shot migration meant to run **once** after `schema.sql` on a new/empty database (or a revision-2 database). Do not re-run it. It supersedes the old `002_b21_auth.sql` from an earlier package — do not apply both. Back up any existing database before importing or migrating; never run test scripts against a database whose data you want to keep.

### Command line (recommended)

```powershell
C:\xampp\mysql\bin\mariadb.exe -u root -e "CREATE DATABASE avengers_assemble CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
cmd /c "C:\xampp\mysql\bin\mariadb.exe -u root avengers_assemble < database\schema.sql"
cmd /c "C:\xampp\mysql\bin\mariadb.exe -u root avengers_assemble < database\migrations\003_b2_platform.sql"
C:\xampp\mysql\bin\mariadb.exe -u root -e "SELECT COUNT(*) AS tables_count FROM information_schema.TABLES WHERE TABLE_SCHEMA='avengers_assemble';"
```

The last query must return **26**. If XAMPP's `root` account has a password, add `-p` to each command.

### phpMyAdmin (alternative)

1. Open `http://localhost/phpmyadmin`.
2. Create a database named `avengers_assemble` with collation `utf8mb4_unicode_ci`.
3. Select it, open **Import**, and import `database/schema.sql`.
4. Import `database/migrations/003_b2_platform.sql`.
5. Confirm the database has 26 tables and that `stones` contains the six Infinity Stones.

### Recommended: dedicated database user

Do not use `root` in production. After importing with an administrative account, create a least-privilege user for the app (choose your own strong password; do not reuse the placeholder):

```sql
CREATE USER 'avengers_app'@'localhost' IDENTIFIED BY 'YOUR_STRONG_PASSWORD_HERE';
GRANT SELECT, INSERT, UPDATE, DELETE ON avengers_assemble.* TO 'avengers_app'@'localhost';
FLUSH PRIVILEGES;
```

The application and CLI seeder need only DML privileges for normal operation.

## 4. Configure the backend

Copy the example configuration and edit it:

```powershell
Copy-Item backend\config.example.php backend\config.local.php
notepad backend\config.local.php
```

Minimum values to review:

```php
'db' => [
    'host' => '127.0.0.1',
    'port' => 3306,
    'name' => 'avengers_assemble',
    'user' => 'avengers_app',
    'pass' => 'YOUR_STRONG_PASSWORD_HERE',
    'charset' => 'utf8mb4',
],
'app' => [
    'timezone' => 'UTC',          // season/stone "today" uses this timezone
    'env' => 'production',        // use 'development' only for the dev reset-link helper
    'name' => 'Avengers Assemble',
],
'mail' => [
    'transport' => 'dev',         // 'dev' writes .eml files and sends NOTHING; 'smtp' for real mail
    'from' => 'no-reply@example.invalid',
    // smtp_host, smtp_port, smtp_user, smtp_pass, smtp_secure ('tls' or 'ssl')
],
'security' => [
    'session_name' => 'AA_SESSION',
    'cookie_secure' => null,      // automatic on HTTPS; set true in production behind HTTPS
    'cookie_samesite' => 'Lax',
    'session_lifetime' => 60 * 60 * 8,
    'dev_show_reset_link' => false,
    'base_url' => 'https://your-domain.example/avengers-assemble',
],
```

How configuration is loaded in this release:

1. If `backend/config.php` exists (development working copy only), it loads defaults, then `backend/config.local.php`, then environment variables.
2. In the release archive (without `backend/config.php`), `backend/lib/config_fallback.php` loads `backend/config.example.php` defaults, overlays `backend/config.local.php`, then applies environment overrides.

Supported environment overrides (intended for isolated tests/CI): `AA_DB_HOST`, `AA_DB_PORT`, `AA_DB_NAME`, `AA_DB_USER`, `AA_DB_PASS`, `AA_TIMEZONE`, `AA_ENV`, `AA_MAIL_TRANSPORT`, `AA_DEV_SHOW_RESET_LINK`, `AA_SESSION_SAVE_PATH`, `AA_BASE_URL`, and `AA_CONFIG_LOCAL` (path to an extra PHP array override for test runners). `AA_SEED_PASSWORD` is used only by the CLI seeder.

Keep `backend/config.local.php` out of source control and public archives. It is ignored by `.gitignore` and `backend/.gitignore`, and `backend/.htaccess` denies HTTP access to it. Confirm PHP can read it and that the web-server user can write `backend/storage/` (created on demand for logs/mail).

## 5. Create the first Platform Super Admin

There is **no public Super Admin sign-up** and no browser-console helper. Run the CLI seeder from the project root on the server, using the same configuration as the app:

```powershell
C:\xampp\php\php.exe backend\seed_super_admin.php --email=admin@example.com --username=admin
```

- If `--password` is omitted, the seeder reads `AA_SEED_PASSWORD` or prompts without echoing input. On Windows it uses PowerShell `Read-Host -AsSecureString`; if input cannot be hidden or there is no interactive terminal, it refuses and exits without changing anything — pass `AA_SEED_PASSWORD` or `--password=...` explicitly in that case.
- Prefer the hidden prompt or `AA_SEED_PASSWORD` over `--password=...` on shared machines so the password is not left in shell history.
- Password rule: at least 8 characters with upper and lower case letters and a number.
- Optional: `--dob=YYYY-MM-DD` (default `1990-01-01`), `--set-password` when promoting an existing account.
- If the email and username both belong to the same active account, it is promoted to Super Admin and reactivated. Its password is **not** overwritten unless `--set-password` is passed. Deleted accounts cannot be promoted. Email and username belonging to different accounts is refused.
- Every seed/promote action is written to `audit_log`.

Example with an environment variable (PowerShell):

```powershell
$sec = Read-Host -AsSecureString
$env:AA_SEED_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringAuto(
    [Runtime.InteropServices.Marshal]::SecureStringToBSTR($sec)
)
C:\xampp\php\php.exe backend\seed_super_admin.php --email=admin@example.com --username=admin
Remove-Item Env:\AA_SEED_PASSWORD
```

Alternatively, run the command interactively without `--password` and let the script's own hidden prompt read it.

## 6. Open the site

With Apache and MySQL running:

- Public site: `http://localhost/avengers-assemble/index.html`
- Member login: `http://localhost/avengers-assemble/login.html`
- Staff login: `http://localhost/avengers-assemble/platform-admin/login.html` (also linked as **Staff access** under the member login form)

For testing without Apache, from the project root:

```powershell
C:\xampp\php\php.exe -S 127.0.0.1:8080 -t .
```

Then open `http://127.0.0.1:8080/index.html`. Do not open pages via `file://` — the API and cookies require HTTP.

## 7. Apache / XAMPP notes

- The root `.htaccess` sets `Options -Indexes`, denies `backend/`, `database/`, `tests/`, `docs/`, dotfiles and sensitive extensions (`.sql`, `.md`, `.log`, `.eml`, `.env`, backup/temp files), unsets `X-Powered-By` and adds security headers/CSP to static HTML and assets.
- `backend/.htaccess` additionally denies all direct HTTP access to backend source/config/storage/logs for both Apache 2.4 (`Require all denied`) and 2.2 (`Deny from all`).
- XAMPP's default Apache configuration uses `AllowOverride All`, so `.htaccess` works. If you disable `.htaccess`, configure equivalent deny rules for `/avengers-assemble/backend` (and preferably `/database`, `/tests`, `/docs`) in your vhost.
- No URL rewriting is required: root `api.php` is the only HTTP entry point into PHP backend code.
- Front-end paths are relative, so the app works under `/avengers-assemble/` or at a domain root.

## 8. First-run checklist

1. Open `index.html`, then `register.html`; create a **Member** or **President** account.
2. Sign in as the Super Admin at `platform-admin/login.html`; `admin.html` should show the Overview and the read-only **Inspector** tab.
3. As a President account, apply at `apply-community.html`; as Super Admin approve the application in **Applications** (or create a community directly).
4. Join a community from **Explore**; approve the community request as President/VP, request a committee, approve it first as committee Head/Vice Head and then as President/VP (**must be a different person**).
5. Create committees, a season with its six stone stages, tasks, events and announcements; confirm events/tasks/evaluations respect role and committee rules.
6. Try **Forgot password**:
   - With the default `mail.transport = 'dev'`, the complete message is written to `backend/storage/mail/mail-*.eml` and **no real email is sent**; the API reports `sent: false, transport: "dev"` and says "No email was sent."
   - Open the link from the `.eml` file (or, in development only with `app.env` not `production` and `dev_show_reset_link = true`, use `dev_reset_link`) to set a new password. Reset tokens are single-use, stored only as SHA-256 hashes, expire after 1 hour and invalidate existing sessions.
   - For real mail, set `app.env = 'production'`, `mail.transport = 'smtp'` and configure SMTP; real SMTP delivery was **not verified** in the build environment.

## 9. Running the test suites

The release test suites are self-contained. They create and drop their own random throwaway databases (`aa_test_static_*`, `aa_test_it_*`, `aa_test_ui_*`) and **never** use `avengers_assemble` or other existing databases.

From the project root with MySQL/MariaDB running:

```powershell
C:\xampp\php\php.exe tests\static_checks.php
C:\xampp\php\php.exe tests\api_integration.php
node tests\browser_smoke.mjs
```

- Default database client: `C:\xampp\mysql\bin\mariadb.exe` (fallback `mysql.exe`), host `127.0.0.1`, user `root`, empty password — matching default XAMPP. Override with `AA_TEST_MARIADB`, `AA_TEST_PHP`, `AA_TEST_CHROME`.
- The browser smoke test requires Node.js 22+ (built-in `fetch`/`WebSocket`) and Chrome or Edge; it cleans up its temporary database, browser profile, sessions and dev mail files.
- Expected results for this release: static `37/37`, API integration `865/865`, browser smoke `65/65`.
- Do not run test harnesses against a production database. Internal UAT harnesses/reports are not included in this public release.

## 10. Verify Apache protection

With Apache running and the project at `C:\xampp\htdocs\avengers-assemble`, confirm (replace the host if different):

| Request | Expected |
|---|---|
| `GET http://localhost/avengers-assemble/backend/config.local.php` | **403** Forbidden |
| `GET http://localhost/avengers-assemble/backend/lib/db.php` | **403** Forbidden |
| `GET http://localhost/avengers-assemble/database/schema.sql` | **403** Forbidden |
| `GET http://localhost/avengers-assemble/tests/static_checks.php` | **403** Forbidden |
| `GET http://localhost/avengers-assemble/.htaccess` | **403** Forbidden |
| `POST http://localhost/avengers-assemble/api.php?action=register` without CSRF/valid session | **419** (or 401/400 depending on route) JSON, not 500 |
| Static page such as `/avengers-assemble/index.html` | **200** with `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, `Permissions-Policy` and CSP headers; no `X-Powered-By` |

If any of these fail, check `AllowOverride All` in `httpd.conf`/vhost and ensure the root `.htaccess` is present. If `.htaccess` cannot be used, deny `/backend`, `/database`, `/tests`, `/docs` and sensitive file extensions in the vhost configuration directly.

## 11. Production checklist

- [ ] `app.env = 'production'`; `security.dev_show_reset_link = false`; no `AA_DEV_SHOW_RESET_LINK` in the environment.
- [ ] Serve over HTTPS with a valid certificate; redirect HTTP → HTTPS and add HSTS; set `security.cookie_secure = true` (or leave `null` so it follows detected HTTPS). Session cookies are `HttpOnly` + `SameSite=Lax` by default.
- [ ] Dedicated least-privilege database user with a strong password (not `root`); `backend/config.local.php` readable only by the web-server user; MariaDB bound to localhost.
- [ ] Real SMTP configured and tested end-to-end; failures logged to `backend/storage/logs/mail.log` without exposing reset tokens; remove any dev `.eml` files.
- [ ] Set `security.base_url` to the public HTTPS URL.
- [ ] Confirm Apache 403/419/header checks in [Section 10](#10-verify-apache-protection).
- [ ] Ensure `backend/storage/` is writable outside public access; monitor logs and `audit_log`; define retention/backup procedures.
- [ ] Remove `tests/`, `docs/` and `*.md` from the public web root if your deployment policy requires it (they are already denied by `.htaccess`), and never deploy `backend/config.php` or private config.
- [ ] Preserve existing production Super Admin credentials; do not create extra Super Admins without operational need.
- [ ] Schedule and verify database backups; keep `database/schema.sql` and `database/migrations/003_b2_platform.sql` with the backup.

See [SECURITY.md](SECURITY.md) for the full security architecture and [CHANGELOG.md](CHANGELOG.md) for verified fixes and test results.

## 12. Troubleshooting

| Symptom | Likely cause / fix |
|---|---|
| "Cannot reach the server" / API error banner | Apache/PHP not running, or the site was opened via `file://`. Open through HTTP. |
| "The database is unavailable. Check backend/config.local.php." | Wrong DB name/user/password/host in `backend/config.local.php` (or `AA_*` env vars); MySQL not running; `pdo_mysql` missing. |
| "Unknown API action." / 404 | `api.php` missing from project root or wrong `action` spelling. Use the pages on the same host/port that serves `api.php`. |
| Login returns to login / session lost | Cookies blocked; host/port mismatch; session save path not writable. Check DevTools → Application → Cookies for `AA_SESSION` (HttpOnly). Verify `security.base_url` and access URL agree. |
| "Your security token expired" / HTTP 419 | Session/CSRF token rotated after login or idle timeout. Reload the page and retry. |
| 500 on mutating request under Apache | Confirm the root `.htaccess` and `backend/lib/http.php` from this release are present; fix sync must return 419 for CSRF failures. Check PHP error log. |
| Forgot password says sent but no mail arrives | Expected with `mail.transport = 'dev'`: read `backend/storage/mail/*.eml`. For real delivery configure SMTP and `app.env = 'production'`. |
| 403 on `api.php` or static files | Check `.htaccess`/vhost rules: only `backend/`, `database/`, `tests/`, `docs/` and sensitive extensions should be denied. |
| Permission denied writing logs/mail | Make `backend/storage/` writable by the Apache/PHP user (it is created on demand). |
| Seeder says "Could not hide password input" | No interactive terminal or hidden input unavailable. Provide `AA_SEED_PASSWORD` or `--password=...` explicitly, or run interactively. |
| Tests cannot connect | Start MySQL. Tests default to `127.0.0.1`, user `root`, empty password (XAMPP defaults); override with `AA_TEST_MARIADB`, `AA_TEST_PHP`. |
| `validate_mysql.sql` reports 2 structure failures after migration | Expected: it validates `schema.sql` alone. Run it before migration 003 or use `tests/static_checks.php`, which automates the order. |
