<?php
declare(strict_types=1);

/**
 * Server-side permission engine. This is the authoritative copy of
 * js/permissions.js; the browser copy only decides what to display.
 *
 * Actor shape:
 *   ['user'=>row, 'community'=>row|null, 'membership'=>row|null,
 *    'positions'=>[['committeeId'=>int,'position'=>string,'isHR'=>bool,'committeeName'=>string]]]
 */

function aa_community(int $id): ?array
{
    return aa_one('SELECT * FROM communities WHERE id = ?', [$id]);
}

function aa_membership(int $userId, int $communityId): ?array
{
    return aa_one('SELECT * FROM memberships WHERE user_id = ? AND community_id = ?', [$userId, $communityId]);
}

function aa_committee_row(int $id): ?array
{
    return aa_one('SELECT * FROM committees WHERE id = ?', [$id]);
}

function aa_committee_positions(int $userId, int $communityId): array
{
    $rows = aa_all(
        'SELECT cm.committee_id, cm.position, c.name, c.is_hr
         FROM committee_members cm
         JOIN committees c ON c.id = cm.committee_id AND c.community_id = cm.community_id
         WHERE cm.user_id = ? AND cm.community_id = ? AND cm.status = \'active\'',
        [$userId, $communityId]
    );
    return array_map(static fn(array $r) => [
        'committeeId' => (int) $r['committee_id'],
        'position' => $r['position'],
        'isHR' => (bool) $r['is_hr'],
        'committeeName' => $r['name'],
    ], $rows);
}

function aa_actor(array $user, ?int $communityId): array
{
    $community = $communityId ? aa_community($communityId) : null;
    $membership = ($communityId && $community) ? aa_membership((int) $user['id'], $communityId) : null;
    $positions = [];
    if ($community && $membership && $membership['status'] === 'active') {
        $positions = aa_committee_positions((int) $user['id'], $communityId);
    }
    return [
        'user' => $user,
        'community' => $community,
        'membership' => $membership,
        'positions' => $positions,
    ];
}

function aa_is_super(array $a): bool
{
    return ($a['user']['platform_role'] ?? 'user') === 'super_admin'
        && ($a['user']['status'] ?? '') === 'active';
}

function aa_active_membership(array $a): ?array
{
    $m = $a['membership'] ?? null;
    if (!$m || ($m['status'] ?? '') !== 'active') {
        return null;
    }
    return $m;
}

function aa_is_president(array $a): bool
{
    $m = aa_active_membership($a);
    return $m !== null && $m['role'] === 'president';
}

function aa_is_vp(array $a): bool
{
    $m = aa_active_membership($a);
    return $m !== null && $m['role'] === 'vice_president';
}

function aa_is_leader(array $a): bool
{
    return aa_is_president($a) || aa_is_vp($a);
}

function aa_is_member(array $a): bool
{
    return aa_active_membership($a) !== null;
}

function aa_heads(array $a): array
{
    return array_values(array_filter($a['positions'] ?? [], static fn(array $p) => in_array($p['position'], ['head', 'vice_head'], true)));
}

function aa_leads(array $a, ?int $committeeId = null): bool
{
    if (!aa_is_member($a)) {
        return false;
    }
    foreach (aa_heads($a) as $p) {
        if ($committeeId === null || $p['committeeId'] === $committeeId) {
            return true;
        }
    }
    return false;
}

function aa_is_hr(array $a): bool
{
    if (!aa_is_member($a)) {
        return false;
    }
    foreach (aa_heads($a) as $p) {
        if ($p['isHR']) {
            return true;
        }
    }
    return false;
}

function aa_led_ids(array $a): array
{
    return aa_is_member($a) ? array_map(static fn(array $p) => $p['committeeId'], aa_heads($a)) : [];
}

function aa_targets_allowed(array $a, ?array $scope): bool
{
    if (aa_is_leader($a)) {
        return true;
    }
    $led = aa_led_ids($a);
    if ($scope === null || !isset($scope['committeeIds'])) {
        return count($led) > 0;
    }
    if (!count($scope['committeeIds'])) {
        return false; // whole-community targets are leaders only
    }
    foreach ($scope['committeeIds'] as $id) {
        if (!in_array((int) $id, $led, true)) {
            return false;
        }
    }
    return true;
}

