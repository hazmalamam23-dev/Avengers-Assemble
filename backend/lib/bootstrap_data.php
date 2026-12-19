<?php
declare(strict_types=1);

/**
 * Build the read snapshot used by the existing vanilla-JS stores.
 *
 * Only what the signed-in person may read is included:
 *  - all public community listings (the Explore page needs them),
 *  - every row of communities they belong to (or all communities for a
 *    Super Admin, whose inspection is read-only),
 *  - their own requests/applications/evaluations,
 *  - task/submission/event/announcement/request/evaluation/audit rows are
 *    narrowed to the caller's role inside each community.
 * Cross-community rows are never included.
 */
function aa_bootstrap_data(?array $me): array
{
    $isSuper = $me !== null && ($me['platform_role'] ?? 'user') === 'super_admin';
    $myId = $me ? (int) $me['id'] : 0;
    $now = aa_now();

    $communities = aa_all('SELECT * FROM communities ORDER BY name');
    $communityIds = array_map(static fn(array $c) => (int) $c['id'], $communities);

    // My memberships in ANY community (needed for switching/Explore state).
    $myMemberships = $myId ? aa_all('SELECT * FROM memberships WHERE user_id = ?', [$myId]) : [];
    $myActiveCommunityIds = [];
    $leaderCommunityIds = [];
    foreach ($myMemberships as $m) {
        if ($m['status'] === 'active') {
            $cid = (int) $m['community_id'];
            $myActiveCommunityIds[] = $cid;
            if (in_array($m['role'], ['president', 'vice_president'], true)) {
                $leaderCommunityIds[] = $cid;
            }
        }
    }
    $myActiveCommunityIds = array_values(array_unique($myActiveCommunityIds));
    $leaderCommunityIds = array_values(array_unique($leaderCommunityIds));
    $visible = $isSuper ? $communityIds : $myActiveCommunityIds;
    $visibleSet = array_flip($visible);
    $leaderSet = array_flip($leaderCommunityIds);

    $inVisible = static function (string $table, string $order = 'id') use ($visible): array {
        if (!count($visible)) {
            return [];
        }
        return aa_all("SELECT * FROM {$table} WHERE community_id IN (" . aa_in($visible) . ") ORDER BY {$order}", $visible);
    };

    // Memberships: my rows everywhere + rows of communities I belong to.
    $memberships = [];
    if ($myId) {
        if (count($visible)) {
            $memberships = aa_all(
                'SELECT * FROM memberships WHERE user_id = ? OR community_id IN (' . aa_in($visible) . ') ORDER BY id',
                array_merge([$myId], $visible)
            );
        } else {
            $memberships = $myMemberships;
        }
    }

    $committees = $inVisible('committees', 'name');
    $committeeMembers = $inVisible('committee_members');

    // My committee seats / led committees / HR communities.
    $myCommitteeIdsByCommunity = [];
    $ledCommitteeIds = [];
    $hrCommunitySet = [];
    $committeeIsHr = [];
    foreach ($committees as $c) {
        $committeeIsHr[(int) $c['id']] = (int) $c['is_hr'] === 1;
    }
    foreach ($committeeMembers as $cm) {
        if ((int) $cm['user_id'] !== $myId || $cm['status'] !== 'active') {
            continue;
        }
        $cid = (int) $cm['community_id'];
        $mid = (int) $cm['committee_id'];
        $myCommitteeIdsByCommunity[$cid][] = $mid;
        if (in_array($cm['position'], ['head', 'vice_head'], true)) {
            $ledCommitteeIds[] = $mid;
            if (!empty($committeeIsHr[$mid])) {
                $hrCommunitySet[$cid] = true;
            }
        }
    }
    $ledSet = array_flip(array_values(array_unique($ledCommitteeIds)));
    $myCommitteeSet = [];
    foreach ($myCommitteeIdsByCommunity as $list) {
        foreach ($list as $mid) {
            $myCommitteeSet[$mid] = true;
        }
    }

    // Active Heads/Vice Heads of each HR committee, keyed by community + user.
    // Used to recognise an "HR-written" evaluation (see visibility below).
    $hrHeadIdsByCommunity = [];
    foreach ($committeeMembers as $cm) {
        if ($cm['status'] !== 'active' || !in_array($cm['position'], ['head', 'vice_head'], true)) {
            continue;
        }
        $mid = (int) $cm['committee_id'];
        if (!empty($committeeIsHr[$mid])) {
            $hrHeadIdsByCommunity[(int) $cm['community_id']][(int) $cm['user_id']] = true;
        }
    }

    // HR Head/Vice Head powers cover evaluations only; they do not see every
    // task, submission, event, registration or announcement in the community.
    $seesAllCommunity = static function (int $cid) use ($isSuper, $leaderSet): bool {
        return $isSuper || isset($leaderSet[$cid]);
    };

    // ---- join requests -------------------------------------------------
    $allJoinRequests = $inVisible('join_requests', 'requested_at DESC');
    $joinRequests = [];
    foreach ($allJoinRequests as $r) {
        $cid = (int) $r['community_id'];
        $mid = (int) $r['committee_id'];
        if ($isSuper || isset($leaderSet[$cid]) || (int) $r['user_id'] === $myId || isset($ledSet[$mid])) {
            $joinRequests[] = $r;
        }
    }
    // My own join requests in communities I already left are still "mine".
    if ($myId && !$isSuper) {
        $have = array_flip(array_map(static fn(array $r) => (int) $r['id'], $joinRequests));
        foreach (aa_all('SELECT * FROM join_requests WHERE user_id = ? ORDER BY requested_at DESC', [$myId]) as $r) {
            if (!isset($have[(int) $r['id']])) {
                $joinRequests[] = $r;
            }
        }
    }

    // ---- position history + nominations --------------------------------
    $allPositions = $inVisible('position_history', 'at');
    $positions = [];
    foreach ($allPositions as $p) {
        $cid = (int) $p['community_id'];
        $mid = $p['committee_id'] === null ? 0 : (int) $p['committee_id'];
        if ($isSuper || isset($leaderSet[$cid]) || (int) $p['member_id'] === $myId || ($mid && isset($ledSet[$mid]))) {
            $positions[] = $p;
        }
    }
    $allNominations = $inVisible('nominations', 'created_at');
    $nominations = [];
    foreach ($allNominations as $n) {
        $cid = (int) $n['community_id'];
        $mid = (int) $n['committee_id'];
        if ($isSuper || isset($leaderSet[$cid]) || isset($ledSet[$mid])) {
            $nominations[] = $n;
        }
    }

    // ---- community requests + applications ------------------------------
    $communityRequests = [];
    if ($myId) {
        foreach (aa_all('SELECT * FROM community_requests ORDER BY requested_at DESC') as $r) {
            $cid = (int) $r['community_id'];
            if ((int) $r['user_id'] === $myId || $isSuper || (isset($visibleSet[$cid]) && isset($leaderSet[$cid]))) {
                $communityRequests[] = $r;
            }
        }
    }
    $applications = [];
    if ($myId) {
        $applications = $isSuper
            ? aa_all('SELECT * FROM community_applications ORDER BY submitted_at DESC')
            : aa_all('SELECT * FROM community_applications WHERE applicant_id = ? ORDER BY submitted_at DESC', [$myId]);
    }

    // ---- users (public profile; email only self / Super Admin) -----------
    // Deleted accounts are anonymised and never included in the snapshot.
    $users = aa_all('SELECT * FROM users WHERE status <> \'deleted\' ORDER BY username');
    $outUsers = [];
    foreach ($users as $u) {
        $uid = (int) $u['id'];
        $outUsers[] = aa_public_user($u, $me !== null && ($uid === $myId || $isSuper));
    }

    // ---- seasons + stages ------------------------------------------------
    $seasons = $inVisible('seasons', 'start_date');
    $stagesBySeason = [];
    if (count($visible)) {
        $stageRows = aa_all('SELECT * FROM season_stages WHERE community_id IN (' . aa_in($visible) . ') ORDER BY stage_no', $visible);
        foreach ($stageRows as $s) {
            $stagesBySeason[(int) $s['season_id']][] = [
                'stone' => $s['stone'],
                'start' => $s['start_date'],
                'end' => $s['end_date'],
            ];
        }
    }
    $outSeasons = array_map(static function (array $s) use ($stagesBySeason): array {
        return [
            'id' => (string) $s['id'],
            'communityId' => (string) $s['community_id'],
            'name' => $s['name'],
            'stages' => $stagesBySeason[(int) $s['id']] ?? [],
            'createdBy' => (string) $s['created_by'],
            'createdAt' => aa_iso($s['created_at']),
        ];
    }, $seasons);

    // ---- tasks + assignees ----------------------------------------------
    $allTasks = $inVisible('tasks', 'created_at');
    $assigneesByTask = [];
    if (count($allTasks)) {
        $taskIds = array_map(static fn(array $t) => (int) $t['id'], $allTasks);
        $rows = aa_all('SELECT * FROM task_assignees WHERE task_id IN (' . aa_in($taskIds) . ')', $taskIds);
        foreach ($rows as $r) {
            $assigneesByTask[(int) $r['task_id']][] = (string) $r['user_id'];
        }
    }
    $tasks = [];
    foreach ($allTasks as $t) {
        $cid = (int) $t['community_id'];
        $mid = (int) $t['committee_id'];
        $assignees = $assigneesByTask[(int) $t['id']] ?? [];
        $allowed = $seesAllCommunity($cid)
            || isset($ledSet[$mid])
            || (isset($myCommitteeSet[$mid]) && (!count($assignees) || in_array((string) $myId, $assignees, true)));
        if ($allowed) {
            $tasks[] = $t;
        }
    }
    $outTasks = array_map(static function (array $t) use ($assigneesByTask): array {
        return [
            'id' => (string) $t['id'],
            'communityId' => (string) $t['community_id'],
            'seasonId' => (string) $t['season_id'],
            'committeeId' => (string) $t['committee_id'],
            'stone' => $t['stone'],
            'title' => $t['title'],
            'description' => $t['description'],
            'dueDate' => $t['due_date'] ?? '',
            'status' => $t['status'],
            'assigneeIds' => $assigneesByTask[(int) $t['id']] ?? [],
            'createdBy' => (string) $t['created_by'],
            'createdAt' => aa_iso($t['created_at']),
        ];
    }, $tasks);

    // ---- submissions -----------------------------------------------------
    $allSubmissions = $inVisible('submissions', 'submitted_at');
    $submissions = [];
    foreach ($allSubmissions as $s) {
        $cid = (int) $s['community_id'];
        $mid = (int) $s['committee_id'];
        if ($seesAllCommunity($cid) || (int) $s['user_id'] === $myId || isset($ledSet[$mid])) {
            $submissions[] = $s;
        }
    }
    $outSubmissions = array_map(static fn(array $s) => [
        'id' => (string) $s['id'],
        'communityId' => (string) $s['community_id'],
        'taskId' => (string) $s['task_id'],
        'committeeId' => (string) $s['committee_id'],
        'userId' => (string) $s['user_id'],
        'content' => $s['content'],
        'status' => $s['status'],
        'feedback' => $s['feedback'],
        'reviewedBy' => $s['reviewed_by'] === null ? null : (string) $s['reviewed_by'],
        'reviewedAt' => aa_iso($s['reviewed_at']),
        'submittedAt' => aa_iso($s['submitted_at']),
    ], $submissions);

    // ---- events + targets + registrations -------------------------------
    $allEvents = $inVisible('events', 'starts_at');
    $eventTargets = [];
    if (count($allEvents)) {
        $ids = array_map(static fn(array $e) => (int) $e['id'], $allEvents);
        foreach (aa_all('SELECT * FROM event_targets WHERE event_id IN (' . aa_in($ids) . ')', $ids) as $r) {
            $eventTargets[(int) $r['event_id']][] = (string) $r['committee_id'];
        }
    }
    $events = [];
    $visibleEventIds = [];
    foreach ($allEvents as $e) {
        $cid = (int) $e['community_id'];
        $targets = $eventTargets[(int) $e['id']] ?? [];
        $targetIds = array_map('intval', $targets);
        $allowed = $seesAllCommunity($cid)
            || !count($targetIds)
            || count(array_intersect($targetIds, array_keys($myCommitteeSet))) > 0
            || count(array_intersect($targetIds, array_keys($ledSet))) > 0;
        if ($allowed) {
            $events[] = $e;
            $visibleEventIds[(int) $e['id']] = true;
        }
    }
    $outEvents = array_map(static function (array $e) use ($eventTargets): array {
        return [
            'id' => (string) $e['id'],
            'communityId' => (string) $e['community_id'],
            'committeeIds' => $eventTargets[(int) $e['id']] ?? [],
            'title' => $e['title'],
            'description' => $e['description'],
            'location' => $e['location'],
            'startsAt' => aa_local_input($e['starts_at']),
            'endsAt' => aa_local_input($e['ends_at']),
            'capacity' => (int) $e['capacity'],
            'status' => $e['status'],
            'createdBy' => (string) $e['created_by'],
            'createdAt' => aa_iso($e['created_at']),
        ];
    }, $events);

    $regs = [];
    foreach ($inVisible('event_registrations', 'at') as $r) {
        if (isset($visibleEventIds[(int) $r['event_id']])) {
            $regs[] = $r;
        }
    }
    $outRegs = array_map(static fn(array $r) => [
        'id' => (string) $r['id'],
        'eventId' => (string) $r['event_id'],
        'communityId' => (string) $r['community_id'],
        'userId' => (string) $r['user_id'],
        'status' => $r['status'],
        'at' => aa_iso($r['at']),
    ], $regs);

    // ---- announcements ---------------------------------------------------
    $allAnnouncements = $inVisible('announcements', 'created_at');
    $annTargets = [];
    if (count($allAnnouncements)) {
        $ids = array_map(static fn(array $a) => (int) $a['id'], $allAnnouncements);
        foreach (aa_all('SELECT * FROM announcement_targets WHERE announcement_id IN (' . aa_in($ids) . ')', $ids) as $r) {
            $annTargets[(int) $r['announcement_id']][] = (string) $r['committee_id'];
        }
    }
    $announcements = [];
    foreach ($allAnnouncements as $a) {
        $cid = (int) $a['community_id'];
        $targets = $annTargets[(int) $a['id']] ?? [];
        $targetIds = array_map('intval', $targets);
        $allowed = $seesAllCommunity($cid)
            || !count($targetIds)
            || count(array_intersect($targetIds, array_keys($myCommitteeSet))) > 0
            || count(array_intersect($targetIds, array_keys($ledSet))) > 0;
        if ($allowed) {
            $announcements[] = $a;
        }
    }
    $outAnnouncements = array_map(static function (array $a) use ($annTargets): array {
        return [
            'id' => (string) $a['id'],
            'communityId' => (string) $a['community_id'],
            'committeeIds' => $annTargets[(int) $a['id']] ?? [],
            'title' => $a['title'],
            'body' => $a['body'],
            'createdBy' => (string) $a['created_by'],
            'createdAt' => aa_iso($a['created_at']),
        ];
    }, $announcements);

    // ---- evaluations -----------------------------------------------------
    // Visible:
    //   - the author: always (own drafts included);
    //   - the evaluated member: every submitted/decided evaluation about them
    //     (prompt override: members can view their own evaluations; never
    //     someone else's draft);
    //   - HR Head/Vice Head: non-draft evaluations NOT written by HR
    //     (those are the ones HR reviews);
    //   - Head/Vice Head of the evaluated member's committee: non-draft
    //     HR-written evaluations (prompt override: HR-written evaluations are
    //     reviewed by the evaluated member's committee Head/Vice Head);
    //   - President/Vice President: approved evaluations only;
    //   - Super Admin: everything, read-only.
    $allEvaluations = $inVisible('evaluations', 'created_at');
    $visibleEvals = [];
    $evalIds = [];
    $fullHistoryEvalIds = [];
    foreach ($allEvaluations as $e) {
        $cid = (int) $e['community_id'];
        $author = (int) $e['author_id'] === $myId;
        $subject = (int) $e['subject_id'] === $myId;
        $hr = isset($hrCommunitySet[$cid]);
        $leader = isset($leaderSet[$cid]);
        $leadsEvalCommittee = isset($ledSet[(int) $e['committee_id']]);
        $hrWritten = isset($hrHeadIdsByCommunity[$cid][(int) $e['author_id']]);
        $notDraft = $e['status'] !== 'draft';
        $allowed = $isSuper
            || $author
            || ($subject && $notDraft)
            || ($hr && !$hrWritten && $notDraft)
            || ($hrWritten && $leadsEvalCommittee && $notDraft)
            || ($leader && $e['status'] === 'approved');
        if ($allowed) {
            $visibleEvals[] = $e;
            $evalIds[] = (int) $e['id'];
            $fullHistoryEvalIds[(int) $e['id']] = true;
        }
    }
    $historyByEval = [];
    if (count($evalIds)) {
        foreach (aa_all('SELECT * FROM evaluation_history WHERE evaluation_id IN (' . aa_in($evalIds) . ') ORDER BY at', $evalIds) as $h) {
            if (!isset($fullHistoryEvalIds[(int) $h['evaluation_id']])) {
                continue;
            }
            $historyByEval[(int) $h['evaluation_id']][] = [
                'at' => aa_iso($h['at']),
                'by' => (string) $h['by_user'],
                'action' => $h['action'],
                'note' => $h['note'],
            ];
        }
    }
    $outEvals = array_map(static function (array $e) use ($historyByEval): array {
        return [
            'id' => (string) $e['id'],
            'communityId' => (string) $e['community_id'],
            'committeeId' => (string) $e['committee_id'],
            'subjectId' => (string) $e['subject_id'],
            'authorId' => (string) $e['author_id'],
            'strengths' => $e['strengths'],
            'improvements' => $e['improvements'],
            'recommendation' => $e['recommendation'],
            'status' => $e['status'],
            'reviewerId' => $e['reviewer_id'] === null ? null : (string) $e['reviewer_id'],
            'reviewNote' => $e['review_note'],
            'history' => $historyByEval[(int) $e['id']] ?? [],
            'createdAt' => aa_iso($e['created_at']),
        ];
    }, $visibleEvals);

    // ---- audit -----------------------------------------------------------
    $auditRows = [];
    if ($isSuper) {
        $auditRows = aa_all('SELECT * FROM audit_log ORDER BY at DESC, id DESC LIMIT 2000');
    } elseif (count($leaderCommunityIds)) {
        $auditRows = aa_all('SELECT * FROM audit_log WHERE community_id IN (' . aa_in($leaderCommunityIds) . ') ORDER BY at DESC, id DESC LIMIT 2000', $leaderCommunityIds);
    }
    $outAudit = array_map(static fn(array $a) => [
        'id' => (string) $a['id'],
        'at' => aa_iso($a['at']),
        'actorId' => $a['actor_id'] === null ? null : (string) $a['actor_id'],
        'action' => $a['action'],
        'communityId' => $a['community_id'] === null ? null : (string) $a['community_id'],
        'entity' => $a['entity'],
        'targetId' => $a['target_id'] === null ? null : (string) $a['target_id'],
        'detail' => $a['detail'],
        'changes' => $a['changes'] === null ? null : json_decode($a['changes'], true),
    ], $auditRows);

    return [
        'me' => $me ? aa_self_user($me) : null,
        'accountCount' => (int) aa_scalar('SELECT COUNT(*) FROM users WHERE status <> \'deleted\''),
        'data' => [
            'users' => $outUsers,
            'communities' => array_map(static fn(array $c) => [
                'id' => (string) $c['id'],
                'name' => $c['name'],
                'slug' => aa_slug($c['name']),
                'description' => $c['description'],
                'category' => $c['category'] ?? 'Other',
                'status' => $c['status'],
                'createdBy' => (string) $c['created_by'],
                'createdAt' => aa_iso($c['created_at']),
            ], $communities),
            'memberships' => array_map(static fn(array $m) => [
                'id' => (string) $m['id'],
                'userId' => (string) $m['user_id'],
                'communityId' => (string) $m['community_id'],
                'role' => $m['role'],
                'status' => $m['status'],
                'joinedAt' => aa_iso($m['joined_at']),
            ], $memberships),
            'committees' => array_map(static fn(array $c) => [
                'id' => (string) $c['id'],
                'communityId' => (string) $c['community_id'],
                'name' => $c['name'],
                'description' => $c['description'],
                'isHR' => (bool) $c['is_hr'],
                'createdAt' => aa_iso($c['created_at']),
            ], $committees),
            'committee_members' => array_map(static fn(array $r) => [
                'id' => (string) $r['id'],
                'communityId' => (string) $r['community_id'],
                'committeeId' => (string) $r['committee_id'],
                'userId' => (string) $r['user_id'],
                'position' => $r['position'],
                'status' => $r['status'],
                'joinedAt' => aa_iso($r['joined_at']),
            ], $committeeMembers),
            'join_requests' => array_map(static fn(array $r) => [
                'id' => (string) $r['id'],
                'communityId' => (string) $r['community_id'],
                'committeeId' => (string) $r['committee_id'],
                'userId' => (string) $r['user_id'],
                'status' => $r['status'],
                'requestedAt' => aa_iso($r['requested_at']),
                'headApproval' => $r['head_by'] === null ? null : ['by' => (string) $r['head_by'], 'at' => aa_iso($r['head_at'])],
                'finalApproval' => $r['final_by'] === null ? null : ['by' => (string) $r['final_by'], 'at' => aa_iso($r['final_at'])],
                'rejection' => $r['rejected_by'] === null ? null : [
                    'by' => (string) $r['rejected_by'],
                    'at' => aa_iso($r['rejected_at']),
                    'stage' => $r['rejected_stage'],
                    'reason' => $r['rejection_reason'],
                ],
            ], $joinRequests),
            'positions' => array_map(static fn(array $p) => [
                'id' => (string) $p['id'],
                'communityId' => (string) $p['community_id'],
                'committeeId' => $p['committee_id'] === null ? null : (string) $p['committee_id'],
                'memberId' => (string) $p['member_id'],
                'previous' => $p['previous'],
                'next' => $p['next'],
                'decidedBy' => $p['decided_by'] === null ? null : (string) $p['decided_by'],
                'reason' => $p['reason'],
                'nominationId' => $p['nomination_id'] === null ? null : (string) $p['nomination_id'],
                'at' => aa_iso($p['at']),
            ], $positions),
            'nominations' => array_map(static fn(array $n) => [
                'id' => (string) $n['id'],
                'communityId' => (string) $n['community_id'],
                'committeeId' => (string) $n['committee_id'],
                'nomineeId' => (string) $n['nominee_id'],
                'nominatedBy' => (string) $n['nominated_by'],
                'position' => $n['position'],
                'reason' => $n['reason'],
                'status' => $n['status'],
                'decidedBy' => $n['decided_by'] === null ? null : (string) $n['decided_by'],
                'decidedAt' => aa_iso($n['decided_at']),
                'decisionReason' => $n['decision_reason'],
                'createdAt' => aa_iso($n['created_at']),
            ], $nominations),
            'community_requests' => array_map(static fn(array $r) => [
                'id' => (string) $r['id'],
                'communityId' => (string) $r['community_id'],
                'userId' => (string) $r['user_id'],
                'status' => $r['status'],
                'requestedAt' => aa_iso($r['requested_at']),
                'decidedBy' => $r['decided_by'] === null ? null : (string) $r['decided_by'],
                'decidedAt' => aa_iso($r['decided_at']),
                'reason' => $r['reason'],
            ], $communityRequests),
            'community_applications' => array_map(static fn(array $a) => [
                'id' => (string) $a['id'],
                'applicantId' => (string) $a['applicant_id'],
                'name' => $a['name'],
                'description' => $a['description'],
                'category' => $a['category'],
                'purpose' => $a['purpose'],
                'status' => $a['status'],
                'submittedAt' => aa_iso($a['submitted_at']),
                'decidedBy' => $a['decided_by'] === null ? null : (string) $a['decided_by'],
                'decidedAt' => aa_iso($a['decided_at']),
                'decisionReason' => $a['decision_reason'],
                'communityId' => $a['community_id'] === null ? null : (string) $a['community_id'],
            ], $applications),
            'seasons' => $outSeasons,
            'tasks' => $outTasks,
            'submissions' => $outSubmissions,
            'events' => $outEvents,
            'event_regs' => $outRegs,
            'announcements' => $outAnnouncements,
            'evaluations' => $outEvals,
            'audit' => $outAudit,
        ],
    ];
}

function aa_slug(string $s): string
{
    $s = strtolower(trim($s));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
    return trim($s, '-');
}
