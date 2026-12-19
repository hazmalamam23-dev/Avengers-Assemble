<?php
declare(strict_types=1);

/* Section 06 — HR evaluations: authorship, two review paths, own-evaluation visibility, history. */

section('06. HR evaluations and the prompt overrides');

$pres = $S['pres'];
$m2 = $S['m2'];
$hr1 = $S['hr1'];
$hr2 = $S['hr2'];
$opshead = $S['opshead'];
$m1 = $S['m1'];
$extra = $S['extra'];
$m5 = $S['m5'];
$hrm = $S['hrm'];
$super = $S['super'];
$pres2 = $S['pres2'];
$alphaId = $S['alpha'];
$opsId = $S['ops'];
$hrId = $S['hr'];
$designId = $S['design'];
$betaTeamId = $S['betaTeam'];
$uid = $S['uid'];

$countEval = static fn(): int => (int) q1('SELECT COUNT(*) FROM evaluations');

/* ---- Creation rules ---- */
$r = $opshead->post('create_evaluation', ['committeeId' => $opsId, 'subjectId' => $uid['opshead'], 'strengths' => 'Knows the work well.', 'improvements' => 'Could delegate more.', 'recommendation' => '']);
api_err($r, 'Head cannot evaluate themselves', 400, 'evaluate yourself');
$r = $opshead->post('create_evaluation', ['committeeId' => $opsId, 'subjectId' => $uid['m5'], 'strengths' => 'Knows the work well.', 'improvements' => 'Could delegate more.', 'recommendation' => '']);
api_err($r, 'subject must be a plain member of the committee', 400, 'member of this committee');
$r = $m1->post('create_evaluation', ['committeeId' => $opsId, 'subjectId' => $uid['opshead'], 'strengths' => 'Knows the work well.', 'improvements' => 'Could delegate more.', 'recommendation' => '']);
api_err($r, 'a committee Head is not a valid evaluation subject', 400, 'member of this committee');
$r = $opshead->post('create_evaluation', ['committeeId' => $opsId, 'subjectId' => $uid['extra'], 'strengths' => 'short', 'improvements' => 'Could delegate more.', 'recommendation' => '']);
api_err($r, 'strengths length is validated', 400, 'too short');
$r = $opshead->post('create_evaluation', ['committeeId' => $opsId, 'subjectId' => $uid['extra'], 'strengths' => 'Knows the work well.', 'improvements' => 'short', 'recommendation' => '']);
api_err($r, 'improvements length is validated', 400, 'too short');
$r = $extra->post('create_evaluation', ['committeeId' => $opsId, 'subjectId' => $uid['extra'], 'strengths' => 'Knows the work well.', 'improvements' => 'Could delegate more.', 'recommendation' => '']);
api_err($r, 'plain member cannot write evaluations', 403);
$r = $pres->post('create_evaluation', ['committeeId' => $opsId, 'subjectId' => $uid['extra'], 'strengths' => 'Knows the work well.', 'improvements' => 'Could delegate more.', 'recommendation' => '']);
api_err($r, 'President does not write committee evaluations', 403);
$r = $m2->post('create_evaluation', ['committeeId' => $opsId, 'subjectId' => $uid['extra'], 'strengths' => 'Knows the work well.', 'improvements' => 'Could delegate more.', 'recommendation' => '']);
api_err($r, 'Head of Design cannot evaluate an Operations member', 403);
$r = $hr1->post('create_evaluation', ['committeeId' => $opsId, 'subjectId' => $uid['extra'], 'strengths' => 'Knows the work well.', 'improvements' => 'Could delegate more.', 'recommendation' => '']);
api_err($r, 'Head of HR cannot write a line evaluation for Operations', 403);
$r = $super->post('create_evaluation', ['committeeId' => $opsId, 'subjectId' => $uid['extra'], 'strengths' => 'Knows the work well.', 'improvements' => 'Could delegate more.', 'recommendation' => '']);
api_err($r, 'Super Admin cannot write evaluations', 403);
$r = $opshead->post('create_evaluation', ['committeeId' => 999999, 'subjectId' => $uid['extra'], 'strengths' => 'Knows the work well.', 'improvements' => 'Could delegate more.', 'recommendation' => '']);
api_err($r, 'evaluating in a missing committee returns 404', 404, 'not found');
check($countEval() === 0, 'no evaluation row was created by rejected attempts');

