/* =====================================================================
   permissions.js — who may do what (UI mirror of the server rules).

   IMPORTANT: this runs in the browser, so it only controls what the UI
   shows and which actions are offered. It is NOT security. The PHP
   backend (backend/lib/permissions.php + backend/actions/*.php) enforces
   the same rules on every request using ids read from the database and
   the session user, never ids trusted from the browser.

   Two separate levels (they never overlap):

   PLATFORM  user.platformRole: "super_admin" | "user"
             The Super Admin runs the whole platform and does NOT need to
             belong to any community. The Super Admin has READ-ONLY
             visibility into every community (members, committees, tasks,
             submissions, evaluations, analytics) for inspection, but does
             not review submissions/evaluations and gains no community
             powers by being Super Admin. A Super Admin who also holds a
             community membership gets that community's powers only from
             that membership.

   COMMUNITY membership.role: "president" | "vice_president" | "member"
             The Executive Board is ONLY the President and Vice President.
   COMMITTEE committee_member.position: "head" | "vice_head" | "member"
             Head and Vice Head have equal powers inside their own
             committee only. "HR" is not a separate rank: it is the Head
             or Vice Head of the committee flagged as the HR committee.

   Committee membership for leaders: every active community member must
   belong to at least one committee; the server's appoint/join flows make
   sure a Vice President (and any Head/Vice Head) holds a committee seat.
   The President is the only leader not required to sit in a committee.
   The CLI/seed bootstrap path that creates a community's first President
   is the documented exception.

   Evaluations (see backend/actions/hr.php):
     - Members can view their own evaluations (never another author's draft).
     - Head/Vice Head of a member's committee writes the evaluation; an HR
       Head/Vice Head reviews it.
     - An HR-written evaluation is reviewed by a Head/Vice Head of the
       evaluated member's committee instead (prompt override).
     - Authors and subjects can never review.

   An "actor" is built by Communities.actor(user, communityId):
     { user, community, membership, positions: [{committeeId, position, isHR}] }
   ===================================================================== */

const COMMUNITY_ROLES = {
  president:      { label: "President" },
  vice_president: { label: "Vice President" },
  member:         { label: "Community Member" },
};
const POSITIONS = {
  head:      { label: "Committee Head" },
  vice_head: { label: "Committee Vice Head" },
  member:    { label: "Committee Member" },
};
const PLATFORM_ROLES = {
  super_admin: { label: "Platform Super Admin" },
  user:        { label: "Platform User" },
};

