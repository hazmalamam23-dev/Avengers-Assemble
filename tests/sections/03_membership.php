<?php
declare(strict_types=1);

/* Section 03 — community membership requests, committee two-stage joins, VP, nominations, extra appointments. */

section('03. Membership requests, committee join workflow, VP, nominations');

$pres = $S['pres'];
$pres2 = $S['pres2'];
$super = $S['super'];
$alphaId = $S['alpha'];
$betaId = $S['beta'];
$opsId = $S['ops'];
$hrId = $S['hr'];
$designId = $S['design'];
$uid = $S['uid'];
$hr = $S['hr1'];
$hr2 = $S['hr2'];
$opshead = $S['opshead'];
$m1 = $S['m1'];
$m2 = $S['m2'];
$hrm = $S['hrm'];
$extra = $S['extra'];
$m5 = $S['m5'];

/* Extra throwaway members for removal/leaving tests */
$S['leaver'] = register_user('leaver', 'leaver@example.com', 'leaver_one', 'MemPass123');
$S['quitter'] = register_user('quitter', 'quitter@example.com', 'quitter_one', 'MemPass123');
$leaver = $S['leaver'];
$quitter = $S['quitter'];
$uid['leaver'] = uid('leaver_one');
$uid['quitter'] = uid('quitter_one');
$S['uid'] = $uid;

/* ---- Community join requests (membership without committee) ---- */
$r = $m1->post('request_community', ['communityId' => $alphaId]);
ok200($r, 'member requests to join Alpha Community');
$reqM1 = (int) ($r['json']['request']['id'] ?? 0);
$r = $m1->post('request_community', ['communityId' => $alphaId]);
api_err($r, 'duplicate pending community request is refused', 400, 'already have a pending request');
$r = $m1->post('cancel_community_request', ['id' => $reqM1]);
ok200($r, 'requester cancels their pending community request');
$r = $m1->post('cancel_community_request', ['id' => $reqM1]);
api_err($r, 'cancelling a non-pending request fails', 400, 'No pending request');
$r = $m1->post('request_community', ['communityId' => $alphaId]);
ok200($r, 'member re-requests after cancelling');
$reqM1 = (int) ($r['json']['request']['id'] ?? 0);
$r = $pres2->post('review_community_request', ['id' => $reqM1, 'approve' => true, 'reason' => '']);
api_err($r, 'President of another community cannot review this request', 403);
$r = $m1->post('review_community_request', ['id' => $reqM1, 'approve' => true, 'reason' => '']);
api_err($r, 'applicant cannot review their own community request', 403);
$r = $super->post('review_community_request', ['id' => $reqM1, 'approve' => true, 'reason' => '']);
api_err($r, 'Super Admin has read-only inspection, cannot review community requests', 403);
$r = $pres->post('review_community_request', ['id' => $reqM1, 'approve' => true, 'reason' => 'Welcome']);
ok200($r, 'President approves the community request');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['m1'], $alphaId]) === 'member', 'approval creates an active plain membership (no committee yet)');
$r = $pres->post('review_community_request', ['id' => $reqM1, 'approve' => true, 'reason' => '']);
api_err($r, 'decided community request cannot be reviewed again', 400, 'already been decided');

$r = $extra->post('request_community', ['communityId' => $alphaId]);
ok200($r, 'extra member requests Alpha Community');
$reqExtra = (int) ($r['json']['request']['id'] ?? 0);
$r = $extra->post('request_community', ['communityId' => $alphaId]);
api_err($r, 'second pending community request is refused', 400, 'already have a pending request');
$r = $pres->post('review_community_request', ['id' => $reqExtra, 'approve' => true, 'reason' => '']);
ok200($r, 'President approves extra member');

$r = $hrm->post('request_community', ['communityId' => $alphaId]);
$reqHrm = (int) ($r['json']['request']['id'] ?? 0);
ok200($r, 'hr member requests Alpha Community');
$r = $pres->post('review_community_request', ['id' => $reqHrm, 'approve' => true, 'reason' => '']);
ok200($r, 'President approves hr member');

