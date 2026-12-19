<?php
declare(strict_types=1);

function aa_action_request_join(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $communityId = aa_int($in, 'communityId', 1);
    $committeeId = aa_int($in, 'committeeId', 1);
    $c = aa_community($communityId);
    if (!$c || $c['status'] !== 'active') {
        aa_fail('This community is not accepting members.');
    }
    $t = aa_committee_row($committeeId);
    if (!$t || (int) $t['community_id'] !== $communityId) {
        aa_fail('Choose a committee of this community.');
    }
    $m = aa_membership((int) $u['id'], $communityId);
    if (!$m || $m['status'] !== 'active') {
        aa_fail('Join the community first. Committee requests open once the President or Vice President approves your community request.');
    }
    if (aa_is_active_committee_member((int) $u['id'], $committeeId)) {
        aa_fail('You are already in this committee.');
    }
    $id = aa_tx(function () use ($u, $communityId, $committeeId) {
        if (aa_scalar('SELECT COUNT(*) FROM join_requests WHERE user_id = ? AND committee_id = ? AND status IN (\'pending_head\',\'pending_final\')', [(int) $u['id'], $committeeId])) {
            aa_fail('You already have a request for this committee.');
        }
        aa_exec(
            'INSERT INTO join_requests (community_id, committee_id, user_id, status, requested_at) VALUES (?, ?, ?, \'pending_head\', ?)',
            [$communityId, $committeeId, (int) $u['id'], aa_now()]
        );
        $id = (int) aa_db()->lastInsertId();
        aa_audit('join.request', ['communityId' => $communityId, 'entity' => 'committee:' . $committeeId, 'targetId' => (int) $u['id']]);
        return $id;
    });
    aa_ok(['request' => ['id' => (string) $id, 'status' => 'pending_head']]);
}

function aa_action_cancel_join(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $r = aa_one('SELECT * FROM join_requests WHERE id = ? AND user_id = ? AND status IN (\'pending_head\',\'pending_final\')', [$id, (int) $u['id']]);
    if (!$r) {
        aa_fail('No open request found.');
    }
    aa_tx(function () use ($id, $r, $u) {
        aa_exec('UPDATE join_requests SET status = \'cancelled\' WHERE id = ? AND status IN (\'pending_head\',\'pending_final\')', [$id]);
        aa_audit('join.cancel', ['communityId' => (int) $r['community_id'], 'entity' => 'committee:' . $r['committee_id'], 'targetId' => (int) $u['id']]);
    });
    aa_ok();
}

function aa_action_head_review(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $approve = aa_bool($in, 'approve');
    $reason = aa_str($in, 'reason', 0, 300);
    $r = aa_one('SELECT * FROM join_requests WHERE id = ?', [$id]);
    if (!$r) {
        aa_fail('Request not found.', null, 404);
    }
    $t = aa_committee_row((int) $r['committee_id']);
    if (!$t) {
        aa_fail('This committee no longer exists.');
    }
    aa_require_perm(aa_actor($u, (int) $r['community_id']), 'joinrequests.head_review', ['committeeId' => (int) $r['committee_id']]);
    if ($r['status'] !== 'pending_head') {
        aa_fail('This request is not waiting for a Head or Vice Head.');
    }
    if ((int) $r['user_id'] === (int) $u['id']) {
        aa_fail('You cannot review your own request.');
    }
    aa_tx(function () use ($r, $approve, $reason, $u) {
        $t0 = aa_now();
        if ($approve) {
            aa_exec('UPDATE join_requests SET status = \'pending_final\', head_by = ?, head_at = ? WHERE id = ?', [(int) $u['id'], $t0, (int) $r['id']]);
        } else {
            aa_exec(
                'UPDATE join_requests SET status = \'rejected\', rejected_by = ?, rejected_at = ?, rejected_stage = \'head\', rejection_reason = ? WHERE id = ?',
                [(int) $u['id'], $t0, $reason, (int) $r['id']]
            );
        }
        aa_audit($approve ? 'join.head_approve' : 'join.head_reject', [
            'communityId' => (int) $r['community_id'],
            'entity' => 'committee:' . $r['committee_id'],
            'targetId' => (int) $r['user_id'],
            'detail' => $reason,
        ]);
    });
    aa_ok();
}

