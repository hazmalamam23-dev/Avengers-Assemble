<?php
declare(strict_types=1);

function aa_clean_targets(int $communityId, mixed $ids): array
{
    if (!is_array($ids)) {
        $ids = [];
    }
    $valid = array_map(static fn(array $r) => (int) $r['id'], aa_all('SELECT id FROM committees WHERE community_id = ?', [$communityId]));
    $out = [];
    foreach ($ids as $raw) {
        if (!is_scalar($raw) || !preg_match('/^\d+$/', (string) $raw)) {
            aa_fail('Unknown committee selected.', 'committeeIds');
        }
        $id = (int) $raw;
        if (!in_array($id, $valid, true)) {
            aa_fail('Unknown committee selected.', 'committeeIds');
        }
        if (!in_array($id, $out, true)) {
            $out[] = $id;
        }
    }
    return $out;
}

function aa_event_target_ids(int $eventId): array
{
    return array_map(static fn(array $r) => (int) $r['committee_id'], aa_all('SELECT committee_id FROM event_targets WHERE event_id = ?', [$eventId]));
}

function aa_announcement_target_ids(int $id): array
{
    return array_map(static fn(array $r) => (int) $r['committee_id'], aa_all('SELECT committee_id FROM announcement_targets WHERE announcement_id = ?', [$id]));
}

function aa_event_visible(array $event, array $actor): bool
{
    if (aa_is_leader($actor) || aa_is_super($actor)) {
        return true;
    }
    $targets = aa_event_target_ids((int) $event['id']);
    if (!count($targets)) {
        return true;
    }
    $mine = array_map(static fn(array $p) => $p['committeeId'], $actor['positions'] ?? []);
    return count(array_intersect($targets, $mine)) > 0;
}

function aa_parse_local_dt(string $v): ?string
{
    if ($v === '') {
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $v, aa_tz());
    if ($d === false) {
        $d = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $v, aa_tz());
    }
    if ($d === false) {
        aa_fail('Choose a valid start date and time.', 'startsAt');
    }
    return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function aa_event_check(array $in, bool $partial = false): array
{
    $title = aa_str($in, 'title', 3, 80);
    $description = aa_str($in, 'description', 0, 600);
    $location = aa_str($in, 'location', 0, 80);
    $starts = aa_str($in, 'startsAt', 1, 30);
    $ends = aa_str($in, 'endsAt', 0, 30);
    $startUtc = aa_parse_local_dt($starts);
    if ($startUtc === null) {
        aa_fail('Choose a start date and time.', 'startsAt');
    }
    $endUtc = $ends === '' ? null : aa_parse_local_dt($ends);
    if ($endUtc !== null && $endUtc < $startUtc) {
        aa_fail('The end must be after the start.', 'endsAt');
    }
    $capRaw = $in['capacity'] ?? 0;
    if ($capRaw === '' || $capRaw === null) {
        $capRaw = 0;
    }
    if (!is_numeric($capRaw) || (float) $capRaw != (int) $capRaw) {
        aa_fail('Capacity must be a whole number (0 = unlimited).', 'capacity');
    }
    $cap = (int) $capRaw;
    if ($cap < 0 || $cap > 10000) {
        aa_fail('Capacity must be a whole number (0 = unlimited).', 'capacity');
    }
    return [$title, $description, $location, $startUtc, $endUtc, $cap];
}

function aa_action_create_event(): never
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
    $ids = aa_clean_targets($communityId, $in['committeeIds'] ?? []);
    aa_require_perm(aa_actor($u, $communityId), 'events.manage', ['committeeIds' => $ids]);
    [$title, $description, $location, $startUtc, $endUtc, $cap] = aa_event_check($in);
    $id = aa_tx(function () use ($u, $communityId, $ids, $title, $description, $location, $startUtc, $endUtc, $cap) {
        aa_exec(
            'INSERT INTO events (community_id, title, description, location, starts_at, ends_at, capacity, status, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, \'scheduled\', ?, ?)',
            [$communityId, $title, $description, $location, $startUtc, $endUtc, $cap, (int) $u['id'], aa_now()]
        );
        $eid = (int) aa_db()->lastInsertId();
        foreach ($ids as $cid) {
            aa_exec('INSERT INTO event_targets (event_id, committee_id, community_id) VALUES (?, ?, ?)', [$eid, $cid, $communityId]);
        }
        aa_audit('event.create', ['communityId' => $communityId, 'entity' => 'event:' . $eid, 'detail' => $title]);
        return $eid;
    });
    aa_ok(['eventId' => (string) $id]);
}

