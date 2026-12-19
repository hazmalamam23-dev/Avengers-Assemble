<?php
declare(strict_types=1);

/* Section 04 — seasons, six sequential stone stages, tasks, submissions, reviews. */

section('04. Seasons, stones, tasks and submissions');

$pres = $S['pres'];
$m2 = $S['m2'];
$hr = $S['hr1'];
$opshead = $S['opshead'];
$m1 = $S['m1'];
$extra = $S['extra'];
$m5 = $S['m5'];
$alphaId = $S['alpha'];
$opsId = $S['ops'];
$designId = $S['design'];
$uid = $S['uid'];
$today = gmdate('Y-m-d');
$d = static fn(int $n): string => (new DateTimeImmutable($today))->modify(($n >= 0 ? '+' : '') . $n . ' day')->format('Y-m-d');

$goodStages = [
    ['start' => $d(-10), 'end' => $d(-2)],
    ['start' => $d(-1), 'end' => $d(0)],
    ['start' => $d(1), 'end' => $d(2)],
    ['start' => $d(3), 'end' => $d(4)],
    ['start' => $d(5), 'end' => $d(6)],
    ['start' => $d(7), 'end' => $d(8)],
];
$S['stages'] = $goodStages;

/* Validation */
$r = $pres->post('create_season', ['communityId' => $alphaId, 'name' => 'Season One', 'stages' => array_slice($goodStages, 0, 5)]);
api_err($r, 'a season needs exactly six stages', 400, 'six stages');
$bad = $goodStages;
$bad[0]['end'] = $d(-11);
$r = $pres->post('create_season', ['communityId' => $alphaId, 'name' => 'Season One', 'stages' => $bad]);
api_err($r, 'stage end before start is rejected', 400, 'before the start');
$bad = $goodStages;
$bad[1]['start'] = $d(-2);
$r = $pres->post('create_season', ['communityId' => $alphaId, 'name' => 'Season One', 'stages' => $bad]);
api_err($r, 'stages must start after the previous stage ends (no overlap)', 400, 'after the previous stage');
$bad = $goodStages;
$bad[2]['start'] = 'not-a-date';
$r = $pres->post('create_season', ['communityId' => $alphaId, 'name' => 'Season One', 'stages' => $bad]);
api_err($r, 'stage dates must be valid calendar dates', 400, 'start and end date');
$r = $m5->post('create_season', ['communityId' => $alphaId, 'name' => 'Season One', 'stages' => $goodStages]);
api_err($r, 'only President/VP can create seasons', 403);
$r = $m1->post('create_season', ['communityId' => $alphaId, 'name' => 'Season One', 'stages' => $goodStages]);
api_err($r, 'committee Vice Head cannot create a season', 403);
$r = $opshead->post('create_season', ['communityId' => $alphaId, 'name' => 'Season One', 'stages' => $goodStages]);
api_err($r, 'committee Head cannot create a season', 403);

$r = $pres->post('create_season', ['communityId' => $alphaId, 'name' => 'Season One', 'stages' => $goodStages]);
ok200($r, 'President creates Season One');
$seasonId = (int) ($r['json']['seasonId'] ?? 0);
$S['season'] = $seasonId;
check($seasonId > 0, 'season id returned');
$stones = qall('SELECT stone, stage_no, start_date, end_date FROM season_stages WHERE season_id = ? ORDER BY stage_no', [$seasonId]);
check(array_column($stones, 'stone') === ['power', 'space', 'reality', 'soul', 'mind', 'time'], 'six stages are stored in fixed order Power, Space, Reality, Soul, Mind, Time');
check(q1('SELECT start_date FROM seasons WHERE id = ?', [$seasonId]) === $d(-10) && q1('SELECT end_date FROM seasons WHERE id = ?', [$seasonId]) === $d(8), 'season start/end are derived from first/last stage');
$r = $pres->post('create_season', ['communityId' => $alphaId, 'name' => 'season one', 'stages' => [
    ['start' => $d(30), 'end' => $d(30)], ['start' => $d(31), 'end' => $d(31)], ['start' => $d(32), 'end' => $d(32)],
    ['start' => $d(33), 'end' => $d(33)], ['start' => $d(34), 'end' => $d(34)], ['start' => $d(35), 'end' => $d(35)],
]]);
api_err($r, 'season names are unique per community (case-insensitive)', 400, 'already exists');
$r = $pres->post('create_season', ['communityId' => $alphaId, 'name' => 'Overlapping', 'stages' => [
    ['start' => $d(7), 'end' => $d(7)], ['start' => $d(8), 'end' => $d(8)], ['start' => $d(9), 'end' => $d(9)],
    ['start' => $d(10), 'end' => $d(10)], ['start' => $d(11), 'end' => $d(11)], ['start' => $d(12), 'end' => $d(12)],
]]);
api_err($r, 'seasons cannot overlap each other in the same community', 400, 'overlap another season');

