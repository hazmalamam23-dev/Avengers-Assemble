-- =====================================================================
-- Phase B1 — MySQL/MariaDB validation harness for schema.sql
--
-- STATUS: EXECUTED on MariaDB 10.11.19 (XAMPP binaries, 2026-12-17):
-- 94 PASS / 0 FAIL against schema.sql alone. Re-run on your server with
-- the steps in B1_MYSQL_SETUP.md. If it errors on your server, that is a
-- finding: fix it and record it in PROJECT_STATUS.md. Do not report
-- results you did not see. Do NOT run this after migration 003 (it
-- expects the 22-table B1 schema; two structure checks would differ).
--
-- RUN ONLY ON A THROWAWAY DATABASE (see B1_MYSQL_SETUP.md). It inserts
-- fixture rows (fake users, hashes) that must never reach the real DB.
-- It drops nothing. Prerequisite: schema.sql already imported into the
-- same empty database.
--
-- How it works: b1_expect() runs one statement via PREPARE/EXECUTE and
-- records whether MySQL accepted or rejected it. A "must be rejected"
-- test only passes when the error code is a constraint error
-- (1062 duplicate, 1452 foreign key, 3819/4025 check, 1048 null) — a
-- typo/syntax error therefore FAILS the test instead of passing by luck.
-- All fixture ids are explicit because failed INSERTs burn AUTO_INCREMENT.
-- =====================================================================
SET NAMES utf8mb4;
SET @@foreign_key_checks = 1;

CREATE TABLE b1_results (
  n        INT AUTO_INCREMENT PRIMARY KEY,
  area     VARCHAR(30)  NOT NULL,
  label    VARCHAR(160) NOT NULL,
  expected VARCHAR(10)  NOT NULL,
  errno_   INT NULL,
  message  VARCHAR(200) NULL,
  passed   TINYINT(1) NOT NULL
) ENGINE=InnoDB;

DELIMITER $$
CREATE PROCEDURE b1_expect(IN p_area VARCHAR(30), IN p_label VARCHAR(160), IN p_stmt TEXT, IN p_ok TINYINT)
BEGIN
  DECLARE v_errno INT DEFAULT 0;
  DECLARE v_msg VARCHAR(200) DEFAULT NULL;
  DECLARE CONTINUE HANDLER FOR SQLEXCEPTION
  BEGIN
    GET DIAGNOSTICS CONDITION 1 v_errno = MYSQL_ERRNO, v_msg = MESSAGE_TEXT;
  END;
  SET @b1_sql = p_stmt;
  PREPARE b1_s FROM @b1_sql;
  IF v_errno = 0 THEN EXECUTE b1_s; END IF;
  DEALLOCATE PREPARE b1_s;
  INSERT INTO b1_results (area, label, expected, errno_, message, passed)
  VALUES (p_area, p_label, IF(p_ok = 1, 'accepted', 'rejected'),
          NULLIF(v_errno, 0), LEFT(v_msg, 200),
          IF(p_ok = 1, v_errno = 0, v_errno IN (1062, 1452, 3819, 4025, 1048)));
END$$
DELIMITER ;

-- ---------------------------------------------------------------
-- PART 1: structure (read from information_schema)
-- ---------------------------------------------------------------
INSERT INTO b1_results (area, label, expected, passed)
SELECT 'structure', CONCAT('tables created (found ', COUNT(*), ', expected 22 + b1_results)'), 'equal',
       COUNT(*) = 23
FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE';

INSERT INTO b1_results (area, label, expected, passed)
SELECT 'structure', CONCAT('foreign keys created (found ', COUNT(*), ', expected 44)'), '44', COUNT(*) = 44
FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE();

INSERT INTO b1_results (area, label, expected, passed)
SELECT 'structure', CONCAT('all tables are InnoDB (non-InnoDB: ', COUNT(*), ')'), '0', COUNT(*) = 0
FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE <> 'InnoDB';