/* ---- Evaluation A: Head of Operations writes about extra; HR reviews ---- */
$r = $opshead->post('create_evaluation', ['committeeId' => $opsId, 'subjectId' => $uid['extra'], 'strengths' => 'Reliable and quick to help.', 'improvements' => 'Should share updates earlier.', 'recommendation' => 'Keep growing.']);
ok200($r, 'Head of Operations creates a draft evaluation for extra');
$eA = (int) ($r['json']['evaluationId'] ?? 0);
$S['evalA'] = $eA;
check($eA > 0 && q1('SELECT status FROM evaluations WHERE id = ?', [$eA]) === 'draft', 'new evaluation starts as draft');
check((int) q1('SELECT author_id FROM evaluations WHERE id = ?', [$eA]) === $uid['opshead'] && (int) q1('SELECT subject_id FROM evaluations WHERE id = ?', [$eA]) === $uid['extra'], 'author and subject are stored');
check((int) q1('SELECT COUNT(*) FROM evaluation_history WHERE evaluation_id = ? AND action = \'created\'', [$eA]) === 1, 'creation is recorded in evaluation history');

$opshead->boot();
$row = $opshead->dataRow('evaluations', (string) $eA);
check($row !== null && $row['status'] === 'draft', 'author sees their own draft');
$extra->boot();
check($extra->dataRow('evaluations', (string) $eA) === null, 'subject never sees a draft about them');
$hr1->boot();
check($hr1->dataRow('evaluations', (string) $eA) === null, 'HR reviewer does not see drafts');
$pres->boot();
check($pres->dataRow('evaluations', (string) $eA) === null, 'President does not see drafts');

$r = $m1->post('update_evaluation', ['id' => $eA, 'strengths' => 'Hijacked strengths text.', 'improvements' => 'Hijacked improvements.', 'recommendation' => '']);
api_err($r, 'only the author can edit an evaluation', 403);
$r = $m1->post('submit_evaluation', ['id' => $eA]);
api_err($r, 'only the author can submit an evaluation', 403);
$r = $m1->post('delete_draft', ['id' => $eA]);
api_err($r, 'only the author can delete a draft', 403);
$r = $opshead->post('update_evaluation', ['id' => $eA, 'strengths' => 'Reliable, quick to help and thorough.', 'improvements' => 'Should share updates earlier.', 'recommendation' => 'Keep growing.']);
ok200($r, 'author edits the draft');
check((int) q1('SELECT COUNT(*) FROM evaluation_history WHERE evaluation_id = ? AND action = \'edited\'', [$eA]) === 1, 'edit is recorded in evaluation history');
/* Throwaway draft deletion */
$r = $opshead->post('create_evaluation', ['committeeId' => $opsId, 'subjectId' => $uid['extra'], 'strengths' => 'Temporary draft text here.', 'improvements' => 'Temporary improvements text.', 'recommendation' => '']);
ok200($r, 'author creates a throwaway draft');
$eTmp = (int) ($r['json']['evaluationId'] ?? 0);
$r = $opshead->post('delete_draft', ['id' => $eTmp]);
ok200($r, 'author deletes a draft');
check((int) q1('SELECT COUNT(*) FROM evaluations WHERE id = ?', [$eTmp]) === 0, 'deleted draft is gone');
check((int) q1('SELECT COUNT(*) FROM evaluation_history WHERE evaluation_id = ?', [$eTmp]) === 0, 'deleted draft history cascades');

