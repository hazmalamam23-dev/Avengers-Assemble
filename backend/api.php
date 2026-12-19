<?php
declare(strict_types=1);

/**
 * Single JSON API entry point. All production writes go through here.
 * The acting user always comes from the PHP session, never from the request.
 */
require_once __DIR__ . '/bootstrap.php';

require_once __DIR__ . '/actions/auth.php';
require_once __DIR__ . '/actions/platform.php';
require_once __DIR__ . '/actions/community.php';
require_once __DIR__ . '/actions/join.php';
require_once __DIR__ . '/actions/seasons.php';
require_once __DIR__ . '/actions/tasks.php';
require_once __DIR__ . '/actions/events.php';
require_once __DIR__ . '/actions/hr.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$routes = [
    // read
    'bootstrap' => 'aa_action_bootstrap',
    'platform_inspect' => 'aa_action_platform_inspect',

    // auth
    'register' => 'aa_action_register',
    'login' => 'aa_action_login',
    'logout' => 'aa_action_logout',
    'update_profile' => 'aa_action_update_profile',
    'update_avatar' => 'aa_action_update_avatar',
    'change_password' => 'aa_action_change_password',
    'forgot_password' => 'aa_action_forgot_password',
    'reset_password' => 'aa_action_reset_password',
    'delete_account' => 'aa_action_delete_account',

    // platform
    'set_user_status' => 'aa_action_set_user_status',
    'set_super_admin' => 'aa_action_set_super_admin',
    'create_community' => 'aa_action_create_community',
    'update_community' => 'aa_action_update_community',
    'set_community_status' => 'aa_action_set_community_status',
    'delete_community' => 'aa_action_delete_community',
    'assign_president' => 'aa_action_assign_president',
    'review_application' => 'aa_action_review_application',

    // community / committees
    'create_committee' => 'aa_action_create_committee',
    'update_committee' => 'aa_action_update_committee',
    'delete_committee' => 'aa_action_delete_committee',
    'remove_committee_member' => 'aa_action_remove_committee_member',
    'leave_committee' => 'aa_action_leave_committee',
    'remove_member' => 'aa_action_remove_member',
    'leave_community' => 'aa_action_leave_community',
    'assign_vice_president' => 'aa_action_assign_vice_president',
    'request_community' => 'aa_action_request_community',
    'cancel_community_request' => 'aa_action_cancel_community_request',
    'review_community_request' => 'aa_action_review_community_request',
    'submit_application' => 'aa_action_submit_application',
    'cancel_application' => 'aa_action_cancel_application',

    // committee join + positions
    'request_join' => 'aa_action_request_join',
    'cancel_join' => 'aa_action_cancel_join',
    'head_review' => 'aa_action_head_review',
    'final_review' => 'aa_action_final_review',
    'appoint' => 'aa_action_appoint',
    'demote' => 'aa_action_demote',
    'nominate' => 'aa_action_nominate',
    'decide_nomination' => 'aa_action_decide_nomination',

    // seasons + tasks
    'create_season' => 'aa_action_create_season',
    'update_season' => 'aa_action_update_season',
    'delete_season' => 'aa_action_delete_season',
    'create_task' => 'aa_action_create_task',
    'update_task' => 'aa_action_update_task',
    'set_task_status' => 'aa_action_set_task_status',
    'delete_task' => 'aa_action_delete_task',
    'submit_task' => 'aa_action_submit_task',
    'review_submission' => 'aa_action_review_submission',

    // events + announcements
    'create_event' => 'aa_action_create_event',
    'update_event' => 'aa_action_update_event',
    'set_event_status' => 'aa_action_set_event_status',
    'delete_event' => 'aa_action_delete_event',
    'register_event' => 'aa_action_register_event',
    'unregister_event' => 'aa_action_unregister_event',
    'mark_attendance' => 'aa_action_mark_attendance',
    'publish_announcement' => 'aa_action_publish_announcement',
    'update_announcement' => 'aa_action_update_announcement',
    'delete_announcement' => 'aa_action_delete_announcement',

    // HR
    'create_evaluation' => 'aa_action_create_evaluation',
    'update_evaluation' => 'aa_action_update_evaluation',
    'submit_evaluation' => 'aa_action_submit_evaluation',
    'delete_draft' => 'aa_action_delete_draft',
    'review_evaluation' => 'aa_action_review_evaluation',
];

$actionRaw = $_GET['action'] ?? '';
$action = is_string($actionRaw) ? $actionRaw : '';
if ($action === '' || !isset($routes[$action])) {
    aa_json(['ok' => false, 'error' => 'Unknown API action.'], 404);
}

try {
    $routes[$action]();
} catch (AAException $e) {
    aa_json([
        'ok' => false,
        'error' => $e->getMessage(),
        'field' => $e->field,
    ], $e->status);
} catch (Throwable $e) {
    aa_log_error($e);
    aa_json(['ok' => false, 'error' => 'A server error occurred. Please try again.'], 500);
}
