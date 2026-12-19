<?php
declare(strict_types=1);

const AA_CATEGORIES = ['Technology', 'Academic', 'Arts & Culture', 'Sports', 'Volunteering', 'Business', 'Other'];

function aa_validate_community_info(string $name, string $description, string $category, ?int $exceptId = null): array
{
    $name = trim($name);
    $description = trim($description);
    $category = trim($category) ?: 'Other';
    if (mb_strlen($name) < 3 || mb_strlen($name) > 40) {
        aa_fail('Name must be 3-40 characters.', 'name');
    }
    if (mb_strlen($description) > 200) {
        aa_fail('Description must be 200 characters or fewer.', 'description');
    }
    if (!in_array($category, AA_CATEGORIES, true)) {
        aa_fail('Choose a category from the list.', 'category');
    }
    $sql = 'SELECT COUNT(*) FROM communities WHERE LOWER(name) = LOWER(?)';
    $params = [$name];
    if ($exceptId !== null) {
        $sql .= ' AND id <> ?';
        $params[] = $exceptId;
    }
    if (aa_scalar($sql, $params)) {
        aa_fail('A community with this name already exists.', 'name');
    }
    return [$name, $description, $category];
}

function aa_community_out(array $c): array
{
    return [
        'id' => (string) $c['id'],
        'name' => $c['name'],
        'slug' => aa_slug($c['name']),
        'description' => $c['description'],
        'category' => $c['category'] ?? 'Other',
        'status' => $c['status'],
        'createdBy' => (string) $c['created_by'],
        'createdAt' => aa_iso($c['created_at']),
    ];
}