function aa_action_update_event(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $e = aa_one('SELECT * FROM events WHERE id = ?', [$id]);
    if (!$e) {
        aa_fail('Event not found.', null, 404);
    }
    $oldIds = aa_event_target_ids($id);
    aa_require_perm(aa_actor($u, (int) $e['community_id']), 'events.manage', ['committeeIds' => $oldIds]);
    $ids = array_key_exists('committeeIds', $in) ? aa_clean_targets((int) $e['community_id'], $in['committeeIds']) : $oldIds;
    aa_require_perm(aa_actor($u, (int) $e['community_id']), 'events.manage', ['committeeIds' => $ids]);
    $merged = array_merge([
        'title' => $e['title'],
        'description' => $e['description'],
        'location' => $e['location'],
        'startsAt' => aa_local_input($e['starts_at']),
        'endsAt' => aa_local_input($e['ends_at']),
        'capacity' => (int) $e['capacity'],
    ], $in);
    [$title, $description, $location, $startUtc, $endUtc, $cap] = aa_event_check($merged);
    $regs = (int) aa_scalar('SELECT COUNT(*) FROM event_registrations WHERE event_id = ? AND status <> \'cancelled\'', [$id]);
    if ($cap && $cap < $regs) {
        aa_fail('Capacity cannot be lower than the ' . $regs . ' people already registered.', 'capacity');
    }
    aa_tx(function () use ($id, $e, $ids, $title, $description, $location, $startUtc, $endUtc, $cap) {
        aa_exec(
            'UPDATE events SET title = ?, description = ?, location = ?, starts_at = ?, ends_at = ?, capacity = ? WHERE id = ?',
            [$title, $description, $location, $startUtc, $endUtc, $cap, $id]
        );
        aa_exec('DELETE FROM event_targets WHERE event_id = ?', [$id]);
        foreach ($ids as $cid) {
            aa_exec('INSERT INTO event_targets (event_id, committee_id, community_id) VALUES (?, ?, ?)', [$id, $cid, (int) $e['community_id']]);
        }
        aa_audit('event.update', ['communityId' => (int) $e['community_id'], 'entity' => 'event:' . $id, 'detail' => $title]);
    });
    aa_ok();
}

function aa_action_set_event_status(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $status = aa_raw_str($in, 'status');
    $e = aa_one('SELECT * FROM events WHERE id = ?', [$id]);
    if (!$e || !in_array($status, ['scheduled', 'cancelled'], true)) {
        aa_fail('Event not found.');
    }
    aa_require_perm(aa_actor($u, (int) $e['community_id']), 'events.manage', ['committeeIds' => aa_event_target_ids($id)]);
    aa_tx(function () use ($status, $id, $e) {
        aa_exec('UPDATE events SET status = ? WHERE id = ?', [$status, $id]);
        aa_audit('event.' . ($status === 'cancelled' ? 'cancel' : 'restore'), ['communityId' => (int) $e['community_id'], 'entity' => 'event:' . $id, 'detail' => $e['title']]);
    });
    aa_ok();
}