$tempStages = [
    ['start' => $d(40), 'end' => $d(40)], ['start' => $d(41), 'end' => $d(41)], ['start' => $d(42), 'end' => $d(42)],
    ['start' => $d(43), 'end' => $d(43)], ['start' => $d(44), 'end' => $d(44)], ['start' => $d(45), 'end' => $d(45)],
];
$r = $pres->post('create_season', ['communityId' => $alphaId, 'name' => 'Temp Season', 'stages' => $tempStages]);
ok200($r, 'President creates a second non-overlapping season');
$tempSeason = (int) ($r['json']['seasonId'] ?? 0);
$movedStages = array_map(static fn(array $s) => ['start' => (new DateTimeImmutable($s['start']))->modify('+2 day')->format('Y-m-d'), 'end' => (new DateTimeImmutable($s['end']))->modify('+2 day')->format('Y-m-d')], $tempStages);
$r = $pres->post('update_season', ['id' => $tempSeason, 'name' => 'Temp Season Renamed', 'stages' => $movedStages]);
ok200($r, 'President updates a season (name and stage dates)');
check(q1('SELECT name FROM seasons WHERE id = ?', [$tempSeason]) === 'Temp Season Renamed', 'season update persisted');
$r = $m1->post('update_season', ['id' => $tempSeason, 'name' => 'Nope', 'stages' => $movedStages]);
api_err($r, 'committee Vice Head cannot update a season', 403);
$r = $pres->post('delete_season', ['id' => $tempSeason]);
ok200($r, 'President deletes an empty season');
check((int) q1('SELECT COUNT(*) FROM seasons WHERE id = ?', [$tempSeason]) === 0, 'deleted season is gone with its stages');
check((int) q1('SELECT COUNT(*) FROM season_stages WHERE season_id = ?', [$tempSeason]) === 0, 'deleted season stages cascade');

/* Tasks */
$r = $opshead->post('create_task', ['seasonId' => $seasonId, 'committeeId' => $opsId, 'stone' => 'space', 'title' => 'Build onboarding guide', 'description' => 'Write the guide.', 'dueDate' => $today, 'assigneeIds' => [(string) $uid['extra']]]);
ok200($r, 'Head of Operations creates a task in the active Space stage');
$t1 = (int) ($r['json']['taskId'] ?? 0);
$S['t1'] = $t1;
$r = $pres->post('create_task', ['seasonId' => $seasonId, 'committeeId' => $opsId, 'stone' => 'power', 'title' => 'Ended stage task', 'description' => '', 'dueDate' => $d(-5), 'assigneeIds' => [(string) $uid['extra']]]);
ok200($r, 'President creates a task in the ended Power stage');
$t2 = (int) ($r['json']['taskId'] ?? 0);
$S['t2'] = $t2;
$r = $pres->post('create_task', ['seasonId' => $seasonId, 'committeeId' => $opsId, 'stone' => 'reality', 'title' => 'Upcoming stage task', 'description' => '', 'dueDate' => $d(1), 'assigneeIds' => [(string) $uid['extra']]]);
ok200($r, 'President creates a task in the upcoming Reality stage');
$t3 = (int) ($r['json']['taskId'] ?? 0);
$S['t3'] = $t3;
$r = $opshead->post('create_task', ['seasonId' => $seasonId, 'committeeId' => $opsId, 'stone' => 'space', 'title' => 'Close and reopen task', 'description' => '', 'dueDate' => $today, 'assigneeIds' => [(string) $uid['extra']]]);
ok200($r, 'Head creates a task used for close/reopen checks');
$t4 = (int) ($r['json']['taskId'] ?? 0);
$S['t4'] = $t4;
$r = $opshead->post('create_task', ['seasonId' => $seasonId, 'committeeId' => $opsId, 'stone' => 'space', 'title' => 'Delete me', 'description' => '', 'dueDate' => '', 'assigneeIds' => []]);
ok200($r, 'Head creates a task with no assignees (open to all plain committee members)');
$t5 = (int) ($r['json']['taskId'] ?? 0);
$r = $m2->post('create_task', ['seasonId' => $seasonId, 'committeeId' => $designId, 'stone' => 'space', 'title' => 'Design review', 'description' => '', 'dueDate' => $today, 'assigneeIds' => []]);
ok200($r, 'Vice President creates a Design committee task');
$tdesign = (int) ($r['json']['taskId'] ?? 0);

