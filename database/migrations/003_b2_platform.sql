-- =====================================================================
-- Avengers Assemble — migration 003 (Phase B2.1 auth + Phase B2 platform)
--
-- Apply AFTER database/schema.sql on a fresh database:
--   mysql ... < database/schema.sql
--   mysql ... < database/migrations/003_b2_platform.sql
-- Do NOT edit schema.sql for these changes; this file is the historical,
-- repeatable migration. It is safe to run once on a revision-2 schema.
-- =====================================================================
SET NAMES utf8mb4;

-- ---------------------------------------------------------------- users
-- account_type is INFORMATION ONLY ("member" or "president"): it never
-- grants platform or community authority.
ALTER TABLE users
  ADD COLUMN account_type ENUM('member','president') NOT NULL DEFAULT 'member' AFTER platform_role,
  ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 0 AFTER account_type,
  MODIFY COLUMN status ENUM('active','suspended','deleted') NOT NULL DEFAULT 'active';

ALTER TABLE users
  ADD KEY ix_users_role (platform_role, status);

-- ----------------------------------------------------------- communities
ALTER TABLE communities
  ADD COLUMN category VARCHAR(30) NOT NULL DEFAULT 'Other' AFTER description;

-- ------------------------------------- request to join a COMMUNITY
-- Separate from join_requests (committee two-step workflow).
CREATE TABLE community_requests (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  community_id INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  status       ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  requested_at DATETIME NOT NULL,
  decided_by   INT UNSIGNED NULL,
  decided_at   DATETIME NULL,
  reason       VARCHAR(300) NOT NULL DEFAULT '',
  KEY ix_cr_comm (community_id, status),
  KEY ix_cr_user (user_id, status),
  CONSTRAINT fk_cr_comm FOREIGN KEY (community_id) REFERENCES communities(id) ON DELETE CASCADE,
  CONSTRAINT fk_cr_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_cr_decider FOREIGN KEY (decided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------- application to ESTABLISH a community
-- Reviewed by a Platform Super Admin. Approval creates the community.
CREATE TABLE community_applications (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  applicant_id    INT UNSIGNED NOT NULL,
  name            VARCHAR(40)  NOT NULL,
  description     VARCHAR(200) NOT NULL,
  category        VARCHAR(30)  NOT NULL DEFAULT 'Other',
  purpose         VARCHAR(500) NOT NULL DEFAULT '',
  status          ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  submitted_at    DATETIME NOT NULL,
  decided_by      INT UNSIGNED NULL,
  decided_at      DATETIME NULL,
  decision_reason VARCHAR(300) NOT NULL DEFAULT '',
  community_id    INT UNSIGNED NULL,
  KEY ix_app_applicant (applicant_id, status),
  KEY ix_app_status (status),
  CONSTRAINT fk_app_applicant FOREIGN KEY (applicant_id) REFERENCES users(id),
  CONSTRAINT fk_app_decider FOREIGN KEY (decided_by) REFERENCES users(id),
  CONSTRAINT fk_app_comm FOREIGN KEY (community_id) REFERENCES communities(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------- password resets
-- Only the SHA-256 hash of the single-use token is stored.
CREATE TABLE password_resets (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at    DATETIME NULL,
  created_at DATETIME NOT NULL,
  ip         VARCHAR(45) NOT NULL DEFAULT '',
  UNIQUE KEY uq_reset_token (token_hash),
  KEY ix_reset_user (user_id, used_at),
  CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------- rate limits
-- Fixed-window counters per action bucket (hashed/opaque keys only).
CREATE TABLE rate_limits (
  bucket       VARCHAR(190) NOT NULL,
  window_start DATETIME NOT NULL,
  hits         INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (bucket, window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