$r = $m5->post('request_community', ['communityId' => $alphaId]);
$reqM5 = (int) ($r['json']['request']['id'] ?? 0);
ok200($r, 'member_five requests Alpha Community');
$r = $pres->post('review_community_request', ['id' => $reqM5, 'approve' => false, 'reason' => 'Please try again later']);
ok200($r, 'President rejects a community request with a reason');
check(q1('SELECT status FROM community_requests WHERE id = ?', [$reqM5]) === 'rejected', 'rejected community request is stored');
$r = $m5->post('request_join', ['communityId' => $alphaId, 'committeeId' => $opsId]);
api_err($r, 'rejected applicant cannot request a committee before being a member', 400, 'Join the community first');
$r = $m5->post('request_community', ['communityId' => $alphaId]);
ok200($r, 'rejected applicant may submit a new community request');
$reqM5 = (int) ($r['json']['request']['id'] ?? 0);
$r = $pres->post('review_community_request', ['id' => $reqM5, 'approve' => true, 'reason' => '']);
ok200($r, 'President approves the new request');

/* leaver: joins Design via two-stage, then is removed */
$r = $leaver->post('request_community', ['communityId' => $alphaId]);
$reqLeaver = (int) ($r['json']['request']['id'] ?? 0);
$r = $pres->post('review_community_request', ['id' => $reqLeaver, 'approve' => true, 'reason' => '']);
ok200($r, 'leaver joins the community');
$r = $leaver->post('request_join', ['communityId' => $alphaId, 'committeeId' => $designId]);
ok200($r, 'leaver requests the Design committee');
$reqLeaverJoin = (int) ($r['json']['request']['id'] ?? 0);
$r = $m2->post('head_review', ['id' => $reqLeaverJoin, 'approve' => true, 'reason' => '']);
ok200($r, 'Design Head approves leaver at stage 1');
$r = $pres->post('final_review', ['id' => $reqLeaverJoin, 'approve' => true, 'reason' => '']);
ok200($r, 'President gives final approval for leaver');
$r = $pres->post('remove_member', ['communityId' => $alphaId, 'userId' => $uid['leaver']]);
ok200($r, 'President removes leaver from the community');
check(q1('SELECT status FROM memberships WHERE user_id = ? AND community_id = ?', [$uid['leaver'], $alphaId]) === 'removed', 'removed membership is kept with status removed');
check((int) q1('SELECT COUNT(*) FROM committee_members WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['leaver'], $alphaId]) === 0, 'removal drops all active committee seats');
$r = $leaver->post('request_community', ['communityId' => $alphaId]);
api_err($r, 'removed member can never rejoin the community', 400, 'cannot rejoin');

/* quitter: joins Ops, cannot leave their only committee, then leaves the community */
$r = $quitter->post('request_community', ['communityId' => $alphaId]);
$reqQuitter = (int) ($r['json']['request']['id'] ?? 0);
$r = $pres->post('review_community_request', ['id' => $reqQuitter, 'approve' => true, 'reason' => '']);
ok200($r, 'quitter joins the community');
$r = $quitter->post('request_join', ['communityId' => $alphaId, 'committeeId' => $opsId]);
$reqQuitterJoin = (int) ($r['json']['request']['id'] ?? 0);
ok200($r, 'quitter requests the Operations committee');
$r = $opshead->post('head_review', ['id' => $reqQuitterJoin, 'approve' => true, 'reason' => '']);
ok200($r, 'Head of Operations approves quitter at stage 1');
$r = $pres->post('final_review', ['id' => $reqQuitterJoin, 'approve' => true, 'reason' => '']);
ok200($r, 'President gives final approval for quitter');
$r = $quitter->post('leave_committee', ['committeeId' => $opsId]);
api_err($r, 'plain member cannot leave their only committee', 400, 'only committee');
$r = $pres->post('leave_community', ['communityId' => $alphaId]);
api_err($r, 'President must transfer the presidency before leaving', 400, 'transfer the presidency');
$r = $quitter->post('leave_community', ['communityId' => $alphaId]);
ok200($r, 'plain member leaves the community');
check(q1('SELECT status FROM memberships WHERE user_id = ? AND community_id = ?', [$uid['quitter'], $alphaId]) === 'left', 'leaving sets membership status to left');
check((int) q1('SELECT COUNT(*) FROM committee_members WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['quitter'], $alphaId]) === 0, 'leaving removes active committee seats');
$r = $quitter->post('request_community', ['communityId' => $alphaId]);
ok200($r, 'a member who left may request to join again');

/* ---- Committee join requests: two stages, different people ---- */
$r = $m1->post('request_join', ['communityId' => $alphaId, 'committeeId' => $opsId]);
ok200($r, 'm1 requests the Operations committee');
$reqJoinM1 = (int) ($r['json']['request']['id'] ?? 0);
$r = $m1->post('request_join', ['communityId' => $alphaId, 'committeeId' => $opsId]);
api_err($r, 'duplicate open committee request is refused', 400, 'already have a request');
$r = $m1->post('cancel_join', ['id' => $reqJoinM1]);
ok200($r, 'member cancels their open committee request');
$r = $m1->post('request_join', ['communityId' => $alphaId, 'committeeId' => $opsId]);
ok200($r, 'member re-requests the Operations committee');
$reqJoinM1 = (int) ($r['json']['request']['id'] ?? 0);

$r = $pres->post('final_review', ['id' => $reqJoinM1, 'approve' => true, 'reason' => '']);
api_err($r, 'final review fails before the Head approval stage', 400, 'not waiting for final');
$r = $pres->post('head_review', ['id' => $reqJoinM1, 'approve' => true, 'reason' => '']);
api_err($r, 'President cannot perform the Head/Vice Head review', 403);
$r = $m1->post('head_review', ['id' => $reqJoinM1, 'approve' => true, 'reason' => '']);
api_err($r, 'requester cannot review their own committee request', 403);
$r = $hr->post('head_review', ['id' => $reqJoinM1, 'approve' => true, 'reason' => '']);
api_err($r, 'Head of another committee cannot review an Operations request', 403);
$r = $opshead->post('head_review', ['id' => $reqJoinM1, 'approve' => true, 'reason' => 'Good fit']);
ok200($r, 'Head of Operations approves m1 (stage 1)');
check(q1('SELECT status FROM join_requests WHERE id = ?', [$reqJoinM1]) === 'pending_final', 'request moves to pending_final after stage 1');
check((int) q1('SELECT head_by FROM join_requests WHERE id = ?', [$reqJoinM1]) === $uid['opshead'], 'head approver is recorded');
$r = $opshead->post('final_review', ['id' => $reqJoinM1, 'approve' => true, 'reason' => '']);
api_err($r, 'Head cannot perform the final President/Vice President review', 403);
$r = $m2->post('final_review', ['id' => $reqJoinM1, 'approve' => true, 'reason' => '']);
api_err($r, 'plain committee Head cannot perform final review', 403);
$r = $pres->post('final_review', ['id' => $reqJoinM1, 'approve' => true, 'reason' => 'Welcome']);
ok200($r, 'President gives final approval for m1 (stage 2)');
check(q1('SELECT status FROM join_requests WHERE id = ?', [$reqJoinM1]) === 'approved', 'request becomes approved');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$opsId, $uid['m1']]) === 'member', 'final approval creates an active plain committee seat');
$r = $pres->post('final_review', ['id' => $reqJoinM1, 'approve' => true, 'reason' => '']);
api_err($r, 'approved committee request cannot be confirmed twice', 400, 'not waiting for final');

/* ---- Nominations: Head recommends, President/VP decides ---- */
$r = $opshead->post('nominate', ['committeeId' => $opsId, 'nomineeId' => $uid['m1'], 'position' => 'vice_head', 'reason' => 'Gets things done']);
ok200($r, 'Head of Operations nominates m1 for Vice Head');
$nomM1 = (int) ($r['json']['nomination']['id'] ?? 0);
$r = $opshead->post('nominate', ['committeeId' => $opsId, 'nomineeId' => $uid['m1'], 'position' => 'vice_head', 'reason' => 'Again']);
api_err($r, 'duplicate pending nomination is refused', 400, 'already pending');
$r = $opshead->post('nominate', ['committeeId' => $opsId, 'nomineeId' => $uid['opshead'], 'position' => 'head', 'reason' => 'Me']);
api_err($r, 'Head cannot nominate themselves', 400, 'nominate yourself');
$r = $m1->post('nominate', ['committeeId' => $opsId, 'nomineeId' => $uid['m1'], 'position' => 'head', 'reason' => 'Not head yet']);
api_err($r, 'plain member cannot nominate', 403);
$r = $m5->post('nominate', ['committeeId' => $opsId, 'nomineeId' => $uid['m1'], 'position' => 'head', 'reason' => 'Outsider']);
api_err($r, 'member of another committee cannot nominate in Operations', 403);
$r = $pres->post('nominate', ['committeeId' => $opsId, 'nomineeId' => $uid['m1'], 'position' => 'head', 'reason' => 'President is not Head']);
api_err($r, 'President/VP do not nominate (Heads/Vice Heads only)', 403);
$r = $m1->post('decide_nomination', ['id' => $nomM1, 'accept' => true, 'reason' => '']);
api_err($r, 'committee member cannot decide a nomination', 403);
$r = $pres->post('decide_nomination', ['id' => $nomM1, 'accept' => true, 'reason' => 'Approved']);
ok200($r, 'President accepts the nomination');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$opsId, $uid['m1']]) === 'vice_head', 'accepting the nomination promotes the nominee to Vice Head');
check((int) q1('SELECT nomination_id FROM position_history WHERE member_id = ? AND next = \'vice_head\' ORDER BY id DESC LIMIT 1', [$uid['m1']]) === $nomM1, 'position history links the nomination');
$r = $pres->post('decide_nomination', ['id' => $nomM1, 'accept' => true, 'reason' => '']);
api_err($r, 'a nomination cannot be decided twice', 400, 'already decided');