$r = $opshead->post('create_task', ['seasonId' => $seasonId, 'committeeId' => $opsId, 'stone' => 'space', 'title' => 'Late due', 'description' => '', 'dueDate' => $d(1), 'assigneeIds' => []]);
api_err($r, 'task due date must fall inside the stage dates', 400, 'inside the stage');
$r = $opshead->post('create_task', ['seasonId' => $seasonId, 'committeeId' => $opsId, 'stone' => 'space', 'title' => 'Bad assignee', 'description' => '', 'dueDate' => $today, 'assigneeIds' => [(string) $uid['m1']]]);
api_err($r, 'assignees must be plain members of the committee (Vice Head rejected)', 400, 'Assignees must be members');
$r = $opshead->post('create_task', ['seasonId' => $seasonId, 'committeeId' => $opsId, 'stone' => 'space', 'title' => 'Other committee assignee', 'description' => '', 'dueDate' => $today, 'assigneeIds' => [(string) $uid['m5']]]);
api_err($r, 'assignees from another committee are rejected', 400, 'Assignees must be members');
$r = $opshead->post('create_task', ['seasonId' => $seasonId, 'committeeId' => $opsId, 'stone' => 'unknown', 'title' => 'Bad stone', 'description' => '', 'dueDate' => '', 'assigneeIds' => []]);
api_err($r, 'stone must be one of the six stones', 400, 'stone stage');
$r = $opshead->post('create_task', ['seasonId' => $seasonId, 'committeeId' => $S['betaTeam'], 'stone' => 'space', 'title' => 'Cross task', 'description' => '', 'dueDate' => '', 'assigneeIds' => []]);
api_err($r, 'season and committee must belong to the same community', 400, 'does not belong');
$r = $hr->post('create_task', ['seasonId' => $seasonId, 'committeeId' => $opsId, 'stone' => 'space', 'title' => 'Not my committee', 'description' => '', 'dueDate' => '', 'assigneeIds' => []]);
api_err($r, 'Head of another committee cannot create an Operations task', 403);
$r = $m5->post('create_task', ['seasonId' => $seasonId, 'committeeId' => $designId, 'stone' => 'space', 'title' => 'Plain member task', 'description' => '', 'dueDate' => '', 'assigneeIds' => []]);
api_err($r, 'plain committee member cannot create tasks', 403);

/* Update, close/reopen, delete */
$r = $opshead->post('update_task', ['id' => $t4, 'title' => 'Close and reopen task (edited)', 'description' => 'Edited.', 'dueDate' => $today, 'assigneeIds' => []]);
ok200($r, 'Head updates task title/description and clears assignees before submissions');
$r = $opshead->post('update_task', ['id' => $t4, 'title' => 'Close and reopen task', 'description' => '', 'dueDate' => $today, 'assigneeIds' => [(string) $uid['extra']]]);
ok200($r, 'Head re-adds an assignee to the task');
$r = $opshead->post('update_task', ['id' => $t4, 'title' => 'Bad due', 'description' => '', 'dueDate' => $d(3), 'assigneeIds' => [(string) $uid['extra']]]);
api_err($r, 'task update validates due date against the stage', 400, 'inside the stage');
$r = $m5->post('update_task', ['id' => $t4, 'title' => 'Hijack', 'description' => '', 'dueDate' => $today, 'assigneeIds' => []]);
api_err($r, 'member of another committee cannot update the task', 403);
$r = $pres->post('update_task', ['id' => 999999, 'title' => 'Ghost', 'description' => '', 'dueDate' => '', 'assigneeIds' => []]);
api_err($r, 'updating a missing task returns 404', 404, 'not found');

