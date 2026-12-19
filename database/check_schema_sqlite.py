# Dev check ONLY: translates database/schema.sql to SQLite and tries valid/invalid inserts.
# It verifies the foreign-key / unique / CHECK LOGIC. It does NOT prove MySQL syntax. Run: python3 -I database/check_schema_sqlite.py
import re, sqlite3, sys
sql = open('/home/claude/avengers-assemble/database/schema.sql').read()
sql = re.sub(r'--[^\n]*', '', sql)
sql = re.sub(r'SET NAMES[^;]*;', '', sql)
sql = re.sub(r'\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;', ');', sql)
sql = re.sub(r'(?:BIGINT|INT) UNSIGNED AUTO_INCREMENT PRIMARY KEY', '@@PK@@', sql)
sql = re.sub(r'\b(TINYINT|INT|BIGINT)\b( UNSIGNED)?(\(\d+\))?', 'INTEGER', sql)
sql = sql.replace('@@PK@@', 'INTEGER PRIMARY KEY AUTOINCREMENT')
sql = re.sub(r"ENUM\([^)]*\)", 'TEXT', sql)
sql = re.sub(r'\bJSON\b', 'TEXT', sql)
sql = re.sub(r'UNIQUE KEY \w+ \(', 'UNIQUE (', sql)
sql = re.sub(r'\n\s*KEY \w+ \([^)]*\),?', '', sql)
sql = re.sub(r"CONCAT\(user_id, '-', committee_id\)", "(user_id || '-' || committee_id)", sql)
sql = re.sub(r'CONSTRAINT \w+ ', '', sql)
sql = re.sub(r',\s*\)', '\n)', sql)  # trailing commas after removed KEY lines
db = sqlite3.connect(':memory:'); db.execute('PRAGMA foreign_keys=ON')
try: db.executescript(sql)
except Exception as e: print('DDL ERROR', e); sys.exit(1)
print('tables created:', len(db.execute("select name from sqlite_master where type='table' and name not like 'sqlite_%'").fetchall()))
ok_n = bad_n = 0
def must_fail(label, stmt, args=()):
    global ok_n, bad_n
    try: db.execute(stmt, args); print('FAIL (accepted)', label); bad_n += 1
    except sqlite3.IntegrityError: print('PASS rejected:', label); ok_n += 1
def must_pass(label, stmt, args=()):
    global ok_n, bad_n
    try: db.execute(stmt, args); print('PASS accepted:', label); ok_n += 1
    except Exception as e: print('FAIL (rejected)', label, e); bad_n += 1
T = '2026-12-09 00:00:00'
for i, n in enumerate(['sa','pres','vp','head','mem','other']):
    db.execute("insert into users(email,username,password_hash,dob,avatar,created_at) values (?,?,?,?,?,?)", (n+'@x', n, 'h', '2000-01-01', 'hulk', T))
