<?php
declare(strict_types=1);

/* Section 02 — president applications, community creation, committees, first appointments. */

section('02. President applications, communities and committees');

$pres = $S['pres'];
$pres2 = $S['pres2'];
$super = $S['super'];
$uid = $S['uid'];

/* Application gate: only President accounts, never Super Admin */
$r = $S['m1']->post('submit_application', ['name' => 'Member Attempt', 'description' => 'This should never be accepted at all.', 'category' => 'Technology', 'purpose' => '']);
api_err($r, 'member account cannot apply to establish a community', 400, 'President account');
$r = $super->post('submit_application', ['name' => 'Admin Attempt', 'description' => 'Super admins create communities directly.', 'category' => 'Technology', 'purpose' => '']);
api_err($r, 'Super Admin cannot submit a president application', 400, 'Platform administrators');

$r = $pres->post('submit_application', ['name' => 'Alpha Community', 'description' => 'Too short', 'category' => 'Technology', 'purpose' => '']);
api_err($r, 'application description length is validated', 400, 'too short');
$r = $pres->post('submit_application', ['name' => 'Alpha Community', 'description' => 'A community for builders and learners.', 'category' => 'NotACategory', 'purpose' => '']);
api_err($r, 'application category must be from the list', 400, 'category');

$r = $pres->post('submit_application', [
    'name' => 'Alpha Community',
    'description' => 'A community for builders and learners.',
    'category' => 'Technology',
    'purpose' => 'Learn together and run stone-stage projects.',
]);
ok200($r, 'President account submits a community application');
$alphaAppId = (int) q1('SELECT id FROM community_applications WHERE applicant_id = ? ORDER BY id DESC LIMIT 1', [$uid['pres']]);
check($alphaAppId > 0 && (string) q1('SELECT status FROM community_applications WHERE id = ?', [$alphaAppId]) === 'pending', 'application starts pending');

$r = $pres->post('submit_application', ['name' => 'Alpha Duplicate', 'description' => 'Another application while one is pending.', 'category' => 'Technology', 'purpose' => '']);
api_err($r, 'one pending application per applicant is enforced', 400, 'already have a pending application');

$pres->boot();
$myApps = array_values(array_filter($pres->lastBoot['data']['community_applications'], static fn(array $a) => $a['id'] === (string) $alphaAppId));
check(count($myApps) === 1 && $myApps[0]['status'] === 'pending', 'applicant sees their own pending application in the snapshot');
$S['m1']->boot();
check(($S['m1']->lastBoot['data']['community_applications'] ?? []) === [], 'other members never see someone else\'s application');

$super->boot();
check(in_array((string) $alphaAppId, $super->dataIds('community_applications'), true), 'Super Admin sees all applications');
check($super->dataRow('community_applications', (string) $alphaAppId)['status'] === 'pending', 'Super Admin snapshot shows application as pending');

$r = $pres->post('review_application', ['id' => $alphaAppId, 'approve' => true, 'reason' => '']);
api_err($r, 'applicant cannot review their own application', 403);
$r = $super->post('review_application', ['id' => $alphaAppId, 'approve' => false, 'reason' => '']);
api_err($r, 'rejecting an application requires a reason', 400, 'reason');
$r = $super->post('review_application', ['id' => $alphaAppId, 'approve' => true, 'reason' => 'Welcome']);
ok200($r, 'Super Admin approves the application');
$alphaId = (int) ($r['json']['communityId'] ?? 0);
$S['alpha'] = $alphaId;
check($alphaId > 0 && cid('Alpha Community') === $alphaId, 'approval creates the community in one step');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['pres'], $alphaId]) === 'president', 'applicant becomes the initial President');
check((int) q1('SELECT COUNT(*) FROM position_history WHERE community_id = ? AND member_id = ? AND next = \'president\'', [$alphaId, $uid['pres']]) === 1, 'initial presidency is recorded in position history');
check((string) q1('SELECT status FROM community_applications WHERE id = ?', [$alphaAppId]) === 'approved', 'application status becomes approved');
$r = $super->post('review_application', ['id' => $alphaAppId, 'approve' => true, 'reason' => '']);
api_err($r, 'an application cannot be decided twice', 400, 'already been decided');
check((string) q1('SELECT action FROM audit_log WHERE action = \'application.approve\' ORDER BY id DESC LIMIT 1') === 'application.approve', 'approval is audited');

