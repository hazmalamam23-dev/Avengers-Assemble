<?php
declare(strict_types=1);

/**
 * HR evaluations.
 *
 * Default workflow:
 *   Head / Vice Head of the evaluated member's committee writes (draft) and
 *   submits -> an active Head / Vice Head of the community's HR committee
 *   approves, requests a revision or rejects.
 *
 * Prompt overrides (documented in docs/API.md):
 *   - Members can see their own evaluations (every submitted or decided one,
 *     never another author's draft).
 *   - An HR-written evaluation (author is a Head or Vice Head of the HR
 *     committee) is reviewed by a Head / Vice Head of the evaluated
 *     member's committee - the committee the evaluation belongs to - never
 *     by its author.
 *
 * Reviewers can never be the author or the subject.
 */

function aa_eval_text(array $in): array
{
    $strengths = aa_str($in, 'strengths', 10, 1500);
    $improvements = aa_str($in, 'improvements', 10, 1500);
    $recommendation = aa_str($in, 'recommendation', 0, 600);
    return [$strengths, $improvements, $recommendation];
}

function aa_eval_history(int $evaluationId, int $communityId, int $userId, string $action, string $note = ''): void
{
    aa_exec(
        'INSERT INTO evaluation_history (evaluation_id, community_id, by_user, action, note, at) VALUES (?, ?, ?, ?, ?, ?)',
        [$evaluationId, $communityId, $userId, $action, mb_substr($note, 0, 500), aa_now()]
    );
}

function aa_eval_row(int $id): ?array
{
    return aa_one('SELECT * FROM evaluations WHERE id = ?', [$id]);
}

function aa_action_create_evaluation(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $committeeId = aa_int($in, 'committeeId', 1);
    $subjectId = aa_int($in, 'subjectId', 1);
    $t = aa_committee_row($committeeId);
    if (!$t) {
        aa_fail('Committee not found.', null, 404);
    }
    $communityId = (int) $t['community_id'];
    $c = aa_community($communityId);
    if (!$c || $c['status'] !== 'active') {
        aa_fail('This community is not active.');
    }
    aa_require_perm(aa_actor($u, $communityId), 'evaluations.create', ['committeeId' => $committeeId]);
    if ($subjectId === (int) $u['id']) {
        aa_fail('You cannot evaluate yourself.', 'subjectId');
    }
    if (!aa_is_plain_committee_member($subjectId, $committeeId)) {
        aa_fail('Choose a member of this committee.', 'subjectId');
    }
    [$strengths, $improvements, $recommendation] = aa_eval_text($in);

    $id = aa_tx(function () use ($communityId, $committeeId, $subjectId, $u, $strengths, $improvements, $recommendation) {
        aa_exec(
            'INSERT INTO evaluations (community_id, committee_id, subject_id, author_id, strengths, improvements, recommendation, status, reviewer_id, review_note, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, \'draft\', NULL, \'\', ?)',
            [$communityId, $committeeId, $subjectId, (int) $u['id'], $strengths, $improvements, $recommendation, aa_now()]
        );
        $eid = (int) aa_db()->lastInsertId();
        aa_eval_history($eid, $communityId, (int) $u['id'], 'created');
        aa_audit('evaluation.create', [
            'communityId' => $communityId,
            'entity' => 'evaluation:' . $eid,
            'targetId' => $subjectId,
        ]);
        return $eid;
    });
    aa_ok(['evaluationId' => (string) $id]);
}

function aa_action_update_evaluation(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $e = aa_eval_row($id);
    if (!$e) {
        aa_fail('Evaluation not found.', null, 404);
    }
    if ((int) $e['author_id'] !== (int) $u['id']) {
        aa_deny();
    }
    if (!aa_can(aa_actor($u, (int) $e['community_id']), 'evaluations.create', ['committeeId' => (int) $e['committee_id']])) {
        aa_deny();
    }
    if (!in_array($e['status'], ['draft', 'revision_requested'], true)) {
        aa_fail('Only drafts and evaluations needing revision can be edited.');
    }
    [$strengths, $improvements, $recommendation] = aa_eval_text($in);
    aa_tx(function () use ($e, $u, $strengths, $improvements, $recommendation) {
        aa_exec(
            'UPDATE evaluations SET strengths = ?, improvements = ?, recommendation = ? WHERE id = ?',
            [$strengths, $improvements, $recommendation, (int) $e['id']]
        );
        aa_eval_history((int) $e['id'], (int) $e['community_id'], (int) $u['id'], 'edited');
        aa_audit('evaluation.edit', [
            'communityId' => (int) $e['community_id'],
            'entity' => 'evaluation:' . $e['id'],
            'targetId' => (int) $e['subject_id'],
        ]);
    });
    aa_ok();
}

