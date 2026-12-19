# API reference

All backend traffic goes through the single entry point:

```
api.php?action=<action_name>
```

- `GET` is allowed only for the two read actions `bootstrap` and `platform_inspect`.
- Every other action is `POST` with a **JSON body** (`Content-Type: application/json`; an empty body is treated as `{}`), a valid session cookie, a same-origin `Origin`/`Referer` (when the browser sends one), and the CSRF token in the `X-CSRF-Token` header (legacy form posts may also send it as the `_csrf` form field; a `_csrf` key inside a JSON body is not accepted).
- The acting user always comes from the PHP session. Request bodies never choose the actor; ids are loaded and their community is derived from the stored row.
- Responses use the envelope:
  - success: `{"ok": true, ...}` with HTTP 200
  - failure: `{"ok": false, "error": "human readable message", "field": "fieldName"|null}` with 400 (validation/business rule), 401 (not signed in), 403 (forbidden/suspended), 404 (not found/unknown action), 405 (wrong HTTP method), 419 (CSRF token missing/stale), 429 (rate limited), 500 (safe generic server error; details go to the error log), 503 (rate-limit store unavailable; fail-closed).
- All JSON responses disable framing (`X-Frame-Options: DENY`), MIME sniffing (`X-Content-Type-Options: nosniff`), caching (`Cache-Control: no-store`) and referrer leakage (`Referrer-Policy: no-referrer`), and send `Permissions-Policy: geolocation=(), microphone=(), camera=()` plus `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'`.
- The front-end client (`js/api.js`) automatically attaches the CSRF header, retries once after refreshing the token on 419, and dispatches `aa-session-expired` on 401 for non-public actions.

## Read actions (`GET`)

### `bootstrap`

Returns everything the UI needs for its initial synchronous snapshot. It performs one query set filtered by the signed-in user's role; no cross-community rows are included.

```json
{
  "ok": true,
  "me": { "id": "1", "username": "...", "email": "...", "avatar": "...", "bio": "...", "favoriteHero": "...", "dob": "2000-01-01", "accountType": "member", "platformRole": "user", "status": "active", "createdAt": "2026-..." } | null,
  "accountCount": 3,
  "csrf": "…",
  "today": "2026-12-17",
  "timezone": "UTC",
  "now": "2026-12-17T14:05",
  "data": {
    "users": [], "communities": [], "memberships": [], "committees": [],
    "committee_members": [], "join_requests": [], "positions": [], "nominations": [],
    "community_requests": [], "community_applications": [],
    "seasons": [], "tasks": [], "submissions": [],
    "events": [], "event_regs": [], "announcements": [],
    "evaluations": [], "audit": []
  }
}
```

- Rows use the legacy camelCase shapes and string ids the original vanilla-JS stores expect.
- `today`, `timezone` and `now` come from the server (`app.timezone`), used for stone-stage schedules and event start/end comparisons.
- Visibility rules (enforced in `backend/lib/bootstrap_data.php`):
  - all public community listings (Explore needs them);
  - every row of communities the caller actively belongs to; all communities for a Super Admin (read-only inspection);
  - own requests/applications/evaluations, plus own join requests even after leaving;
  - audit rows for Super Admin (all) and community leaders (their community);
  - join requests visible to the applicant, Head/VH of that committee, President/VP;
  - submissions: task assignees, the task committee's Head/VH, President/VP, HR; evaluations: own authored rows (any status/history), non-draft owned rows for the subject, HR Head/VH non-draft rows not written by HR, Head/VH of the evaluation committee non-draft HR-written rows, approved rows for President/VP, all rows for Super Admin.
- `users` in the snapshot exposes only public fields (never password hashes, reset/session internals or emails to plain members where hidden by the UI).

### `platform_inspect&communityId=<id>`

Super Admin only, read-only. Returns:

```json
{ "ok": true, "readOnly": true, "community": {}, "members": [], "committees": [], "tasks": [], "submissions": [], "evaluations": [], "joinRequests": [], "audit": [], "note": "..." }
```

Returns 403 for any non-Super-Admin, 400/404 for an invalid/unknown community id. It never exposes write actions; community internals stay private to each community otherwise.