/* Second president: rejected application, then direct Super Admin creation */
$r = $pres2->post('submit_application', ['name' => 'Beta Community', 'description' => 'A second community used for isolation tests.', 'category' => 'Sports', 'purpose' => 'Test isolation.']);
ok200($r, 'second President submits an application');
$betaAppId = (int) ($r['json']['application']['id'] ?? 0);
$r = $super->post('review_application', ['id' => $betaAppId, 'approve' => false, 'reason' => '']);
api_err($r, 'rejection without a reason is refused', 400, 'reason');
$r = $super->post('review_application', ['id' => $betaAppId, 'approve' => false, 'reason' => 'Use the direct channel for the test.']);
ok200($r, 'Super Admin rejects with a reason');
check((string) q1('SELECT status FROM community_applications WHERE id = ?', [$betaAppId]) === 'rejected', 'rejected application is stored as rejected');
check((int) q1('SELECT COUNT(*) FROM communities WHERE name = ?', ['Beta Community']) === 0, 'rejected application creates no community');
$pres2->boot();
$found = array_values(array_filter($pres2->lastBoot['data']['community_applications'], static fn(array $a) => $a['id'] === (string) $betaAppId));
check(count($found) === 1 && $found[0]['status'] === 'rejected' && $found[0]['decisionReason'] !== '', 'applicant sees rejection and reason');

$r = $pres2->post('create_community', ['name' => 'Gamma', 'description' => '', 'category' => 'Other', 'presidentId' => $uid['pres2']]);
api_err($r, 'non-Super-Admin cannot create a community', 403);
$r = $super->post('create_community', ['name' => 'Alpha Community', 'description' => '', 'category' => 'Other', 'presidentId' => $uid['pres2']]);
api_err($r, 'community names must be unique', 400, 'already exists');
$r = $super->post('create_community', ['name' => 'Al', 'description' => '', 'category' => 'Other', 'presidentId' => $uid['pres2']]);
api_err($r, 'community name length is validated', 400, 'too short');
$r = $super->post('create_community', ['name' => 'Valid Name', 'description' => '', 'category' => 'Nope', 'presidentId' => $uid['pres2']]);
api_err($r, 'community category is validated', 400, 'category');
$r = $super->post('create_community', ['name' => 'Valid Name', 'description' => '', 'category' => 'Other', 'presidentId' => 999999]);
api_err($r, 'president must be an active user', 400, 'active user');
$r = $super->post('create_community', ['name' => 'Beta Community', 'description' => 'Second community for isolation checks.', 'category' => 'Sports', 'presidentId' => $uid['pres2']]);
ok200($r, 'Super Admin creates Beta Community directly');
$betaId = (int) ($r['json']['community']['id'] ?? 0);
$S['beta'] = $betaId;
check($betaId > 0 && q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['pres2'], $betaId]) === 'president', 'direct creation assigns the President');
$super->boot();
check(in_array((string) $betaId, $super->dataIds('communities'), true), 'Super Admin snapshot lists both communities');
$r = $super->post('request_community', ['communityId' => $alphaId]);
api_err($r, 'Super Admin cannot request to join a community as a member', 400, 'do not join');

/* Community visibility: non-members only see public listings, no internal rows */
$m1client = $S['m1'];
$m1client->boot();
check(in_array((string) $alphaId, $m1client->dataIds('communities'), true), 'Explore listing shows active communities to non-members');
check(($m1client->lastBoot['data']['committees'] ?? []) === [], 'non-members cannot see committees of a community they are not in');
check((int) q1('SELECT COUNT(*) FROM memberships WHERE community_id = ? AND user_id = ?', [$alphaId, $uid['m1']]) === 0, 'non-member has no membership row');

