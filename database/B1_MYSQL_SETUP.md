# Phase B1 â€” validating `schema.sql` on a real MySQL / MariaDB

**Status: DONE (2026-12-17) on MariaDB 10.11.19 (XAMPP binaries, `127.0.0.1`).**
`database/schema.sql` imported cleanly (22 tables, 44 foreign keys, 8 CHECK constraints) and `database/validate_mysql.sql` reported **94 PASS / 0 FAIL**. The migration `database/migrations/003_b2_platform.sql` was then imported cleanly, giving the final schema of **26 tables, 51 foreign keys, 8 CHECK constraints**. `database/schema.sql` was not changed after the real import (the B1 revision stays intact; all later additions live in the numbered migration).

The steps below remain the manual way to reproduce the validation on any XAMPP/MySQL machine. For the full application installation (including migration 003, `config.local.php`, the Super Admin seeder and the site itself) follow [`INSTALLATION.md`](../INSTALLATION.md) and [`docs/DATABASE.md`](../docs/DATABASE.md).

> **Important:** `validate_mysql.sql` validates `schema.sql` **alone**. Run it before applying migration 003. On a database that already has migration 003 it reports two expected structure mismatches (it sees 27 tables including `b1_results` and 51 FKs, while B1 expects 22 + 1 and 44). `tests/static_checks.php` automates the correct order.

## 1. Install and start XAMPP (Windows)
1. Download XAMPP (PHP 8.3+ with MariaDB 10.2.1+ / MySQL 8.0.16+) from apachefriends.org and install to `C:\xampp`.
2. Open **XAMPP Control Panel** â†’ click **Start** next to **MySQL** (Apache is not needed for B1). Port 3306 must turn green.
3. From a terminal:
   ```powershell
   C:\xampp\mysql\bin\mariadb.exe -u root -e "SELECT VERSION(), @@version_comment;"
   ```
   *(default XAMPP root has an empty password; add `-p` if yours has one.)* CHECK constraints are only enforced from MySQL 8.0.16 / MariaDB 10.2.1.

## 2. Create a THROWAWAY database (never your real data)
```powershell
C:\xampp\mysql\bin\mariadb.exe -u root -e "CREATE DATABASE avengers_assemble_b1_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```
If it already exists, stop and pick another name â€” never drop a database you did not create.

## 3. Import the schema
From the project folder:
```powershell
cmd /c "C:\xampp\mysql\bin\mariadb.exe -u root avengers_assemble_b1_test < database\schema.sql"
C:\xampp\mysql\bin\mariadb.exe -u root avengers_assemble_b1_test -e "SHOW TABLES;"
```
Expect **22 tables**.

## 4. Run the validation harness
```powershell
cmd /c "C:\xampp\mysql\bin\mariadb.exe -u root -t --default-character-set=utf8mb4 avengers_assemble_b1_test < database\validate_mysql.sql"
```
It prints the server version, one PASS/FAIL row per check (structure, community isolation, leadership uniqueness, history preserved, cascade, audit survival) and a total. Expected: every row PASS, **94 passed / 0 failed / 94 total**, 22 + 1 tables (`b1_results`), 44 foreign keys, 8 CHECK constraints.

If a row fails, record the check, error number/message and server version before changing anything. Do not report results you did not see.

## 5. Apply the migration (optional B1 â†’ B2 check)
On the same throwaway database only:
```powershell
cmd /c "C:\xampp\mysql\bin\mariadb.exe -u root avengers_assemble_b1_test < database\migrations\003_b2_platform.sql"
C:\xampp\mysql\bin\mariadb.exe -u root -e "SELECT COUNT(*) AS tables_count FROM information_schema.TABLES WHERE TABLE_SCHEMA='avengers_assemble_b1_test';"
```
Expect **26** tables. The migration is one-shot; do not re-run it or apply an old `002_b21_auth.sql`.

## 6. Clean up
```powershell
C:\xampp\mysql\bin\mariadb.exe -u root -e "DROP DATABASE avengers_assemble_b1_test;"
```
Only drop the throwaway database you created. The application database `avengers_assemble` is created separately in `INSTALLATION.md`.

## Automated version
`tests/static_checks.php` creates a random `aa_test_static_*` database, imports `schema.sql`, checks 22 tables + 8 CHECK constraints, runs `validate_mysql.sql` and asserts 94 PASS / 0 FAIL, then imports `003_b2_platform.sql` and checks 26 tables, the four new tables and the two new `users` columns, and finally drops the throwaway database.