$r = $opshead->post('nominate', ['committeeId' => $opsId, 'nomineeId' => $uid['extra'], 'position' => 'head', 'reason' => 'Not yet']);
api_err($r, 'nominee must be a plain member of the committee', 400, 'regular member');

/* extra joins Operations: Vice Head m1 performs the first-stage review */
$r = $extra->post('request_join', ['communityId' => $alphaId, 'committeeId' => $opsId]);
ok200($r, 'extra requests the Operations committee');
$reqJoinExtra = (int) ($r['json']['request']['id'] ?? 0);
$r = $m1->post('head_review', ['id' => $reqJoinExtra, 'approve' => true, 'reason' => 'Welcome']);
ok200($r, 'Vice Head of Operations approves extra (stage 1)');
$r = $pres->post('final_review', ['id' => $reqJoinExtra, 'approve' => true, 'reason' => 'Welcome']);
ok200($r, 'President gives final approval for extra (stage 2)');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$opsId, $uid['extra']]) === 'member', 'extra is an active plain member of Operations');

/* Now extra can be nominated and declined */
$r = $opshead->post('nominate', ['committeeId' => $opsId, 'nomineeId' => $uid['extra'], 'position' => 'head', 'reason' => 'Not yet']);
ok200($r, 'Head nominates extra for Head of Operations');
$nomExtra = (int) ($r['json']['nomination']['id'] ?? 0);
$r = $S['hr1']->post('decide_nomination', ['id' => $nomExtra, 'accept' => false, 'reason' => 'No']);
api_err($r, 'committee Head cannot decide a nomination', 403);
$r = $pres->post('decide_nomination', ['id' => $nomExtra, 'accept' => false, 'reason' => 'Not this season']);
ok200($r, 'President declines the nomination with a reason');
check(q1('SELECT status FROM nominations WHERE id = ?', [$nomExtra]) === 'declined', 'declined nomination is stored');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$opsId, $uid['extra']]) === 'member', 'declining leaves the nominee position unchanged');