/* Submit A */
$r = $opshead->post('submit_evaluation', ['id' => $eA]);
ok200($r, 'author submits the evaluation to HR');
check(q1('SELECT status FROM evaluations WHERE id = ?', [$eA]) === 'submitted', 'status becomes submitted');
$r = $opshead->post('submit_evaluation', ['id' => $eA]);
api_err($r, 'an evaluation cannot be submitted twice', 400, 'already submitted');
$r = $opshead->post('update_evaluation', ['id' => $eA, 'strengths' => 'Editing after submit attempt.', 'improvements' => 'Should be refused cleanly.', 'recommendation' => '']);
api_err($r, 'a submitted evaluation can no longer be edited', 400, 'Only drafts');
$r = $opshead->post('delete_draft', ['id' => $eA]);
api_err($r, 'a submitted evaluation cannot be deleted as a draft', 400, 'Only drafts');
$extra->boot();
$row = $extra->dataRow('evaluations', (string) $eA);
check($row !== null && $row['status'] === 'submitted', 'subject can now see their own submitted evaluation');
$hr1->boot();
check($hr1->dataRow('evaluations', (string) $eA) !== null, 'HR reviewer now sees the submitted non-HR evaluation');
$pres->boot();
check($pres->dataRow('evaluations', (string) $eA) === null, 'President sees only approved evaluations');

/* Review A: only HR Head / Vice Head for a non-HR-written evaluation */
$r = $pres->post('review_evaluation', ['id' => $eA, 'decision' => 'approve', 'note' => '']);
api_err($r, 'President cannot review evaluations', 403);
$r = $m2->post('review_evaluation', ['id' => $eA, 'decision' => 'approve', 'note' => '']);
api_err($r, 'Vice President cannot review evaluations', 403);
$r = $m1->post('review_evaluation', ['id' => $eA, 'decision' => 'approve', 'note' => '']);
api_err($r, 'Head of the evaluated committee cannot review a line-written evaluation', 403);
$r = $opshead->post('review_evaluation', ['id' => $eA, 'decision' => 'approve', 'note' => '']);
api_err($r, 'author cannot review their own evaluation', 403);
$r = $extra->post('review_evaluation', ['id' => $eA, 'decision' => 'approve', 'note' => '']);
api_err($r, 'subject cannot review their own evaluation', 403);
$r = $hr1->post('review_evaluation', ['id' => 999999, 'decision' => 'approve', 'note' => '']);
api_err($r, 'reviewing a missing evaluation returns 404', 404, 'not found');
$r = $hr1->post('review_evaluation', ['id' => $eA, 'decision' => 'maybe', 'note' => '']);
api_err($r, 'decision must be approve, revise or reject', 400, 'Choose approve');
$r = $hr1->post('review_evaluation', ['id' => $eA, 'decision' => 'revise', 'note' => '']);
api_err($r, 'requesting a revision requires a note', 400, 'at least 3');
$r = $hr1->post('review_evaluation', ['id' => $eA, 'decision' => 'revise', 'note' => 'no']);
api_err($r, 'revision note must be at least 3 characters', 400, 'at least 3');
$r = $hr1->post('review_evaluation', ['id' => $eA, 'decision' => 'revise', 'note' => 'Add one concrete example.']);
ok200($r, 'Head of HR requests a revision with a note');
check(q1('SELECT status FROM evaluations WHERE id = ?', [$eA]) === 'revision_requested', 'status becomes revision_requested');
check((int) q1('SELECT reviewer_id FROM evaluations WHERE id = ?', [$eA]) === $uid['hr1'], 'reviewer id is stored');