$r = $opshead->post('set_task_status', ['id' => $t4, 'status' => 'closed']);
ok200($r, 'Head closes the task');
$r = $extra->post('submit_task', ['taskId' => $t4, 'content' => 'Attempt while closed']);
api_err($r, 'submission to a closed task is rejected', 400, 'is closed');
$r = $m5->post('set_task_status', ['id' => $t4, 'status' => 'closed']);
api_err($r, 'plain member cannot close tasks', 403);
$r = $opshead->post('set_task_status', ['id' => $t4, 'status' => 'bogus']);
api_err($r, 'task status must be open or closed', 400, 'Task not found');
$r = $opshead->post('set_task_status', ['id' => $t4, 'status' => 'open']);
ok200($r, 'Head reopens the task');
$r = $opshead->post('delete_task', ['id' => $t5]);
ok200($r, 'Head deletes a task with no submissions');
check((int) q1('SELECT COUNT(*) FROM tasks WHERE id = ?', [$t5]) === 0, 'deleted task is gone');

/* Submissions */
$r = $extra->post('submit_task', ['taskId' => $t1, 'content' => 'Here is my onboarding guide draft.']);
ok200($r, 'assigned plain member submits work during the active stage');
$s1 = (int) ($r['json']['submissionId'] ?? 0);
$S['s1'] = $s1;
$r = $extra->post('submit_task', ['taskId' => $t1, 'content' => 'Second copy while waiting']);
api_err($r, 'a second submission while one is waiting is refused', 400, 'waiting for review');
$r = $extra->post('submit_task', ['taskId' => $t1, 'content' => 'x']);
api_err($r, 'submission content length is validated', 400, 'too short');
$r = $m1->post('submit_task', ['taskId' => $t1, 'content' => 'Vice Head tries to submit']);
api_err($r, 'committee Vice Head cannot submit as a plain member', 400, 'Only members of this task');
$r = $opshead->post('submit_task', ['taskId' => $t1, 'content' => 'Head tries to submit']);
api_err($r, 'committee Head cannot submit work', 400, 'Only members of this task');
$r = $m5->post('submit_task', ['taskId' => $t1, 'content' => 'Other committee member tries']);
api_err($r, 'member of another committee cannot submit', 400, 'Only members of this task');
$r = $pres->post('submit_task', ['taskId' => $t1, 'content' => 'President tries to submit']);
api_err($r, 'President cannot submit committee work', 400, 'Only members of this task');
$r = $extra->post('submit_task', ['taskId' => $t3, 'content' => 'Too early submission']);
api_err($r, 'submission to an upcoming stage is rejected', 400, 'has not started yet');
$r = $extra->post('submit_task', ['taskId' => $t2, 'content' => 'Too late submission']);
api_err($r, 'submission to an ended stage is rejected', 400, 'has ended');

/* Update cannot remove a member who already submitted */
$r = $opshead->post('update_task', ['id' => $t1, 'title' => 'Build onboarding guide v2', 'description' => 'Updated.', 'dueDate' => $today, 'assigneeIds' => []]);
api_err($r, 'cannot remove an assignee who already submitted work', 400, 'already submitted');
$r = $opshead->post('update_task', ['id' => $t1, 'title' => 'Build onboarding guide v2', 'description' => 'Updated.', 'dueDate' => $today, 'assigneeIds' => [(string) $uid['extra']]]);
ok200($r, 'task update keeping the submitter as assignee succeeds');