/* ---- Direct appointment must validate and consume a pending nomination id ---- */
$r = $opshead->post('nominate', ['committeeId' => $opsId, 'nomineeId' => $uid['extra'], 'position' => 'head', 'reason' => 'Ready for Head']);
ok200($r, 'Head nominates extra for Head of Operations for the appointment-link checks');
$nomExtraHead = (int) ($r['json']['nomination']['id'] ?? 0);
$r = $pres->post('appoint', ['committeeId' => $opsId, 'userId' => $uid['m1'], 'position' => 'head', 'reason' => 'Wrong nominee', 'nominationId' => $nomExtraHead]);
api_err($r, 'appointment rejects a nomination for a different nominee', 400, 'does not match');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$opsId, $uid['m1']]) === 'vice_head', 'rejected nomination mismatch leaves positions unchanged');
$r = $pres->post('appoint', ['committeeId' => $opsId, 'userId' => $uid['extra'], 'position' => 'vice_head', 'reason' => 'Wrong position', 'nominationId' => $nomExtraHead]);
api_err($r, 'appointment rejects a nomination for a different position', 400, 'does not match');
$r = $pres->post('appoint', ['committeeId' => $hrId, 'userId' => $uid['hr2'], 'position' => 'head', 'reason' => 'Wrong committee', 'nominationId' => $nomExtraHead]);
api_err($r, 'appointment rejects a nomination from a different committee', 400, 'does not match');
$r = $pres->post('appoint', ['committeeId' => $opsId, 'userId' => $uid['extra'], 'position' => 'head', 'reason' => 'Ghost nomination', 'nominationId' => 999999]);
api_err($r, 'appointment rejects a missing nomination id', 404, 'Nomination not found');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$opsId, $uid['opshead']]) === 'head', 'failed nomination checks never change the Head seat');
check(q1('SELECT status FROM nominations WHERE id = ?', [$nomExtraHead]) === 'pending', 'failed appointment attempts leave the nomination pending');
$r = $pres->post('appoint', ['committeeId' => $opsId, 'userId' => $uid['extra'], 'position' => 'head', 'reason' => 'Accepts the recommendation', 'nominationId' => $nomExtraHead]);
ok200($r, 'President directly appoints extra as Head using the pending nomination');
$nomRow = qrow('SELECT * FROM nominations WHERE id = ?', [$nomExtraHead]);
check($nomRow !== null && $nomRow['status'] === 'accepted' && (int) $nomRow['decided_by'] === $uid['pres'], 'direct appointment consumes the matching nomination');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$opsId, $uid['extra']]) === 'head', 'nominee holds the Head seat after direct appointment');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$opsId, $uid['opshead']]) === 'member', 'previous Head is demoted by the direct appointment');
$r = $pres->post('demote', ['committeeId' => $opsId, 'userId' => $uid['extra'], 'reason' => 'Reset before replay']);
ok200($r, 'President demotes extra back to member for the replay check');
$r = $pres->post('appoint', ['committeeId' => $opsId, 'userId' => $uid['extra'], 'position' => 'head', 'reason' => 'Replay', 'nominationId' => $nomExtraHead]);
api_err($r, 'a consumed nomination id cannot be replayed for a second appointment', 400, 'already decided');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$opsId, $uid['extra']]) === 'member', 'failed replay leaves extra as a plain member');
$r = $pres->post('appoint', ['committeeId' => $opsId, 'userId' => $uid['opshead'], 'position' => 'head', 'reason' => 'Restore Head']);
ok200($r, 'President restores opshead as Head of Operations');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$opsId, $uid['m1']]) === 'vice_head' && q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$opsId, $uid['extra']]) === 'member', 'Operations leadership is restored after the nomination checks');