$extra->boot();
$row = $extra->dataRow('evaluations', (string) $eA);
check($row !== null && $row['status'] === 'revision_requested' && str_contains($row['reviewNote'], 'concrete example'), 'subject sees the revision-requested state and note');
$r = $opshead->post('update_evaluation', ['id' => $eA, 'strengths' => 'Reliable, quick to help and thorough.', 'improvements' => 'Should share updates earlier; e.g. post a daily summary.', 'recommendation' => 'Keep growing.']);
ok200($r, 'author edits an evaluation needing revision');
$r = $opshead->post('submit_evaluation', ['id' => $eA]);
ok200($r, 'author resubmits the revised evaluation');
check(q1('SELECT status FROM evaluations WHERE id = ?', [$eA]) === 'submitted' && q1('SELECT review_note FROM evaluations WHERE id = ?', [$eA]) === '', 'resubmission clears the old review note');
$r = $hr2->post('review_evaluation', ['id' => $eA, 'decision' => 'approve', 'note' => '']);
ok200($r, 'Vice Head of HR approves the resubmitted evaluation');
check(q1('SELECT status FROM evaluations WHERE id = ?', [$eA]) === 'approved' && (int) q1('SELECT reviewer_id FROM evaluations WHERE id = ?', [$eA]) === $uid['hr2'], 'status becomes approved with reviewer hr2');
$r = $hr1->post('review_evaluation', ['id' => $eA, 'decision' => 'approve', 'note' => '']);
api_err($r, 'an approved evaluation cannot be reviewed again', 400, 'not waiting for review');
$r = $opshead->post('update_evaluation', ['id' => $eA, 'strengths' => 'Too late to edit now.', 'improvements' => 'Too late to edit now.', 'recommendation' => '']);
api_err($r, 'an approved evaluation can no longer be edited', 400, 'Only drafts');
$histActions = array_column(qall('SELECT action FROM evaluation_history WHERE evaluation_id = ? ORDER BY id', [$eA]), 'action');
check($histActions === ['created', 'edited', 'submitted', 'revision_requested', 'edited', 'submitted', 'approved'], 'evaluation history captures the whole lifecycle in order', $histActions);

/* ---- Evaluation B: Vice Head of Operations writes; Head of HR rejects ---- */
$r = $m1->post('create_evaluation', ['committeeId' => $opsId, 'subjectId' => $uid['extra'], 'strengths' => 'Great at teamwork.', 'improvements' => 'Could document work better.', 'recommendation' => '']);
ok200($r, 'Vice Head of Operations creates a draft evaluation');
$eB = (int) ($r['json']['evaluationId'] ?? 0);
$S['evalB'] = $eB;
$r = $m1->post('submit_evaluation', ['id' => $eB]);
ok200($r, 'Vice Head submits the evaluation');
$r = $hr1->post('review_evaluation', ['id' => $eB, 'decision' => 'reject', 'note' => '']);
api_err($r, 'rejecting requires a note', 400, 'at least 3');
$r = $hr1->post('review_evaluation', ['id' => $eB, 'decision' => 'reject', 'note' => 'Too vague to be useful.']);
ok200($r, 'Head of HR rejects with a note');
check(q1('SELECT status FROM evaluations WHERE id = ?', [$eB]) === 'rejected', 'status becomes rejected');
$r = $m1->post('update_evaluation', ['id' => $eB, 'strengths' => 'Trying to edit a rejected one.', 'improvements' => 'Trying to edit a rejected one.', 'recommendation' => '']);
api_err($r, 'a rejected evaluation cannot be edited', 400, 'Only drafts');
$r = $m1->post('delete_draft', ['id' => $eB]);
api_err($r, 'a rejected evaluation cannot be deleted as a draft', 400, 'Only drafts');
$extra->boot();
check($extra->dataRow('evaluations', (string) $eB) !== null, 'subject sees the rejected evaluation about them');

