<?php
declare(strict_types=1);

/* Section 07 — platform Super Admin: read-only inspection, statuses, president transfer, admin grants. */

section('07. Platform administration, president transfer and Super Admin protections');

$pres = $S['pres'];
$pres2 = $S['pres2'];
$super = $S['super'];
$m5 = $S['m5'];
$extra = $S['extra'];
$quitter = $S['quitter'];
$alphaId = $S['alpha'];
$betaId = $S['beta'];
$uid = $S['uid'];

/* ---- Read-only platform inspection ---- */
$anon2 = new_client('anon2');
$anon2->boot();
$r = $anon2->get('platform_inspect', ['communityId' => $alphaId]);
api_err($r, 'anonymous visitor cannot call platform_inspect', 401);
$r = $pres->get('platform_inspect', ['communityId' => $alphaId]);
api_err($r, 'President cannot call platform_inspect', 403);
$r = $super->get('platform_inspect');
api_err($r, 'platform_inspect without a community id is rejected', 400, 'Choose a community');
$r = $super->get('platform_inspect', ['communityId' => 999999]);
api_err($r, 'platform_inspect for a missing community returns 404', 404, 'not found');
$r = $super->get('platform_inspect', ['communityId' => $alphaId]);
ok200($r, 'Super Admin inspects Alpha Community');
check(($r['json']['readOnly'] ?? null) === true, 'inspection payload is explicitly read-only');
check(str_contains((string) ($r['json']['note'] ?? ''), 'read-only'), 'inspection note explains the read-only boundary');
check(($r['json']['community']['id'] ?? '') === (string) $alphaId, 'inspection payload includes the community');
$inspectedUsernames = array_column($r['json']['members'] ?? [], 'username');
check(in_array('pres_one', $inspectedUsernames, true) && in_array('member_one', $inspectedUsernames, true), 'inspection payload includes community members');
check(count($r['json']['committees'] ?? []) >= 3, 'inspection payload includes committees');
check(count($r['json']['tasks'] ?? []) >= 1 && count($r['json']['submissions'] ?? []) >= 1, 'inspection payload includes tasks and submissions');
check(count($r['json']['evaluations'] ?? []) >= 4, 'inspection payload includes non-draft evaluations');
check(count($r['json']['joinRequests'] ?? []) >= 1, 'inspection payload includes join requests');
check(count($r['json']['audit'] ?? []) >= 1, 'inspection payload includes audit rows');
check(!str_contains($r['raw'], 'password'), 'inspection payload never contains passwords or hashes');
check(!str_contains($r['raw'], '@example.com'), 'inspection payload never exposes member emails');
$r = $super->get('platform_inspect', ['communityId' => $betaId]);
ok200($r, 'Super Admin inspects Beta Community');
$betaNames = array_column($r['json']['members'] ?? [], 'username');
check($betaNames === ['pres_two'], 'Beta inspection only contains Beta members (no Alpha leakage)', $betaNames);

/* ---- Super Admin cannot act inside community workflows ---- */
$r = $super->post('request_join', ['communityId' => $alphaId, 'committeeId' => $S['ops']]);
api_err($r, 'Super Admin cannot request to join a committee', 400, 'Join the community first');
$r = $super->post('appoint', ['committeeId' => $S['ops'], 'userId' => $uid['m5'], 'position' => 'head', 'reason' => 'No']);
api_err($r, 'Super Admin cannot appoint committee Heads', 403);
$r = $super->post('assign_vice_president', ['communityId' => $alphaId, 'userId' => $uid['m5']]);
api_err($r, 'Super Admin cannot assign a Vice President', 403);
$r = $super->post('create_season', ['communityId' => $alphaId, 'name' => 'Super Season', 'stages' => []]);
api_err($r, 'Super Admin cannot create seasons', 403);