/* Committees */
$r = $pres->post('create_committee', ['communityId' => $alphaId, 'name' => 'Operations', 'description' => 'Runs community operations.', 'isHR' => false]);
ok200($r, 'President creates the Operations committee');
$opsId = (int) ($r['json']['committee']['id'] ?? 0);
$r = $pres->post('create_committee', ['communityId' => $alphaId, 'name' => 'HR', 'description' => 'Human resources committee.', 'isHR' => true]);
ok200($r, 'President creates the HR committee');
$hrId = (int) ($r['json']['committee']['id'] ?? 0);
$r = $pres->post('create_committee', ['communityId' => $alphaId, 'name' => 'Design', 'description' => 'Design committee.', 'isHR' => false]);
ok200($r, 'President creates the Design committee');
$designId = (int) ($r['json']['committee']['id'] ?? 0);
$r = $pres->post('create_committee', ['communityId' => $alphaId, 'name' => 'Temp', 'description' => 'To be deleted.', 'isHR' => false]);
ok200($r, 'President creates a temporary committee');
$tempCommitteeId = (int) ($r['json']['committee']['id'] ?? 0);
$S['alpha'] = $alphaId;
$S['ops'] = $opsId;
$S['hr'] = $hrId;
$S['design'] = $designId;
check($opsId > 0 && $hrId > 0 && $designId > 0 && $tempCommitteeId > 0, 'committee ids returned by the API');

$r = $pres->post('create_committee', ['communityId' => $alphaId, 'name' => 'operations', 'description' => '', 'isHR' => false]);
api_err($r, 'committee names are unique per community (case-insensitive)', 400, 'already has a committee');
$r = $pres->post('create_committee', ['communityId' => $alphaId, 'name' => 'HR Two', 'description' => '', 'isHR' => true]);
api_err($r, 'a community can have at most one HR committee', 400, 'already has an HR committee');
$r = $pres->post('create_committee', ['communityId' => $alphaId, 'name' => 'X', 'description' => '', 'isHR' => false]);
api_err($r, 'committee name length is validated', 400, 'too short');
$r = $m1client->post('create_committee', ['communityId' => $alphaId, 'name' => 'Sneaky', 'description' => '', 'isHR' => false]);
api_err($r, 'non-member cannot create a committee', 403);
$r = $S['pres2']->post('create_committee', ['communityId' => $alphaId, 'name' => 'Cross', 'description' => '', 'isHR' => false]);
api_err($r, 'President of another community cannot create a committee here', 403);

$r = $pres->post('update_committee', ['id' => $tempCommitteeId, 'name' => 'Temp Renamed', 'description' => 'Updated description.', 'isHR' => false]);
ok200($r, 'President updates a committee');
check(q1('SELECT name FROM committees WHERE id = ?', [$tempCommitteeId]) === 'Temp Renamed', 'committee update persisted');
$r = $pres->post('update_committee', ['id' => $tempCommitteeId, 'name' => 'Temp Renamed', 'description' => '', 'isHR' => true]);
api_err($r, 'update cannot create a second HR committee', 400, 'already has an HR committee');
$r = $m1client->post('update_committee', ['id' => $opsId, 'name' => 'Hijacked', 'description' => '', 'isHR' => false]);
api_err($r, 'non-member cannot update a committee', 403);
$r = $pres->post('update_committee', ['id' => 999999, 'name' => 'Ghost', 'description' => '', 'isHR' => false]);
api_err($r, 'updating a missing committee returns 404', 404, 'not found');

$r = $pres->post('delete_committee', ['id' => $tempCommitteeId]);
ok200($r, 'President deletes an empty committee');
check((int) q1('SELECT COUNT(*) FROM committees WHERE id = ?', [$tempCommitteeId]) === 0, 'deleted committee is gone');
$r = $pres->post('delete_committee', ['id' => 999999]);
api_err($r, 'deleting a missing committee returns 404', 404, 'not found');