/* ---- Evaluation C: Head of Design writes about m5; HR approves ---- */
$r = $m2->post('create_evaluation', ['committeeId' => $designId, 'subjectId' => $uid['m5'], 'strengths' => 'Strong visual thinking.', 'improvements' => 'Share drafts sooner.', 'recommendation' => 'Ready for more scope.']);
ok200($r, 'Head of Design creates a draft evaluation for m5');
$eC = (int) ($r['json']['evaluationId'] ?? 0);
$S['evalC'] = $eC;
$r = $m2->post('submit_evaluation', ['id' => $eC]);
ok200($r, 'Head of Design submits the evaluation');
$r = $hr1->post('review_evaluation', ['id' => $eC, 'decision' => 'approve', 'note' => '']);
ok200($r, 'Head of HR approves the Design evaluation');
check(q1('SELECT status FROM evaluations WHERE id = ?', [$eC]) === 'approved', 'Design evaluation is approved');
$m5->boot();
check($m5->dataRow('evaluations', (string) $eC) !== null, 'subject m5 sees their approved evaluation');
$opshead->boot();
check($opshead->dataRow('evaluations', (string) $eC) === null, 'Head of another committee does not see the Design evaluation');
$extra->boot();
check($extra->dataRow('evaluations', (string) $eC) === null, 'unrelated member does not see the Design evaluation');
$pres->boot();
$row = $pres->dataRow('evaluations', (string) $eC);
check($row !== null && $row['status'] === 'approved', 'President sees approved evaluations');
$hr1->boot();
check($hr1->dataRow('evaluations', (string) $eC) !== null, 'HR Head sees submitted/decided non-HR evaluations');

/* HR Head powers are evaluation-only; they do not widen task/event visibility. */
$r = $opshead->post('publish_announcement', ['communityId' => $alphaId, 'title' => 'Ops scoped check', 'body' => 'Operations scoped announcement body.', 'committeeIds' => [$opsId]]);
ok200($r, 'Head of Operations publishes an Operations-only announcement for the HR scope check');
$opsAnnId = (int) ($r['json']['announcementId'] ?? 0);
$opsTaskId = (int) q1('SELECT id FROM tasks WHERE community_id = ? AND committee_id = ? ORDER BY id LIMIT 1', [$alphaId, $opsId]);
$opsSubmissionId = (int) q1('SELECT id FROM submissions WHERE community_id = ? AND committee_id = ? ORDER BY id LIMIT 1', [$alphaId, $opsId]);
$opsEventId = (int) q1('SELECT et.event_id FROM event_targets et JOIN events e ON e.id = et.event_id WHERE e.community_id = ? AND et.committee_id <> ? ORDER BY et.event_id LIMIT 1', [$alphaId, $hrId]);
$hrAnnId = (int) q1('SELECT at.announcement_id FROM announcement_targets at JOIN announcements a ON a.id = at.announcement_id WHERE a.community_id = ? AND at.committee_id = ? ORDER BY at.announcement_id LIMIT 1', [$alphaId, $hrId]);
check($opsTaskId > 0 && $opsSubmissionId > 0 && $opsEventId > 0 && $opsAnnId > 0 && $hrAnnId > 0, 'fixtures for the HR snapshot scope checks exist', [$opsTaskId, $opsSubmissionId, $opsEventId, $opsAnnId, $hrAnnId]);
$hr1->boot();
check($opsTaskId > 0 && $hr1->dataRow('tasks', (string) $opsTaskId) === null, 'HR Head does not see Operations tasks through the community-wide snapshot');
check($opsSubmissionId > 0 && $hr1->dataRow('submissions', (string) $opsSubmissionId) === null, 'HR Head does not see Operations submissions');
check($opsEventId > 0 && $hr1->dataRow('events', (string) $opsEventId) === null, 'HR Head does not see Operations-only events');
check($opsAnnId > 0 && $hr1->dataRow('announcements', (string) $opsAnnId) === null, 'HR Head does not see Operations-only announcements');
check($hrAnnId > 0 && $hr1->dataRow('announcements', (string) $hrAnnId) !== null, 'HR Head still sees HR committee announcements');
$pres->boot();
check($pres->dataRow('tasks', (string) $opsTaskId) !== null && $pres->dataRow('events', (string) $opsEventId) !== null && $pres->dataRow('announcements', (string) $opsAnnId) !== null, 'President still sees Operations tasks, events and announcements');