/* hrm joins HR: Head hr1 approves, President confirms */
$r = $hrm->post('request_join', ['communityId' => $alphaId, 'committeeId' => $hrId]);
ok200($r, 'hr member requests the HR committee');
$reqJoinHrm = (int) ($r['json']['request']['id'] ?? 0);
$r = $hr->post('head_review', ['id' => $reqJoinHrm, 'approve' => true, 'reason' => 'Welcome']);
ok200($r, 'Head of HR approves hr member (stage 1)');
$r = $pres->post('final_review', ['id' => $reqJoinHrm, 'approve' => true, 'reason' => 'Welcome']);
ok200($r, 'President gives final approval for hr member (stage 2)');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$hrId, $uid['hrm']]) === 'member', 'hr member is an active plain member of HR');

/* m5 joins Design; m2 is Head + (later) VP and cannot confirm their own first-stage approval */
$r = $m5->post('request_join', ['communityId' => $alphaId, 'committeeId' => $designId]);
ok200($r, 'member_five requests the Design committee');
$reqJoinM5 = (int) ($r['json']['request']['id'] ?? 0);
$r = $m2->post('head_review', ['id' => $reqJoinM5, 'approve' => true, 'reason' => 'Welcome']);
ok200($r, 'Design Head approves member_five (stage 1)');

