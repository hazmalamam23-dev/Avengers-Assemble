-- =====================================================================
-- Avengers Assemble — MySQL schema, revision 2 (REVIEWED, NOT RUN ON MYSQL)
--
-- STATUS: written for MySQL 8.0.16+ (CHECK constraints are enforced from
-- 8.0.16; XAMPP builds ship MariaDB 10.4+/MySQL 8 — verify yours). This file
-- has NOT been executed on MySQL/MariaDB (none exists in the dev sandbox).
-- Its relational rules were exercised on a SQLite translation of the same
-- DDL (see PROJECT_STATUS.md) — that checks the foreign-key / unique logic
-- only, NOT MySQL syntax. Import it in phpMyAdmin first and fix any errors.
--
-- DESIGN RULES
-- 1. Community isolation: every community-owned table carries community_id
--    and references its parents with COMPOSITE foreign keys
--    (parent_id, community_id), so a child can never point at a parent in
--    another community. Parents therefore declare UNIQUE (id, community_id).
-- 2. "Exactly one / at most one" rules use UNIQUE indexes on generated
--    columns that are NULL when the rule does not apply (NULLs never clash):
--      one active President, one active VP per community,
--      one HR committee per community, one active Head and one active
--      Vice Head per committee, one open join request per user+committee.
-- 3. Rules a constraint cannot express are listed under "BACKEND MUST
--    ENFORCE" at the end. They need transactions and authorization code.
-- 4. CHECK constraints deliberately avoid columns that have ON DELETE
--    CASCADE (MySQL rejects that combination).
-- 4b. The uniqueness helper columns are VIRTUAL, not STORED: MySQL does not
--    allow CASCADE foreign keys on base columns of STORED generated columns.
--    (InnoDB supports unique secondary indexes on VIRTUAL columns.)
-- 4c. No ENUM column takes part in a foreign key; the six stones live in a
--    small reference table (`stones`) so season stages and tasks can
--    reference them safely.
-- 5. The frontend simulation stores the same entities in localStorage
--    (js/*-store.js); table names map 1:1.
-- Engine/charset: InnoDB, utf8mb4. All timestamps UTC.
-- =====================================================================
SET NAMES utf8mb4;

-- ---------------------------------------------------------------- platform
CREATE TABLE users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email         VARCHAR(190) NOT NULL,
  username      VARCHAR(30)  NOT NULL,
  password_hash VARCHAR(255) NOT NULL,               -- PHP password_hash(); never store the password
  dob           DATE NOT NULL,
  avatar        VARCHAR(40)  NOT NULL,
  favorite_hero VARCHAR(40)  NOT NULL DEFAULT '',
  bio           VARCHAR(300) NOT NULL DEFAULT '',
  platform_role ENUM('super_admin','user') NOT NULL DEFAULT 'user',
  status        ENUM('active','suspended') NOT NULL DEFAULT 'active',
  created_at    DATETIME NOT NULL,
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Case-insensitive uniqueness comes from the default utf8mb4 *_ci collation.

CREATE TABLE communities (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(40)  NOT NULL,
  description VARCHAR(300) NOT NULL DEFAULT '',
  status      ENUM('active','suspended') NOT NULL DEFAULT 'active',
  created_by  INT UNSIGNED NOT NULL,                 -- the Super Admin who created it
  created_at  DATETIME NOT NULL,
  UNIQUE KEY uq_communities_name (name),
  CONSTRAINT fk_comm_creator FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------- membership
-- user <-> community. Executive Board = president + vice_president only.
CREATE TABLE memberships (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id      INT UNSIGNED NOT NULL,
  community_id INT UNSIGNED NOT NULL,
  role         ENUM('president','vice_president','member') NOT NULL DEFAULT 'member',
  status       ENUM('active','removed','left') NOT NULL DEFAULT 'active',
  joined_at    DATETIME NOT NULL,
  -- NULL unless this row is the active President / VP: unique => at most one each
  president_key INT UNSIGNED AS (CASE WHEN role = 'president' AND status = 'active' THEN community_id END) VIRTUAL,
  vp_key        INT UNSIGNED AS (CASE WHEN role = 'vice_president' AND status = 'active' THEN community_id END) VIRTUAL,
  UNIQUE KEY uq_member (user_id, community_id),
  UNIQUE KEY uq_one_president (president_key),
  UNIQUE KEY uq_one_vp (vp_key),
  KEY ix_member_comm (community_id, status),
  CONSTRAINT fk_mem_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_mem_comm FOREIGN KEY (community_id) REFERENCES communities(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE committees (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  community_id INT UNSIGNED NOT NULL,
  name         VARCHAR(40)  NOT NULL,
  description  VARCHAR(200) NOT NULL DEFAULT '',
  is_hr        TINYINT(1)   NOT NULL DEFAULT 0,
  hr_key       INT UNSIGNED AS (CASE WHEN is_hr = 1 THEN community_id END) VIRTUAL,   -- one HR committee per community
  created_at   DATETIME NOT NULL,
  UNIQUE KEY uq_committee_name (community_id, name),
  UNIQUE KEY uq_committee_comm (id, community_id),            -- target of composite FKs
  UNIQUE KEY uq_one_hr (hr_key),
  CONSTRAINT fk_cmt_comm FOREIGN KEY (community_id) REFERENCES communities(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- user <-> committee. The user MUST already have a membership row in the SAME
-- community (composite FK), and the committee MUST be in that community.
CREATE TABLE committee_members (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  community_id INT UNSIGNED NOT NULL,
  committee_id INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  position     ENUM('head','vice_head','member') NOT NULL DEFAULT 'member',
  status       ENUM('active','removed','left') NOT NULL DEFAULT 'active',
  joined_at    DATETIME NOT NULL,
  head_key     INT UNSIGNED AS (CASE WHEN position = 'head' AND status = 'active' THEN committee_id END) VIRTUAL,
  vice_key     INT UNSIGNED AS (CASE WHEN position = 'vice_head' AND status = 'active' THEN committee_id END) VIRTUAL,
  UNIQUE KEY uq_cm (committee_id, user_id),
  UNIQUE KEY uq_cm_comm (committee_id, user_id, community_id),
  UNIQUE KEY uq_one_head (head_key),
  UNIQUE KEY uq_one_vice (vice_key),
  KEY ix_cm_user (user_id, community_id),
  CONSTRAINT fk_cm_committee FOREIGN KEY (committee_id, community_id) REFERENCES committees(id, community_id) ON DELETE CASCADE,
  CONSTRAINT fk_cm_member FOREIGN KEY (user_id, community_id) REFERENCES memberships(user_id, community_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Two-step join: head/vice head first, then President/VP.
CREATE TABLE join_requests (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  community_id  INT UNSIGNED NOT NULL,
  committee_id  INT UNSIGNED NOT NULL,
  user_id       INT UNSIGNED NOT NULL,
  status        ENUM('pending_head','pending_final','approved','rejected','cancelled') NOT NULL DEFAULT 'pending_head',
  requested_at  DATETIME NOT NULL,
  head_by       INT UNSIGNED NULL, head_at  DATETIME NULL,
  final_by      INT UNSIGNED NULL, final_at DATETIME NULL,
  rejected_by   INT UNSIGNED NULL, rejected_at DATETIME NULL,
  rejected_stage ENUM('head','final') NULL, rejection_reason VARCHAR(300) NULL,
  open_key      VARCHAR(40) AS (CASE WHEN status IN ('pending_head','pending_final') THEN CONCAT(user_id, '-', committee_id) END) VIRTUAL,
  UNIQUE KEY uq_one_open_request (open_key),
  KEY ix_jr_comm (community_id, status),
  CONSTRAINT ck_jr_two_people CHECK (final_by IS NULL OR head_by IS NULL OR final_by <> head_by),
  CONSTRAINT ck_jr_final_needs_head CHECK (final_by IS NULL OR head_by IS NOT NULL),
  CONSTRAINT fk_jr_committee FOREIGN KEY (committee_id, community_id) REFERENCES committees(id, community_id) ON DELETE CASCADE,
  CONSTRAINT fk_jr_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_jr_head FOREIGN KEY (head_by) REFERENCES users(id),
  CONSTRAINT fk_jr_final FOREIGN KEY (final_by) REFERENCES users(id),
  CONSTRAINT fk_jr_rej FOREIGN KEY (rejected_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------- appointments + history
CREATE TABLE nominations (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  community_id  INT UNSIGNED NOT NULL,
  committee_id  INT UNSIGNED NOT NULL,
  nominee_id    INT UNSIGNED NOT NULL,
  nominated_by  INT UNSIGNED NOT NULL,
  position      ENUM('head','vice_head') NOT NULL,
  reason        VARCHAR(300) NOT NULL DEFAULT '',
  status        ENUM('pending','accepted','declined') NOT NULL DEFAULT 'pending',
  decided_by    INT UNSIGNED NULL, decided_at DATETIME NULL, decision_reason VARCHAR(300) NOT NULL DEFAULT '',
  created_at    DATETIME NOT NULL,
  UNIQUE KEY uq_nomination_id_comm (id, community_id),
  KEY ix_nom (community_id, status),
  CONSTRAINT fk_nom_nominee FOREIGN KEY (committee_id, nominee_id, community_id) REFERENCES committee_members(committee_id, user_id, community_id) ON DELETE CASCADE,
  CONSTRAINT fk_nom_by FOREIGN KEY (nominated_by) REFERENCES users(id),
  CONSTRAINT fk_nom_decider FOREIGN KEY (decided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Append-only record of every President/VP/Head/Vice Head change.
CREATE TABLE position_history (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  community_id  INT UNSIGNED NOT NULL,
  committee_id  INT UNSIGNED NULL,                    -- NULL for President/VP changes
  member_id     INT UNSIGNED NOT NULL,
  previous      VARCHAR(20) NOT NULL,
  next          VARCHAR(20) NOT NULL,
  decided_by    INT UNSIGNED NULL,
  reason        VARCHAR(300) NOT NULL DEFAULT '',
  nomination_id INT UNSIGNED NULL,
  at            DATETIME NOT NULL,
  KEY ix_ph (community_id, at),
  CONSTRAINT fk_ph_comm FOREIGN KEY (community_id) REFERENCES communities(id) ON DELETE CASCADE,
  CONSTRAINT fk_ph_member FOREIGN KEY (member_id) REFERENCES users(id),
  CONSTRAINT fk_ph_decider FOREIGN KEY (decided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Reference data (not demo data): the six Infinity Stones and their fixed order.
CREATE TABLE stones (
  code     VARCHAR(10) NOT NULL PRIMARY KEY,
  stage_no TINYINT UNSIGNED NOT NULL,
  name     VARCHAR(20) NOT NULL,
  UNIQUE KEY uq_stone_no (stage_no),
  UNIQUE KEY uq_stone_code_no (code, stage_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO stones (code, stage_no, name) VALUES
  ('power',1,'Power'), ('space',2,'Space'), ('reality',3,'Reality'),
  ('soul',4,'Soul'), ('mind',5,'Mind'), ('time',6,'Time');

-- ------------------------------------------------------ seasons and stones
-- Overall season dates = first stage start .. last stage end (denormalised so
-- overlap checks are simple; the backend keeps them in sync in one transaction).
CREATE TABLE seasons (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  community_id INT UNSIGNED NOT NULL,
  name         VARCHAR(40) NOT NULL,
  start_date   DATE NOT NULL,
  end_date     DATE NOT NULL,
  created_by   INT UNSIGNED NOT NULL,
  created_at   DATETIME NOT NULL,
  UNIQUE KEY uq_season_name (community_id, name),
  UNIQUE KEY uq_season_comm (id, community_id),
  KEY ix_season_dates (community_id, start_date, end_date),
  CONSTRAINT ck_season_dates CHECK (end_date >= start_date),
  CONSTRAINT fk_season_comm FOREIGN KEY (community_id) REFERENCES communities(id) ON DELETE CASCADE,
  CONSTRAINT fk_season_creator FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Exactly six rows per season (one per stone). stage_no fixes the order
-- Power(1) Space(2) Reality(3) Soul(4) Mind(5) Time(6).
CREATE TABLE season_stages (
  season_id  INT UNSIGNED NOT NULL,
  community_id INT UNSIGNED NOT NULL,
  stone      VARCHAR(10) NOT NULL,
  stage_no   TINYINT UNSIGNED NOT NULL,
  start_date DATE NOT NULL,
  end_date   DATE NOT NULL,
  PRIMARY KEY (season_id, stone),
  UNIQUE KEY uq_stage_no (season_id, stage_no),
  UNIQUE KEY uq_stage_comm (season_id, stone, community_id),
  CONSTRAINT ck_stage_dates CHECK (end_date >= start_date),
  CONSTRAINT ck_stage_no CHECK (stage_no BETWEEN 1 AND 6),
  CONSTRAINT fk_stage_season FOREIGN KEY (season_id, community_id) REFERENCES seasons(id, community_id) ON DELETE CASCADE,
  -- stone code and its order must match the reference table
  CONSTRAINT fk_stage_stone FOREIGN KEY (stone, stage_no) REFERENCES stones(code, stage_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------- tasks
CREATE TABLE tasks (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  community_id INT UNSIGNED NOT NULL,
  season_id    INT UNSIGNED NOT NULL,
  committee_id INT UNSIGNED NOT NULL,
  stone        VARCHAR(10)  NOT NULL,
  title        VARCHAR(80)  NOT NULL,
  description  VARCHAR(600) NOT NULL DEFAULT '',
  due_date     DATE NULL,
  status       ENUM('open','closed') NOT NULL DEFAULT 'open',
  created_by   INT UNSIGNED NOT NULL,
  created_at   DATETIME NOT NULL,
  UNIQUE KEY uq_task_comm_cmt (id, community_id, committee_id),
  UNIQUE KEY uq_task_cmt (id, committee_id),
  KEY ix_task_cmt (committee_id, stone),
  -- season + stone + SAME community must exist; committee must be in the SAME community
  CONSTRAINT fk_task_stage FOREIGN KEY (season_id, stone, community_id) REFERENCES season_stages(season_id, stone, community_id) ON DELETE CASCADE,
  CONSTRAINT fk_task_cmt FOREIGN KEY (committee_id, community_id) REFERENCES committees(id, community_id) ON DELETE CASCADE,
  CONSTRAINT fk_task_creator FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Optional assignees. No rows = the whole committee. Assignee must be a member of the task's committee.
CREATE TABLE task_assignees (
  task_id      INT UNSIGNED NOT NULL,
  committee_id INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  PRIMARY KEY (task_id, user_id),
  CONSTRAINT fk_ta_task FOREIGN KEY (task_id, committee_id) REFERENCES tasks(id, committee_id) ON DELETE CASCADE,
  CONSTRAINT fk_ta_member FOREIGN KEY (committee_id, user_id) REFERENCES committee_members(committee_id, user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- History is kept: a rejected submission stays, a resubmission is a new row.
CREATE TABLE submissions (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  community_id INT UNSIGNED NOT NULL,
  task_id      INT UNSIGNED NOT NULL,
  committee_id INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  content      VARCHAR(2000) NOT NULL,
  status       ENUM('submitted','approved','rejected') NOT NULL DEFAULT 'submitted',
  feedback     VARCHAR(500) NOT NULL DEFAULT '',
  reviewed_by  INT UNSIGNED NULL,
  reviewed_at  DATETIME NULL,
  submitted_at DATETIME NOT NULL,
  KEY ix_sub_task (task_id, user_id),
  KEY ix_sub_review (committee_id, status),
  CONSTRAINT ck_sub_review_consistent CHECK ((status = 'submitted' AND reviewed_by IS NULL) OR (status <> 'submitted' AND reviewed_by IS NOT NULL)),
  CONSTRAINT fk_sub_task FOREIGN KEY (task_id, community_id, committee_id) REFERENCES tasks(id, community_id, committee_id) ON DELETE CASCADE,
  CONSTRAINT fk_sub_member FOREIGN KEY (committee_id, user_id) REFERENCES committee_members(committee_id, user_id) ON DELETE CASCADE,
  CONSTRAINT fk_sub_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------ events and announcements
-- No target rows = whole community; otherwise only the listed committees.
CREATE TABLE events (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  community_id INT UNSIGNED NOT NULL,
  title        VARCHAR(80)  NOT NULL,
  description  VARCHAR(600) NOT NULL DEFAULT '',
  location     VARCHAR(80)  NOT NULL DEFAULT '',
  starts_at    DATETIME NOT NULL,                      -- UTC. The frontend uses the organiser's local clock; the backend must convert.
  ends_at      DATETIME NULL,
  capacity     INT UNSIGNED NOT NULL DEFAULT 0,        -- 0 = unlimited
  status       ENUM('scheduled','cancelled') NOT NULL DEFAULT 'scheduled',
  created_by   INT UNSIGNED NOT NULL,
  created_at   DATETIME NOT NULL,
  UNIQUE KEY uq_event_comm (id, community_id),
  KEY ix_event_when (community_id, starts_at),
  CONSTRAINT ck_event_times CHECK (ends_at IS NULL OR ends_at >= starts_at),
  CONSTRAINT fk_event_comm FOREIGN KEY (community_id) REFERENCES communities(id) ON DELETE CASCADE,
  CONSTRAINT fk_event_creator FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE event_targets (
  event_id     INT UNSIGNED NOT NULL,
  committee_id INT UNSIGNED NOT NULL,
  community_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (event_id, committee_id),
  CONSTRAINT fk_et_event FOREIGN KEY (event_id, community_id) REFERENCES events(id, community_id) ON DELETE CASCADE,
  CONSTRAINT fk_et_cmt FOREIGN KEY (committee_id, community_id) REFERENCES committees(id, community_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE event_registrations (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id     INT UNSIGNED NOT NULL,
  community_id INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  status       ENUM('registered','attended','cancelled') NOT NULL DEFAULT 'registered',
  at           DATETIME NOT NULL,
  UNIQUE KEY uq_reg (event_id, user_id),
  CONSTRAINT fk_er_event FOREIGN KEY (event_id, community_id) REFERENCES events(id, community_id) ON DELETE CASCADE,
  CONSTRAINT fk_er_member FOREIGN KEY (user_id, community_id) REFERENCES memberships(user_id, community_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE announcements (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  community_id INT UNSIGNED NOT NULL,
  title        VARCHAR(80)   NOT NULL,
  body         VARCHAR(2000) NOT NULL,
  created_by   INT UNSIGNED NOT NULL,
  created_at   DATETIME NOT NULL,
  UNIQUE KEY uq_ann_comm (id, community_id),
  KEY ix_ann (community_id, created_at),
  CONSTRAINT fk_ann_comm FOREIGN KEY (community_id) REFERENCES communities(id) ON DELETE CASCADE,
  CONSTRAINT fk_ann_creator FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE announcement_targets (
  announcement_id INT UNSIGNED NOT NULL,
  committee_id    INT UNSIGNED NOT NULL,
  community_id    INT UNSIGNED NOT NULL,
  PRIMARY KEY (announcement_id, committee_id),
  CONSTRAINT fk_at_ann FOREIGN KEY (announcement_id, community_id) REFERENCES announcements(id, community_id) ON DELETE CASCADE,
  CONSTRAINT fk_at_cmt FOREIGN KEY (committee_id, community_id) REFERENCES committees(id, community_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------- HR evaluations
-- Free text only, no scoring. Subject and author must both sit in the committee.
CREATE TABLE evaluations (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  community_id INT UNSIGNED NOT NULL,
  committee_id INT UNSIGNED NOT NULL,
  subject_id   INT UNSIGNED NOT NULL,
  author_id    INT UNSIGNED NOT NULL,
  strengths    TEXT NOT NULL,
  improvements TEXT NOT NULL,
  recommendation VARCHAR(600) NOT NULL DEFAULT '',
  status       ENUM('draft','submitted','revision_requested','approved','rejected') NOT NULL DEFAULT 'draft',
  reviewer_id  INT UNSIGNED NULL,
  review_note  VARCHAR(500) NOT NULL DEFAULT '',
  created_at   DATETIME NOT NULL,
  UNIQUE KEY uq_eval_comm (id, community_id),
  KEY ix_eval (community_id, status),
  CONSTRAINT fk_eval_subject FOREIGN KEY (committee_id, subject_id, community_id) REFERENCES committee_members(committee_id, user_id, community_id) ON DELETE CASCADE,
  CONSTRAINT fk_eval_author FOREIGN KEY (committee_id, author_id, community_id) REFERENCES committee_members(committee_id, user_id, community_id) ON DELETE CASCADE,
  CONSTRAINT fk_eval_reviewer FOREIGN KEY (reviewer_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE evaluation_history (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  evaluation_id INT UNSIGNED NOT NULL,
  community_id  INT UNSIGNED NOT NULL,
  by_user       INT UNSIGNED NOT NULL,
  action        VARCHAR(30)  NOT NULL,
  note          VARCHAR(500) NOT NULL DEFAULT '',
  at            DATETIME NOT NULL,
  KEY ix_eh (evaluation_id, at),
  CONSTRAINT fk_eh_eval FOREIGN KEY (evaluation_id, community_id) REFERENCES evaluations(id, community_id) ON DELETE CASCADE,
  CONSTRAINT fk_eh_user FOREIGN KEY (by_user) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------- audit
-- No foreign keys on purpose: audit rows must survive deletions of what they describe.
CREATE TABLE audit_log (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  at           DATETIME NOT NULL,
  actor_id     INT UNSIGNED NULL,
  action       VARCHAR(60) NOT NULL,
  community_id INT UNSIGNED NULL,                     -- NULL = platform-level
  entity       VARCHAR(80) NULL,
  target_id    INT UNSIGNED NULL,
  detail       VARCHAR(500) NOT NULL DEFAULT '',
  changes      JSON NULL,
  KEY ix_audit_comm (community_id, at),
  KEY ix_audit_actor (actor_id, at),
  KEY ix_audit_action (action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- =====================================================================
-- BACKEND MUST ENFORCE (cannot be expressed as constraints) — each inside
-- a transaction, after the permission check, with the acting user taken
-- from the PHP session and every id re-loaded from the database:
--  1. Every ACTIVE plain member keeps >= 1 ACTIVE committee seat (check
--     on committee leave/removal, demotion, President change).
--  2. Removing a user from a community must also mark ALL their
--     committee_members rows removed (the FK only guarantees the row exists).
--  3. A season's six stages are sequential and do not overlap, with
--     stage_no matching the stone order; seasons.start_date/end_date equal
--     the first stage start / last stage end; seasons of one community
--     do not overlap.
--  4. A task's due_date lies inside its stage dates; a submission is only
--     accepted while the task is open AND its stage is active today.
--  5. Only the Head/Vice Head of the TASK'S committee may review a
--     submission (the President/VP may not), and rejection needs feedback.
--  6. Only President/VP appoint, promote or demote; the final join
--     approver is a President/VP different from the first approver.
--  7. HR reviewer must be an active Head/Vice Head of the community's
--     is_hr committee, and differ from the evaluation's author and subject;
--     author must be that committee's Head/Vice Head and differ from the
--     subject. (Not CHECKs: MySQL forbids CHECKs on cascading-FK columns.)
--  7b. A nominator is the committee's Head/Vice Head and not the nominee; a
--     submission's reviewer is never its submitter.
--  8. Event visibility, capacity and "registration only before the event
--     ends"; announcement/event targets limited to committees the
--     author leads (leaders: any).
--  9. Platform: at least one active super_admin must always remain;
--     a Super Admin cannot suspend themselves.
-- 10. Suspended community or user => deny every write (reads limited).
-- 11. Community deletion: typed-name confirmation; cascades remove all
--     community rows; audit_log rows are kept.
-- 12. Super Admin policy (UNRESOLVED, needs owner confirmation): the
--     current frontend lets the Super Admin see community STRUCTURE and
--     platform statistics only — not members' private records, task
--     submissions or evaluations. Keep that until the owner decides.
-- =====================================================================
