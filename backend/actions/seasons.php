<?php
declare(strict_types=1);

const AA_STONES = [
    ['id' => 'power', 'stage' => 1, 'name' => 'Power'],
    ['id' => 'space', 'stage' => 2, 'name' => 'Space'],
    ['id' => 'reality', 'stage' => 3, 'name' => 'Reality'],
    ['id' => 'soul', 'stage' => 4, 'name' => 'Soul'],
    ['id' => 'mind', 'stage' => 5, 'name' => 'Mind'],
    ['id' => 'time', 'stage' => 6, 'name' => 'Time'],
];

/** Validate and normalise the six scheduled stages. Returns [[stone,start,end],...]. */
function aa_validate_stages(mixed $stages): array
{
    if (!is_array($stages) || count($stages) !== 6) {
        aa_fail('A season needs exactly six stages.', 'stages');
    }
    $out = [];
    $prevEnd = null;
    for ($i = 0; $i < 6; $i++) {
        $g = $stages[$i] ?? null;
        $stone = AA_STONES[$i];
        if (!is_array($g)) {
            aa_fail($stone['name'] . ': choose a start and end date.', 'stages');
        }
        $start = (string) ($g['start'] ?? '');
        $end = (string) ($g['end'] ?? '');
        if (!aa_is_date($start) || !aa_is_date($end)) {
            aa_fail($stone['name'] . ': choose a start and end date.', 'stages');
        }
        if ($end < $start) {
            aa_fail($stone['name'] . ': the end date is before the start date.', 'stages');
        }
        if ($prevEnd !== null && $start <= $prevEnd) {
            aa_fail($stone['name'] . ' must start after the previous stage ends (' . $prevEnd . ').', 'stages');
        }
        $prevEnd = $end;
        $out[] = [$stone['id'], $start, $end];
    }
    return $out;
}

function aa_season_name_ok(string $name): string
{
    $n = trim($name);
    if (mb_strlen($n) < 3 || mb_strlen($n) > 40) {
        aa_fail('Season name must be 3-40 characters.', 'name');
    }
    return $n;
}

function aa_seasons_overlap(int $communityId, string $start, string $end, ?int $exceptId): bool
{
    // Two ranges overlap unless one ends before the other starts.
    // Disjoint = existing.start_date > new.end OR existing.end_date < new.start.
    $sql = 'SELECT COUNT(*) FROM seasons WHERE community_id = ? AND id <> ? AND NOT (start_date > ? OR end_date < ?)';
    return (int) aa_scalar($sql, [$communityId, $exceptId ?? 0, $end, $start]) > 0;
}

function aa_action_create_season(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $communityId = aa_int($in, 'communityId', 1);
    $c = aa_community($communityId);
    if (!$c || $c['status'] !== 'active') {
        aa_fail('Community not found or not active.');
    }
    aa_require_perm(aa_actor($u, $communityId), 'seasons.manage');
    $name = aa_season_name_ok(aa_str($in, 'name', 3, 40));
    $stages = aa_validate_stages($in['stages'] ?? null);
    if (aa_scalar('SELECT COUNT(*) FROM seasons WHERE community_id = ? AND LOWER(name) = LOWER(?)', [$communityId, $name])) {
        aa_fail('A season with this name already exists.', 'name');
    }
    if (aa_seasons_overlap($communityId, $stages[0][1], $stages[5][2], null)) {
        aa_fail('These dates overlap another season.', 'stages');
    }
    $seasonId = aa_tx(function () use ($u, $communityId, $name, $stages) {
        aa_exec(
            'INSERT INTO seasons (community_id, name, start_date, end_date, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$communityId, $name, $stages[0][1], $stages[5][2], (int) $u['id'], aa_now()]
        );
        $sid = (int) aa_db()->lastInsertId();
        foreach ($stages as $i => $s) {
            aa_exec(
                'INSERT INTO season_stages (season_id, community_id, stone, stage_no, start_date, end_date) VALUES (?, ?, ?, ?, ?, ?)',
                [$sid, $communityId, $s[0], $i + 1, $s[1], $s[2]]
            );
        }
        aa_audit('season.create', ['communityId' => $communityId, 'entity' => 'season:' . $sid, 'detail' => $name]);
        return $sid;
    });
    aa_ok(['seasonId' => (string) $seasonId]);
}

function aa_action_update_season(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $s = aa_one('SELECT * FROM seasons WHERE id = ?', [$id]);
    if (!$s) {
        aa_fail('Season not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $s['community_id']), 'seasons.manage');
    $name = aa_season_name_ok(aa_str($in, 'name', 3, 40));
    $stages = aa_validate_stages($in['stages'] ?? null);
    if (aa_scalar('SELECT COUNT(*) FROM seasons WHERE community_id = ? AND LOWER(name) = LOWER(?) AND id <> ?', [(int) $s['community_id'], $name, $id])) {
        aa_fail('A season with this name already exists.', 'name');
    }
    if (aa_seasons_overlap((int) $s['community_id'], $stages[0][1], $stages[5][2], $id)) {
        aa_fail('These dates overlap another season.', 'stages');
    }
    aa_tx(function () use ($id, $s, $name, $stages) {
        aa_exec('UPDATE seasons SET name = ?, start_date = ?, end_date = ? WHERE id = ?', [$name, $stages[0][1], $stages[5][2], $id]);
        foreach ($stages as $i => $st) {
            aa_exec(
                'UPDATE season_stages SET start_date = ?, end_date = ? WHERE season_id = ? AND stone = ?',
                [$st[1], $st[2], $id, $st[0]]
            );
        }
        aa_audit('season.update', ['communityId' => (int) $s['community_id'], 'entity' => 'season:' . $id, 'detail' => $name]);
    });
    aa_ok();
}

function aa_action_delete_season(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $s = aa_one('SELECT * FROM seasons WHERE id = ?', [$id]);
    if (!$s) {
        aa_fail('Season not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $s['community_id']), 'seasons.manage');
    if (aa_scalar('SELECT COUNT(*) FROM tasks WHERE season_id = ?', [$id])) {
        aa_fail('This season has tasks. Delete or move them first.');
    }
    aa_tx(function () use ($id, $s) {
        aa_exec('DELETE FROM seasons WHERE id = ?', [$id]);
        aa_audit('season.delete', ['communityId' => (int) $s['community_id'], 'entity' => 'season:' . $id, 'detail' => $s['name']]);
    });
    aa_ok();
}