INSERT INTO b1_results (area, label, expected, passed)
SELECT 'structure', CONCAT('unique index exists: ', t.idx), 'present',
       EXISTS (SELECT 1 FROM information_schema.STATISTICS s
               WHERE s.TABLE_SCHEMA = DATABASE() AND s.INDEX_NAME = t.idx AND s.NON_UNIQUE = 0)
FROM (SELECT 'uq_one_president' idx UNION ALL SELECT 'uq_one_vp' UNION ALL SELECT 'uq_one_hr'
      UNION ALL SELECT 'uq_one_head' UNION ALL SELECT 'uq_one_vice' UNION ALL SELECT 'uq_one_open_request'
      UNION ALL SELECT 'uq_member' UNION ALL SELECT 'uq_cm' UNION ALL SELECT 'uq_cm_comm'
      UNION ALL SELECT 'uq_committee_comm' UNION ALL SELECT 'uq_season_comm' UNION ALL SELECT 'uq_stage_comm'
      UNION ALL SELECT 'uq_task_comm_cmt' UNION ALL SELECT 'uq_task_cmt' UNION ALL SELECT 'uq_event_comm'
      UNION ALL SELECT 'uq_ann_comm' UNION ALL SELECT 'uq_eval_comm' UNION ALL SELECT 'uq_reg') t;

INSERT INTO b1_results (area, label, expected, passed)
SELECT 'structure', CONCAT('check constraints present (found ', COUNT(*), ', expected 8)'), '8', COUNT(*) = 8
FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'CHECK';

INSERT INTO b1_results (area, label, expected, passed)
SELECT 'structure', CONCAT('stones reference rows (found ', COUNT(*), ')'), '6', COUNT(*) = 6 FROM stones;

-- ---------------------------------------------------------------
-- PART 2: behaviour. Fixtures use explicit ids.
-- ---------------------------------------------------------------
INSERT INTO users (id,email,username,password_hash,dob,avatar,created_at) VALUES
 (1,'sa@x.test','sa','TESTONLY','2000-01-01','hulk','2026-12-09 00:00:00'),
 (2,'pres@x.test','pres','TESTONLY','2000-01-01','hulk','2026-12-09 00:00:00'),
 (3,'vp@x.test','vp','TESTONLY','2000-01-01','hulk','2026-12-09 00:00:00'),
 (4,'head@x.test','head','TESTONLY','2000-01-01','hulk','2026-12-09 00:00:00'),
 (5,'mem@x.test','mem','TESTONLY','2000-01-01','hulk','2026-12-09 00:00:00'),
 (6,'other@x.test','other','TESTONLY','2000-01-01','hulk','2026-12-09 00:00:00');
INSERT INTO communities (id,name,created_by,created_at) VALUES (1,'A',1,'2026-12-09 00:00:00'),(2,'B',1,'2026-12-09 00:00:00');

SET @T = '2026-12-09 00:00:00';
-- Community isolation + leadership uniqueness
CALL b1_expect('leadership','president of A accepted',  'INSERT INTO memberships (id,user_id,community_id,role,status,joined_at) VALUES (1,2,1,"president","active","2026-12-09")', 1);
CALL b1_expect('leadership','second ACTIVE president of A rejected', 'INSERT INTO memberships (id,user_id,community_id,role,status,joined_at) VALUES (2,3,1,"president","active","2026-12-09")', 0);
CALL b1_expect('leadership','plain member row accepted', 'INSERT INTO memberships (id,user_id,community_id,role,status,joined_at) VALUES (3,3,1,"member","active","2026-12-09")', 1);
CALL b1_expect('leadership','vice president of A accepted', 'INSERT INTO memberships (id,user_id,community_id,role,status,joined_at) VALUES (4,4,1,"vice_president","active","2026-12-09")', 1);
CALL b1_expect('leadership','second ACTIVE vice president rejected', 'INSERT INTO memberships (id,user_id,community_id,role,status,joined_at) VALUES (5,5,1,"vice_president","active","2026-12-09")', 0);
CALL b1_expect('leadership','same user twice in one community rejected', 'INSERT INTO memberships (id,user_id,community_id,role,status,joined_at) VALUES (6,3,1,"member","active","2026-12-09")', 0);
CALL b1_expect('leadership','president of B (other community) accepted', 'INSERT INTO memberships (id,user_id,community_id,role,status,joined_at) VALUES (7,2,2,"president","active","2026-12-09")', 1);
CALL b1_expect('setup','member 5 in A', 'INSERT INTO memberships (id,user_id,community_id,role,status,joined_at) VALUES (8,5,1,"member","active","2026-12-09")', 1);
CALL b1_expect('setup','member 6 in B', 'INSERT INTO memberships (id,user_id,community_id,role,status,joined_at) VALUES (9,6,2,"member","active","2026-12-09")', 1);