function aa_action_delete_event(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $e = aa_one('SELECT * FROM events WHERE id = ?', [$id]);
    if (!$e) {
        aa_fail('Event not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $e['community_id']), 'events.manage', ['committeeIds' => aa_event_target_ids($id)]);
    aa_tx(function () use ($id, $e) {
        aa_exec('DELETE FROM events WHERE id = ?', [$id]);
        aa_audit('event.delete', ['communityId' => (int) $e['community_id'], 'entity' => 'event:' . $id, 'detail' => $e['title']]);
    });
    aa_ok();
}

function aa_action_register_event(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $eventId = aa_int($in, 'eventId', 1);
    $uid = (int) $u['id'];
    aa_tx(function () use ($eventId, $u, $uid) {
        $e = aa_one('SELECT * FROM events WHERE id = ? FOR UPDATE', [$eventId]);
        if (!$e) {
            aa_fail('Event not found.', null, 404);
        }
        $c = aa_community((int) $e['community_id']);
        if (!$c || $c['status'] !== 'active') {
            aa_fail('This community is not active.');
        }
        $actor = aa_actor($u, (int) $e['community_id']);
        aa_require_perm($actor, 'events.register');
        if (!aa_event_visible($e, $actor)) {
            aa_deny();
        }
        if ($e['status'] !== 'scheduled') {
            aa_fail('This event was cancelled.');
        }
        $endRef = $e['ends_at'] ?? $e['starts_at'];
        if ($endRef < aa_now()) {
            aa_fail('This event is over.');
        }
        $existing = aa_one('SELECT * FROM event_registrations WHERE event_id = ? AND user_id = ? FOR UPDATE', [$eventId, $uid]);
        if ($existing && $existing['status'] !== 'cancelled') {
            aa_fail('You are already registered.');
        }
        if ((int) $e['capacity'] > 0) {
            $count = (int) aa_scalar('SELECT COUNT(*) FROM event_registrations WHERE event_id = ? AND status <> \'cancelled\'', [$eventId]);
            if ($count >= (int) $e['capacity']) {
                aa_fail('This event is full.');
            }
        }
        if ($existing) {
            aa_exec('UPDATE event_registrations SET status = \'registered\', at = ? WHERE id = ?', [aa_now(), (int) $existing['id']]);
        } else {
            aa_exec(
                'INSERT INTO event_registrations (event_id, community_id, user_id, status, at) VALUES (?, ?, ?, \'registered\', ?)',
                [$eventId, (int) $e['community_id'], $uid, aa_now()]
            );
        }
        aa_audit('event.register', ['communityId' => (int) $e['community_id'], 'entity' => 'event:' . $eventId, 'detail' => $e['title']]);
    });
    aa_ok();
}

function aa_action_unregister_event(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $eventId = aa_int($in, 'eventId', 1);
    $r = aa_one('SELECT * FROM event_registrations WHERE event_id = ? AND user_id = ? AND status = \'registered\'', [$eventId, (int) $u['id']]);
    if (!$r) {
        aa_fail('You are not registered for this event.');
    }
    aa_tx(function () use ($r, $eventId) {
        aa_exec('UPDATE event_registrations SET status = \'cancelled\' WHERE id = ? AND status = \'registered\'', [(int) $r['id']]);
        aa_audit('event.unregister', ['communityId' => (int) $r['community_id'], 'entity' => 'event:' . $eventId]);
    });
    aa_ok();
}

function aa_action_mark_attendance(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $regId = aa_int($in, 'registrationId', 1);
    $attRaw = $in['attended'] ?? null;
    if (!in_array($attRaw, [true, false, 1, 0, '1', '0', 'true', 'false'], true)) {
        aa_fail('Attended must be true or false.', 'attended');
    }
    $attended = aa_bool($in, 'attended');
    $r = aa_one('SELECT * FROM event_registrations WHERE id = ?', [$regId]);
    if (!$r) {
        aa_fail('Registration not found.', null, 404);
    }
    $e = aa_one('SELECT * FROM events WHERE id = ?', [(int) $r['event_id']]);
    if (!$e) {
        aa_fail('Event not found.');
    }
    aa_require_perm(aa_actor($u, (int) $e['community_id']), 'events.manage', ['committeeIds' => aa_event_target_ids((int) $e['id'])]);
    if ($e['status'] === 'cancelled') {
        aa_fail('This event was cancelled.');
    }
    if ($r['status'] === 'cancelled') {
        aa_fail('This registration was cancelled.');
    }
    if ($e['starts_at'] > aa_now()) {
        aa_fail('Attendance can be marked once the event has started.');
    }
    aa_tx(function () use ($attended, $regId, $e, $r) {
        aa_exec('UPDATE event_registrations SET status = ? WHERE id = ?', [$attended ? 'attended' : 'registered', $regId]);
        aa_audit('event.attendance', [
            'communityId' => (int) $e['community_id'],
            'entity' => 'event:' . $e['id'],
            'targetId' => (int) $r['user_id'],
            'detail' => $attended ? 'attended' : 'cleared',
        ]);
    });
    aa_ok();
}

function aa_action_publish_announcement(): never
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
    $ids = aa_clean_targets($communityId, $in['committeeIds'] ?? []);
    aa_require_perm(aa_actor($u, $communityId), 'announcements.publish', ['committeeIds' => $ids]);
    $title = aa_str($in, 'title', 3, 80);
    $body = aa_str($in, 'body', 3, 2000);
    $id = aa_tx(function () use ($u, $communityId, $ids, $title, $body) {
        aa_exec(
            'INSERT INTO announcements (community_id, title, body, created_by, created_at) VALUES (?, ?, ?, ?, ?)',
            [$communityId, $title, $body, (int) $u['id'], aa_now()]
        );
        $aid = (int) aa_db()->lastInsertId();
        foreach ($ids as $cid) {
            aa_exec('INSERT INTO announcement_targets (announcement_id, committee_id, community_id) VALUES (?, ?, ?)', [$aid, $cid, $communityId]);
        }
        aa_audit('announcement.publish', ['communityId' => $communityId, 'entity' => 'announcement:' . $aid, 'detail' => $title]);
        return $aid;
    });
    aa_ok(['announcementId' => (string) $id]);
}

function aa_action_update_announcement(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $a = aa_one('SELECT * FROM announcements WHERE id = ?', [$id]);
    if (!$a) {
        aa_fail('Announcement not found.', null, 404);
    }
    $oldIds = aa_announcement_target_ids($id);
    aa_require_perm(aa_actor($u, (int) $a['community_id']), 'announcements.publish', ['committeeIds' => $oldIds]);
    $ids = array_key_exists('committeeIds', $in) ? aa_clean_targets((int) $a['community_id'], $in['committeeIds']) : $oldIds;
    aa_require_perm(aa_actor($u, (int) $a['community_id']), 'announcements.publish', ['committeeIds' => $ids]);
    $title = aa_str($in, 'title', 3, 80);
    $body = aa_str($in, 'body', 3, 2000);
    aa_tx(function () use ($id, $a, $ids, $title, $body) {
        aa_exec('UPDATE announcements SET title = ?, body = ? WHERE id = ?', [$title, $body, $id]);
        aa_exec('DELETE FROM announcement_targets WHERE announcement_id = ?', [$id]);
        foreach ($ids as $cid) {
            aa_exec('INSERT INTO announcement_targets (announcement_id, committee_id, community_id) VALUES (?, ?, ?)', [$id, $cid, (int) $a['community_id']]);
        }
        aa_audit('announcement.update', ['communityId' => (int) $a['community_id'], 'entity' => 'announcement:' . $id, 'detail' => $title]);
    });
    aa_ok();
}

function aa_action_delete_announcement(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $id = aa_int($in, 'id', 1);
    $a = aa_one('SELECT * FROM announcements WHERE id = ?', [$id]);
    if (!$a) {
        aa_fail('Announcement not found.', null, 404);
    }
    aa_require_perm(aa_actor($u, (int) $a['community_id']), 'announcements.publish', ['committeeIds' => aa_announcement_target_ids($id)]);
    aa_tx(function () use ($id, $a) {
        aa_exec('DELETE FROM announcements WHERE id = ?', [$id]);
        aa_audit('announcement.delete', ['communityId' => (int) $a['community_id'], 'entity' => 'announcement:' . $id, 'detail' => $a['title']]);
    });
    aa_ok();
}
