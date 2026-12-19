<?php
declare(strict_types=1);

function aa_stage_state(array $stage): string
{
    $today = aa_today();
    if ($today < $stage['start_date']) {
        return 'upcoming';
    }
    if ($today > $stage['end_date']) {
        return 'ended';
    }
    return 'active';
}

function aa_task_stage(array $task): ?array
{
    return aa_one('SELECT * FROM season_stages WHERE season_id = ? AND stone = ? AND community_id = ?', [(int) $task['season_id'], $task['stone'], (int) $task['community_id']]);
}

function aa_clean_assignees(int $committeeId, mixed $ids): array
{
    if (!is_array($ids)) {
        aa_fail('Assignees must be members of this committee.', 'assigneeIds');
    }
    $clean = [];
    foreach ($ids as $raw) {
        if (!is_scalar($raw) || !preg_match('/^\d+$/', (string) $raw)) {
            aa_fail('Assignees must be members of this committee.', 'assigneeIds');
        }
        $uid = (int) $raw;
        if (!in_array($uid, $clean, true)) {
            $clean[] = $uid;
        }
    }
    foreach ($clean as $uid) {
        if (!aa_is_plain_committee_member($uid, $committeeId)) {
            aa_fail('Assignees must be members of this committee.', 'assigneeIds');
        }
    }
    return $clean;
}

function aa_action_create_task(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $seasonId = aa_int($in, 'seasonId', 1);
    $committeeId = aa_int($in, 'committeeId', 1);
    $season = aa_one('SELECT * FROM seasons WHERE id = ?', [$seasonId]);
    $t = aa_committee_row($committeeId);
    if (!$season || !$t) {
        aa_fail('Season or committee not found.');
    }
    if ((int) $season['community_id'] !== (int) $t['community_id']) {
        aa_fail('The committee does not belong to this season\'s community.');
    }
    $communityId = (int) $t['community_id'];
    $c = aa_community($communityId);
    if (!$c || $c['status'] !== 'active') {
        aa_fail('This community is not active.');
    }
    aa_require_perm(aa_actor($u, $communityId), 'tasks.manage', ['committeeId' => $committeeId]);
    $stone = aa_str($in, 'stone', 1, 10);
    if (!in_array($stone, array_column(AA_STONES, 'id'), true)) {
        aa_fail('Choose a stone stage.', 'stone');
    }
    $title = aa_str($in, 'title', 3, 80);
    $description = aa_str($in, 'description', 0, 600);
    $dueDate = aa_str($in, 'dueDate', 0, 10);
    $stage = aa_one('SELECT * FROM season_stages WHERE season_id = ? AND stone = ?', [$seasonId, $stone]);
    if (!$stage) {
        aa_fail('That stage is not part of this season.', 'stone');
    }
    if ($dueDate !== '' && (!aa_is_date($dueDate) || $dueDate < $stage['start_date'] || $dueDate > $stage['end_date'])) {
        aa_fail('The due date must fall inside the stage dates (' . $stage['start_date'] . ' to ' . $stage['end_date'] . ').', 'dueDate');
    }
    $assignees = aa_clean_assignees($committeeId, $in['assigneeIds'] ?? []);

    $taskId = aa_tx(function () use ($u, $communityId, $seasonId, $committeeId, $stone, $title, $description, $dueDate, $assignees) {
        aa_exec(
            'INSERT INTO tasks (community_id, season_id, committee_id, stone, title, description, due_date, status, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, \'open\', ?, ?)',
            [$communityId, $seasonId, $committeeId, $stone, $title, $description, $dueDate === '' ? null : $dueDate, (int) $u['id'], aa_now()]
        );
        $tid = (int) aa_db()->lastInsertId();
        foreach ($assignees as $uid) {
            aa_exec('INSERT INTO task_assignees (task_id, committee_id, user_id) VALUES (?, ?, ?)', [$tid, $committeeId, $uid]);
        }
        aa_audit('task.create', ['communityId' => $communityId, 'entity' => 'task:' . $tid, 'detail' => $title]);
        return $tid;
    });
    aa_ok(['taskId' => (string) $taskId]);
}