/* ---- Community status (suspend / reactivate) ---- */
$r = $pres->post('set_community_status', ['id' => $betaId, 'status' => 'suspended']);
api_err($r, 'non-Super-Admin cannot suspend a community', 403);
$r = $super->post('set_community_status', ['id' => $betaId, 'status' => 'deleted']);
api_err($r, 'invalid community status is rejected', 400, 'Invalid status');
$r = $super->post('set_community_status', ['id' => 999999, 'status' => 'suspended']);
api_err($r, 'suspending a missing community returns 404', 404, 'not found');
$r = $super->post('set_community_status', ['id' => $betaId, 'status' => 'suspended']);
ok200($r, 'Super Admin suspends Beta Community');
check(q1('SELECT status FROM communities WHERE id = ?', [$betaId]) === 'suspended', 'community status stored as suspended');
$anon2->boot();
$listing = null;
foreach ($anon2->lastBoot['data']['communities'] as $c) {
    if ($c['id'] === (string) $betaId) {
        $listing = $c;
    }
}
check($listing !== null && $listing['status'] === 'suspended', 'public listing reflects the suspended status');
$r = $pres2->post('create_committee', ['communityId' => $betaId, 'name' => 'Blocked', 'description' => 'Should be refused.', 'isHR' => false]);
api_err($r, 'a suspended community blocks normal operations', 403);
$r = $super->post('set_community_status', ['id' => $betaId, 'status' => 'active']);
ok200($r, 'Super Admin reactivates Beta Community');
$r = $super->post('set_community_status', ['id' => $betaId, 'status' => 'active']);
ok200($r, 'reactivating an active community is idempotent');
$r = $pres2->post('create_committee', ['communityId' => $betaId, 'name' => 'Beta Ops', 'description' => 'Works after reactivation.', 'isHR' => false]);
ok200($r, 'Beta operations work again after reactivation');
$betaOps = (int) ($r['json']['committee']['id'] ?? 0);
$r = $pres2->post('delete_committee', ['id' => $betaOps]);
ok200($r, 'Beta president cleans up the re-test committee');
check((int) q1('SELECT COUNT(*) FROM audit_log WHERE action IN (\'community.suspend\',\'community.reactivate\')') >= 2, 'community status changes are audited');

/* ---- Temporary community for president transfer rules ---- */
$r = $pres->post('create_community', ['name' => 'Pres Attempt', 'description' => '', 'category' => 'Other', 'presidentId' => $uid['pres']]);
api_err($r, 'President cannot create a community directly', 403);
$r = $super->post('create_community', ['name' => 'Transfer Town', 'description' => 'Temporary community for leadership tests.', 'category' => 'Other', 'presidentId' => $uid['quitter']]);
ok200($r, 'Super Admin creates Transfer Town with quitter as President');
$townId = (int) ($r['json']['community']['id'] ?? 0);
$S['town'] = $townId;
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['quitter'], $townId]) === 'president', 'quitter is the initial President of Transfer Town');

/* A removed member of a still committee-less community cannot be made President. */
$removedTown = register_user('removed_town', 'removed_town@example.com', 'removed_town_user', 'MemPass123');
$uid['removed_town'] = (int) ($removedTown->me['id'] ?? 0);
$S['uid'] = $uid;
$r = $removedTown->post('request_community', ['communityId' => $townId]);
ok200($r, 'throwaway user requests to join the new committee-less community');
$reqTown = (int) ($r['json']['request']['id'] ?? 0);
$r = $quitter->post('review_community_request', ['id' => $reqTown, 'approve' => true, 'reason' => '']);
ok200($r, 'President quitter approves the throwaway member');
$r = $quitter->post('remove_member', ['communityId' => $townId, 'userId' => $uid['removed_town']]);
ok200($r, 'President quitter removes the throwaway member');
$r = $super->post('assign_president', ['communityId' => $townId, 'userId' => $uid['removed_town'], 'previous' => 'leave']);
api_err($r, 'assign_president rejects a target removed from the community', 400, 'cannot rejoin');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ?', [$uid['removed_town'], $townId]) === 'member' && q1('SELECT status FROM memberships WHERE user_id = ? AND community_id = ?', [$uid['removed_town'], $townId]) === 'removed', 'removed target membership stays removed after the blocked transfer');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['quitter'], $townId]) === 'president', 'quitter remains President after the blocked transfer');

