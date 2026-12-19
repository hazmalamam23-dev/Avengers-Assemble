<?php
declare(strict_types=1);

function aa_action_create_committee(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $communityId = aa_int($in, 'communityId', 1);
    $c = aa_community($communityId);
    if (!$c) {
        aa_fail('Community not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, $communityId), 'committees.manage');
    $name = aa_str($in, 'name', 2, 40);
    $description = aa_str($in, 'description', 0, 200);
    $isHR = aa_bool($in, 'isHR');
    $id = aa_tx(function () use ($communityId, $name, $description, $isHR) {
        if (aa_scalar('SELECT COUNT(*) FROM committees WHERE community_id = ? AND LOWER(name) = LOWER(?)', [$communityId, $name])) {
            aa_fail('This community already has a committee with that name.', 'name');
        }
        if ($isHR && aa_scalar('SELECT COUNT(*) FROM committees WHERE community_id = ? AND is_hr = 1', [$communityId])) {
            aa_fail('This community already has an HR committee.', 'isHR');
        }
        aa_exec('INSERT INTO committees (community_id, name, description, is_hr, created_at) VALUES (?, ?, ?, ?, ?)', [$communityId, $name, $description, $isHR ? 1 : 0, aa_now()]);
        $id = (int) aa_db()->lastInsertId();
        aa_audit('committee.create', ['communityId' => $communityId, 'entity' => 'committee:' . $id, 'detail' => $name]);
        return $id;
    });
    aa_ok(['committee' => ['id' => (string) $id, 'communityId' => (string) $communityId, 'name' => $name, 'description' => $description, 'isHR' => $isHR]]);
}

function aa_action_update_committee(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $t = aa_committee_row($id);
    if (!$t) {
        aa_fail('Committee not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $t['community_id']), 'committees.manage');
    $name = aa_str($in, 'name', 2, 40);
    $description = aa_str($in, 'description', 0, 200);
    $isHR = aa_bool($in, 'isHR');
    aa_tx(function () use ($id, $t, $name, $description, $isHR) {
        if (aa_scalar('SELECT COUNT(*) FROM committees WHERE community_id = ? AND LOWER(name) = LOWER(?) AND id <> ?', [(int) $t['community_id'], $name, $id])) {
            aa_fail('This community already has a committee with that name.', 'name');
        }
        if ($isHR && aa_scalar('SELECT COUNT(*) FROM committees WHERE community_id = ? AND is_hr = 1 AND id <> ?', [(int) $t['community_id'], $id])) {
            aa_fail('This community already has an HR committee.', 'isHR');
        }
        aa_exec('UPDATE committees SET name = ?, description = ?, is_hr = ? WHERE id = ?', [$name, $description, $isHR ? 1 : 0, $id]);
        aa_audit('committee.update', [
            'communityId' => (int) $t['community_id'],
            'entity' => 'committee:' . $id,
            'changes' => ['from' => ['name' => $t['name'], 'description' => $t['description'], 'isHR' => (bool) $t['is_hr']], 'to' => ['name' => $name, 'description' => $description, 'isHR' => $isHR]],
        ]);
    });
    aa_ok();
}

function aa_action_delete_committee(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $t = aa_committee_row($id);
    if (!$t) {
        aa_fail('Committee not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $t['community_id']), 'committees.manage');
    if (aa_scalar('SELECT COUNT(*) FROM committee_members WHERE committee_id = ? AND status = \'active\'', [$id])) {
        aa_fail('Remove or move all members first (this committee still has members).');
    }
    if (aa_scalar('SELECT COUNT(*) FROM tasks WHERE committee_id = ?', [$id])) {
        aa_fail('This committee has tasks and cannot be deleted.');
    }
    aa_tx(function () use ($id, $t) {
        aa_exec('DELETE FROM committees WHERE id = ?', [$id]);
        aa_audit('committee.delete', ['communityId' => (int) $t['community_id'], 'entity' => 'committee:' . $id, 'detail' => $t['name']]);
    });
    aa_ok();
}

function aa_action_remove_committee_member(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $committeeId = aa_int($in, 'committeeId', 1);
    $userId = aa_int($in, 'userId', 1);
    $t = aa_committee_row($committeeId);
    if (!$t) {
        aa_fail('Committee not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $t['community_id']), 'committee.members.remove', ['committeeId' => $committeeId]);
    $row = aa_one('SELECT * FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$committeeId, $userId]);
    if (!$row) {
        aa_fail('This person is not in the committee.');
    }
    if ($row['position'] !== 'member') {
        aa_fail('Demote the Head / Vice Head first (Appointments), then remove them.');
    }
    $m = aa_membership($userId, (int) $t['community_id']);
    if ($m && $m['status'] === 'active' && aa_active_committee_count($userId, (int) $t['community_id']) <= 1) {
        if ($m['role'] !== 'member') {
            aa_fail('This is their only committee. The President and Vice President must keep an active committee seat.');
        }
        aa_fail('This is their only committee. Every community member must belong to at least one committee, so remove them from the community instead.');
    }
    aa_tx(function () use ($row, $committeeId, $userId, $t) {
        aa_exec('UPDATE committee_members SET status = \'removed\' WHERE id = ?', [(int) $row['id']]);
        aa_audit('committee.member_remove', ['communityId' => (int) $t['community_id'], 'entity' => 'committee:' . $committeeId, 'targetId' => $userId]);
    });
    aa_ok();
}

function aa_action_leave_committee(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $committeeId = aa_int($in, 'committeeId', 1);
    $t = aa_committee_row($committeeId);
    if (!$t) {
        aa_fail('Committee not found.', null, 404);
    }
    $row = aa_one('SELECT * FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$committeeId, (int) $u['id']]);
    if (!$row) {
        aa_fail('You are not in this committee.');
    }
    if ($row['position'] !== 'member') {
        aa_fail('Heads and Vice Heads cannot leave. Ask the President or Vice President to change the position first.');
    }
    $m = aa_membership((int) $u['id'], (int) $t['community_id']);
    if ($m && $m['status'] === 'active' && aa_active_committee_count((int) $u['id'], (int) $t['community_id']) <= 1) {
        if ($m['role'] !== 'member') {
            aa_fail('This is your only committee. The President and Vice President must keep an active committee seat.');
        }
        aa_fail('This is your only committee. Leave the community instead.');
    }
    aa_tx(function () use ($row, $committeeId, $t, $u) {
        aa_exec('UPDATE committee_members SET status = \'removed\' WHERE id = ?', [(int) $row['id']]);
        aa_audit('committee.leave', ['communityId' => (int) $t['community_id'], 'entity' => 'committee:' . $committeeId, 'targetId' => (int) $u['id']]);
    });
    aa_ok();
}

function aa_action_remove_member(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $communityId = aa_int($in, 'communityId', 1);
    $userId = aa_int($in, 'userId', 1);
    $a = aa_actor($u, $communityId);
    aa_require_perm($a, 'members.remove');
    $m = aa_membership($userId, $communityId);
    if (!$m || $m['status'] !== 'active') {
        aa_fail('This person is not a member.');
    }
    if ($userId === (int) $u['id']) {
        aa_fail('Use "Leave community" to remove yourself.');
    }
    if ($m['role'] === 'president') {
        aa_fail('Only a change of President (by the President or a Super Admin) can remove the President.');
    }
    if ($m['role'] === 'vice_president' && !aa_is_president($a)) {
        aa_fail('Only the President can remove the Vice President.');
    }
    aa_tx(function () use ($m, $communityId, $userId, $u) {
        aa_exec('UPDATE memberships SET status = \'removed\' WHERE id = ?', [(int) $m['id']]);
        $seats = aa_all('SELECT * FROM committee_members WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$userId, $communityId]);
        foreach ($seats as $seat) {
            aa_exec('UPDATE committee_members SET status = \'removed\' WHERE id = ?', [(int) $seat['id']]);
            if ($seat['position'] !== 'member') {
                aa_exec(
                    'INSERT INTO position_history (community_id, committee_id, member_id, previous, next, decided_by, reason, nomination_id, at)
                     VALUES (?, ?, ?, ?, \'member\', ?, ?, NULL, ?)',
                    [$communityId, (int) $seat['committee_id'], $userId, $seat['position'], (int) $u['id'], 'Removed from the community', aa_now()]
                );
            }
        }
        aa_exec('UPDATE join_requests SET status = \'cancelled\' WHERE user_id = ? AND community_id = ? AND status IN (\'pending_head\',\'pending_final\')', [$userId, $communityId]);
        aa_audit('member.remove', ['communityId' => $communityId, 'entity' => 'community:' . $communityId, 'targetId' => $userId]);
    });
    aa_ok();
}

function aa_action_leave_community(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $communityId = aa_int($in, 'communityId', 1);
    $m = aa_membership((int) $u['id'], $communityId);
    if (!$m || $m['status'] !== 'active') {
        aa_fail('You are not a member of this community.');
    }
    if ($m['role'] === 'president') {
        aa_fail('The President must transfer the presidency before leaving.');
    }
    aa_tx(function () use ($m, $communityId, $u) {
        aa_exec('UPDATE memberships SET status = \'left\' WHERE id = ?', [(int) $m['id']]);
        aa_exec('UPDATE committee_members SET status = \'left\' WHERE user_id = ? AND community_id = ? AND status = \'active\'', [(int) $u['id'], $communityId]);
        aa_exec('UPDATE join_requests SET status = \'cancelled\' WHERE user_id = ? AND community_id = ? AND status IN (\'pending_head\',\'pending_final\')', [(int) $u['id'], $communityId]);
        aa_audit('member.leave', ['communityId' => $communityId, 'entity' => 'community:' . $communityId, 'targetId' => (int) $u['id']]);
    });
    aa_ok();
}

function aa_action_request_community(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $communityId = aa_int($in, 'communityId', 1);
    if (($u['platform_role'] ?? 'user') === 'super_admin') {
        aa_fail('Platform administrators manage communities from Platform Admin and do not join them.');
    }
    $c = aa_community($communityId);
    if (!$c || $c['status'] !== 'active') {
        aa_fail('This community is not accepting members.');
    }
    $m = aa_membership((int) $u['id'], $communityId);
    if ($m && $m['status'] === 'active') {
        aa_fail('You are already a member of this community.');
    }
    if ($m && $m['status'] === 'removed') {
        aa_fail('You were removed from this community and cannot rejoin. Contact its leadership.');
    }
    $id = aa_tx(function () use ($u, $communityId) {
        if (aa_scalar('SELECT COUNT(*) FROM community_requests WHERE user_id = ? AND community_id = ? AND status = \'pending\'', [(int) $u['id'], $communityId])) {
            aa_fail('You already have a pending request for this community.');
        }
        aa_exec(
            'INSERT INTO community_requests (community_id, user_id, status, requested_at) VALUES (?, ?, \'pending\', ?)',
            [$communityId, (int) $u['id'], aa_now()]
        );
        $id = (int) aa_db()->lastInsertId();
        aa_audit('community_request.create', ['communityId' => $communityId, 'entity' => 'community:' . $communityId, 'targetId' => (int) $u['id']]);
        return $id;
    });
    aa_ok(['request' => ['id' => (string) $id, 'status' => 'pending']]);
}

function aa_action_cancel_community_request(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $r = aa_one('SELECT * FROM community_requests WHERE id = ? AND user_id = ? AND status = \'pending\'', [$id, (int) $u['id']]);
    if (!$r) {
        aa_fail('No pending request found.');
    }
    aa_tx(function () use ($id, $r, $u) {
        aa_exec('UPDATE community_requests SET status = \'cancelled\', decided_at = ? WHERE id = ? AND status = \'pending\'', [aa_now(), $id]);
        aa_audit('community_request.cancel', ['communityId' => (int) $r['community_id'], 'entity' => 'community:' . $r['community_id'], 'targetId' => (int) $u['id']]);
    });
    aa_ok();
}

function aa_action_review_community_request(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $approve = aa_bool($in, 'approve');
    $reason = aa_str($in, 'reason', 0, 300);
    $r = aa_one('SELECT * FROM community_requests WHERE id = ?', [$id]);
    if (!$r) {
        aa_fail('Request not found.', null, 404);
    }
    $a = aa_actor($u, (int) $r['community_id']);
    aa_require_perm($a, 'community.requests.review');
    if ($r['status'] !== 'pending') {
        aa_fail('This request has already been decided.');
    }
    if ((int) $r['user_id'] === (int) $u['id']) {
        aa_fail('You cannot review your own request.');
    }
    $c = aa_community((int) $r['community_id']);
    if (!$c || $c['status'] !== 'active') {
        aa_fail('This community is not active.');
    }
    $applicant = aa_one('SELECT * FROM users WHERE id = ?', [(int) $r['user_id']]);
    if (!$applicant || $applicant['status'] !== 'active') {
        aa_fail('This account is not active.');
    }
    aa_tx(function () use ($r, $approve, $reason, $u) {
        $t = aa_now();
        if ($approve) {
            $m = aa_membership((int) $r['user_id'], (int) $r['community_id']);
            if ($m && $m['status'] === 'removed') {
                aa_fail('This person was removed from the community and cannot rejoin.');
            }
            if ($m && $m['status'] === 'active') {
                // The requester was already activated by another path (for
                // example a committee appointment or leadership transfer).
                // Approving the older request must never reset an active
                // President/Vice President (or joined_at) to a plain member.
            } elseif ($m) {
                // Rejoin always starts as a plain member; a former Vice
                // President must be appointed again by the President.
                aa_exec('UPDATE memberships SET role = \'member\', status = \'active\', joined_at = ? WHERE id = ?', [$t, (int) $m['id']]);
            } else {
                aa_exec('INSERT INTO memberships (user_id, community_id, role, status, joined_at) VALUES (?, ?, \'member\', \'active\', ?)', [(int) $r['user_id'], (int) $r['community_id'], $t]);
            }
        }
        aa_exec(
            'UPDATE community_requests SET status = ?, decided_by = ?, decided_at = ?, reason = ? WHERE id = ?',
            [$approve ? 'approved' : 'rejected', (int) $u['id'], $t, $reason, (int) $r['id']]
        );
        aa_audit($approve ? 'community_request.approve' : 'community_request.reject', [
            'communityId' => (int) $r['community_id'],
            'entity' => 'community:' . $r['community_id'],
            'targetId' => (int) $r['user_id'],
            'detail' => $reason,
        ]);
    });
    aa_ok();
}

function aa_action_submit_application(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    if (($u['platform_role'] ?? 'user') === 'super_admin') {
        aa_fail('Platform administrators create communities from Platform Admin.');
    }
    if (($u['account_type'] ?? 'member') !== 'president') {
        aa_fail('Only a President account can apply to establish a community.');
    }
    if (aa_scalar('SELECT COUNT(*) FROM community_applications WHERE applicant_id = ? AND status = \'pending\'', [(int) $u['id']])) {
        aa_fail('You already have a pending application.');
    }
    $name = aa_str($in, 'name', 3, 40);
    $description = aa_str($in, 'description', 20, 200);
    $category = aa_str($in, 'category', 1, 30);
    $purpose = aa_str($in, 'purpose', 0, 500);
    if (!in_array($category, AA_CATEGORIES, true)) {
        aa_fail('Choose a category from the list.', 'category');
    }
    $id = aa_tx(function () use ($u, $name, $description, $category, $purpose) {
        if (aa_scalar('SELECT COUNT(*) FROM community_applications WHERE applicant_id = ? AND status = \'pending\'', [(int) $u['id']])) {
            aa_fail('You already have a pending application.');
        }
        if (aa_scalar('SELECT COUNT(*) FROM communities WHERE LOWER(name) = LOWER(?)', [$name])) {
            aa_fail('A community with this name already exists.', 'name');
        }
        if (aa_scalar('SELECT COUNT(*) FROM community_applications WHERE status = \'pending\' AND LOWER(name) = LOWER(?)', [$name])) {
            aa_fail('Another pending application already uses this name.', 'name');
        }
        aa_exec(
            'INSERT INTO community_applications (applicant_id, name, description, category, purpose, status, submitted_at)
             VALUES (?, ?, ?, ?, ?, \'pending\', ?)',
            [(int) $u['id'], $name, $description, $category, $purpose, aa_now()]
        );
        $id = (int) aa_db()->lastInsertId();
        aa_audit('application.submit', ['entity' => 'application:' . $id, 'targetId' => (int) $u['id'], 'detail' => $name]);
        return $id;
    });
    aa_ok(['application' => ['id' => (string) $id, 'status' => 'pending']]);
}

function aa_action_cancel_application(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $a = aa_one('SELECT * FROM community_applications WHERE id = ? AND applicant_id = ? AND status = \'pending\'', [$id, (int) $u['id']]);
    if (!$a) {
        aa_fail('No pending application found.');
    }
    aa_tx(function () use ($id, $u, $a) {
        aa_exec('UPDATE community_applications SET status = \'cancelled\', decided_at = ? WHERE id = ? AND status = \'pending\'', [aa_now(), $id]);
        aa_audit('application.cancel', ['entity' => 'application:' . $id, 'targetId' => (int) $u['id'], 'detail' => $a['name']]);
    });
    aa_ok();
}