CALL b1_expect('committees','committee Dev in A', 'INSERT INTO committees (id,community_id,name,is_hr,created_at) VALUES (1,1,"Dev",0,"2026-12-09")', 1);
CALL b1_expect('committees','HR committee in A', 'INSERT INTO committees (id,community_id,name,is_hr,created_at) VALUES (2,1,"People",1,"2026-12-09")', 1);
CALL b1_expect('committees','second HR committee in A rejected', 'INSERT INTO committees (id,community_id,name,is_hr,created_at) VALUES (3,1,"People2",1,"2026-12-09")', 0);
CALL b1_expect('committees','duplicate committee name in A rejected', 'INSERT INTO committees (id,community_id,name,is_hr,created_at) VALUES (3,1,"Dev",0,"2026-12-09")', 0);
CALL b1_expect('committees','same name allowed in B', 'INSERT INTO committees (id,community_id,name,is_hr,created_at) VALUES (3,2,"Dev",0,"2026-12-09")', 1);

CALL b1_expect('isolation','member 5 joins Dev (A)', 'INSERT INTO committee_members (id,community_id,committee_id,user_id,position,status,joined_at) VALUES (1,1,1,5,"member","active","2026-12-09")', 1);
CALL b1_expect('isolation','user of B cannot hold a seat in a committee of A', 'INSERT INTO committee_members (id,community_id,committee_id,user_id,position,status,joined_at) VALUES (9,1,1,6,"member","active","2026-12-09")', 0);
CALL b1_expect('isolation','committee of B recorded under community A rejected', 'INSERT INTO committee_members (id,community_id,committee_id,user_id,position,status,joined_at) VALUES (9,1,3,5,"member","active","2026-12-09")', 0);
CALL b1_expect('isolation','non-member (user 1) cannot hold a seat', 'INSERT INTO committee_members (id,community_id,committee_id,user_id,position,status,joined_at) VALUES (9,1,1,1,"member","active","2026-12-09")', 0);
CALL b1_expect('leadership','head of Dev accepted', 'INSERT INTO committee_members (id,community_id,committee_id,user_id,position,status,joined_at) VALUES (2,1,1,4,"head","active","2026-12-09")', 1);
CALL b1_expect('leadership','second active head of Dev rejected', 'INSERT INTO committee_members (id,community_id,committee_id,user_id,position,status,joined_at) VALUES (9,1,1,3,"head","active","2026-12-09")', 0);
CALL b1_expect('history','a REMOVED head row does not block a new head', 'INSERT INTO committee_members (id,community_id,committee_id,user_id,position,status,joined_at) VALUES (3,1,2,4,"head","removed","2026-12-09")', 1);

CALL b1_expect('join','open join request accepted', 'INSERT INTO join_requests (id,community_id,committee_id,user_id,status,requested_at) VALUES (1,1,2,5,"pending_head","2026-12-09")', 1);
CALL b1_expect('join','duplicate open request rejected', 'INSERT INTO join_requests (id,community_id,committee_id,user_id,status,requested_at) VALUES (2,1,2,5,"pending_head","2026-12-09")', 0);
CALL b1_expect('isolation','join request committee/community mismatch rejected', 'INSERT INTO join_requests (id,community_id,committee_id,user_id,status,requested_at) VALUES (3,2,2,6,"pending_head","2026-12-09")', 0);
CALL b1_expect('join','final approver equal to first approver rejected', 'INSERT INTO join_requests (id,community_id,committee_id,user_id,status,requested_at,head_by,final_by) VALUES (4,1,2,3,"pending_final","2026-12-09",4,4)', 0);
CALL b1_expect('join','final approval without first approval rejected', 'INSERT INTO join_requests (id,community_id,committee_id,user_id,status,requested_at,final_by) VALUES (5,1,2,3,"pending_final","2026-12-09",2)', 0);
CALL b1_expect('history','closed request does not block a new request', 'INSERT INTO join_requests (id,community_id,committee_id,user_id,status,requested_at) VALUES (6,1,2,5,"rejected","2026-12-09")', 1);

