<?php
declare(strict_types=1);

/* Section 05 — events, committee targeting, registrations, attendance, announcements. */

section('05. Events, attendance and announcements');

$pres = $S['pres'];
$m2 = $S['m2'];
$hr = $S['hr1'];
$opshead = $S['opshead'];
$m1 = $S['m1'];
$extra = $S['extra'];
$m5 = $S['m5'];
$hrm = $S['hrm'];
$super = $S['super'];
$quitter = $S['quitter'];
$alphaId = $S['alpha'];
$betaId = $S['beta'];
$opsId = $S['ops'];
$hrId = $S['hr'];
$designId = $S['design'];
$betaTeamId = $S['betaTeam'];
$uid = $S['uid'];

$ts = time();
$local = static fn(int $unix): string => gmdate('Y-m-d\TH:i', $unix);
$startFuture = $local($ts + 2 * 86400);
$endFuture = $local($ts + 2 * 86400 + 3 * 3600);
$startSoon = $local($ts - 3600);
$endSoon = $local($ts + 3600);
$startOver = $local($ts - 7200);
$endOver = $local($ts - 3600);

/* ---- Validation and permissions ---- */
$r = $m5->post('create_event', ['communityId' => $alphaId, 'title' => 'Member event', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => []]);
api_err($r, 'plain member cannot create a whole-community event', 403);
$r = $opshead->post('create_event', ['communityId' => $alphaId, 'title' => 'Head whole event', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => []]);
api_err($r, 'committee Head cannot create a whole-community event (leaders only)', 403);
$r = $opshead->post('create_event', ['communityId' => $alphaId, 'title' => 'Head cross event', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => [$designId]]);
api_err($r, 'committee Head cannot target a committee they do not lead', 403);
$r = $pres->post('create_event', ['communityId' => $alphaId, 'title' => 'Bad target', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => [$betaTeamId]]);
api_err($r, 'event cannot target a committee of another community', 400, 'Unknown committee');
$r = $pres->post('create_event', ['communityId' => $alphaId, 'title' => 'AB', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => []]);
api_err($r, 'event title length is validated', 400, 'too short');
$r = $pres->post('create_event', ['communityId' => $alphaId, 'title' => 'Bad time', 'description' => '', 'location' => '', 'startsAt' => 'tomorrow', 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => []]);
api_err($r, 'event start must be a valid local date-time', 400, 'valid start');
$r = $pres->post('create_event', ['communityId' => $alphaId, 'title' => 'Backwards', 'description' => '', 'location' => '', 'startsAt' => $endFuture, 'endsAt' => $startFuture, 'capacity' => 0, 'committeeIds' => []]);
api_err($r, 'event end must not be before start', 400, 'after the start');
$r = $pres->post('create_event', ['communityId' => $alphaId, 'title' => 'Bad cap', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => -1, 'committeeIds' => []]);
api_err($r, 'event capacity must be a non-negative whole number', 400, 'Capacity');
$r = $pres->post('create_event', ['communityId' => $alphaId, 'title' => 'Bad cap', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 'many', 'committeeIds' => []]);
api_err($r, 'event capacity rejects non-numeric values', 400, 'Capacity');
$r = $S['pres2']->post('create_event', ['communityId' => $alphaId, 'title' => 'Cross president', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => []]);
api_err($r, 'President of another community cannot create events here', 403);
$r = $super->post('create_event', ['communityId' => $alphaId, 'title' => 'Super event', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => []]);
api_err($r, 'Super Admin has read-only inspection and cannot create events', 403);