function aa_action_final_review(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $approve = aa_bool($in, 'approve');
    $reason = aa_str($in, 'reason', 0, 300);
    $r = aa_one('SELECT * FROM join_requests WHERE id = ?', [$id]);
    if (!$r) {
        aa_fail('Request not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $r['community_id']), 'joinrequests.final_review');
    if ($r['status'] !== 'pending_final') {
        aa_fail('This request is not waiting for final confirmation.');
    }
    if ((int) $r['user_id'] === (int) $u['id']) {
        aa_fail('You cannot confirm your own request.');
    }
    if ($r['head_by'] !== null && (int) $r['head_by'] === (int) $u['id']) {
        aa_fail('The final confirmation must come from a different person than the first approval.');
    }
    aa_tx(function () use ($r, $approve, $reason, $u) {
        $t0 = aa_now();
        if (!$approve) {
            aa_exec(
                'UPDATE join_requests SET status = \'rejected\', rejected_by = ?, rejected_at = ?, rejected_stage = \'final\', rejection_reason = ? WHERE id = ?',
                [(int) $u['id'], $t0, $reason, (int) $r['id']]
            );
            aa_audit('join.final_reject', ['communityId' => (int) $r['community_id'], 'entity' => 'committee:' . $r['committee_id'], 'targetId' => (int) $r['user_id'], 'detail' => $reason]);
            return;
        }
        $m = aa_membership((int) $r['user_id'], (int) $r['community_id']);
        if (!$m || $m['status'] !== 'active') {
            aa_exec('UPDATE join_requests SET status = \'cancelled\' WHERE id = ?', [(int) $r['id']]);
            aa_fail('This person is no longer a member of the community, so the request was closed.');
        }
        $old = aa_one('SELECT * FROM committee_members WHERE committee_id = ? AND user_id = ?', [(int) $r['committee_id'], (int) $r['user_id']]);
        if ($old) {
            aa_exec('UPDATE committee_members SET status = \'active\', position = \'member\', joined_at = ? WHERE id = ?', [$t0, (int) $old['id']]);
        } else {
            aa_exec(
                'INSERT INTO committee_members (community_id, committee_id, user_id, position, status, joined_at) VALUES (?, ?, ?, \'member\', \'active\', ?)',
                [(int) $r['community_id'], (int) $r['committee_id'], (int) $r['user_id'], $t0]
            );
        }
        aa_exec('UPDATE join_requests SET status = \'approved\', final_by = ?, final_at = ? WHERE id = ?', [(int) $u['id'], $t0, (int) $r['id']]);
        aa_audit('join.final_approve', ['communityId' => (int) $r['community_id'], 'entity' => 'committee:' . $r['committee_id'], 'targetId' => (int) $r['user_id']]);
    });
    aa_ok();
}

function aa_appoint_core(int $actorId, int $committeeId, int $userId, string $position, string $reason, ?int $nominationId = null): void
{
    $t = aa_committee_row($committeeId);
    if (!$t) {
        aa_fail('Committee not found.', null, 404);
    }
    if (!in_array($position, ['head', 'vice_head'], true)) {
        aa_fail('Choose Head or Vice Head.', 'position');
    }
    if ($userId === $actorId) {
        aa_fail('You cannot appoint yourself.', 'user');
    }
    $target = aa_one('SELECT * FROM users WHERE id = ?', [$userId]);
    if (!$target || $target['status'] !== 'active') {
        aa_fail('Choose an active user.', 'user');
    }
    $community = aa_community((int) $t['community_id']);
    if (!$community || $community['status'] !== 'active') {
        aa_fail('This community is not active.');
    }
    $tm = aa_membership($userId, (int) $t['community_id']);
    if ($tm && $tm['status'] === 'removed') {
        aa_fail('This person was removed from the community. Their access must be restored first.', 'user');
    }
    if ($tm && $tm['status'] === 'active' && $tm['role'] === 'president') {
        aa_fail('The President cannot be appointed to a committee seat.', 'user');
    }
    $row = aa_one('SELECT * FROM committee_members WHERE committee_id = ? AND user_id = ?', [$committeeId, $userId]);
    if ($row && $row['status'] === 'active' && $row['position'] === $position) {
        aa_fail('They already hold this position.', 'user');
    }

    aa_tx(function () use ($actorId, $committeeId, $userId, $position, $reason, $nominationId, $t, $target, $tm, $row) {
        $t0 = aa_now();
        // A nomination id supplied with a direct appointment must be a real,
        // still-pending recommendation for exactly this seat and person.
        if ($nominationId !== null) {
            $nomination = aa_one('SELECT * FROM nominations WHERE id = ? FOR UPDATE', [$nominationId]);
            if (!$nomination) {
                aa_fail('Nomination not found.', null, 404);
            }
            if ((int) $nomination['community_id'] !== (int) $t['community_id']
                || (int) $nomination['committee_id'] !== $committeeId
                || (int) $nomination['nominee_id'] !== $userId
                || $nomination['position'] !== $position) {
                aa_fail('This nomination does not match the appointment.');
            }
            if ($nomination['status'] !== 'pending') {
                aa_fail('This nomination was already decided.');
            }
        }
        if ($tm) {
            if ($tm['status'] !== 'active') {
                aa_exec('UPDATE memberships SET status = \'active\', role = \'member\', joined_at = ? WHERE id = ?', [$t0, (int) $tm['id']]);
            }
        } else {
            aa_exec('INSERT INTO memberships (user_id, community_id, role, status, joined_at) VALUES (?, ?, \'member\', \'active\', ?)', [$userId, (int) $t['community_id'], $t0]);
        }
        $holder = aa_one('SELECT * FROM committee_members WHERE committee_id = ? AND position = ? AND status = \'active\' AND user_id <> ?', [$committeeId, $position, $userId]);
        if ($holder) {
            aa_exec('UPDATE committee_members SET position = \'member\' WHERE id = ?', [(int) $holder['id']]);
            aa_exec(
                'INSERT INTO position_history (community_id, committee_id, member_id, previous, next, decided_by, reason, nomination_id, at)
                 VALUES (?, ?, ?, ?, \'member\', ?, ?, NULL, ?)',
                [(int) $t['community_id'], $committeeId, (int) $holder['user_id'], $position, $actorId, 'Replaced by ' . $target['username'], $t0]
            );
        }
        $previous = ($row && $row['status'] === 'active') ? $row['position'] : 'none';
        if ($row) {
            $joined = $row['status'] === 'active' ? $row['joined_at'] : $t0;
            aa_exec('UPDATE committee_members SET status = \'active\', position = ?, joined_at = ? WHERE id = ?', [$position, $joined, (int) $row['id']]);
        } else {
            aa_exec('INSERT INTO committee_members (community_id, committee_id, user_id, position, status, joined_at) VALUES (?, ?, ?, ?, \'active\', ?)', [(int) $t['community_id'], $committeeId, $userId, $position, $t0]);
        }
        aa_exec(
            'INSERT INTO position_history (community_id, committee_id, member_id, previous, next, decided_by, reason, nomination_id, at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [(int) $t['community_id'], $committeeId, $userId, $previous, $position, $actorId, mb_substr($reason, 0, 300), $nominationId, $t0]
        );
        aa_audit('position.appoint', [
            'communityId' => (int) $t['community_id'],
            'entity' => 'committee:' . $committeeId,
            'targetId' => $userId,
            'detail' => $reason,
            'changes' => ['from' => $previous, 'to' => $position, 'nominationId' => $nominationId],
        ]);
        if ($nominationId !== null) {
            // Consume the pending nomination so the same id can never be
            // replayed for a second appointment.
            $consumed = aa_exec(
                'UPDATE nominations SET status = \'accepted\', decided_by = ?, decided_at = ?, decision_reason = ? WHERE id = ? AND status = \'pending\'',
                [$actorId, $t0, mb_substr($reason !== '' ? $reason : 'Nomination accepted', 0, 300), $nominationId]
            );
            if ($consumed !== 1) {
                aa_fail('This nomination was already decided.');
            }
        }
    });
}

function aa_action_appoint(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $committeeId = aa_int($in, 'committeeId', 1);
    $userId = aa_int($in, 'userId', 1);
    $position = aa_str($in, 'position', 1, 20);
    $reason = aa_str($in, 'reason', 0, 300);
    $nominationId = isset($in['nominationId']) && $in['nominationId'] !== null && $in['nominationId'] !== '' ? aa_int($in, 'nominationId', 1) : null;
    $t = aa_committee_row($committeeId);
    if (!$t) {
        aa_fail('Committee not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $t['community_id']), 'positions.manage');
    aa_appoint_core((int) $u['id'], $committeeId, $userId, $position, $reason, $nominationId);
    aa_ok();
}

function aa_action_demote(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $committeeId = aa_int($in, 'committeeId', 1);
    $userId = aa_int($in, 'userId', 1);
    $reason = aa_str($in, 'reason', 0, 300);
    $t = aa_committee_row($committeeId);
    if (!$t) {
        aa_fail('Committee not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $t['community_id']), 'positions.manage');
    if ($userId === (int) $u['id']) {
        aa_fail('You cannot change your own position.');
    }
    $row = aa_one('SELECT * FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$committeeId, $userId]);
    if (!$row || $row['position'] === 'member') {
        aa_fail('This person does not hold a Head or Vice Head position.');
    }
    $previous = $row['position'];
    aa_tx(function () use ($row, $t, $committeeId, $userId, $previous, $reason, $u) {
        aa_exec('UPDATE committee_members SET position = \'member\' WHERE id = ?', [(int) $row['id']]);
        aa_exec(
            'INSERT INTO position_history (community_id, committee_id, member_id, previous, next, decided_by, reason, nomination_id, at)
             VALUES (?, ?, ?, ?, \'member\', ?, ?, NULL, ?)',
            [(int) $t['community_id'], $committeeId, $userId, $previous, (int) $u['id'], mb_substr($reason, 0, 300), aa_now()]
        );
        aa_audit('position.demote', [
            'communityId' => (int) $t['community_id'],
            'entity' => 'committee:' . $committeeId,
            'targetId' => $userId,
            'detail' => $reason,
            'changes' => ['from' => $previous, 'to' => 'member'],
        ]);
    });
    aa_ok();
}

function aa_action_nominate(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $committeeId = aa_int($in, 'committeeId', 1);
    $nomineeId = aa_int($in, 'nomineeId', 1);
    $position = aa_str($in, 'position', 1, 20);
    $reason = aa_str($in, 'reason', 0, 300);
    $t = aa_committee_row($committeeId);
    if (!$t) {
        aa_fail('Committee not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $t['community_id']), 'nominations.create', ['committeeId' => $committeeId]);
    if (!in_array($position, ['head', 'vice_head'], true)) {
        aa_fail('Choose Head or Vice Head.', 'position');
    }
    if ($nomineeId === (int) $u['id']) {
        aa_fail('You cannot nominate yourself.', 'nominee');
    }
    $row = aa_one('SELECT * FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$committeeId, $nomineeId]);
    if (!$row || $row['position'] !== 'member') {
        aa_fail('Choose a regular member of your committee.', 'nominee');
    }
    $id = aa_tx(function () use ($u, $t, $committeeId, $nomineeId, $position, $reason) {
        if (aa_scalar('SELECT COUNT(*) FROM nominations WHERE committee_id = ? AND nominee_id = ? AND position = ? AND status = \'pending\'', [$committeeId, $nomineeId, $position])) {
            aa_fail('This nomination is already pending.', 'nominee');
        }
        aa_exec(
            'INSERT INTO nominations (community_id, committee_id, nominee_id, nominated_by, position, reason, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, \'pending\', ?)',
            [(int) $t['community_id'], $committeeId, $nomineeId, (int) $u['id'], $position, $reason, aa_now()]
        );
        $id = (int) aa_db()->lastInsertId();
        aa_audit('nomination.create', ['communityId' => (int) $t['community_id'], 'entity' => 'committee:' . $committeeId, 'targetId' => $nomineeId, 'detail' => $reason, 'changes' => ['position' => $position]]);
        return $id;
    });
    aa_ok(['nomination' => ['id' => (string) $id]]);
}

function aa_action_decide_nomination(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $accept = aa_bool($in, 'accept');
    $reason = aa_str($in, 'reason', 0, 300);
    $n = aa_one('SELECT * FROM nominations WHERE id = ?', [$id]);
    if (!$n) {
        aa_fail('Nomination not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $n['community_id']), 'nominations.decide');
    if ($n['status'] !== 'pending') {
        aa_fail('This nomination was already decided.');
    }
    aa_tx(function () use ($n, $accept, $reason, $u) {
        if ($accept) {
            aa_appoint_core((int) $u['id'], (int) $n['committee_id'], (int) $n['nominee_id'], $n['position'], $reason !== '' ? $reason : 'Nomination accepted', (int) $n['id']);
        }
        aa_exec('UPDATE nominations SET status = ?, decided_by = ?, decided_at = ?, decision_reason = ? WHERE id = ?', [$accept ? 'accepted' : 'declined', (int) $u['id'], aa_now(), $reason, (int) $n['id']]);
        aa_audit($accept ? 'nomination.accept' : 'nomination.decline', [
            'communityId' => (int) $n['community_id'],
            'entity' => 'committee:' . $n['committee_id'],
            'targetId' => (int) $n['nominee_id'],
            'detail' => $reason,
        ]);
    });
    aa_ok();
}