$r = $quitter->post('create_committee', ['communityId' => $townId, 'name' => 'Town Team', 'description' => 'Only committee in town.', 'isHR' => false]);
ok200($r, 'President quitter creates Town Team');
$townTeam = (int) ($r['json']['committee']['id'] ?? 0);
$r = $quitter->post('appoint', ['committeeId' => $townTeam, 'userId' => $uid['pres2'], 'position' => 'head', 'reason' => 'Town lead']);
ok200($r, 'quitter appoints pres2 (president of Beta) as Head of Town Team');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['pres2'], $townId]) === 'member', 'appointee from outside the community becomes an active member');
check(q1('SELECT status FROM memberships WHERE user_id = ? AND community_id = ?', [$uid['quitter'], $townId]) === 'active', 'quitter remains an active member without a committee seat');

$r = $quitter->post('assign_president', ['communityId' => $townId, 'userId' => $uid['pres2'], 'previous' => 'bogus']);
api_err($r, 'previous-president choice is validated', 400, 'Choose what happens');
$r = $quitter->post('assign_president', ['communityId' => $townId, 'userId' => 999999, 'previous' => 'leave']);
api_err($r, 'new President must be an active user', 400, 'active user');
$r = $quitter->post('assign_president', ['communityId' => $townId, 'userId' => $uid['quitter'], 'previous' => 'leave']);
api_err($r, 'current President cannot be assigned again', 400, 'already the President');
$r = $pres->post('assign_president', ['communityId' => $townId, 'userId' => $uid['pres2'], 'previous' => 'leave']);
api_err($r, 'President of another community cannot transfer this presidency', 403);
$r = $quitter->post('assign_president', ['communityId' => $townId, 'userId' => $uid['pres2'], 'previous' => 'member']);
api_err($r, 'current President without a committee seat cannot stay as a plain member', 400, 'not in any committee');
$r = $super->post('assign_president', ['communityId' => $townId, 'userId' => $uid['pres2'], 'previous' => 'leave']);
ok200($r, 'Super Admin (platform power) transfers the presidency to pres2; quitter leaves');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['pres2'], $townId]) === 'president', 'pres2 is now President of Transfer Town');
check(q1('SELECT status FROM memberships WHERE user_id = ? AND community_id = ?', [$uid['quitter'], $townId]) === 'left', 'quitter membership is marked left');
check((int) q1('SELECT COUNT(*) FROM position_history WHERE community_id = ? AND member_id = ? AND previous = \'president\' AND next = \'left\'', [$townId, $uid['quitter']]) === 1, 'leaving president is recorded in position history');
check((int) q1('SELECT COUNT(*) FROM position_history WHERE community_id = ? AND member_id = ? AND next = \'president\'', [$townId, $uid['pres2']]) === 1, 'new president is recorded in position history');
$r = $quitter->post('assign_vice_president', ['communityId' => $townId, 'userId' => $uid['pres2']]);
api_err($r, 'former President loses presidential powers immediately', 403);