## Auth actions (`POST`)

| Action | Body | Notes / response |
|---|---|---|
| `register` | `{email, username, password, dob, avatar, accountType?}` | Public. Validates password/email/username/dob/avatar; `accountType` is informational (`member` or `president`); `platformRole` is always `user`. Auto signs in and returns `{ok:true, user}`. Rate limited 8/hour per IP. |
| `login` | `{identifier, password, audience?}` | `audience: "admin"` accepts only active Super Admins; any other value is the public/member door, which refuses Super Admin accounts (generic error). Generic 401 on bad credentials; 403 if suspended. Regenerates the session id and rotates CSRF; returns `{ok:true, user}`. Rate limited 10/15min per IP+identifier. |
| `logout` | `{}` | Destroys the session and expires the cookie. `{ok:true}`. |
| `update_profile` | `{username, bio, favoriteHero}` | Updates own profile. `{ok:true}`. |
| `update_avatar` | `{avatar}` | Updates own avatar slug. `{ok:true}`. |
| `change_password` | `{currentPassword, newPassword}` | Verifies current password, validates new password, updates hash, bumps `session_version` (other sessions become invalid), marks unused resets used, re-establishes current session. `{ok:true}`. |
| `forgot_password` | `{email}` | Returns the same generic success shape for known/unknown/inactive emails. For an active account creates a single-use 1-hour token (stored hashed), sends via configured mailer, audit-logs. Dev mailer response includes `mail:{sent:false,transport:"dev"}` and a message stating "No email was sent."; with `AA_DEV_SHOW_RESET_LINK`/`dev_show_reset_link` **and** `app.env != 'production'` it also returns `dev_reset_link`, `dev_expires_at` for active accounts only (never in production). In SMTP mode only the generic `{ok, message}` is returned; failures are logged server-side, not reflected. Rate limited 5/hour per IP. |
| `reset_password` | `{token, password}` | Validates new password; inside a transaction locks the matching unused/unexpired token row `FOR UPDATE`, consumes it with a conditional update (rowCount must be 1), marks remaining tokens used, stores `password_hash()`, bumps `session_version` (invalidating all sessions) and audits. Error text: "This reset link is invalid or has expired." Rate limited 10/hour per IP. |
| `delete_account` | `{}` | Soft-deletes own account. Server blocks deletion when the user is an active President of a community that still has a President transfer rule unresolved, or is the last active Super Admin. Destroys session. |

Passwords are stored only with `password_hash(..., PASSWORD_DEFAULT)` and verified with `password_verify()`. Minimum rule: 8+ characters with upper and lower case letters and a number, different from the current password for change-password.

## Platform (Super Admin) actions (`POST`)

| Action | Body | Response / notes |
|---|---|---|
| `set_user_status` | `{userId, status}` | `status`: `active` or `suspended`. Revokes active sessions when status changes; blocks suspending the last active Super Admin or self-suspend rule. `{ok:true}`. |
| `set_super_admin` | `{userId, grant}` | Promote (`true`) / revoke (`false`). Blocks revoking the last active Super Admin. `{ok:true}`. |
| `create_community` | `{name, description, category?, presidentId}` | Creates community + President membership + initial position history. `{ok:true, community}`. |
| `update_community` | `{id, name, description, category}` | Empty category defaults to existing. `{ok:true, community}`. |
| `set_community_status` | `{id, status}` | `active` / `suspended`. `{ok:true}`. |
| `delete_community` | `{id, confirmName}` | Requires exact community name; cascades community data, audit survives. `{ok:true}`. |
| `assign_president` | `{communityId, userId, previous}` | `previous`: `"member"` or `"leave"`. New President must be an active account; server demotes/removes current President accordingly and requires committee membership for a President staying as member (with the documented bootstrap exception only for a brand-new community). `{ok:true}`. |
| `review_application` | `{id, approve, reason}` | Approve creates the community with the applicant as initial President; reject requires a reason. `{ok:true, communityId}` (on approve). |

## Community & committee actions (`POST`)