/* ---- Vice President ---- */
$r = $pres->post('assign_vice_president', ['communityId' => $alphaId, 'userId' => $uid['pres2']]);
api_err($r, 'Vice President must be an active member of this community', 400, 'active community member');
$r = $pres->post('assign_vice_president', ['communityId' => $alphaId, 'userId' => $uid['pres']]);
api_err($r, 'President cannot be their own Vice President', 400, 'not the President');
$r = $pres->post('assign_vice_president', ['communityId' => $alphaId, 'userId' => $uid['m2']]);
ok200($r, 'President appoints m2 as Vice President');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['m2'], $alphaId]) === 'vice_president', 'VP role is stored on the membership');
$r = $m2->post('assign_vice_president', ['communityId' => $alphaId, 'userId' => $uid['m1']]);
api_err($r, 'Vice President cannot choose a Vice President (President only)', 403);
$r = $m2->post('head_review', ['id' => $reqJoinM5, 'approve' => true, 'reason' => 'Again']);
api_err($r, 'request already moved on from the Head stage', 400, 'not waiting for a Head');

$r = $m2->post('final_review', ['id' => $reqJoinM5, 'approve' => true, 'reason' => 'Confirm']);
api_err($r, 'final confirmation must come from a different person than the first approver', 400, 'different person');
$r = $pres->post('final_review', ['id' => $reqJoinM5, 'approve' => true, 'reason' => 'Welcome']);
ok200($r, 'President gives final approval for member_five (stage 2)');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$designId, $uid['m5']]) === 'member', 'member_five is an active plain member of Design');