/* ---- Evaluation D: HR Head writes about an HR member; HR Vice Head reviews ---- */
$r = $hr1->post('create_evaluation', ['committeeId' => $hrId, 'subjectId' => $uid['hrm'], 'strengths' => 'Careful with confidential data.', 'improvements' => 'Answer requests a bit faster.', 'recommendation' => 'Good progress.']);
ok200($r, 'Head of HR creates a draft evaluation for an HR member');
$eD = (int) ($r['json']['evaluationId'] ?? 0);
$S['evalD'] = $eD;
$hr1->boot();
check($hr1->dataRow('evaluations', (string) $eD) !== null, 'HR author sees their own draft');
$hr2->boot();
check($hr2->dataRow('evaluations', (string) $eD) === null, 'HR Vice Head does not see another author\'s draft');
$hrm->boot();
check($hrm->dataRow('evaluations', (string) $eD) === null, 'HR member does not see the draft about them');
$pres->boot();
check($pres->dataRow('evaluations', (string) $eD) === null, 'President does not see the HR draft');
$r = $hr1->post('submit_evaluation', ['id' => $eD]);
ok200($r, 'Head of HR submits the HR-written evaluation');
$hr2->boot();
check($hr2->dataRow('evaluations', (string) $eD) !== null, 'HR Vice Head sees the submitted HR-written evaluation for review');
$m2->boot();
check($m2->dataRow('evaluations', (string) $eD) === null, 'Vice President who does not lead the evaluated committee does not see the submitted HR evaluation');
$r = $hr1->post('review_evaluation', ['id' => $eD, 'decision' => 'approve', 'note' => '']);
api_err($r, 'HR author cannot review their own evaluation', 400, 'evaluation you wrote');
$r = $hrm->post('review_evaluation', ['id' => $eD, 'decision' => 'approve', 'note' => '']);
api_err($r, 'evaluated member cannot review the evaluation about them', 403);
$r = $pres->post('review_evaluation', ['id' => $eD, 'decision' => 'approve', 'note' => '']);
api_err($r, 'President cannot review an HR-written evaluation', 403);
$r = $m2->post('review_evaluation', ['id' => $eD, 'decision' => 'approve', 'note' => '']);
api_err($r, 'Head of Design (not leading the evaluated committee) cannot review an HR-written evaluation', 403);
$r = $opshead->post('review_evaluation', ['id' => $eD, 'decision' => 'approve', 'note' => '']);
api_err($r, 'Head of Operations cannot review an HR-written evaluation', 403);
$r = $hr2->post('review_evaluation', ['id' => $eD, 'decision' => 'approve', 'note' => '']);
ok200($r, 'Head/Vice Head of the evaluated member\'s committee reviews the HR-written evaluation (approve)');
check(q1('SELECT status FROM evaluations WHERE id = ?', [$eD]) === 'approved' && (int) q1('SELECT reviewer_id FROM evaluations WHERE id = ?', [$eD]) === $uid['hr2'], 'HR-written evaluation is approved by hr2');
$hrm->boot();
$row = $hrm->dataRow('evaluations', (string) $eD);
check($row !== null && $row['status'] === 'approved' && $row['reviewerId'] === (string) $uid['hr2'], 'evaluated member sees their approved HR evaluation and reviewer');
$opshead->boot();
check($opshead->dataRow('evaluations', (string) $eD) === null, 'Head of another committee does not see the approved HR evaluation');
$m5->boot();
check($m5->dataRow('evaluations', (string) $eD) === null, 'plain member elsewhere does not see the approved HR evaluation');

/* ---- Evaluation E: HR Vice Head writes; HR Head reviews ---- */
$r = $hr2->post('create_evaluation', ['committeeId' => $hrId, 'subjectId' => $uid['hrm'], 'strengths' => 'Very organised with records.', 'improvements' => 'Could mentor newer members.', 'recommendation' => 'Solid.']);
ok200($r, 'HR Vice Head creates a draft evaluation');
$eE = (int) ($r['json']['evaluationId'] ?? 0);
$S['evalE'] = $eE;
$r = $hr2->post('submit_evaluation', ['id' => $eE]);
ok200($r, 'HR Vice Head submits the evaluation');
$r = $hr2->post('review_evaluation', ['id' => $eE, 'decision' => 'approve', 'note' => '']);
api_err($r, 'HR author cannot review their own submitted evaluation', 400, 'evaluation you wrote');
$r = $hr1->post('review_evaluation', ['id' => $eE, 'decision' => 'approve', 'note' => '']);
ok200($r, 'HR Head reviews the HR Vice Head\'s written evaluation');
check(q1('SELECT status FROM evaluations WHERE id = ?', [$eE]) === 'approved' && (int) q1('SELECT reviewer_id FROM evaluations WHERE id = ?', [$eE]) === $uid['hr1'], 'second HR-written evaluation is approved by hr1');