CALL b1_expect('seasons','season accepted', 'INSERT INTO seasons (id,community_id,name,start_date,end_date,created_by,created_at) VALUES (1,1,"S1","2026-12-01","2027-02-01",2,"2026-12-09")', 1);
CALL b1_expect('seasons','season ending before start rejected', 'INSERT INTO seasons (id,community_id,name,start_date,end_date,created_by,created_at) VALUES (2,1,"S2","2027-02-01","2026-12-01",2,"2026-12-09")', 0);
CALL b1_expect('seasons','duplicate season name in a community rejected', 'INSERT INTO seasons (id,community_id,name,start_date,end_date,created_by,created_at) VALUES (3,1,"S1","2028-01-01","2028-02-01",2,"2026-12-09")', 0);
CALL b1_expect('seasons','stage power accepted', 'INSERT INTO season_stages (season_id,community_id,stone,stage_no,start_date,end_date) VALUES (1,1,"power",1,"2026-12-01","2026-12-10")', 1);
CALL b1_expect('isolation','stage under the wrong community rejected', 'INSERT INTO season_stages (season_id,community_id,stone,stage_no,start_date,end_date) VALUES (1,2,"space",2,"2026-12-11","2026-12-20")', 0);
CALL b1_expect('seasons','stage with end before start rejected', 'INSERT INTO season_stages (season_id,community_id,stone,stage_no,start_date,end_date) VALUES (1,1,"space",2,"2026-12-20","2026-12-11")', 0);
CALL b1_expect('seasons','stone with wrong stage_no rejected', 'INSERT INTO season_stages (season_id,community_id,stone,stage_no,start_date,end_date) VALUES (1,1,"space",3,"2026-12-11","2026-12-20")', 0);
CALL b1_expect('seasons','unknown stone code rejected', 'INSERT INTO season_stages (season_id,community_id,stone,stage_no,start_date,end_date) VALUES (1,1,"gem",2,"2026-12-11","2026-12-20")', 0);
CALL b1_expect('seasons','duplicate stone in a season rejected', 'INSERT INTO season_stages (season_id,community_id,stone,stage_no,start_date,end_date) VALUES (1,1,"power",2,"2026-12-11","2026-12-20")', 0);
CALL b1_expect('seasons','stage space accepted', 'INSERT INTO season_stages (season_id,community_id,stone,stage_no,start_date,end_date) VALUES (1,1,"space",2,"2026-12-11","2026-12-20")', 1);

CALL b1_expect('tasks','task accepted', 'INSERT INTO tasks (id,community_id,season_id,committee_id,stone,title,created_by,created_at) VALUES (1,1,1,1,"power","t",4,"2026-12-09")', 1);
CALL b1_expect('isolation','task with a committee from another community rejected', 'INSERT INTO tasks (id,community_id,season_id,committee_id,stone,title,created_by,created_at) VALUES (2,1,1,3,"power","t",4,"2026-12-09")', 0);
CALL b1_expect('isolation','task with a season from another community rejected', 'INSERT INTO tasks (id,community_id,season_id,committee_id,stone,title,created_by,created_at) VALUES (3,2,1,3,"power","t",4,"2026-12-09")', 0);
CALL b1_expect('tasks','task for a stone not scheduled in the season rejected', 'INSERT INTO tasks (id,community_id,season_id,committee_id,stone,title,created_by,created_at) VALUES (4,1,1,1,"time","t",4,"2026-12-09")', 0);
CALL b1_expect('tasks','assign a committee member', 'INSERT INTO task_assignees (task_id,committee_id,user_id) VALUES (1,1,5)', 1);
CALL b1_expect('tasks','assign someone outside the committee rejected', 'INSERT INTO task_assignees (task_id,committee_id,user_id) VALUES (1,1,3)', 0);
CALL b1_expect('tasks','assignee committee different from task committee rejected', 'INSERT INTO task_assignees (task_id,committee_id,user_id) VALUES (1,2,5)', 0);