function aa_create_community_core(int $actorId, string $name, string $description, string $category, int $presidentId): int
{
    $president = aa_one('SELECT * FROM users WHERE id = ?', [$presidentId]);
    if (!$president || $president['status'] !== 'active') {
        aa_fail('Choose an active user as the President.', 'president');
    }
    return aa_tx(function () use ($actorId, $name, $description, $category, $presidentId, $president) {
        aa_exec(
            'INSERT INTO communities (name, description, category, status, created_by, created_at) VALUES (?, ?, ?, \'active\', ?, ?)',
            [$name, $description, $category, $actorId, aa_now()]
        );
        $communityId = (int) aa_db()->lastInsertId();
        $existing = aa_membership($presidentId, $communityId);
        if ($existing) {
            aa_exec('UPDATE memberships SET role = \'president\', status = \'active\', joined_at = ? WHERE id = ?', [aa_now(), (int) $existing['id']]);
        } else {
            aa_exec(
                'INSERT INTO memberships (user_id, community_id, role, status, joined_at) VALUES (?, ?, \'president\', \'active\', ?)',
                [$presidentId, $communityId, aa_now()]
            );
        }
        aa_exec(
            'INSERT INTO position_history (community_id, committee_id, member_id, previous, next, decided_by, reason, nomination_id, at)
             VALUES (?, NULL, ?, \'none\', \'president\', ?, ?, NULL, ?)',
            [$communityId, $presidentId, $actorId, 'Initial President assigned by a Super Admin', aa_now()]
        );
        aa_audit('community.create', [
            'communityId' => $communityId,
            'entity' => 'community:' . $communityId,
            'targetId' => $presidentId,
            'detail' => $name,
            'changes' => ['president' => $president['username']],
        ]);
        return $communityId;
    });
}

function aa_action_create_community(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_super();
    $in = aa_input();
    $name = aa_str($in, 'name', 3, 40);
    $description = aa_str($in, 'description', 0, 200);
    $category = aa_str($in, 'category', 0, 30);
    $presidentId = aa_int($in, 'presidentId', 1);
    [$name, $description, $category] = aa_validate_community_info($name, $description, $category);
    $cid = aa_create_community_core((int) $u['id'], $name, $description, $category, $presidentId);
    aa_ok(['community' => aa_community_out(aa_community($cid))]);
}

function aa_action_update_community(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $c = aa_community($id);
    if (!$c) {
        aa_fail('Community not found.', null, 404);
    }
    $a = aa_actor($u, $id);
    if (!aa_can($a, 'platform.communities.manage') && !aa_can($a, 'community.settings.edit')) {
        aa_deny();
    }
    $name = aa_str($in, 'name', 3, 40);
    $description = aa_str($in, 'description', 0, 200);
    $category = aa_str($in, 'category', 0, 30);
    if ($category === '') {
        $category = $c['category'] ?? 'Other';
    }
    [$name, $description, $category] = aa_validate_community_info($name, $description, $category, $id);
    aa_tx(function () use ($id, $c, $name, $description, $category) {
        aa_exec('UPDATE communities SET name = ?, description = ?, category = ? WHERE id = ?', [$name, $description, $category, $id]);
        aa_audit('community.update', [
            'communityId' => $id,
            'entity' => 'community:' . $id,
            'changes' => ['from' => ['name' => $c['name'], 'description' => $c['description']], 'to' => ['name' => $name, 'description' => $description]],
        ]);
    });
    aa_ok(['community' => aa_community_out(aa_community($id))]);
}

function aa_action_set_community_status(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_super();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $status = aa_raw_str($in, 'status');
    if (!in_array($status, ['active', 'suspended'], true)) {
        aa_fail('Invalid status.', 'status');
    }
    $c = aa_community($id);
    if (!$c) {
        aa_fail('Community not found.', null, 404);
    }
    if ($c['status'] === $status) {
        aa_ok();
    }
    aa_tx(function () use ($status, $id, $c) {
        aa_exec('UPDATE communities SET status = ? WHERE id = ?', [$status, $id]);
        aa_audit($status === 'suspended' ? 'community.suspend' : 'community.reactivate', [
            'communityId' => $id,
            'entity' => 'community:' . $id,
            'changes' => ['from' => $c['status'], 'to' => $status],
        ]);
    });
    aa_ok();
}

function aa_action_delete_community(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $confirm = aa_str($in, 'confirmName', 1, 40);
    $c = aa_community($id);
    if (!$c) {
        aa_fail('Community not found.', null, 404);
    }
    $a = aa_actor($u, $id);
    if (!aa_can($a, 'platform.communities.manage') && !aa_can($a, 'community.delete')) {
        aa_deny();
    }
    if ($confirm !== $c['name']) {
        aa_fail('Type the community name exactly to confirm.', 'confirm');
    }
    aa_tx(function () use ($id, $c) {
        aa_exec('DELETE FROM communities WHERE id = ?', [$id]);
        aa_audit('community.delete', ['communityId' => null, 'entity' => 'community:' . $id, 'detail' => $c['name']]);
    });
    aa_ok();
}

function aa_action_assign_president(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $communityId = aa_int($in, 'communityId', 1);
    $newUserId = aa_int($in, 'userId', 1);
    $previous = aa_raw_str($in, 'previous', 'member');
    if (!in_array($previous, ['member', 'leave'], true)) {
        aa_fail('Choose what happens to the current President.', 'previous');
    }
    $c = aa_community($communityId);
    if (!$c) {
        aa_fail('Community not found.', null, 404);
    }
    $a = aa_actor($u, $communityId);
    if (!aa_can($a, 'platform.president.assign') && !aa_can($a, 'community.leadership.transfer')) {
        aa_deny();
    }
    $target = aa_one('SELECT * FROM users WHERE id = ?', [$newUserId]);
    if (!$target || $target['status'] !== 'active') {
        aa_fail('Choose an active user.', 'president');
    }
    $cur = aa_one('SELECT * FROM memberships WHERE community_id = ? AND role = \'president\' AND status = \'active\' LIMIT 1', [$communityId]);
    if ($cur && (int) $cur['user_id'] === $newUserId) {
        aa_fail('This user is already the President.', 'president');
    }
    $committeeCount = (int) aa_scalar('SELECT COUNT(*) FROM committees WHERE community_id = ?', [$communityId]);
    if ($committeeCount > 0 && aa_active_committee_count($newUserId, $communityId) < 1) {
        aa_fail('The new President must already belong to at least one committee of this community.', 'president');
    }
    if ($cur && $previous !== 'leave' && aa_active_committee_count((int) $cur['user_id'], $communityId) < 1) {
        aa_fail('The current President is not in any committee. Choose "leave the community", or add them to a committee first.', 'previous');
    }
    $nm = aa_membership($newUserId, $communityId);
    if ($nm && $nm['status'] === 'removed') {
        aa_fail('This person was removed from the community and cannot rejoin.', 'president');
    }

    aa_tx(function () use ($communityId, $newUserId, $cur, $previous, $u, $target, $nm) {
        $t = aa_now();
        $prevRole = 'none';
        // Step the current President down first: the generated president_key
        // column enforces at most one active President per community.
        if ($cur) {
            if ($previous === 'leave') {
                aa_exec('UPDATE memberships SET status = \'left\' WHERE id = ?', [(int) $cur['id']]);
                aa_exec('UPDATE committee_members SET status = \'removed\' WHERE user_id = ? AND community_id = ? AND status = \'active\'', [(int) $cur['user_id'], $communityId]);
            } else {
                aa_exec('UPDATE memberships SET role = \'member\' WHERE id = ?', [(int) $cur['id']]);
            }
        }
        if ($nm) {
            $prevRole = $nm['status'] === 'active' ? $nm['role'] : 'none';
            if ($nm['status'] === 'active' && $nm['role'] === 'president') {
                $prevRole = 'member';
            }
            aa_exec('UPDATE memberships SET role = \'president\', status = \'active\', joined_at = COALESCE(joined_at, ?) WHERE id = ?', [$t, (int) $nm['id']]);
        } else {
            aa_exec('INSERT INTO memberships (user_id, community_id, role, status, joined_at) VALUES (?, ?, \'president\', \'active\', ?)', [$newUserId, $communityId, $t]);
        }
        aa_exec(
            'INSERT INTO position_history (community_id, committee_id, member_id, previous, next, decided_by, reason, nomination_id, at)
             VALUES (?, NULL, ?, ?, \'president\', ?, ?, NULL, ?)',
            [$communityId, $newUserId, $prevRole, (int) $u['id'], 'President changed', $t]
        );
        if ($cur) {
            aa_exec(
                'INSERT INTO position_history (community_id, committee_id, member_id, previous, next, decided_by, reason, nomination_id, at)
                 VALUES (?, NULL, ?, \'president\', ?, ?, ?, NULL, ?)',
                [$communityId, (int) $cur['user_id'], $previous === 'leave' ? 'left' : 'member', (int) $u['id'], 'President changed', $t]
            );
        }
        aa_audit('community.president_change', [
            'communityId' => $communityId,
            'entity' => 'community:' . $communityId,
            'targetId' => $newUserId,
            'changes' => ['from' => $cur ? (string) $cur['user_id'] : null, 'to' => $target['username']],
        ]);
    });
    aa_ok();
}

function aa_action_assign_vice_president(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $communityId = aa_int($in, 'communityId', 1);
    $userId = isset($in['userId']) && $in['userId'] !== '' && $in['userId'] !== null ? aa_int($in, 'userId', 1) : null;
    $c = aa_community($communityId);
    if (!$c) {
        aa_fail('Community not found.', null, 404);
    }
    $a = aa_actor($u, $communityId);
    aa_require_perm($a, 'community.vp.assign');

    $cur = aa_one('SELECT * FROM memberships WHERE community_id = ? AND role = \'vice_president\' AND status = \'active\' LIMIT 1', [$communityId]);
    $target = null;
    if ($userId !== null) {
        $target = aa_one('SELECT * FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$userId, $communityId]);
        if (!$target || $target['role'] !== 'member') {
            aa_fail('Choose an active community member who is not the President.', 'vp');
        }
        if ($userId === (int) $u['id']) {
            aa_fail('You cannot appoint yourself.', 'vp');
        }
        if (aa_active_committee_count($userId, $communityId) < 1) {
            aa_fail('The Vice President must already belong to a committee.', 'vp');
        }
    }
    if ($cur && ($target === null || (int) $cur['user_id'] !== (int) $target['user_id']) && aa_active_committee_count((int) $cur['user_id'], $communityId) < 1) {
        aa_fail('The current Vice President is not in any committee, so they cannot become a plain member. Add them to a committee first.');
    }

    aa_tx(function () use ($communityId, $cur, $target, $u) {
        $t = aa_now();
        if ($cur && ($target === null || (int) $cur['user_id'] !== (int) $target['user_id'])) {
            aa_exec('UPDATE memberships SET role = \'member\' WHERE id = ?', [(int) $cur['id']]);
            aa_exec(
                'INSERT INTO position_history (community_id, committee_id, member_id, previous, next, decided_by, reason, nomination_id, at)
                 VALUES (?, NULL, ?, \'vice_president\', \'member\', ?, ?, NULL, ?)',
                [$communityId, (int) $cur['user_id'], (int) $u['id'], 'Vice President changed', $t]
            );
        }
        if ($target && $target['role'] !== 'vice_president') {
            aa_exec('UPDATE memberships SET role = \'vice_president\' WHERE id = ?', [(int) $target['id']]);
            aa_exec(
                'INSERT INTO position_history (community_id, committee_id, member_id, previous, next, decided_by, reason, nomination_id, at)
                 VALUES (?, NULL, ?, \'member\', \'vice_president\', ?, ?, NULL, ?)',
                [$communityId, (int) $target['user_id'], (int) $u['id'], 'Appointed by the President', $t]
            );
        }
        aa_audit('community.vp_change', [
            'communityId' => $communityId,
            'entity' => 'community:' . $communityId,
            'targetId' => $target ? (int) $target['user_id'] : ($cur ? (int) $cur['user_id'] : null),
            'changes' => ['from' => $cur ? (string) $cur['user_id'] : null, 'to' => $target ? (string) $target['user_id'] : null],
        ]);
    });
    aa_ok();
}

function aa_action_set_user_status(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_super();
    $in = aa_input();
    $userId = aa_int($in, 'userId', 1);
    $status = aa_raw_str($in, 'status');
    if (!in_array($status, ['active', 'suspended'], true)) {
        aa_fail('Invalid status.', 'status');
    }
    if ($userId === (int) $u['id']) {
        aa_fail('You cannot suspend your own account.');
    }
    $target = aa_one('SELECT * FROM users WHERE id = ?', [$userId]);
    if (!$target || $target['status'] === 'deleted') {
        aa_fail('Account not found.', null, 404);
    }
    if ($status === 'suspended' && $target['platform_role'] === 'super_admin') {
        $others = (int) aa_scalar('SELECT COUNT(*) FROM users WHERE platform_role = \'super_admin\' AND status = \'active\' AND id <> ?', [$userId]);
        if ($others < 1) {
            aa_fail('The last active Super Admin cannot be suspended.');
        }
    }
    aa_tx(function () use ($userId, $status, $target) {
        if ($target['status'] !== $status) {
            // Only an actual transition invalidates the target's sessions.
            aa_exec('UPDATE users SET status = ?, session_version = session_version + 1 WHERE id = ?', [$status, $userId]);
        }
        aa_audit($status === 'suspended' ? 'user.suspend' : 'user.reactivate', [
            'targetId' => $userId,
            'entity' => 'user:' . $userId,
            'changes' => ['from' => $target['status'], 'to' => $status],
        ]);
    });
    aa_ok();
}

function aa_action_set_super_admin(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_super();
    $in = aa_input();
    $userId = aa_int($in, 'userId', 1);
    $grant = aa_bool($in, 'grant');
    $target = aa_one('SELECT * FROM users WHERE id = ?', [$userId]);
    if (!$target || $target['status'] === 'deleted') {
        aa_fail('Account not found.', null, 404);
    }
    if ($grant && $target['status'] !== 'active') {
        aa_fail('Only an active account can be granted Super Admin.');
    }
    if (!$grant && $userId === (int) $u['id']) {
        aa_fail('You cannot revoke your own Super Admin access.');
    }
    if (!$grant) {
        $others = (int) aa_scalar('SELECT COUNT(*) FROM users WHERE platform_role = \'super_admin\' AND status = \'active\' AND id <> ?', [$userId]);
        if ($others < 1) {
            aa_fail('At least one active Super Admin must remain.');
        }
    }
    aa_tx(function () use ($userId, $grant, $target) {
        aa_exec('UPDATE users SET platform_role = ?, session_version = session_version + 1 WHERE id = ?', [$grant ? 'super_admin' : 'user', $userId]);
        aa_audit($grant ? 'admin.grant' : 'admin.revoke', [
            'targetId' => $userId,
            'entity' => 'user:' . $userId,
            'changes' => ['from' => $target['platform_role'], 'to' => $grant ? 'super_admin' : 'user'],
        ]);
    });
    aa_ok();
}

function aa_action_review_application(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_super();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $approve = aa_bool($in, 'approve');
    $reason = aa_str($in, 'reason', 0, 300);
    $app = aa_one('SELECT * FROM community_applications WHERE id = ?', [$id]);
    if (!$app) {
        aa_fail('Application not found.', null, 404);
    }
    if ($app['status'] !== 'pending') {
        aa_fail('This application has already been decided.');
    }
    if (!$approve && mb_strlen($reason) < 3) {
        aa_fail('Give the applicant a short reason for the rejection.', 'reason');
    }
    $communityId = null;
    aa_tx(function () use ($app, $approve, $reason, $u, &$communityId) {
        $t = aa_now();
        if ($approve) {
            [$name, $description, $category] = aa_validate_community_info($app['name'], $app['description'], $app['category']);
            $communityId = aa_create_community_core((int) $u['id'], $name, $description, $category, (int) $app['applicant_id']);
            aa_exec('UPDATE community_applications SET status = \'approved\', decided_by = ?, decided_at = ?, decision_reason = ?, community_id = ? WHERE id = ?', [(int) $u['id'], $t, $reason, $communityId, (int) $app['id']]);
        } else {
            aa_exec('UPDATE community_applications SET status = \'rejected\', decided_by = ?, decided_at = ?, decision_reason = ? WHERE id = ?', [(int) $u['id'], $t, $reason, (int) $app['id']]);
        }
        aa_audit($approve ? 'application.approve' : 'application.reject', [
            'communityId' => $communityId,
            'entity' => 'application:' . $app['id'],
            'targetId' => (int) $app['applicant_id'],
            'detail' => $app['name'] . ($reason ? ' - ' . $reason : ''),
        ]);
    });
    aa_ok(['communityId' => $communityId === null ? null : (string) $communityId]);
}

function aa_action_platform_inspect(): never
{
    aa_get();
    $u = aa_require_super();
    if (!isset($_GET['communityId']) || $_GET['communityId'] === '') {
        aa_fail('Choose a community.', null, 400);
    }
    $communityId = aa_int($_GET, 'communityId', 1);
    $c = aa_community($communityId);
    if (!$c) {
        aa_fail('Community not found.', null, 404);
    }
    $members = aa_all(
        'SELECT m.role, m.status, m.joined_at, u.id, u.username, u.avatar
         FROM memberships m JOIN users u ON u.id = m.user_id WHERE m.community_id = ? ORDER BY u.username',
        [$communityId]
    );
    $committees = aa_all('SELECT * FROM committees WHERE community_id = ? ORDER BY name', [$communityId]);
    $tasks = aa_all('SELECT id, title, status, stone, committee_id, created_at FROM tasks WHERE community_id = ? ORDER BY created_at DESC', [$communityId]);
    $submissions = aa_all('SELECT id, task_id, user_id, status, submitted_at FROM submissions WHERE community_id = ? ORDER BY submitted_at DESC', [$communityId]);
    $evaluations = aa_all('SELECT id, subject_id, author_id, status, created_at FROM evaluations WHERE community_id = ? AND status <> \'draft\' ORDER BY created_at DESC', [$communityId]);
    $requests = aa_all('SELECT id, user_id, committee_id, status, requested_at FROM join_requests WHERE community_id = ? ORDER BY requested_at DESC', [$communityId]);
    $audit = aa_all('SELECT * FROM audit_log WHERE community_id = ? ORDER BY at DESC LIMIT 200', [$communityId]);
    aa_ok([
        'readOnly' => true,
        'community' => aa_community_out($c),
        'members' => $members,
        'committees' => $committees,
        'tasks' => $tasks,
        'submissions' => $submissions,
        'evaluations' => $evaluations,
        'joinRequests' => $requests,
        'audit' => $audit,
        'note' => 'Super Admin inspection is read-only. It does not grant review or approval power.',
    ]);
}