/* ---- Snapshot visibility matrix after all evaluations ---- */
$extra->boot();
$extraEvals = $extra->dataIds('evaluations');
check(in_array((string) $eA, $extraEvals, true) && in_array((string) $eB, $extraEvals, true), 'extra (subject) sees both evaluations about them');
check(!in_array((string) $eC, $extraEvals, true) && !in_array((string) $eD, $extraEvals, true) && !in_array((string) $eE, $extraEvals, true), 'extra sees no evaluations about other members');

$m5->boot();
$m5Evals = $m5->dataIds('evaluations');
check(in_array((string) $eC, $m5Evals, true) && count($m5Evals) === 1, 'm5 sees only their own evaluation', $m5Evals);

$hrm->boot();
$hrmEvals = $hrm->dataIds('evaluations');
check(in_array((string) $eD, $hrmEvals, true) && in_array((string) $eE, $hrmEvals, true) && !in_array((string) $eA, $hrmEvals, true), 'HR member sees both evaluations about them and nothing else', $hrmEvals);

$pres->boot();
$presEvals = $pres->dataIds('evaluations');
sort($presEvals);
$expectPres = [(string) $eA, (string) $eC, (string) $eD, (string) $eE];
sort($expectPres);
check($presEvals === $expectPres, 'President sees all approved evaluations but never the rejected one', $presEvals);

$m2->boot();
$m2Evals = $m2->dataIds('evaluations');
sort($m2Evals);
sort($expectPres);
check($m2Evals === $expectPres, 'Vice President (also Design Head) sees own + approved evaluations only', $m2Evals);

$hr1->boot();
$hr1Evals = $hr1->dataIds('evaluations');
sort($hr1Evals);
$allIds = [(string) $eA, (string) $eB, (string) $eC, (string) $eD, (string) $eE];
sort($allIds);
check($hr1Evals === $allIds, 'HR Head sees every decided evaluation in the community', $hr1Evals);

$hr2->boot();
$hr2Evals = $hr2->dataIds('evaluations');
sort($hr2Evals);
check($hr2Evals === $allIds, 'HR Vice Head sees every decided evaluation in the community', $hr2Evals);

$opshead->boot();
$opsheadEvals = $opshead->dataIds('evaluations');
check($opsheadEvals === [(string) $eA], 'Head of Operations sees only the evaluation they authored', $opsheadEvals);

$m1->boot();
$m1Evals = $m1->dataIds('evaluations');
check($m1Evals === [(string) $eB], 'Vice Head of Operations sees only the evaluation they authored', $m1Evals);

$super->boot();
$superEvals = $super->dataIds('evaluations');
sort($superEvals);
check($superEvals === $allIds, 'Super Admin sees every evaluation read-only');

$pres2->boot();
check(($pres2->lastBoot['data']['evaluations'] ?? []) === [], 'President of another community sees no Alpha evaluations');

/* History travels with every visible evaluation */
$extra->boot();
$row = $extra->dataRow('evaluations', (string) $eA);
check($row !== null && count($row['history']) === 7, 'full evaluation history is attached for the evaluated member', $row['history'] ?? null);
$hActions = array_column($row['history'] ?? [], 'action');
check($hActions === ['created', 'edited', 'submitted', 'revision_requested', 'edited', 'submitted', 'approved'], 'history actions are exposed in order', $hActions);
check((int) q1('SELECT COUNT(*) FROM audit_log WHERE action LIKE \'evaluation.%\' AND community_id = ?', [$alphaId]) >= 8, 'evaluation lifecycle is audited');