$r = $pres2->post('assign_president', ['communityId' => $townId, 'userId' => $uid['extra'], 'previous' => 'member']);
api_err($r, 'new President must belong to a committee of this community', 400, 'at least one committee');
$r = $pres2->post('appoint', ['committeeId' => $townTeam, 'userId' => $uid['extra'], 'position' => 'head', 'reason' => 'Replacement lead']);
ok200($r, 'President pres2 appoints extra as Head of Town Team (replacing pres2)');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$townTeam, $uid['pres2']]) === 'member', 'replaced Head pres2 is demoted to member');
$r = $pres2->post('assign_president', ['communityId' => $townId, 'userId' => $uid['extra'], 'previous' => 'member']);
ok200($r, 'President pres2 transfers the presidency to extra and stays as a member');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['extra'], $townId]) === 'president', 'extra is now President of Transfer Town');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['pres2'], $townId]) === 'member', 'former President pres2 becomes a plain member');
$r = $extra->post('assign_vice_president', ['communityId' => $townId, 'userId' => $uid['pres2']]);
ok200($r, 'President extra appoints pres2 as Vice President of Transfer Town');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['pres2'], $townId]) === 'vice_president', 'VP role stored in Transfer Town');
$r = $pres2->post('leave_committee', ['committeeId' => $townTeam]);
api_err($r, 'Vice President cannot leave their only committee seat', 400, 'only committee');
check(str_contains((string) ($r['json']['error'] ?? ''), 'must keep an active committee seat'), 'VP last-seat rejection explains the leadership seat rule');
$r = $extra->post('remove_committee_member', ['committeeId' => $townTeam, 'userId' => $uid['pres2']]);
api_err($r, 'President cannot remove the Vice President from their only committee', 400, 'only committee');
check(q1('SELECT status FROM committee_members WHERE committee_id = ? AND user_id = ?', [$townTeam, $uid['pres2']]) === 'active', 'Vice President seat stays active after blocked removal');
$r = $extra->post('assign_vice_president', ['communityId' => $townId, 'userId' => null]);
ok200($r, 'President extra unassigns the Vice President');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['pres2'], $townId]) === 'member', 'unassigned VP returns to plain member');
$r = $extra->post('assign_vice_president', ['communityId' => $townId, 'userId' => $uid['pres2']]);
ok200($r, 'President extra re-appoints pres2 as Vice President for the rejoin check');
$r = $pres2->post('leave_community', ['communityId' => $townId]);
ok200($r, 'Vice President may leave the community (only the President must transfer first)');
check(q1('SELECT status FROM memberships WHERE user_id = ? AND community_id = ?', [$uid['pres2'], $townId]) === 'left', 'leaving Vice President membership is marked left');
$r = $pres2->post('request_community', ['communityId' => $townId]);
ok200($r, 'former Vice President requests to rejoin Transfer Town');
$reqRejoin = (int) ($r['json']['request']['id'] ?? 0);
$r = $extra->post('review_community_request', ['id' => $reqRejoin, 'approve' => true, 'reason' => 'Back as a member']);
ok200($r, 'President extra approves the rejoin request');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['pres2'], $townId]) === 'member', 'a rejoining former Vice President returns as a plain member');
$r = $pres2->post('delete_community', ['id' => $townId, 'confirmName' => 'Transfer Town']);
api_err($r, 'Vice President cannot delete the community', 403);
$r = $extra->post('delete_community', ['id' => $townId, 'confirmName' => 'Transfer Town']);
ok200($r, 'President extra deletes Transfer Town (President-only power)');
check((int) q1('SELECT COUNT(*) FROM communities WHERE id = ?', [$townId]) === 0, 'deleted community row is gone');
check((int) q1('SELECT COUNT(*) FROM memberships WHERE community_id = ?', [$townId]) === 0, 'deleted community memberships cascade');
check((int) q1('SELECT COUNT(*) FROM committees WHERE community_id = ?', [$townId]) === 0, 'deleted community committees cascade');
$delAudit = qrow('SELECT * FROM audit_log WHERE action = \'community.delete\' AND entity = ? ORDER BY id DESC LIMIT 1', ['community:' . $townId]);
check($delAudit !== null && $delAudit['community_id'] === null && $delAudit['detail'] === 'Transfer Town', 'community deletion is audited at platform level');
$r = $extra->post('delete_community', ['id' => 999999, 'confirmName' => 'Ghost Town']);
api_err($r, 'deleting a missing community returns 404', 404, 'not found');

/* Direct platform deletion with confirmation */
$r = $super->post('create_community', ['name' => 'Delete Me', 'description' => 'Temporary community to delete.', 'category' => 'Other', 'presidentId' => $uid['pres2']]);
ok200($r, 'Super Admin creates a throwaway community');
$delId = (int) ($r['json']['community']['id'] ?? 0);
$r = $pres->post('delete_community', ['id' => $delId, 'confirmName' => 'Delete Me']);
api_err($r, 'President of another community cannot delete it', 403);
$r = $super->post('delete_community', ['id' => $delId, 'confirmName' => 'delete me']);
api_err($r, 'platform deletion requires the exact community name', 400, 'exactly');
$r = $super->post('delete_community', ['id' => $delId, 'confirmName' => 'Delete Me']);
ok200($r, 'Super Admin deletes the community with confirmation');
check((int) q1('SELECT COUNT(*) FROM communities WHERE id = ?', [$delId]) === 0, 'platform-deleted community is gone');