/* Review: only Head / Vice Head of the task's committee */
$r = $pres->post('review_submission', ['id' => $s1, 'approve' => true, 'feedback' => '']);
api_err($r, 'President cannot review task submissions', 403);
$r = $hr->post('review_submission', ['id' => $s1, 'approve' => true, 'feedback' => '']);
api_err($r, 'Head of another committee cannot review submissions', 403);
$r = $m5->post('review_submission', ['id' => $s1, 'approve' => true, 'feedback' => '']);
api_err($r, 'plain member cannot review submissions', 403);
$r = $opshead->post('review_submission', ['id' => $s1, 'approve' => false, 'feedback' => '']);
api_err($r, 'rejecting a submission requires feedback', 400, 'Explain what needs to change');
$r = $opshead->post('review_submission', ['id' => $s1, 'approve' => false, 'feedback' => 'x']);
api_err($r, 'rejection feedback must be at least 3 characters', 400, 'Explain what needs to change');
$r = $opshead->post('review_submission', ['id' => $s1, 'approve' => false, 'feedback' => 'Add more detail about the stages']);
ok200($r, 'Head of the committee rejects with feedback');
check(q1('SELECT status FROM submissions WHERE id = ?', [$s1]) === 'rejected' && q1('SELECT feedback FROM submissions WHERE id = ?', [$s1]) !== '', 'rejected submission stores status and feedback');
$r = $opshead->post('review_submission', ['id' => $s1, 'approve' => true, 'feedback' => '']);
api_err($r, 'a reviewed submission cannot be decided twice', 400, 'already reviewed');

$r = $extra->post('submit_task', ['taskId' => $t1, 'content' => 'Resubmission with much more detail.']);
ok200($r, 'member can resubmit after a rejection');
$s2 = (int) ($r['json']['submissionId'] ?? 0);
$r = $extra->post('submit_task', ['taskId' => $t1, 'content' => 'Another copy while waiting']);
api_err($r, 'one waiting submission per task remains enforced', 400, 'waiting for review');
$r = $m1->post('review_submission', ['id' => $s2, 'approve' => true, 'feedback' => 'Great work']);
ok200($r, 'Vice Head of the committee approves the resubmission');
$r = $extra->post('submit_task', ['taskId' => $t1, 'content' => 'After approval attempt']);
api_err($r, 'cannot submit again after approval', 400, 'already approved');

$r = $extra->post('submit_task', ['taskId' => $t4, 'content' => 'Submission on the reopen task.']);
ok200($r, 'member submits on the reopened task');
$s4 = (int) ($r['json']['submissionId'] ?? 0);
$r = $opshead->post('review_submission', ['id' => $s4, 'approve' => true, 'feedback' => 'Approved']);
ok200($r, 'Head approves a submission');
$r = $opshead->post('delete_task', ['id' => $t4]);
api_err($r, 'task with submissions cannot be deleted', 400, 'has submissions');
$r = $pres->post('delete_season', ['id' => $seasonId]);
api_err($r, 'season with tasks cannot be deleted', 400, 'has tasks');

/* Snapshot shapes + per-committee visibility */
$pres->boot();
$seasonRow = null;
foreach ($pres->lastBoot['data']['seasons'] as $s) {
    if ($s['id'] === (string) $seasonId) {
        $seasonRow = $s;
    }
}
check($seasonRow !== null && count($seasonRow['stages']) === 6 && array_column($seasonRow['stages'], 'stone') === ['power', 'space', 'reality', 'soul', 'mind', 'time'], 'snapshot season embeds six stages in canonical order');
$extra->boot();
$extraTaskIds = $extra->dataIds('tasks');
check(in_array((string) $t1, $extraTaskIds, true) && in_array((string) $t2, $extraTaskIds, true) && in_array((string) $t3, $extraTaskIds, true), 'Operations member sees Operations tasks');
check(!in_array((string) $tdesign, $extraTaskIds, true), 'Operations member does not see Design tasks');
$m5->boot();
$m5TaskIds = $m5->dataIds('tasks');
check(in_array((string) $tdesign, $m5TaskIds, true) && !in_array((string) $t1, $m5TaskIds, true), 'Design member sees Design tasks but not Operations tasks');
check(q1('SELECT status FROM submissions WHERE id = ?', [$s2]) === 'approved' && q1('SELECT status FROM submissions WHERE id = ?', [$s4]) === 'approved', 'approved submissions are stored as approved');
check((int) q1('SELECT reviewed_by FROM submissions WHERE id = ?', [$s2]) === $uid['m1'], 'reviewer id is stored');