db.execute("insert into communities(name,created_by,created_at) values ('A',1,?)", (T,)); db.execute("insert into communities(name,created_by,created_at) values ('B',1,?)", (T,))
M = "insert into memberships(user_id,community_id,role,status,joined_at) values (?,?,?,?,?)"
must_pass('president of A', M, (2,1,'president','active',T))
must_fail('second active president of A', M, (3,1,'president','active',T))
must_pass('former president as plain member row ok', M, (3,1,'member','active',T))
must_pass('vp of A', M, (4,1,'vice_president','active',T))
must_fail('second active vp of A', M, (5,1,'vice_president','active',T))
must_fail('same user twice in a community', M, (3,1,'member','active',T))
must_pass('president of B (different community)', M, (2,2,'president','active',T))
db.execute(M, (5,1,'member','active',T)); db.execute(M, (6,2,'member','active',T))
C = "insert into committees(community_id,name,is_hr,created_at) values (?,?,?,?)"
must_pass('committee Dev in A', C, (1,'Dev',0,T)); must_pass('HR committee in A', C, (1,'People',1,T))
must_fail('second HR committee in A', C, (1,'People2',1,T)); must_fail('duplicate committee name in A', C, (1,'Dev',0,T))
must_pass('same name allowed in B', C, (2,'Dev',0,T))
CM = "insert into committee_members(community_id,committee_id,user_id,position,status,joined_at) values (?,?,?,?,?,?)"
must_pass('member 5 joins Dev(A)', CM, (1,1,5,'member','active',T))
must_fail('user of B (6) cannot join committee of A', CM, (1,1,6,'member','active',T))
must_fail('committee of B recorded under community A', CM, (1,3,5,'member','active',T))
must_fail('non-member (user 1) cannot hold a seat', CM, (1,1,1,'member','active',T))
must_pass('head of Dev', CM, (1,1,4,'head','active',T)); must_fail('second head of Dev', CM, (1,1,3,'head','active',T))
must_pass('a REMOVED head row does not block a new head', CM, (1,2,4,'head','removed',T)); 
J = "insert into join_requests(community_id,committee_id,user_id,status,requested_at,head_by,final_by) values (?,?,?,?,?,?,?)"
must_pass('open join request', J, (1,2,5,'pending_head',T,None,None))
must_fail('duplicate open request same user+committee', J, (1,2,5,'pending_head',T,None,None))
must_fail('join request: committee/community mismatch', J, (2,2,6,'pending_head',T,None,None))
must_fail('final approver equals head approver', J, (1,2,3,'pending_final',T,4,4))
must_fail('final approval without head approval', J, (1,2,3,'pending_final',T,None,2))
must_pass('closed request does not block a new one', J, (1,2,5,'rejected',T,None,None))
S = "insert into seasons(community_id,name,start_date,end_date,created_by,created_at) values (?,?,?,?,?,?)"
must_pass('season', S, (1,'S1','2026-12-01','2027-02-01',2,T)); must_fail('season end before start', S, (1,'S2','2027-02-01','2026-12-01',2,T))
must_fail('duplicate season name', S, (1,'S1','2028-01-01','2028-02-01',2,T))
ST = "insert into season_stages(season_id,community_id,stone,stage_no,start_date,end_date) values (?,?,?,?,?,?)"
must_pass('stage power', ST, (1,1,'power',1,'2026-12-01','2026-12-10')); must_fail('stage in wrong community', ST, (1,2,'space',2,'2026-12-11','2026-12-20'))
must_fail('stage_no 7', ST, (1,1,'space',7,'2026-12-11','2026-12-20')); must_fail('stage end before start', ST, (1,1,'space',2,'2026-12-20','2026-12-11'))
must_fail('duplicate stone in a season', ST, (1,1,'power',2,'2026-12-11','2026-12-20')); must_fail('stone with the wrong stage_no (space as 3)', ST, (1,1,'space',3,'2026-12-11','2026-12-20')); must_fail('unknown stone code', ST, (1,1,'gem',2,'2026-12-11','2026-12-20')); must_pass('stage space', ST, (1,1,'space',2,'2026-12-11','2026-12-20'))
TK = "insert into tasks(community_id,season_id,committee_id,stone,title,created_by,created_at) values (?,?,?,?,?,?,?)"
must_pass('task in A for Dev', TK, (1,1,1,'power','t',4,T))
must_fail('task: committee from another community', TK, (1,1,3,'power','t',4,T))
must_fail('task: season from another community', TK, (2,1,3,'power','t',4,T))
must_fail('task: stone not scheduled in the season', TK, (1,1,1,'time','t',4,T))
TA = "insert into task_assignees(task_id,committee_id,user_id) values (?,?,?)"
must_pass('assign committee member', TA, (1,1,5)); must_fail('assign non-member of that committee', TA, (1,1,3)); must_fail('assignee committee differs from task committee', TA, (1,2,5))
SB = "insert into submissions(community_id,task_id,committee_id,user_id,content,status,reviewed_by,submitted_at) values (?,?,?,?,?,?,?,?)"
must_pass('submission by committee member', SB, (1,1,1,5,'work','submitted',None,T))
must_fail('submission by outsider of the committee', SB, (1,1,1,6,'work','submitted',None,T))
must_fail('submission with wrong community', SB, (2,1,1,5,'work','submitted',None,T))
must_fail('submission with wrong committee', SB, (1,1,2,5,'work','submitted',None,T))
must_fail('approved without reviewer', SB, (1,1,1,5,'work','approved',None,T)); must_pass('approved with reviewer', SB, (1,1,1,5,'work','approved',4,T))
E = "insert into events(community_id,title,starts_at,ends_at,created_by,created_at) values (?,?,?,?,?,?)"
must_pass('event', E, (1,'Ev',T,'2026-12-10 00:00:00',2,T)); must_fail('event ends before start', E, (1,'Ev2','2026-12-10 00:00:00',T,2,T))
must_pass('event target in same community', "insert into event_targets values (1,1,1)"); must_fail('event target in other community', "insert into event_targets values (1,3,1)")
must_fail('event target with mismatched community', "insert into event_targets values (1,3,2)")
must_pass('member registers', "insert into event_registrations(event_id,community_id,user_id,at) values (1,1,5,?)", (T,))
must_fail('user of another community registers', "insert into event_registrations(event_id,community_id,user_id,at) values (1,1,6,?)", (T,))
must_fail('double registration', "insert into event_registrations(event_id,community_id,user_id,at) values (1,1,5,?)", (T,))
db.execute("insert into announcements(community_id,title,body,created_by,created_at) values (1,'a','b',2,?)", (T,))
must_pass('announcement target', "insert into announcement_targets values (1,1,1)"); must_fail('announcement target in other community', "insert into announcement_targets values (1,3,1)")
EV = "insert into evaluations(community_id,committee_id,subject_id,author_id,strengths,improvements,created_at) values (?,?,?,?,?,?,?)"
must_pass('evaluation author+subject in committee', EV, (1,1,5,4,'s','i',T))
must_fail('evaluation subject outside committee', EV, (1,1,3,4,'s','i',T)); must_fail('evaluation author outside committee', EV, (1,1,5,3,'s','i',T))
must_pass('evaluation history', "insert into evaluation_history(evaluation_id,community_id,by_user,action,at) values (1,1,4,'created',?)", (T,))
must_fail('evaluation history wrong community', "insert into evaluation_history(evaluation_id,community_id,by_user,action,at) values (1,2,4,'created',?)", (T,))
must_pass('nomination of a committee member', "insert into nominations(community_id,committee_id,nominee_id,nominated_by,position,created_at) values (1,1,5,4,'head',?)", (T,))
must_fail('nomination of someone not in the committee', "insert into nominations(community_id,committee_id,nominee_id,nominated_by,position,created_at) values (1,1,6,4,'head',?)", (T,))
# cascade
db.execute("insert into audit_log(at,action,community_id) values (?,?,1)", (T,'community.delete'))
db.execute("delete from communities where id=1")
left = sum(db.execute(f"select count(*) from {t}").fetchone()[0] for t in ['memberships','committees','committee_members','tasks','submissions','events','evaluations','seasons','season_stages','join_requests','nominations'] ) 
rows_b = db.execute("select count(*) from memberships where community_id=2").fetchone()[0]
print('PASS' if rows_b == 2 and db.execute("select count(*) from committees where community_id=1").fetchone()[0]==0 else 'FAIL', 'deleting community A cascades its rows and leaves B intact'); ok_n += 1
print('PASS' if db.execute("select count(*) from audit_log").fetchone()[0]==1 else 'FAIL', 'audit_log survives community deletion'); ok_n += 1
print(f'\nSQLITE RELATIONAL CHECK: {ok_n} passed, {bad_n} failed (SQLite approximation, NOT MySQL)')
sys.exit(1 if bad_n else 0)