function aa_action_submit_evaluation(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $e = aa_eval_row($id);
    if (!$e) {
        aa_fail('Evaluation not found.', null, 404);
    }
    if ((int) $e['author_id'] !== (int) $u['id']) {
        aa_deny();
    }
    if (!aa_can(aa_actor($u, (int) $e['community_id']), 'evaluations.create', ['committeeId' => (int) $e['committee_id']])) {
        aa_deny();
    }
    if (!in_array($e['status'], ['draft', 'revision_requested'], true)) {
        aa_fail('This evaluation was already submitted.');
    }
    aa_tx(function () use ($e, $u) {
        aa_exec('UPDATE evaluations SET status = \'submitted\', review_note = \'\' WHERE id = ?', [(int) $e['id']]);
        aa_eval_history((int) $e['id'], (int) $e['community_id'], (int) $u['id'], 'submitted');
        aa_audit('evaluation.submit', [
            'communityId' => (int) $e['community_id'],
            'entity' => 'evaluation:' . $e['id'],
            'targetId' => (int) $e['subject_id'],
        ]);
    });
    aa_ok();
}

function aa_action_delete_draft(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $e = aa_eval_row($id);
    if (!$e) {
        aa_fail('Evaluation not found.', null, 404);
    }
    if ((int) $e['author_id'] !== (int) $u['id']) {
        aa_deny();
    }
    if ($e['status'] !== 'draft') {
        aa_fail('Only drafts can be deleted.');
    }
    aa_tx(function () use ($e) {
        aa_exec('DELETE FROM evaluations WHERE id = ?', [(int) $e['id']]);
        aa_audit('evaluation.delete_draft', [
            'communityId' => (int) $e['community_id'],
            'entity' => 'evaluation:' . $e['id'],
            'targetId' => (int) $e['subject_id'],
        ]);
    });
    aa_ok();
}

function aa_action_review_evaluation(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $decision = aa_raw_str($in, 'decision');
    $note = aa_str($in, 'note', 0, 500);

    $e = aa_eval_row($id);
    if (!$e) {
        aa_fail('Evaluation not found.', null, 404);
    }
    $communityId = (int) $e['community_id'];
    $committeeId = (int) $e['committee_id'];
    $c = aa_community($communityId);
    if (!$c || $c['status'] !== 'active') {
        aa_fail('This community is not active.');
    }
    $actor = aa_actor($u, $communityId);

    // Was this evaluation written by a Head/Vice Head of an HR committee?
    $hrWritten = (bool) aa_scalar(
        'SELECT COUNT(*) FROM committee_members cm JOIN committees c ON c.id = cm.committee_id
         WHERE cm.community_id = ? AND cm.user_id = ? AND cm.status = \'active\'
           AND cm.position IN (\'head\',\'vice_head\') AND c.is_hr = 1',
        [$communityId, (int) $e['author_id']]
    );
    if ($hrWritten) {
        // Prompt override: an HR-written evaluation is reviewed by a Head /
        // Vice Head of the evaluated member's committee (the committee the
        // evaluation belongs to), never by its author.
        if (!aa_leads($actor, $committeeId)) {
            aa_deny();
        }
    } elseif (!aa_can($actor, 'evaluations.review')) {
        aa_deny();
    }
    if ((int) $e['author_id'] === (int) $u['id']) {
        aa_fail('You cannot review an evaluation you wrote.');
    }
    if ((int) $e['subject_id'] === (int) $u['id']) {
        aa_fail('You cannot review an evaluation about yourself.');
    }
    if ($e['status'] !== 'submitted') {
        aa_fail('This evaluation is not waiting for review.');
    }
    if (!in_array($decision, ['approve', 'revise', 'reject'], true)) {
        aa_fail('Choose approve, request revision or reject.');
    }
    if ($decision !== 'approve' && mb_strlen($note) < 3) {
        aa_fail('Explain your decision (at least 3 characters).', 'note');
    }
    $newStatus = ['approve' => 'approved', 'revise' => 'revision_requested', 'reject' => 'rejected'][$decision];

    aa_tx(function () use ($e, $u, $decision, $newStatus, $note) {
        aa_exec(
            'UPDATE evaluations SET status = ?, reviewer_id = ?, review_note = ? WHERE id = ?',
            [$newStatus, (int) $u['id'], $note, (int) $e['id']]
        );
        aa_eval_history((int) $e['id'], (int) $e['community_id'], (int) $u['id'], $newStatus, $note);
        aa_audit('evaluation.' . $decision, [
            'communityId' => (int) $e['community_id'],
            'entity' => 'evaluation:' . $e['id'],
            'targetId' => (int) $e['subject_id'],
            'detail' => $note,
        ]);
    });
    aa_ok();
}