CALL b1_expect('submissions','submission by committee member', 'INSERT INTO submissions (id,community_id,task_id,committee_id,user_id,content,status,submitted_at) VALUES (1,1,1,1,5,"work","submitted","2026-12-09")', 1);
CALL b1_expect('submissions','submission by someone outside the committee rejected', 'INSERT INTO submissions (id,community_id,task_id,committee_id,user_id,content,status,submitted_at) VALUES (2,1,1,1,6,"work","submitted","2026-12-09")', 0);
CALL b1_expect('submissions','submission with the wrong community rejected', 'INSERT INTO submissions (id,community_id,task_id,committee_id,user_id,content,status,submitted_at) VALUES (3,2,1,1,5,"work","submitted","2026-12-09")', 0);
CALL b1_expect('submissions','submission with the wrong committee rejected', 'INSERT INTO submissions (id,community_id,task_id,committee_id,user_id,content,status,submitted_at) VALUES (4,1,1,2,5,"work","submitted","2026-12-09")', 0);
CALL b1_expect('submissions','approved without a reviewer rejected', 'INSERT INTO submissions (id,community_id,task_id,committee_id,user_id,content,status,submitted_at) VALUES (5,1,1,1,5,"work","approved","2026-12-09")', 0);
CALL b1_expect('history','resubmission keeps history (approved row with reviewer)', 'INSERT INTO submissions (id,community_id,task_id,committee_id,user_id,content,status,reviewed_by,reviewed_at,submitted_at) VALUES (6,1,1,1,5,"work2","approved",4,"2026-12-09","2026-12-09")', 1);

CALL b1_expect('events','event accepted', 'INSERT INTO events (id,community_id,title,starts_at,ends_at,created_by,created_at) VALUES (1,1,"Ev","2026-12-09","2026-12-10",2,"2026-12-09")', 1);
CALL b1_expect('events','event ending before start rejected', 'INSERT INTO events (id,community_id,title,starts_at,ends_at,created_by,created_at) VALUES (2,1,"Ev2","2026-12-10","2026-12-09",2,"2026-12-09")', 0);
CALL b1_expect('events','event target in same community', 'INSERT INTO event_targets (event_id,committee_id,community_id) VALUES (1,1,1)', 1);
CALL b1_expect('isolation','event target committee from another community rejected', 'INSERT INTO event_targets (event_id,committee_id,community_id) VALUES (1,3,1)', 0);
CALL b1_expect('isolation','event target with mismatching community rejected', 'INSERT INTO event_targets (event_id,committee_id,community_id) VALUES (1,3,2)', 0);
CALL b1_expect('events','member registers', 'INSERT INTO event_registrations (id,event_id,community_id,user_id,at) VALUES (1,1,1,5,"2026-12-09")', 1);
CALL b1_expect('isolation','user of another community cannot register', 'INSERT INTO event_registrations (id,event_id,community_id,user_id,at) VALUES (2,1,1,6,"2026-12-09")', 0);
CALL b1_expect('events','double registration rejected', 'INSERT INTO event_registrations (id,event_id,community_id,user_id,at) VALUES (3,1,1,5,"2026-12-09")', 0);

CALL b1_expect('announcements','announcement accepted', 'INSERT INTO announcements (id,community_id,title,body,created_by,created_at) VALUES (1,1,"a","b",2,"2026-12-09")', 1);
CALL b1_expect('announcements','announcement target in same community', 'INSERT INTO announcement_targets (announcement_id,committee_id,community_id) VALUES (1,1,1)', 1);
CALL b1_expect('isolation','announcement target from another community rejected', 'INSERT INTO announcement_targets (announcement_id,committee_id,community_id) VALUES (1,3,1)', 0);