| Action | Body | Response / notes |
|---|---|---|
| `create_committee` | `{communityId, name, description, isHR}` | President/VP. One HR committee per community (server + DB generated key). `{ok:true, committee:{id,communityId,name,description,isHR}}`. |
| `update_committee` | `{id, name, description, isHR}` | `{ok:true}`. |
| `delete_committee` | `{id}` | Blocked if committee has active seats/tasks that depend on it per server rules; `{ok:true}`. |
| `remove_committee_member` | `{committeeId, userId}` | Cannot remove the last committee seat of a plain member (remove from community instead). `{ok:true}`. |
| `leave_committee` | `{committeeId}` | Blocked for the last seat; `{ok:true}`. |
| `remove_member` | `{communityId, userId}` | President/VP; ends seats/history; `{ok:true}`. |
| `leave_community` | `{communityId}` | Blocked for President/leaders in cases defined by server rules; `{ok:true}`. |
| `assign_vice_president` | `{communityId, userId|null}` | President only. Target must be an active plain member who **already belongs to a committee**; previous VP must be in a committee to stay as member. `null` clears VP. `{ok:true}`. |
| `request_community` | `{communityId}` | Plain active account asks to join a community (not a member yet). `{ok:true, request:{id,status:"pending"}}`. |
| `cancel_community_request` | `{id}` | Own pending request. `{ok:true}`. |
| `review_community_request` | `{id, approve, reason}` | President/VP. Approve creates active membership with role `member` and no committee yet. `{ok:true}`. |
| `submit_application` | `{name, description, category, purpose}` | President account applies to establish a community. `{ok:true, application:{id,status:"pending"}}`. |
| `cancel_application` | `{id}` | Own pending application. `{ok:true}`. |

## Committee join, appointments & nominations (`POST`)

| Action | Body | Response / notes |
|---|---|---|
| `request_join` | `{communityId, committeeId}` | Requires active community membership; committee must belong to that community. `{ok:true, request:{id,status:"pending_head"}}`. |
| `cancel_join` | `{id}` | Own pending join request. `{ok:true}`. |
| `head_review` | `{id, approve, reason}` | Head/Vice Head of the **target committee** only. Approval moves to `pending_final`. `{ok:true}`. |
| `final_review` | `{id, approve, reason}` | President/VP, and must be a **different person** from the Head/VH approver. Approval creates the committee seat (plain member) + history. `{ok:true}`. |
| `appoint` | `{committeeId, userId, position, reason, nominationId?}` | President/VP only; `position`: `head`/`vice_head`; target must be an active community member (not the President) and server enforces one Head/VH per committee; writes position history. `{ok:true}`. |
| `demote` | `{committeeId, userId, reason}` | President/VP only; sets seat to member, writes history; cannot demote into an invalid state. `{ok:true}`. |
| `nominate` | `{committeeId, nomineeId, position, reason}` | Head/Vice Head of that committee recommends a committee member for Head/Vice Head. `{ok:true, nomination:{id}}`. |
| `decide_nomination` | `{id, accept, reason}` | President/VP decides; accepting appoints through the same rules/history. `{ok:true}`. |

## Seasons, tasks & submissions (`POST`)

| Action | Body | Response / notes |
|---|---|---|
| `create_season` | `{communityId, name, stages:[{start,end} x 6]}` | President/VP. Exactly six stages in order Power, Space, Reality, Soul, Mind, Time; each `end >= start`, each stage starts strictly after the previous ends; no overlap with another season of the same community. `{ok:true, seasonId}`. |
| `update_season` | `{id, name, stages}` | Same validation, excluding itself; `{ok:true}`. |
| `delete_season` | `{id}` | Server guards dependent tasks per rules; `{ok:true}`. |
| `create_task` | `{seasonId, committeeId, stone, title, description, dueDate, assigneeIds}` | Leader or Head/VH of that committee per permissions; `dueDate` must be inside the chosen stage's dates; `assigneeIds` empty = whole committee, otherwise active plain members of that committee; stone must match the season stage. `{ok:true, taskId}`. |
| `update_task` | `{id, title, description, dueDate, assigneeIds}` | Season/committee/stone fixed; due date still inside stage; cannot remove an assignee who already submitted. `{ok:true}`. |
| `set_task_status` | `{id, status}` | `open` / `closed`. `{ok:true}`. |
| `delete_task` | `{id}` | Server guards submissions per rules; `{ok:true}`. |
| `submit_task` | `{taskId, content}` | Only assigned committee members while the task is open and the stone stage is active today; `{ok:true, submissionId}`. |
| `review_submission` | `{id, approve, feedback}` | **Only Head/Vice Head of the task's committee**. Reject requires feedback; approved/rejected lock further review; resubmission allowed after rejection per workflow. `{ok:true}`. |