/* Appointments: Head / Vice Head */
$r = $pres->post('appoint', ['committeeId' => $opsId, 'userId' => $uid['opshead'], 'position' => 'head', 'reason' => 'Leads operations']);
ok200($r, 'President appoints Head of Operations');
$r = $pres->post('appoint', ['committeeId' => $hrId, 'userId' => $uid['hr1'], 'position' => 'head', 'reason' => 'Leads HR']);
ok200($r, 'President appoints Head of HR');
$r = $pres->post('appoint', ['committeeId' => $hrId, 'userId' => $uid['hr2'], 'position' => 'vice_head', 'reason' => 'Vice Head of HR']);
ok200($r, 'President appoints Vice Head of HR');
$r = $pres->post('appoint', ['committeeId' => $designId, 'userId' => $uid['m2'], 'position' => 'head', 'reason' => 'Leads design']);
ok200($r, 'President appoints Head of Design (also creates membership for an outside user)');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['m2'], $alphaId]) === 'member', 'appointee without membership becomes an active member');

$r = $m1client->post('appoint', ['committeeId' => $opsId, 'userId' => $uid['m1'], 'position' => 'head', 'reason' => 'Self']);
api_err($r, 'non-member cannot appoint', 403);
$r = $S['opshead']->post('appoint', ['committeeId' => $opsId, 'userId' => $uid['m1'], 'position' => 'head', 'reason' => 'Head is not a leader']);
api_err($r, 'committee Head cannot appoint (only President / Vice President)', 403);
$r = $pres->post('appoint', ['committeeId' => $opsId, 'userId' => $uid['pres'], 'position' => 'head', 'reason' => 'Self']);
api_err($r, 'President cannot appoint themselves', 400, 'appoint yourself');
$r = $pres->post('appoint', ['committeeId' => $opsId, 'userId' => $uid['opshead'], 'position' => 'head', 'reason' => 'Again']);
api_err($r, 'cannot appoint someone already holding that position', 400, 'already hold this position');
$r = $pres->post('appoint', ['committeeId' => $opsId, 'userId' => $uid['m1'], 'position' => 'member', 'reason' => 'Bad position']);
api_err($r, 'appoint only accepts Head or Vice Head', 400, 'Head or Vice Head');
$r = $pres->post('appoint', ['committeeId' => $opsId, 'userId' => 999999, 'position' => 'head', 'reason' => 'Ghost']);
api_err($r, 'appoint target must be an active user', 400, 'active user');
$r = $pres->post('appoint', ['committeeId' => 999999, 'userId' => $uid['m1'], 'position' => 'head', 'reason' => 'Ghost']);
api_err($r, 'appoint into a missing committee returns 404', 404, 'not found');

check((int) q1('SELECT COUNT(*) FROM position_history WHERE community_id = ? AND next IN (\'head\',\'vice_head\')', [$alphaId]) === 4, 'every appointment is written to position history');

$pres->boot();
check(in_array((string) $opsId, $pres->dataIds('committees'), true), 'leader snapshot contains the community committees');
check(count($pres->lastBoot['data']['audit'] ?? []) > 0, 'leader snapshot contains community audit rows');
$m2boot = $S['m2']->boot();
check(in_array((string) $designId, $S['m2']->dataIds('committees'), true), 'newly appointed member sees community committees after refresh');

/* Community update by leader vs others */
$r = $pres->post('update_community', ['id' => $alphaId, 'name' => 'Alpha Community', 'description' => 'Updated by its President.', 'category' => 'Technology']);
ok200($r, 'President updates their community');
$r = $pres2->post('update_community', ['id' => $alphaId, 'name' => 'Cross Update', 'description' => '', 'category' => 'Other']);
api_err($r, 'President of another community cannot update Alpha', 403);
$r = $S['opshead']->post('update_community', ['id' => $alphaId, 'name' => 'Member Update', 'description' => '', 'category' => 'Other']);
api_err($r, 'non-leader member cannot update the community', 403);
$r = $super->post('update_community', ['id' => $alphaId, 'name' => 'Alpha Community', 'description' => 'Reviewed by platform.', 'category' => 'Technology']);
ok200($r, 'Super Admin can update community profile fields');