CALL b1_expect('evaluations','evaluation (author and subject in the committee)', 'INSERT INTO evaluations (id,community_id,committee_id,subject_id,author_id,strengths,improvements,created_at) VALUES (1,1,1,5,4,"s","i","2026-12-09")', 1);
CALL b1_expect('evaluations','subject outside the committee rejected', 'INSERT INTO evaluations (id,community_id,committee_id,subject_id,author_id,strengths,improvements,created_at) VALUES (2,1,1,3,4,"s","i","2026-12-09")', 0);
CALL b1_expect('evaluations','author outside the committee rejected', 'INSERT INTO evaluations (id,community_id,committee_id,subject_id,author_id,strengths,improvements,created_at) VALUES (3,1,1,5,3,"s","i","2026-12-09")', 0);
CALL b1_expect('evaluations','evaluation history entry', 'INSERT INTO evaluation_history (evaluation_id,community_id,by_user,action,at) VALUES (1,1,4,"created","2026-12-09")', 1);
CALL b1_expect('isolation','evaluation history with wrong community rejected', 'INSERT INTO evaluation_history (evaluation_id,community_id,by_user,action,at) VALUES (1,2,4,"created","2026-12-09")', 0);

CALL b1_expect('nominations','nomination of a committee member', 'INSERT INTO nominations (id,community_id,committee_id,nominee_id,nominated_by,position,created_at) VALUES (1,1,1,5,4,"head","2026-12-09")', 1);
CALL b1_expect('nominations','nomination of someone outside the committee rejected', 'INSERT INTO nominations (id,community_id,committee_id,nominee_id,nominated_by,position,created_at) VALUES (2,1,1,6,4,"head","2026-12-09")', 0);

-- ---------------------------------------------------------------
-- PART 3: cascade and preserved history
-- ---------------------------------------------------------------
INSERT INTO audit_log (at, action, community_id, detail) VALUES ('2026-12-09', 'community.delete', 1, 'b1 fixture');
INSERT INTO position_history (community_id, committee_id, member_id, previous, next, at) VALUES (2, NULL, 2, 'none', 'president', '2026-12-09');
DELETE FROM communities WHERE id = 1;

INSERT INTO b1_results (area, label, expected, passed)
SELECT 'cascade', 'deleting community A removed its committees, seats, tasks, submissions, events, evaluations, seasons', 'all 0',
       (SELECT COUNT(*) FROM committees WHERE community_id = 1)
     + (SELECT COUNT(*) FROM memberships WHERE community_id = 1)
     + (SELECT COUNT(*) FROM committee_members WHERE community_id = 1)
     + (SELECT COUNT(*) FROM tasks WHERE community_id = 1)
     + (SELECT COUNT(*) FROM submissions WHERE community_id = 1)
     + (SELECT COUNT(*) FROM events WHERE community_id = 1)
     + (SELECT COUNT(*) FROM evaluations WHERE community_id = 1)
     + (SELECT COUNT(*) FROM seasons WHERE community_id = 1) = 0;
INSERT INTO b1_results (area, label, expected, passed)
SELECT 'cascade', 'community B is untouched by deleting A', '2 memberships, 1 committee',
       (SELECT COUNT(*) FROM memberships WHERE community_id = 2) = 2 AND (SELECT COUNT(*) FROM committees WHERE community_id = 2) = 1;
INSERT INTO b1_results (area, label, expected, passed)
SELECT 'history', 'audit_log row survives deleting the community', '1',
       (SELECT COUNT(*) FROM audit_log WHERE community_id = 1) = 1;

-- ---------------------------------------------------------------
-- REPORT — copy this output (or a screenshot) into PROJECT_STATUS.md
-- ---------------------------------------------------------------
SELECT VERSION() AS server_version, @@version_comment AS server_flavour, @@sql_mode AS sql_mode;
SELECT area, label, expected, IF(passed, 'PASS', 'FAIL') AS result, errno_, message FROM b1_results ORDER BY n;
SELECT SUM(passed) AS passed, SUM(1 - passed) AS failed, COUNT(*) AS total FROM b1_results;