/* ---- Suspending / reactivating accounts ---- */
$r = $pres->post('set_user_status', ['userId' => $uid['m5'], 'status' => 'suspended']);
api_err($r, 'non-Super-Admin cannot suspend accounts', 403);
$r = $super->post('set_user_status', ['userId' => $uid['quitter'], 'status' => 'deleted']);
api_err($r, 'invalid account status is rejected', 400, 'Invalid status');
$r = $super->post('set_user_status', ['userId' => $uid['super'], 'status' => 'suspended']);
api_err($r, 'Super Admin cannot suspend their own account', 400, 'own account');
$r = $super->post('set_user_status', ['userId' => 999999, 'status' => 'suspended']);
api_err($r, 'suspending a missing account returns 404', 404, 'not found');
$r = $super->post('set_user_status', ['userId' => $uid['quitter'], 'status' => 'suspended']);
ok200($r, 'Super Admin suspends quitter');
$quitter->boot();
check(array_key_exists('me', $quitter->lastBoot) && $quitter->lastBoot['me'] === null, 'suspending an account invalidates its existing sessions');
clear_rate_limits();
$suspProbe = new_client('susp_login');
$r = $suspProbe->login('quitter@example.com', 'MemPass123', 'public');
api_err($r, 'suspended account cannot log in', 403, 'suspended');
$r = $super->post('set_super_admin', ['userId' => $uid['quitter'], 'grant' => true]);
api_err($r, 'Super Admin cannot be granted to a suspended account', 400, 'active account');
$anon2->boot();
foreach ($anon2->lastBoot['data']['users'] as $u) {
    if ($u['id'] === (string) $uid['quitter']) {
        check($u['status'] === 'suspended', 'snapshot reports the suspended status');
    }
}
/* suspended account gets no password reset link */
clear_rate_limits();
$suspProbe->boot();
$r = $suspProbe->post('forgot_password', ['email' => 'quitter@example.com']);
ok200($r, 'forgot_password for a suspended account returns the generic response');
check(!isset($r['json']['dev_reset_link']), 'no reset link is generated for a suspended account');
$r = $super->post('set_user_status', ['userId' => $uid['quitter'], 'status' => 'active']);
ok200($r, 'Super Admin reactivates quitter');
clear_rate_limits();
$quitter = new_client('quitter2');
$r = $quitter->login('quitter@example.com', 'MemPass123', 'public');
ok200($r, 'reactivated account can log in again');
$S['quitter'] = $quitter;
$r = $super->post('set_user_status', ['userId' => $uid['quitter'], 'status' => 'active']);
ok200($r, 'reactivating an active account is idempotent');