const Permissions = (() => {
  /* ---------- small predicates ---------- */
  const isSuper = (a) => !!a && !!a.user && a.user.platformRole === "super_admin" && a.user.status !== "suspended";
  const mem = (a) => (a && a.membership && a.membership.status === "active" && a.user && a.membership.userId === a.user.id ? a.membership : null);
  const isPresident = (a) => !!mem(a) && mem(a).role === "president";
  const isVP = (a) => !!mem(a) && mem(a).role === "vice_president";
  const isLeader = (a) => isPresident(a) || isVP(a);        // the Executive Board
  const isMember = (a) => !!mem(a);
  const heads = (a) => ((a && a.positions) || []).filter((p) => p.position === "head" || p.position === "vice_head");
  const leads = (a, committeeId) => isMember(a) && heads(a).some((p) => committeeId === undefined || p.committeeId === committeeId);
  const isHR = (a) => isMember(a) && heads(a).some((p) => p.isHR);
  const ledIds = (a) => (isMember(a) ? heads(a).map((p) => p.committeeId) : []);

  /* Event / announcement targets: leaders may target anything; a Head or
     Vice Head may only target committees they lead. */
  function targetsAllowed(a, scope) {
    if (isLeader(a)) return true;
    if (!scope || !scope.committeeIds) return leads(a);       // "can I create anything at all?"
    if (!scope.committeeIds.length) return false;             // whole-community targets are leaders only
    const mine = ledIds(a);
    return scope.committeeIds.every((id) => mine.includes(id));
  }

  /* ---------- the rules ----------
     Each rule: [human label, function(actor, scope)].
     scope may hold { committeeId, committeeIds }. With no scope the rule
     answers "can this person do this for at least one committee?" */
  const R = {
    // ----- Platform (Super Admin only) -----
    "platform.view":               ["View the platform overview and statistics", (a) => isSuper(a)],
    "platform.communities.manage": ["Create, edit, suspend and delete communities", (a) => isSuper(a)],
    "platform.president.assign":   ["Assign or change a community's President", (a) => isSuper(a)],
    "platform.users.manage":       ["Suspend and reactivate platform accounts", (a) => isSuper(a)],
    "platform.admins.manage":      ["Grant or revoke Super Admin access", (a) => isSuper(a)],
    "platform.audit.view":         ["View the platform audit trail", (a) => isSuper(a)],
    "platform.applications.review": ["Approve or reject community applications", (a) => isSuper(a)],
    "platform.inspect":            ["Read-only view of every community's members, committees, tasks, submissions, evaluations and analytics", (a) => isSuper(a)],

    // ----- Community: everyone in it -----
    "community.view":              ["View the community", (a) => isMember(a)],
    "committees.view":             ["View committees", (a) => isMember(a)],
    "members.view":                ["View the members directory", (a) => isMember(a)],
    "seasons.view":                ["View seasons and the current stone", (a) => isMember(a)],
    "tasks.view":                  ["See your tasks", (a) => isMember(a)],
    "submissions.submit":          ["Submit work for tasks", (a) => isMember(a)],
    "events.view":                 ["View events", (a) => isMember(a)],
    "events.register":             ["Register for events", (a) => isMember(a)],
    "announcements.view":          ["Read announcements", (a) => isMember(a)],
    "analytics.self":              ["View your own progress", (a) => isMember(a)],

    // ----- Community: President and Vice President -----
    "community.settings.edit":     ["Manage community settings", (a) => isLeader(a)],
    "committees.manage":           ["Create and manage committees", (a) => isLeader(a)],
    "members.remove":              ["Remove members from the community", (a) => isLeader(a)],
    "community.requests.review":   ["Approve or reject requests to join the community", (a) => isLeader(a)],
    "joinrequests.final_review":   ["Give final approval to committee join requests", (a) => isLeader(a)],
    "positions.manage":            ["Appoint, promote and demote Heads and Vice Heads", (a) => isLeader(a)],
    "nominations.decide":          ["Decide on nominations", (a) => isLeader(a)],
    "seasons.manage":              ["Create seasons and schedule the six stones", (a) => isLeader(a)],
    "audit.community":             ["View the community audit trail", (a) => isLeader(a)],

    // ----- Community: President only (protected operations) -----
    "community.delete":            ["Delete the community", (a) => isPresident(a)],
    "community.leadership.transfer": ["Change the President", (a) => isPresident(a)],
    "community.vp.assign":         ["Choose the Vice President", (a) => isPresident(a)],

    // ----- Committee scope: Head / Vice Head of THAT committee (leaders where noted) -----
    "committee.members.remove":    ["Remove members from your committee", (a, s) => isLeader(a) || leads(a, s && s.committeeId)],
    "joinrequests.head_review":    ["Approve or reject requests to join your committee", (a, s) => leads(a, s && s.committeeId)],
    "nominations.create":          ["Nominate members for Head or Vice Head", (a, s) => leads(a, s && s.committeeId)],
    "tasks.manage":                ["Create and manage tasks", (a, s) => isLeader(a) || leads(a, s && s.committeeId)],
    // Only the committee's own Head / Vice Head review work. Not the President, VP or HR.
    "submissions.review":          ["Review, approve or reject task submissions", (a, s) => leads(a, s && s.committeeId)],
    "events.manage":               ["Create and manage events", (a, s) => isMember(a) && targetsAllowed(a, s)],
    "announcements.publish":       ["Publish announcements", (a, s) => isMember(a) && targetsAllowed(a, s)],
    "evaluations.create":          ["Evaluate members of your committee", (a, s) => leads(a, s && s.committeeId)],

    // ----- HR -----
    "evaluations.review":          ["Review evaluations (approve or request revision)", (a) => isHR(a)],
    "evaluations.view_approved":   ["View approved evaluations", (a) => isLeader(a) || isHR(a)],
    "analytics.community":         ["View analytics for the whole community", (a) => isLeader(a) || isHR(a)],
    "analytics.committee":         ["View analytics for your committee", (a, s) => isLeader(a) || isHR(a) || leads(a, s && s.committeeId)],

    // ----- pseudo-permissions used only for menus -----
    // Every member can open Analytics (own progress) and Evaluations (own record).
    "analytics.any":               ["", (a) => isMember(a)],
    "evaluations.any":             ["", (a) => isMember(a)],
    "appointments.any":            ["", (a) => isLeader(a) || leads(a)],
  };

  const PLATFORM_PREFIX = "platform.";

  const Permissions = {
    isSuper, isPresident, isVP, isLeader, isMember, isHR, leads, ledIds,

    /* Main check. `scope` is optional (see above). */
    can(actor, perm, scope) {
      if (!actor || !actor.user || actor.user.status === "suspended") return false;
      const rule = R[perm];
      if (!rule) return false;
      if (perm.indexOf(PLATFORM_PREFIX) === 0) return rule[1](actor, scope);
      // A suspended community freezes everything except looking at it.
      if (actor.community && actor.community.status !== "active" && perm !== "community.view") return false;
      return rule[1](actor, scope);
    },

    /* Rule label (human readable). */
    label(perm) { return R[perm] ? R[perm][0] : perm; },

    /* Everything this actor can do, as readable labels (dashboard card). */
    describe(actor) {
      return Object.keys(R).filter((p) => R[p][0] && Permissions.can(actor, p)).map((p) => R[p][0]);
    },

    /* The experience(s) a person has in a community, strongest first.
       Used for the role pill and to explain the dashboard. */
    experiences(actor) {
      const out = [];
      if (isSuper(actor)) out.push("Platform Super Admin");
      if (isPresident(actor)) out.push("President");
      else if (isVP(actor)) out.push("Vice President");
      heads(actor).forEach((p) => out.push(`${POSITIONS[p.position].label.replace("Committee ", "")}, ${p.committeeName || "committee"}`));
      if (isHR(actor)) out.push("HR");
      if (isMember(actor) && !isLeader(actor) && !heads(actor).length) out.push("Member");
      return out;
    },

    /* Short text for the role pill. */
    pillLabel(actor) {
      if (isPresident(actor)) return "President";
      if (isVP(actor)) return "Vice President";
      const h = heads(actor);
      if (h.length) {
        const first = h[0];
        const base = first.position === "head" ? "Head" : "Vice Head";
        return isHR(actor) ? `HR ${base}` : base;
      }
      if (isMember(actor)) return "Member";
      return isSuper(actor) ? "Super Admin" : "Guest";
    },

    /* Can this actor change `targetRole` members at all? (used by tests/UI) */
    isExecutiveBoard: isLeader,
  };
  return Permissions;
})();