/* Unassign and reassign the VP to exercise history */
$r = $pres->post('assign_vice_president', ['communityId' => $alphaId, 'userId' => null]);
ok200($r, 'President can unassign the Vice President');
check(q1('SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'', [$uid['m2'], $alphaId]) === 'member', 'former VP becomes a plain member');
$r = $pres->post('assign_vice_president', ['communityId' => $alphaId, 'userId' => $uid['m2']]);
ok200($r, 'President re-appoints m2 as Vice President');
check((int) q1('SELECT COUNT(*) FROM position_history WHERE community_id = ? AND next = \'vice_president\'', [$alphaId]) === 2, 'VP changes are recorded in position history');

/* VP operational powers */
$r = $m2->post('create_committee', ['communityId' => $alphaId, 'name' => 'Logistics', 'description' => 'Temporary VP-created committee.', 'isHR' => false]);
ok200($r, 'Vice President can create committees');
$logisticsId = (int) ($r['json']['committee']['id'] ?? 0);
$r = $m2->post('delete_committee', ['id' => $logisticsId]);
ok200($r, 'Vice President can delete an empty committee');
$r = $m2->post('remove_member', ['communityId' => $alphaId, 'userId' => $uid['pres']]);
api_err($r, 'Vice President cannot remove the President', 400, 'Only a change of President');
$r = $m2->post('delete_community', ['id' => $alphaId, 'confirmName' => 'Alpha Community']);
api_err($r, 'Vice President cannot delete the community (President only)', 403);
$r = $m2->post('update_community', ['id' => $alphaId, 'name' => 'Alpha Community', 'description' => 'Updated by the Vice President.', 'category' => 'Technology']);
ok200($r, 'Vice President can edit community settings');
$r = $pres->post('add_placeholder', []);
api_err($r, 'unknown/removed route is rejected', 404, 'Unknown API action');

/* ---- Leave committee / remove committee member / replacement ---- */
$r = $pres->post('leave_community', ['communityId' => $alphaId]);
api_err($r, 'President cannot leave the community', 400, 'transfer the presidency');
$r = $m5->post('remove_member', ['communityId' => $alphaId, 'userId' => $uid['extra']]);
api_err($r, 'plain member cannot remove someone from the community', 403);
$r = $m1->post('remove_member', ['communityId' => $alphaId, 'userId' => $uid['extra']]);
api_err($r, 'committee Vice Head who is not a community leader cannot remove community members', 403);

/* Cross-community committee id is rejected */
$r = $pres2->post('create_committee', ['communityId' => $betaId, 'name' => 'Beta Team', 'description' => 'Only for Beta.', 'isHR' => false]);
ok200($r, 'President of Beta creates a committee in Beta');
$betaTeamId = (int) ($r['json']['committee']['id'] ?? 0);
$S['betaTeam'] = $betaTeamId;
$r = $m1->post('request_join', ['communityId' => $alphaId, 'committeeId' => $betaTeamId]);
api_err($r, 'committee from another community is rejected', 400, 'committee of this community');

$r = $extra->post('request_join', ['communityId' => $alphaId, 'committeeId' => $designId]);
ok200($r, 'extra requests a second committee (Design)');
$reqExtraDesign = (int) ($r['json']['request']['id'] ?? 0);
$r = $extra->post('cancel_join', ['id' => $reqExtraDesign]);
ok200($r, 'extra cancels the Design request');
check(q1('SELECT status FROM join_requests WHERE id = ?', [$reqExtraDesign]) === 'cancelled', 'cancelled join request is stored');

$r = $pres->post('create_committee', ['communityId' => $alphaId, 'name' => 'Events', 'description' => 'Event helpers.', 'isHR' => false]);
ok200($r, 'President creates the Events committee');
$eventsCommitteeId = (int) ($r['json']['committee']['id'] ?? 0);
$r = $pres->post('appoint', ['committeeId' => $eventsCommitteeId, 'userId' => $uid['extra'], 'position' => 'head', 'reason' => 'Event lead']);
ok200($r, 'President appoints extra as Head of Events (second committee seat)');
$r = $pres->post('appoint', ['committeeId' => $eventsCommitteeId, 'userId' => $uid['m5'], 'position' => 'head', 'reason' => 'Replacement lead']);
ok200($r, 'President appoints member_five as Head of Events, replacing the holder');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$eventsCommitteeId, $uid['extra']]) === 'member', 'replaced Head is demoted to member, not removed');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$eventsCommitteeId, $uid['m5']]) === 'head', 'replacement Head holds the seat');
check((int) q1('SELECT COUNT(*) FROM position_history WHERE committee_id = ? AND member_id = ? AND previous = \'head\' AND next = \'member\'', [$eventsCommitteeId, $uid['extra']]) === 1, 'replacement is recorded in position history');