/* ---- Granting and revoking Super Admin; last-Super-Admin protections ---- */
$r = $pres->post('set_super_admin', ['userId' => $uid['m5'], 'grant' => true]);
api_err($r, 'non-Super-Admin cannot grant Super Admin', 403);
$r = $super->post('set_super_admin', ['userId' => 999999, 'grant' => true]);
api_err($r, 'granting Super Admin to a missing account returns 404', 404, 'not found');
$r = $super->post('set_super_admin', ['userId' => $uid['m5'], 'grant' => true]);
ok200($r, 'Super Admin grants Super Admin to m5');
check(q1('SELECT platform_role FROM users WHERE id = ?', [$uid['m5']]) === 'super_admin', 'm5 platform_role stored as super_admin');
$m5->boot();
check(array_key_exists('me', $m5->lastBoot) && $m5->lastBoot['me'] === null, 'role change invalidates the target\'s old session');
clear_rate_limits();
$m5admin = new_client('m5admin');
$r = $m5admin->login('m5@example.com', 'MemPass123', 'public');
api_err($r, 'new Super Admin cannot use the public door', 401, 'Incorrect');
clear_rate_limits();
$r = $m5admin->login('m5@example.com', 'MemPass123', 'admin');
ok200($r, 'm5 signs in through the admin door as Super Admin');
check(($m5admin->me['platformRole'] ?? '') === 'super_admin', 'm5 session reports super_admin');
$r = $m5admin->post('set_super_admin', ['userId' => $uid['m5'], 'grant' => false]);
api_err($r, 'Super Admin cannot revoke their own access', 400, 'your own');
$r = $m5admin->post('set_user_status', ['userId' => $uid['m5'], 'status' => 'suspended']);
api_err($r, 'Super Admin cannot suspend their own account (second admin)', 400, 'own account');
$r = $m5admin->post('set_super_admin', ['userId' => $uid['super'], 'grant' => false]);
ok200($r, 'new Super Admin revokes the original Super Admin while another remains');
$super->boot();
check(array_key_exists('me', $super->lastBoot) && $super->lastBoot['me'] === null, 'revoked Super Admin loses their session');
clear_rate_limits();
$superProbe = new_client('superprobe');
$r = $superProbe->login('super@example.com', 'SuperPass1', 'admin');
api_err($r, 'revoked Super Admin can no longer use the admin door', 401, 'Incorrect');
$r = $superProbe->login('super@example.com', 'SuperPass1', 'public');
ok200($r, 'revoked Super Admin can still sign in as a normal user');
check(($superProbe->me['platformRole'] ?? '') === 'user', 'revoked account platformRole falls back to user');
$r = $m5admin->post('delete_account');
api_err($r, 'the last remaining Super Admin cannot delete their account', 400, 'only Super Admin');
check((int) q1('SELECT COUNT(*) FROM users WHERE platform_role = \'super_admin\' AND status = \'active\'') === 1, 'exactly one active Super Admin remains before restoring');
$r = $m5admin->post('set_super_admin', ['userId' => $uid['super'], 'grant' => true]);
ok200($r, 'Super Admin grants Super Admin back to the original account');
clear_rate_limits();
$r = $super->login('super@example.com', 'SuperPass1', 'admin');
ok200($r, 'original Super Admin signs in through the admin door again');
$r = $super->post('set_user_status', ['userId' => $uid['m5'], 'status' => 'suspended']);
ok200($r, 'one Super Admin can suspend another active Super Admin');
$m5admin->boot();
check(array_key_exists('me', $m5admin->lastBoot) && $m5admin->lastBoot['me'] === null, 'suspended Super Admin session is invalidated');
clear_rate_limits();
$m5probe = new_client('m5probe');
$r = $m5probe->login('m5@example.com', 'MemPass123', 'admin');
api_err($r, 'suspended Super Admin cannot use the admin door', 403, 'suspended');
$r = $super->post('set_super_admin', ['userId' => $uid['m5'], 'grant' => false]);
ok200($r, 'Super Admin revokes m5 Super Admin access');
$r = $super->post('set_user_status', ['userId' => $uid['m5'], 'status' => 'active']);
ok200($r, 'Super Admin reactivates m5 as a normal member');
clear_rate_limits();
$m5fresh = new_client('m5fresh');
$r = $m5fresh->login('m5@example.com', 'MemPass123', 'admin');
api_err($r, 'reactivated m5 cannot use the admin door anymore', 401, 'Incorrect');
clear_rate_limits();
$r = $m5fresh->login('m5@example.com', 'MemPass123', 'public');
ok200($r, 'm5 signs in as a normal member again');
$S['m5'] = $m5fresh;
check((int) q1('SELECT COUNT(*) FROM users WHERE platform_role = \'super_admin\' AND status = \'active\'') === 1 && (int) q1('SELECT id FROM users WHERE platform_role = \'super_admin\' AND status = \'active\'') === $uid['super'], 'original Super Admin is the only active Super Admin at the end');
check((int) q1('SELECT COUNT(*) FROM audit_log WHERE action IN (\'admin.grant\',\'admin.revoke\',\'user.suspend\',\'user.reactivate\')') >= 6, 'admin grants, revokes, suspensions and reactivations are audited');
check((int) q1('SELECT COUNT(*) FROM audit_log WHERE action = \'auth.login_wrong_door\'') >= 3, 'wrong-door login attempts are audited');
