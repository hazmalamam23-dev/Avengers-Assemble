# Database and migration guide

## Files and lineage

| File | Purpose | Status |
|---|---|---|
| `database/schema.sql` | Base schema (revision 2/3 lineage): 22 tables, 44 foreign keys, 8 CHECK constraints, 27 unique keys, composite community-isolation keys, generated-column uniqueness helpers | **Validated on MariaDB 10.11.19** with `database/validate_mysql.sql` (94 PASS / 0 FAIL) |
| `database/migrations/003_b2_platform.sql` | Numbered migration applied **after** `schema.sql`: Phase B2.1 auth columns (`users.account_type`, `users.session_version`, `users.status` enum update) and Phase B2 tables (`community_requests`, `community_applications`, `password_resets`, `rate_limits`) plus `communities.category` | Verified on MariaDB 10.11.19: yields **26 tables, 51 foreign keys** |
| `database/validate_mysql.sql` | B1 constraint-behaviour harness for `schema.sql` **alone** (expects 22 tables + its own `b1_results` table and 44 FKs) | 94 PASS / 0 FAIL on MariaDB 10.11.19 |
| `database/check_schema_sqlite.py` | Earlier SQLite translation of relational logic (68 checks). Useful as a fast logic sanity check when editing SQL, but it is **not** MySQL/MariaDB validation | Dev-only |
| `database/B1_MYSQL_SETUP.md` | Notes on the B1 validation environment and how to re-run it | Updated |

> **Superseded migration:** an earlier package (B2.1 zip) used `002_b21_auth.sql` (`account_type`, `login_attempts`). This project's lineage keeps everything in `003_b2_platform.sql`; `login_attempts` was replaced by the hashed-bucket `rate_limits` table. **Do not apply both migrations.** There is no `002` file in this repository.

**Rule for future changes:** do not edit `database/schema.sql` for new features. Add a new numbered migration file (e.g. `004_...sql`) and update this guide plus the tests. `schema.sql` stays at its validated B1 revision.

## Final schema overview (26 tables)

- **Accounts & security:** `users` (+ `account_type`, `session_version`), `password_resets` (SHA-256 token hash, single-use, 1-hour expiry), `rate_limits` (opaque hashed bucket keys, fixed windows).
- **Communities:** `communities` (+ `category`), `memberships` (President / Vice President / member), `community_requests` (user asks to join a community; President/VP approves), `community_applications` (President account applies to establish a community; Super Admin approves/rejects).
- **Committees & positions:** `committees` (one HR committee flag per community via generated-column unique key), `committee_members` (Head / Vice Head / member; one active Head and one active Vice Head per committee), `nominations` (Head/VH recommendation, President decides), `position_history` (append-only history).
- **Joining a committee:** `join_requests` (Head/VH step 1, then President/VP step 2 by a **different** person via `ck_jr_two_people`).
- **Seasons & stones:** `stones` (fixed reference rows: Power, Space, Reality, Soul, Mind, Time), `seasons` (overall start/end derived from stages), `season_stages` (six sequential, non-overlapping stages, tied to `stones` by stone+stage_no FK), `tasks`, `task_assignees`, `submissions`.
- **Operations:** `events`, `event_targets`, `event_registrations`, `announcements`, `announcement_targets`.
- **HR:** `evaluations`, `evaluation_history`.
- **Audit:** `audit_log` (no cascading FKs, so the trail survives community/user deletion).

Cross-community isolation is enforced structurally by repeating `community_id` on child tables and using composite foreign keys (e.g. `(committee_id, community_id) → committees(id, community_id)`), and repeatedly in PHP by loading rows by id and deriving the community from the stored row rather than trusting request fields.

Rules that need transaction-safe PHP logic (because MySQL/MariaDB restrictions prevent a simple CHECK or generated key) are enforced in `backend/actions/*.php` inside `aa_tx(...)`, e.g. two-step join approver difference, evaluation reviewer eligibility, last-Super-Admin protection, evaluation workflow states, task due date inside stage dates, assignee/committee membership, attendance only after event start.

## Applying the schema

On a **new empty** database (recommended):

```powershell
C:\xampp\mysql\bin\mariadb.exe -u root -e "CREATE DATABASE avengers_assemble CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
cmd /c "C:\xampp\mysql\bin\mariadb.exe -u root avengers_assemble < database\schema.sql"
cmd /c "C:\xampp\mysql\bin\mariadb.exe -u root avengers_assemble < database\migrations\003_b2_platform.sql"
```

Expected result:

```sql
SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'avengers_assemble'; -- 26
```

The migration is written to run once on a revision-2 schema (`ALTER TABLE ... ADD COLUMN ...`). Re-running it will fail with duplicate column/table errors; that is expected, do not "fix" it by dropping data.

## Protecting existing databases

- The automated tests never use `avengers_assemble` or any pre-existing database. They generate random `aa_test_it_*`, `aa_test_static_*`, `aa_test_ui_*` databases, load `schema.sql` + `003_b2_platform.sql` into them, run, and drop them at the end.
- The user's existing databases from earlier phases (`aa_test_schema_check`, `aa_test_schema_check2`, `avengers_assemble_b1_test`, the local dev `aa_test_b2` if present) were not modified.
- Before migrating a real database that already has data, take a backup:
  ```powershell
  C:\xampp\mysql\bin\mariadb-dump.exe -u root --single-transaction avengers_assemble > backup_before_003.sql
  ```
  Then apply the migration and check that the 4 new tables and 3 new/changed `users`/`communities` columns exist.

## Re-running the B1 validation harness

`validate_mysql.sql` expects a **fresh throwaway database containing only `schema.sql`** (not the migration). It inserts fixture rows and creates `b1_results`; it drops nothing. Example:

```powershell
$db = "aa_test_validate_manual"
C:\xampp\mysql\bin\mariadb.exe -u root -e "CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
cmd /c "C:\xampp\mysql\bin\mariadb.exe -u root $db < database\schema.sql"
cmd /c "C:\xampp\mysql\bin\mariadb.exe -t --default-character-set=utf8mb4 -u root $db < database\validate_mysql.sql"
C:\xampp\mysql\bin\mariadb.exe -u root -e "DROP DATABASE $db;"
```

The table ends with `94 / 0 / 94` (passed / failed / total). Running the harness on a database that already has migration 003 produces two expected structure failures (it finds 27 tables including `b1_results` and 51 FKs while B1 expects 22 + 1 and 44); that is why `tests/static_checks.php` runs the harness **before** applying the migration. The migration itself is checked separately for 26 tables, 8 CHECKs, new columns/tables and successful import.

`tests/static_checks.php` is the automated, repeatable version of this section (it creates and drops its own throwaway database).