function aa_action_update_task(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $t = aa_one('SELECT * FROM tasks WHERE id = ?', [$id]);
    if (!$t) {
        aa_fail('Task not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $t['community_id']), 'tasks.manage', ['committeeId' => (int) $t['committee_id']]);
    $title = aa_str($in, 'title', 3, 80);
    $description = aa_str($in, 'description', 0, 600);
    $dueDate = aa_str($in, 'dueDate', 0, 10);
    $stage = aa_task_stage($t);
    if ($dueDate !== '' && (!aa_is_date($dueDate) || !$stage || $dueDate < $stage['start_date'] || $dueDate > $stage['end_date'])) {
        aa_fail('The due date must fall inside the stage dates.', 'dueDate');
    }
    $assignees = aa_clean_assignees((int) $t['committee_id'], $in['assigneeIds'] ?? []);
    $existing = aa_all('SELECT DISTINCT user_id FROM submissions WHERE task_id = ?', [$id]);
    foreach ($existing as $row) {
        if (!in_array((int) $row['user_id'], $assignees, true)) {
            aa_fail('Someone who already submitted work cannot be removed from the assignees.', 'assigneeIds');
        }
    }
    aa_tx(function () use ($id, $t, $title, $description, $dueDate, $assignees) {
        aa_exec('UPDATE tasks SET title = ?, description = ?, due_date = ? WHERE id = ?', [$title, $description, $dueDate === '' ? null : $dueDate, $id]);
        aa_exec('DELETE FROM task_assignees WHERE task_id = ?', [$id]);
        foreach ($assignees as $uid) {
            aa_exec('INSERT INTO task_assignees (task_id, committee_id, user_id) VALUES (?, ?, ?)', [$id, (int) $t['committee_id'], $uid]);
        }
        aa_audit('task.update', ['communityId' => (int) $t['community_id'], 'entity' => 'task:' . $id, 'detail' => $title]);
    });
    aa_ok();
}

function aa_action_set_task_status(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $status = aa_raw_str($in, 'status');
    $t = aa_one('SELECT * FROM tasks WHERE id = ?', [$id]);
    if (!$t || !in_array($status, ['open', 'closed'], true)) {
        aa_fail('Task not found.');
    }
    aa_require_perm(aa_actor($u, (int) $t['community_id']), 'tasks.manage', ['committeeId' => (int) $t['committee_id']]);
    aa_tx(function () use ($status, $id, $t) {
        aa_exec('UPDATE tasks SET status = ? WHERE id = ?', [$status, $id]);
        aa_audit('task.' . ($status === 'closed' ? 'close' : 'reopen'), ['communityId' => (int) $t['community_id'], 'entity' => 'task:' . $id, 'detail' => $t['title']]);
    });
    aa_ok();
}

function aa_action_delete_task(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $t = aa_one('SELECT * FROM tasks WHERE id = ?', [$id]);
    if (!$t) {
        aa_fail('Task not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $t['community_id']), 'tasks.manage', ['committeeId' => (int) $t['committee_id']]);
    if (aa_scalar('SELECT COUNT(*) FROM submissions WHERE task_id = ?', [$id])) {
        aa_fail('This task has submissions. Close it instead of deleting it.');
    }
    aa_tx(function () use ($id, $t) {
        aa_exec('DELETE FROM tasks WHERE id = ?', [$id]);
        aa_audit('task.delete', ['communityId' => (int) $t['community_id'], 'entity' => 'task:' . $id, 'detail' => $t['title']]);
    });
    aa_ok();
}

function aa_action_submit_task(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $taskId = aa_int($in, 'taskId', 1);
    $content = aa_str($in, 'content', 3, 2000);
    $t = aa_one('SELECT * FROM tasks WHERE id = ?', [$taskId]);
    if (!$t) {
        aa_fail('Task not found.', null, 404);
    }
    $c = aa_community((int) $t['community_id']);
    if (!$c || $c['status'] !== 'active') {
        aa_fail('This community is not active.');
    }
    aa_require_perm(aa_actor($u, (int) $t['community_id']), 'submissions.submit');
    if (!aa_is_plain_committee_member((int) $u['id'], (int) $t['committee_id'])) {
        aa_fail('Only members of this task\'s committee can submit work.');
    }
    $assigned = aa_all('SELECT user_id FROM task_assignees WHERE task_id = ?', [$taskId]);
    if (count($assigned)) {
        $ids = array_map(static fn(array $r) => (int) $r['user_id'], $assigned);
        if (!in_array((int) $u['id'], $ids, true)) {
            aa_fail('This task is assigned to other members.');
        }
    }
    if ($t['status'] !== 'open') {
        aa_fail('This task is closed.');
    }
    $stage = aa_task_stage($t);
    $state = $stage ? aa_stage_state($stage) : 'ended';
    if ($state === 'upcoming') {
        aa_fail('This stage has not started yet (starts ' . $stage['start_date'] . ').');
    }
    if ($state === 'ended') {
        aa_fail('This stage has ended. Submissions are closed.');
    }
    $last = aa_one('SELECT * FROM submissions WHERE task_id = ? AND user_id = ? ORDER BY submitted_at DESC, id DESC LIMIT 1', [$taskId, (int) $u['id']]);
    if ($last && $last['status'] !== 'rejected') {
        aa_fail($last['status'] === 'approved' ? 'Your work was already approved.' : 'Your submission is waiting for review.');
    }
    $sid = aa_tx(function () use ($u, $t, $taskId, $content) {
        aa_exec(
            'INSERT INTO submissions (community_id, task_id, committee_id, user_id, content, status, feedback, reviewed_by, reviewed_at, submitted_at)
             VALUES (?, ?, ?, ?, ?, \'submitted\', \'\', NULL, NULL, ?)',
            [(int) $t['community_id'], $taskId, (int) $t['committee_id'], (int) $u['id'], $content, aa_now()]
        );
        $id = (int) aa_db()->lastInsertId();
        aa_audit('submission.create', ['communityId' => (int) $t['community_id'], 'entity' => 'task:' . $taskId, 'detail' => $t['title']]);
        return $id;
    });
    aa_ok(['submissionId' => (string) $sid]);
}

function aa_action_review_submission(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $approve = aa_bool($in, 'approve');
    $feedback = aa_str($in, 'feedback', 0, 500);
    $s = aa_one('SELECT * FROM submissions WHERE id = ?', [$id]);
    if (!$s) {
        aa_fail('Submission not found.', null, 404);
    }
    $t = aa_one('SELECT * FROM tasks WHERE id = ?', [(int) $s['task_id']]);
    if (!$t) {
        aa_fail('Task not found.');
    }
    aa_require_perm(aa_actor($u, (int) $s['community_id']), 'submissions.review', ['committeeId' => (int) $t['committee_id']]);
    if ((int) $s['user_id'] === (int) $u['id']) {
        aa_fail('You cannot review your own submission.');
    }
    if ($s['status'] !== 'submitted') {
        aa_fail('This submission was already reviewed.');
    }
    if (!$approve && mb_strlen($feedback) < 3) {
        aa_fail('Explain what needs to change (at least 3 characters).', 'feedback');
    }
    aa_tx(function () use ($s, $t, $u, $approve, $feedback) {
        aa_exec(
            'UPDATE submissions SET status = ?, feedback = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ?',
            [$approve ? 'approved' : 'rejected', $feedback, (int) $u['id'], aa_now(), (int) $s['id']]
        );
        aa_audit($approve ? 'submission.approve' : 'submission.reject', [
            'communityId' => (int) $s['community_id'],
            'entity' => 'task:' . $t['id'],
            'targetId' => (int) $s['user_id'],
            'detail' => $feedback,
        ]);
    });
    aa_ok();
}