## Events & announcements (`POST`)

| Action | Body | Response / notes |
|---|---|---|
| `create_event` | `{communityId, title, description, location, startsAt, endsAt, capacity, committeeIds}` | Leaders (whole community or any committee) or Head/VH (only committees they lead). Local `YYYY-MM-DDTHH:mm` times interpreted in `app.timezone`; `endsAt >= startsAt`; capacity whole number `0..10000` (0 unlimited). `{ok:true, eventId}`. |
| `update_event` | `{id, title, description, location, startsAt, endsAt, capacity, committeeIds}` | Same validations; capacity cannot fall below current registrations; target-scope permission checked on old and new targets. `{ok:true}`. |
| `set_event_status` | `{id, status}` | `scheduled` / `cancelled` etc. per server rules; `{ok:true}`. |
| `delete_event` | `{id}` | `{ok:true}`. |
| `register_event` | `{eventId}` | Member who can see the event, event not cancelled/ended, capacity not exceeded, no duplicate active registration. `{ok:true}`. |
| `unregister_event` | `{eventId}` | Own active registration. `{ok:true}`. |
| `mark_attendance` | `{registrationId, attended}` | Managers; only after the event has started; strict boolean; `{ok:true}`. |
| `publish_announcement` | `{communityId, title, body, committeeIds}` | Same targeting rules as events. `{ok:true, announcementId}`. |
| `update_announcement` | `{id, title, body, committeeIds}` | `{ok:true}`. |
| `delete_announcement` | `{id}` | `{ok:true}`. |

## HR evaluations (`POST`)

| Action | Body | Response / notes |
|---|---|---|
| `create_evaluation` | `{committeeId, subjectId, strengths, improvements, recommendation}` | Active Head/Vice Head of the member's committee; subject must be an active member of that committee; cannot evaluate self; saves a draft. `{ok:true, evaluationId}`. |
| `update_evaluation` | `{id, strengths, improvements, recommendation}` | Author only, draft or `revision_requested`. `{ok:true}`. |
| `submit_evaluation` | `{id}` | Author only; draft/revision_requested → `submitted`. `{ok:true}`. |
| `delete_draft` | `{id}` | Author only; draft/revision_requested only. `{ok:true}`. |
| `review_evaluation` | `{id, decision, note}` | `decision`: approve / request revision / reject per server vocabulary. Reviewer rules: **non-HR-written** evaluation → HR Head/Vice Head; **HR-written** evaluation (author is an active Head/VH of any HR committee in that community) → **Head/Vice Head of the evaluated member's committee** (never requires `evaluations.review`). Author and subject can never review. No double decisions; history rows written. `{ok:true}`. |

Status/review vocabularies and exact server messages are authoritative in `backend/actions/hr.php`; UI mirrors them in `js/hr-store.js` and `js/pages/evaluations.js`.

## Audit and error notes

- Every mutating action writes an `audit_log` row (actor, community, entity, action, detail, optional JSON changes) in the same transaction where applicable. The trail survives community deletion.
- Validation failures return the offending field name in `field` (e.g. `email`, `password`, `name`, `stages`, `dueDate`, `vp`, `decision`).
- Login/registration/forgot/reset are rate limited using hashed bucket keys in `rate_limits`; buckets are pruned opportunistically.
- Server errors never expose stack traces/SQL details to clients; they are logged via `aa_log_error()` to `backend/storage/logs/error.log` when possible.
- There is **no** `analytics` API route and no separate reset-token validation route: analytics are computed in the browser from the filtered snapshot; reset tokens are validated when `reset_password` is submitted.