function aa_can(array $a, string $perm, ?array $scope = null): bool
{
    if (($a['user']['status'] ?? '') !== 'active') {
        return false;
    }
    $platform = str_starts_with($perm, 'platform.');
    $community = $a['community'] ?? null;
    if (!$platform && $community && ($community['status'] ?? '') !== 'active' && $perm !== 'community.view') {
        return false;
    }
    switch ($perm) {
        // platform
        case 'platform.view':
        case 'platform.communities.manage':
        case 'platform.president.assign':
        case 'platform.users.manage':
        case 'platform.admins.manage':
        case 'platform.audit.view':
        case 'platform.applications.review':
        case 'platform.inspect':
            return aa_is_super($a);

        // everyone in the community
        case 'community.view':
        case 'committees.view':
        case 'members.view':
        case 'seasons.view':
        case 'tasks.view':
        case 'submissions.submit':
        case 'events.view':
        case 'events.register':
        case 'announcements.view':
        case 'analytics.self':
            return aa_is_member($a);

        // Executive Board
        case 'community.settings.edit':
        case 'committees.manage':
        case 'members.remove':
        case 'community.requests.review':
        case 'joinrequests.final_review':
        case 'positions.manage':
        case 'nominations.decide':
        case 'seasons.manage':
        case 'audit.community':
            return aa_is_leader($a);

        // President only
        case 'community.delete':
        case 'community.leadership.transfer':
        case 'community.vp.assign':
            return aa_is_president($a);

        // committee scope
        case 'committee.members.remove':
            return aa_is_leader($a) || aa_leads($a, isset($scope['committeeId']) ? (int) $scope['committeeId'] : null);
        case 'joinrequests.head_review':
        case 'nominations.create':
        case 'submissions.review':
        case 'evaluations.create':
            return aa_leads($a, isset($scope['committeeId']) ? (int) $scope['committeeId'] : null);
        case 'tasks.manage':
            return aa_is_leader($a) || aa_leads($a, isset($scope['committeeId']) ? (int) $scope['committeeId'] : null);
        case 'events.manage':
        case 'announcements.publish':
            return aa_is_member($a) && aa_targets_allowed($a, $scope);

        // HR
        case 'evaluations.review':
            return aa_is_hr($a);
        case 'evaluations.view_approved':
            return aa_is_leader($a) || aa_is_hr($a);
        case 'analytics.community':
            return aa_is_leader($a) || aa_is_hr($a);
        case 'analytics.committee':
            return aa_is_leader($a) || aa_is_hr($a)
                || aa_leads($a, isset($scope['committeeId']) ? (int) $scope['committeeId'] : null);

        // menu pseudo-permissions
        case 'analytics.any':
            return aa_is_member($a);
        case 'evaluations.any':
            return count(aa_heads($a)) > 0 || aa_is_hr($a) || aa_is_leader($a);
        case 'appointments.any':
            return aa_is_leader($a) || count(aa_heads($a)) > 0;
    }
    return false;
}

function aa_require_perm(array $a, string $perm, ?array $scope = null): void
{
    if (!aa_can($a, $perm, $scope)) {
        aa_deny();
    }
}

function aa_is_active_committee_member(int $userId, int $committeeId): bool
{
    return (bool) aa_scalar(
        'SELECT COUNT(*) FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\'',
        [$committeeId, $userId]
    );
}

function aa_is_plain_committee_member(int $userId, int $committeeId): bool
{
    return (bool) aa_scalar(
        'SELECT COUNT(*) FROM committee_members WHERE committee_id = ? AND user_id = ? AND status = \'active\' AND position = \'member\'',
        [$committeeId, $userId]
    );
}

function aa_active_committee_count(int $userId, int $communityId): int
{
    return (int) aa_scalar(
        'SELECT COUNT(*) FROM committee_members WHERE user_id = ? AND community_id = ? AND status = \'active\'',
        [$userId, $communityId]
    );
}

function aa_is_leader_of_community(int $userId, int $communityId): bool
{
    $role = aa_scalar(
        'SELECT role FROM memberships WHERE user_id = ? AND community_id = ? AND status = \'active\'',
        [$userId, $communityId]
    );
    return in_array($role, ['president', 'vice_president'], true);
}

function aa_is_hr_reviewer(int $userId, int $communityId): bool
{
    return (bool) aa_scalar(
        'SELECT COUNT(*) FROM committee_members cm JOIN committees c ON c.id = cm.committee_id
         WHERE cm.user_id = ? AND cm.community_id = ? AND cm.status = \'active\'
           AND cm.position IN (\'head\',\'vice_head\') AND c.is_hr = 1',
        [$userId, $communityId]
    );
}