/* ---- Whole-community event ---- */
$r = $pres->post('create_event', ['communityId' => $alphaId, 'title' => 'Community Town Hall', 'description' => 'Quarterly town hall.', 'location' => 'Main Hall', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 2, 'committeeIds' => []]);
ok200($r, 'President creates a whole-community event');
$evWhole = (int) ($r['json']['eventId'] ?? 0);
$S['ev_whole'] = $evWhole;
check($evWhole > 0 && q1('SELECT status FROM events WHERE id = ?', [$evWhole]) === 'scheduled', 'event starts scheduled');
check((int) q1('SELECT COUNT(*) FROM event_targets WHERE event_id = ?', [$evWhole]) === 0, 'whole-community event has no committee targets');
$storedStart = (string) q1('SELECT starts_at FROM events WHERE id = ?', [$evWhole]);
$expectStart = (new DateTimeImmutable($startFuture, new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
check($storedStart === $expectStart, 'event local input is converted to UTC DATETIME', [$storedStart, $expectStart]);

/* Member registration and capacity */
$r = $m5->post('register_event', ['eventId' => $evWhole]);
ok200($r, 'member of the community registers for the whole-community event');
$regM5 = (int) q1('SELECT id FROM event_registrations WHERE event_id = ? AND user_id = ?', [$evWhole, $uid['m5']]);
check($regM5 > 0 && q1('SELECT status FROM event_registrations WHERE id = ?', [$regM5]) === 'registered', 'registration row is registered');
$r = $m5->post('register_event', ['eventId' => $evWhole]);
api_err($r, 'double registration is refused', 400, 'already registered');
$r = $extra->post('register_event', ['eventId' => $evWhole]);
ok200($r, 'second member registers (capacity 2 now full)');
$r = $m1->post('register_event', ['eventId' => $evWhole]);
api_err($r, 'registration beyond capacity is refused', 400, 'full');
$r = $quitter->post('register_event', ['eventId' => $evWhole]);
api_err($r, 'non-member of the community cannot register', 403);
$r = $super->post('register_event', ['eventId' => $evWhole]);
api_err($r, 'Super Admin cannot register for community events', 403);
$r = $extra->post('unregister_event', ['eventId' => $evWhole]);
ok200($r, 'registered member cancels their registration');
check(q1('SELECT status FROM event_registrations WHERE event_id = ? AND user_id = ?', [$evWhole, $uid['extra']]) === 'cancelled', 'cancelled registration keeps status cancelled');
$r = $extra->post('unregister_event', ['eventId' => $evWhole]);
api_err($r, 'cancelling a registration that is not active fails', 400, 'not registered');
$r = $m1->post('register_event', ['eventId' => $evWhole]);
ok200($r, 'freed seat can be taken by another member');
$r = $extra->post('register_event', ['eventId' => $evWhole]);
api_err($r, 'event is full again', 400, 'full');
$r = $pres->post('update_event', ['id' => $evWhole, 'title' => 'Community Town Hall', 'description' => 'Updated.', 'location' => 'Main Hall', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 1, 'committeeIds' => []]);
api_err($r, 'capacity cannot drop below the number of active registrations', 400, 'already registered');
$r = $pres->post('update_event', ['id' => $evWhole, 'title' => 'Community Town Hall (updated)', 'description' => 'Updated details.', 'location' => 'Room B', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => []]);
ok200($r, 'President updates the event (unlimited capacity now)');
check(q1('SELECT title FROM events WHERE id = ?', [$evWhole]) === 'Community Town Hall (updated)', 'event update persisted');
$r = $extra->post('register_event', ['eventId' => $evWhole]);
ok200($r, 'member can register again after capacity is raised');
$r = $m5->post('update_event', ['id' => $evWhole, 'title' => 'Hijack', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => []]);
api_err($r, 'plain member cannot update events', 403);
$r = $opshead->post('update_event', ['id' => $evWhole, 'title' => 'Head edits whole', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => []]);
api_err($r, 'committee Head cannot edit a whole-community event', 403);
$r = $pres->post('update_event', ['id' => 999999, 'title' => 'Ghost event', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => []]);
api_err($r, 'updating a missing event returns 404', 404, 'not found');

/* ---- Committee-targeted events ---- */
$r = $opshead->post('create_event', ['communityId' => $alphaId, 'title' => 'Ops Standup', 'description' => 'Operations only.', 'location' => 'Ops Room', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => [$opsId]]);
ok200($r, 'Head of Operations creates an Operations-targeted event');
$evOps = (int) ($r['json']['eventId'] ?? 0);
$S['ev_ops'] = $evOps;
$r = $pres->post('create_event', ['communityId' => $alphaId, 'title' => 'Design Workshop', 'description' => 'Design only.', 'location' => 'Studio', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => [$designId]]);
ok200($r, 'President creates a Design-targeted event');
$evDesign = (int) ($r['json']['eventId'] ?? 0);
$S['ev_design'] = $evDesign;
check((int) q1('SELECT committee_id FROM event_targets WHERE event_id = ?', [$evOps]) === $opsId, 'event target is stored');

$r = $extra->post('register_event', ['eventId' => $evOps]);
ok200($r, 'Operations member registers for the Operations event');
$r = $m2->post('register_event', ['eventId' => $evOps]);
ok200($r, 'President can register for a committee-targeted event as a community member');
$r = $m5->post('register_event', ['eventId' => $evOps]);
api_err($r, 'Design member cannot register for an Operations-only event', 403);
$r = $m5->post('register_event', ['eventId' => $evDesign]);
ok200($r, 'Design member registers for the Design event');
$r = $extra->post('register_event', ['eventId' => $evDesign]);
api_err($r, 'Operations member cannot register for the Design-only event', 403);
$r = $opshead->post('update_event', ['id' => $evDesign, 'title' => 'Head edits design', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => [$designId]]);
api_err($r, 'Head of Operations cannot edit a Design event', 403);
$r = $opshead->post('update_event', ['id' => $evOps, 'title' => 'Ops Standup (moved)', 'description' => 'Operations only.', 'location' => 'Ops Room 2', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => [$designId]]);
api_err($r, 'Head of Operations cannot retarget the event to Design', 403);
$r = $opshead->post('update_event', ['id' => $evOps, 'title' => 'Ops Standup (moved)', 'description' => 'Operations only.', 'location' => 'Ops Room 2', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => [$opsId, $designId]]);
api_err($r, 'Head of Operations cannot add Design as a co-target', 403);
$r = $pres->post('update_event', ['id' => $evOps, 'title' => 'Ops Standup', 'description' => 'Operations only.', 'location' => 'Ops Room 2', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => [$opsId]]);
ok200($r, 'President can edit any event in the community');

/* Snapshot visibility of targeted events */
$extra->boot();
$extraEventIds = $extra->dataIds('events');
check(in_array((string) $evWhole, $extraEventIds, true) && in_array((string) $evOps, $extraEventIds, true), 'Operations member sees whole-community and Operations events');
check(!in_array((string) $evDesign, $extraEventIds, true), 'Operations member does not see Design-only events');
$m5->boot();
$m5EventIds = $m5->dataIds('events');
check(in_array((string) $evDesign, $m5EventIds, true) && !in_array((string) $evOps, $m5EventIds, true), 'Design member sees Design event but not Operations event');
$pres->boot();
$presEventIds = $pres->dataIds('events');
check(in_array((string) $evOps, $presEventIds, true) && in_array((string) $evDesign, $presEventIds, true), 'President sees every event in the community');
$pres2 = $S['pres2'];
$pres2->boot();
check(!in_array((string) $evWhole, $pres2->dataIds('events'), true), 'President of another community sees no Alpha events');

/* ---- Cancelling, restoring, deleting ---- */
$r = $opshead->post('set_event_status', ['id' => $evOps, 'status' => 'cancelled']);
ok200($r, 'Head of Operations cancels the Operations event');
check(q1('SELECT status FROM events WHERE id = ?', [$evOps]) === 'cancelled', 'event status becomes cancelled');
$r = $m1->post('register_event', ['eventId' => $evOps]);
api_err($r, 'cannot register for a cancelled event', 400, 'cancelled');
$r = $m5->post('set_event_status', ['id' => $evOps, 'status' => 'scheduled']);
api_err($r, 'plain member cannot change event status', 403);
$r = $m5->post('set_event_status', ['id' => $evDesign, 'status' => 'cancelled']);
api_err($r, 'plain member cannot cancel their own committee event', 403);
$r = $opshead->post('set_event_status', ['id' => $evDesign, 'status' => 'cancelled']);
api_err($r, 'Head of Operations cannot cancel a Design event', 403);
$r = $opshead->post('set_event_status', ['id' => $evOps, 'status' => 'scheduled']);
ok200($r, 'Head of Operations restores the event');
$r = $opshead->post('set_event_status', ['id' => $evOps, 'status' => 'bogus']);
api_err($r, 'invalid event status is rejected', 400, 'Event not found');
$r = $m1->post('register_event', ['eventId' => $evOps]);
ok200($r, 'Operations Vice Head registers for the restored event');
$r = $opshead->post('set_event_status', ['id' => $evOps, 'status' => 'cancelled']);
ok200($r, 'Head cancels again (for registration checks)');
$r = $pres->post('delete_event', ['id' => $evOps]);
ok200($r, 'President deletes the cancelled Operations event');
check((int) q1('SELECT COUNT(*) FROM events WHERE id = ?', [$evOps]) === 0, 'deleted event is gone');
check((int) q1('SELECT COUNT(*) FROM event_registrations WHERE event_id = ?', [$evOps]) === 0, 'registrations of a deleted event cascade');
$r = $pres->post('delete_event', ['id' => 999999]);
api_err($r, 'deleting a missing event returns 404', 404, 'not found');

/* ---- Past event: registration closed + attendance ---- */
$r = $pres->post('create_event', ['communityId' => $alphaId, 'title' => 'Already Ended', 'description' => '', 'location' => '', 'startsAt' => $startOver, 'endsAt' => $endOver, 'capacity' => 0, 'committeeIds' => []]);
ok200($r, 'President creates an event that already ended (for closed-registration checks)');
$evOver = (int) ($r['json']['eventId'] ?? 0);
$S['ev_over'] = $evOver;
$r = $extra->post('register_event', ['eventId' => $evOver]);
api_err($r, 'cannot register for an event that is over', 400, 'over');

$r = $pres->post('create_event', ['communityId' => $alphaId, 'title' => 'Happening Now', 'description' => '', 'location' => '', 'startsAt' => $startSoon, 'endsAt' => $endSoon, 'capacity' => 0, 'committeeIds' => []]);
ok200($r, 'President creates an event that has already started');
$evNow = (int) ($r['json']['eventId'] ?? 0);
$S['ev_now'] = $evNow;
$r = $pres->post('create_event', ['communityId' => $alphaId, 'title' => 'Future Attendance', 'description' => '', 'location' => '', 'startsAt' => $startFuture, 'endsAt' => $endFuture, 'capacity' => 0, 'committeeIds' => []]);
ok200($r, 'President creates a future event for the attendance guard');
$evFuture = (int) ($r['json']['eventId'] ?? 0);
$S['ev_future'] = $evFuture;
$r = $m5->post('register_event', ['eventId' => $evFuture]);
ok200($r, 'member registers for the future event');
$regFuture = (int) q1('SELECT id FROM event_registrations WHERE event_id = ? AND user_id = ?', [$evFuture, $uid['m5']]);
$r = $pres->post('mark_attendance', ['registrationId' => $regFuture, 'attended' => true]);
api_err($r, 'attendance cannot be marked before the event starts', 400, 'once the event has started');

$r = $extra->post('register_event', ['eventId' => $evNow]);
ok200($r, 'member registers for the in-progress event');
$regNow = (int) q1('SELECT id FROM event_registrations WHERE event_id = ? AND user_id = ?', [$evNow, $uid['extra']]);
$r = $m5->post('mark_attendance', ['registrationId' => $regNow, 'attended' => true]);
api_err($r, 'plain member cannot mark attendance', 403);
$r = $hr->post('mark_attendance', ['registrationId' => $regNow, 'attended' => true]);
api_err($r, 'committee Head of another committee cannot mark attendance', 403);
$r = $m1->post('mark_attendance', ['registrationId' => $regNow, 'attended' => true]);
api_err($r, 'non-leader committee Vice Head cannot mark attendance on a whole-community event', 403);
$r = $pres->post('mark_attendance', ['registrationId' => 999999, 'attended' => true]);
api_err($r, 'marking a missing registration returns 404', 404, 'not found');
$r = $pres->post('mark_attendance', ['registrationId' => $regNow, 'attended' => 'yes']);
api_err($r, 'attendance flag must be boolean', 400, 'true or false');
$r = $pres->post('mark_attendance', ['registrationId' => $regNow, 'attended' => true]);
ok200($r, 'President marks the registration as attended');
check(q1('SELECT status FROM event_registrations WHERE id = ?', [$regNow]) === 'attended', 'registration status becomes attended');
$r = $pres->post('mark_attendance', ['registrationId' => $regNow, 'attended' => false]);
ok200($r, 'President clears the attendance mark');
check(q1('SELECT status FROM event_registrations WHERE id = ?', [$regNow]) === 'registered', 'cleared attendance returns to registered');
$r = $extra->post('unregister_event', ['eventId' => $evWhole]);
ok200($r, 'member unregisters from the future whole-community event');
$r = $extra->post('register_event', ['eventId' => $evNow]);
api_err($r, 'already registered on the in-progress event', 400, 'already registered');
$r = $extra->post('unregister_event', ['eventId' => $evNow]);
ok200($r, 'member unregisters from the in-progress event');
$regNowRow = (int) q1('SELECT id FROM event_registrations WHERE event_id = ? AND user_id = ?', [$evNow, $uid['extra']]);
$r = $pres->post('mark_attendance', ['registrationId' => $regNowRow, 'attended' => true]);
api_err($r, 'attendance cannot be marked for a cancelled registration', 400, 'cancelled');

/* Committee-targeted attendance: only Head/VH of that committee (or leader) */
$r = $pres->post('create_event', ['communityId' => $alphaId, 'title' => 'Design Review Live', 'description' => '', 'location' => '', 'startsAt' => $startSoon, 'endsAt' => $endSoon, 'capacity' => 0, 'committeeIds' => [$designId]]);
ok200($r, 'President creates an in-progress Design-targeted event');
$evDesignNow = (int) ($r['json']['eventId'] ?? 0);
$r = $m5->post('register_event', ['eventId' => $evDesignNow]);
ok200($r, 'Design member registers for the live Design event');
$regDesign = (int) q1('SELECT id FROM event_registrations WHERE event_id = ? AND user_id = ?', [$evDesignNow, $uid['m5']]);
$r = $m2->post('mark_attendance', ['registrationId' => $regDesign, 'attended' => true]);
ok200($r, 'Head of Design (also VP) marks attendance on the Design event');
$r = $opshead->post('mark_attendance', ['registrationId' => $regDesign, 'attended' => false]);
api_err($r, 'Head of Operations cannot mark attendance on a Design event', 403);
$r = $pres->post('mark_attendance', ['registrationId' => $regDesign, 'attended' => false]);
ok200($r, 'President can mark attendance on any community event');

/* Regression: attendance cannot be marked on a cancelled event even after it has started. */
$r = $pres->post('set_event_status', ['id' => $evDesignNow, 'status' => 'cancelled']);
ok200($r, 'President cancels the in-progress Design-targeted event');
$r = $m2->post('mark_attendance', ['registrationId' => $regDesign, 'attended' => true]);
api_err($r, 'attendance cannot be marked on a cancelled event', 400, 'cancelled');
check(q1('SELECT status FROM event_registrations WHERE id = ?', [$regDesign]) === 'registered', 'cancelled event attendance attempt leaves registration as registered');
$r = $pres->post('mark_attendance', ['registrationId' => $regDesign, 'attended' => false]);
api_err($r, 'clearing attendance on a cancelled event is refused', 400, 'cancelled');
check(q1('SELECT status FROM event_registrations WHERE id = ?', [$regDesign]) === 'registered', 'refused attendance clear leaves registration as registered');

/* ---- Announcements ---- */
$r = $pres->post('publish_announcement', ['communityId' => $alphaId, 'title' => 'Welcome', 'body' => 'Welcome to Alpha Community.', 'committeeIds' => []]);
ok200($r, 'President publishes a whole-community announcement');
$annWhole = (int) ($r['json']['announcementId'] ?? 0);
$S['ann_whole'] = $annWhole;
$r = $opshead->post('publish_announcement', ['communityId' => $alphaId, 'title' => 'Ops only', 'body' => 'Operations announcement body.', 'committeeIds' => [$opsId]]);
ok200($r, 'Head of Operations publishes an Operations announcement');
$annOps = (int) ($r['json']['announcementId'] ?? 0);
$S['ann_ops'] = $annOps;
$r = $hr->post('publish_announcement', ['communityId' => $alphaId, 'title' => 'HR only', 'body' => 'HR announcement body.', 'committeeIds' => [$hrId]]);
ok200($r, 'Head of HR publishes an HR announcement');
$annHr = (int) ($r['json']['announcementId'] ?? 0);
$r = $opshead->post('publish_announcement', ['communityId' => $alphaId, 'title' => 'Ops whole', 'body' => 'Should not be allowed.', 'committeeIds' => []]);
api_err($r, 'committee Head cannot publish a whole-community announcement', 403);
$r = $opshead->post('publish_announcement', ['communityId' => $alphaId, 'title' => 'Ops cross', 'body' => 'Should not be allowed.', 'committeeIds' => [$designId]]);
api_err($r, 'committee Head cannot publish to another committee', 403);
$r = $m5->post('publish_announcement', ['communityId' => $alphaId, 'title' => 'Member ann', 'body' => 'Should not be allowed.', 'committeeIds' => [$designId]]);
api_err($r, 'plain member cannot publish announcements', 403);
$r = $pres->post('publish_announcement', ['communityId' => $alphaId, 'title' => 'Hi', 'body' => 'Too short title.', 'committeeIds' => []]);
api_err($r, 'announcement title length is validated', 400, 'too short');
$r = $pres->post('publish_announcement', ['communityId' => $alphaId, 'title' => 'Body too short', 'body' => 'x', 'committeeIds' => []]);
api_err($r, 'announcement body length is validated', 400, 'too short');
$r = $pres->post('publish_announcement', ['communityId' => $alphaId, 'title' => 'Bad target', 'body' => 'Announcement body text.', 'committeeIds' => [$betaTeamId]]);
api_err($r, 'announcement cannot target another community committee', 400, 'Unknown committee');
$r = $super->post('publish_announcement', ['communityId' => $alphaId, 'title' => 'Super ann', 'body' => 'Read only should block.', 'committeeIds' => []]);
api_err($r, 'Super Admin cannot publish announcements', 403);

/* Snapshot visibility of announcements */
$extra->boot();
$extraAnnIds = $extra->dataIds('announcements');
check(in_array((string) $annWhole, $extraAnnIds, true) && in_array((string) $annOps, $extraAnnIds, true) && !in_array((string) $annHr, $extraAnnIds, true), 'Operations member sees whole + Ops announcements, not HR');
$m5->boot();
$m5AnnIds = $m5->dataIds('announcements');
check(in_array((string) $annWhole, $m5AnnIds, true) && !in_array((string) $annOps, $m5AnnIds, true) && !in_array((string) $annHr, $m5AnnIds, true), 'Design member sees whole announcement only');
$hrm->boot();
check(in_array((string) $annHr, $hrm->dataIds('announcements'), true), 'HR member sees HR announcement');
$quitter->boot();
check(($quitter->lastBoot['data']['announcements'] ?? []) === [], 'non-member sees no announcements');
$pres2->boot();
check(!in_array((string) $annWhole, $pres2->dataIds('announcements'), true), 'other community President sees no Alpha announcements');

/* Update / delete announcements */
$r = $pres->post('update_announcement', ['id' => $annWhole, 'title' => 'Welcome (edited)', 'body' => 'Welcome to Alpha Community, updated.', 'committeeIds' => []]);
ok200($r, 'President edits the whole-community announcement');
check(q1('SELECT title FROM announcements WHERE id = ?', [$annWhole]) === 'Welcome (edited)', 'announcement edit persisted');
$r = $opshead->post('update_announcement', ['id' => $annWhole, 'title' => 'Head edits whole', 'body' => 'Should fail entirely.', 'committeeIds' => []]);
api_err($r, 'committee Head cannot edit a whole-community announcement', 403);
$r = $opshead->post('update_announcement', ['id' => $annOps, 'title' => 'Ops only (edited)', 'body' => 'Operations announcement body, edited.', 'committeeIds' => [$opsId]]);
ok200($r, 'Head of Operations edits their Operations announcement');
$r = $opshead->post('update_announcement', ['id' => $annOps, 'title' => 'Ops only', 'body' => 'Retarget attempt.', 'committeeIds' => [$designId]]);
api_err($r, 'Head of Operations cannot retarget the announcement to Design', 403);
$r = $opshead->post('update_announcement', ['id' => $annOps, 'title' => 'Ops only', 'body' => 'Retarget attempt.', 'committeeIds' => []]);
api_err($r, 'Head of Operations cannot widen the announcement to the whole community', 403);
$r = $opshead->post('update_announcement', ['id' => $annHr, 'title' => 'Head edits HR', 'body' => 'Should fail entirely.', 'committeeIds' => [$hrId]]);
api_err($r, 'Head of Operations cannot edit an HR announcement', 403);
$r = $m5->post('update_announcement', ['id' => $annOps, 'title' => 'Member edit', 'body' => 'Should fail entirely.', 'committeeIds' => [$opsId]]);
api_err($r, 'plain member cannot edit announcements', 403);
$r = $pres->post('update_announcement', ['id' => 999999, 'title' => 'Ghost', 'body' => 'Ghost body text.', 'committeeIds' => []]);
api_err($r, 'updating a missing announcement returns 404', 404, 'not found');
$r = $opshead->post('delete_announcement', ['id' => $annWhole]);
api_err($r, 'committee Head cannot delete a whole-community announcement', 403);
$r = $opshead->post('delete_announcement', ['id' => $annOps]);
ok200($r, 'Head of Operations deletes their Operations announcement');
check((int) q1('SELECT COUNT(*) FROM announcements WHERE id = ?', [$annOps]) === 0, 'deleted announcement is gone');
$r = $pres->post('delete_announcement', ['id' => 999999]);
api_err($r, 'deleting a missing announcement returns 404', 404, 'not found');
check((int) q1("SELECT COUNT(*) FROM audit_log WHERE action = 'announcement.delete'") === 1, 'announcement actions are audited');