$r = $m5->post('demote', ['committeeId' => $eventsCommitteeId, 'userId' => $uid['extra'], 'reason' => 'No']);
api_err($r, 'committee Head cannot demote (only President/VP)', 403);
$r = $pres->post('demote', ['committeeId' => $eventsCommitteeId, 'userId' => $uid['extra'], 'reason' => 'Demote']);
api_err($r, 'cannot demote someone who is not Head or Vice Head', 400, 'does not hold');
$r = $pres->post('demote', ['committeeId' => $eventsCommitteeId, 'userId' => $uid['pres'], 'reason' => 'Self']);
api_err($r, 'President cannot change their own committee position', 400, 'your own position');
$r = $pres->post('demote', ['committeeId' => $eventsCommitteeId, 'userId' => $uid['m5'], 'reason' => 'Rotation']);
ok200($r, 'President demotes member_five from Head of Events');
check(q1('SELECT position FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'', [$eventsCommitteeId, $uid['m5']]) === 'member', 'demoted member is now a plain member');

$r = $m5->post('leave_committee', ['committeeId' => $eventsCommitteeId]);
ok200($r, 'member_five leaves Events (still in Design)');
$r = $m5->post('leave_committee', ['committeeId' => $eventsCommitteeId]);
api_err($r, 'leaving a committee you are not in fails', 400, 'not in this committee');
$r = $m5->post('leave_committee', ['committeeId' => $designId]);
api_err($r, 'plain member cannot leave their only remaining committee', 400, 'only committee');

$r = $extra->post('leave_committee', ['committeeId' => $eventsCommitteeId]);
ok200($r, 'extra leaves Events (still in Operations)');
$r = $extra->post('leave_committee', ['committeeId' => $opsId]);
api_err($r, 'extra cannot leave their only committee (Operations)', 400, 'only committee');

$r = $opshead->post('remove_committee_member', ['committeeId' => $opsId, 'userId' => $uid['extra']]);
api_err($r, 'removing someone from their only committee is blocked', 400, 'only committee');
$r = $pres->post('remove_committee_member', ['committeeId' => $opsId, 'userId' => $uid['opshead']]);
api_err($r, 'Head must be demoted before removal', 400, 'Demote the Head');
$r = $hr->post('remove_committee_member', ['committeeId' => $opsId, 'userId' => $uid['extra']]);
api_err($r, 'Head of another committee cannot remove an Operations member', 403);
$r = $m5->post('remove_committee_member', ['committeeId' => $designId, 'userId' => $uid['m2']]);
api_err($r, 'plain member cannot remove a committee member', 403);

$r = $pres->post('create_committee', ['communityId' => $alphaId, 'name' => 'Temp2', 'description' => 'Temporary.', 'isHR' => false]);
ok200($r, 'President creates another temporary committee');
$temp2 = (int) ($r['json']['committee']['id'] ?? 0);
$r = $pres->post('appoint', ['committeeId' => $temp2, 'userId' => $uid['extra'], 'position' => 'head', 'reason' => 'Temp lead']);
ok200($r, 'extra is appointed Head of Temp2');
$r = $pres->post('demote', ['committeeId' => $temp2, 'userId' => $uid['extra'], 'reason' => 'Done']);
ok200($r, 'extra is demoted from Temp2');
$r = $pres->post('remove_committee_member', ['committeeId' => $temp2, 'userId' => $uid['extra']]);
ok200($r, 'leader removes extra from Temp2 (extra stays in Operations)');
check(q1('SELECT status FROM committee_members WHERE committee_id = ? AND user_id = ?', [$temp2, $uid['extra']]) === 'removed', 'removed committee seat keeps status removed');
$r = $pres->post('delete_committee', ['id' => $temp2]);
ok200($r, 'empty Temp2 committee can now be deleted');
$r = $pres->post('delete_committee', ['id' => $opsId]);
api_err($r, 'committee with active members cannot be deleted', 400, 'still has members');

/* Refresh snapshots and confirm member visibility */
$m1->boot();
$myReqs = array_values(array_filter($m1->lastBoot['data']['join_requests'], static fn(array $r) => $r['id'] === (string) $reqJoinM1));
check(count($myReqs) === 1 && $myReqs[0]['status'] === 'approved', 'member sees own committee request history');
$pres2->boot();
$betaCommittees = array_values(array_filter($pres2->lastBoot['data']['committees'], static fn(array $c) => $c['communityId'] === (string) $betaId));
check(count($betaCommittees) === 1 && $betaCommittees[0]['name'] === 'Beta Team', 'Beta president snapshot contains only Beta committees');
$pres->boot();
$alphaCommitteeIds = array_map(static fn(array $c) => (string) $c['id'], $pres->lastBoot['data']['committees']);
check(!in_array((string) $betaTeamId, $alphaCommitteeIds, true), 'Alpha snapshot never contains Beta committees');
