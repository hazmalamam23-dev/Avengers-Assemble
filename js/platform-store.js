/* =====================================================================
   platform-store.js — platform-level administration (Super Admin).

   A Super Admin has platform-wide administration AND read-only visibility
   into every community: members, committees, tasks, submissions,
   evaluations, analytics and administrative records (inspect() below).
   Visibility is READ-ONLY: the Super Admin does not review submissions or
   evaluations (committee Heads/Vice Heads do) and does not need to join a
   community.

   Reads come from the server snapshot (the bootstrap sends a Super Admin
   the full read-only snapshot). Every change is a request to api.php; the
   server enforces the last-Super-Admin protections and writes the audit
   entry inside the same transaction.
   ===================================================================== */
const Platform = (() => {
  const { raw } = Store;
  const rd = (k) => raw.read(k, []);
  const DENIED = { ok: false, error: "You do not have permission to do that." };
  const fail = (error) => ({ ok: false, error });
  const me = () => Store.currentUser();
  const can = (perm) => !!me() && Permissions.can(Communities.actor(me(), null), perm);
  const uname = (id) => (id && (raw.getUsers().find((u) => u.id === id) || {}).username) || (id ? "Unknown user" : "System");
  const refresh = () => Api.refresh(true);

  const activeAdmins = () => raw.getUsers().filter((u) => u.platformRole === "super_admin" && u.status !== "suspended");

  /* ---------- overview: real counts only ---------- */
  function overview() {
    if (!can("platform.view")) return null;
    const users = raw.getUsers();
    const communities = Communities.all();
    const count = (k) => rd(k).length;
    return {
      users: users.length,
      suspendedUsers: users.filter((u) => u.status === "suspended").length,
      superAdmins: users.filter((u) => u.platformRole === "super_admin").length,
      communities: communities.length,
      suspendedCommunities: communities.filter((c) => c.status === "suspended").length,
      memberships: rd(Communities.KEY.MEMBERSHIPS).filter((m) => m.status === "active").length,
      committees: count(Communities.KEY.COMMITTEES),
      seasons: count("aa_seasons"),
      tasks: count("aa_tasks"),
      submissions: count("aa_submissions"),
      events: count("aa_events"),
      announcements: count("aa_announcements"),
      approvedEvaluations: rd("aa_evaluations").filter((e) => e.status === "approved").length,
    };
  }

  /* One row per community with basic statistics (no internal data). */
  function communityRows() {
    if (!can("platform.view")) return [];
    const tasks = rd("aa_tasks"), seasons = rd("aa_seasons"), events = rd("aa_events");
    return Communities.all().map((c) => {
      const members = Communities.activeMembers(c.id);
      const pres = members.find((m) => m.role === "president");
      const vp = members.find((m) => m.role === "vice_president");
      return {
        community: c,
        president: pres ? uname(pres.userId) : null,
        presidentId: pres ? pres.userId : null,
        vicePresident: vp ? uname(vp.userId) : null,
        members: members.length,
        committees: Communities.committeesOf(c.id).length,
        seasons: seasons.filter((s) => s.communityId === c.id).length,
        tasks: tasks.filter((t) => t.communityId === c.id).length,
        events: events.filter((e) => e.communityId === c.id).length,
      };
    }).sort((a, b) => a.community.name.localeCompare(b.community.name));
  }

  /* Administrative structure of one community: who leads what. */
  function communityStructure(communityId) {
    if (!can("platform.view")) return null;
    const c = Communities.get(communityId);
    if (!c) return null;
    const members = Communities.activeMembers(communityId);
    const pres = members.find((m) => m.role === "president");
    const vp = members.find((m) => m.role === "vice_president");
    const rows = rd(Communities.KEY.COMMITTEE_MEMBERS).filter((r) => r.communityId === communityId && r.status === "active");
    return {
      community: c,
      president: pres ? uname(pres.userId) : null,
      vicePresident: vp ? uname(vp.userId) : null,
      members: members.length,
      committees: Communities.committeesOf(communityId).map((t) => {
        const mine = rows.filter((r) => r.committeeId === t.id);
        const head = mine.find((r) => r.position === "head");
        const vice = mine.find((r) => r.position === "vice_head");
        return { committee: t, head: head ? uname(head.userId) : null, viceHead: vice ? uname(vice.userId) : null, members: mine.length };
      }),
    };
  }

  /* ---------- read-only inspector: everything inside one community ---------- */
  function inspect(communityId) {
    if (!can("platform.inspect")) return null;
    const c = Communities.get(communityId);
    if (!c) return null;
    const by = (k) => rd(k).filter((r) => r.communityId === communityId);
    const members = Communities.activeMembers(communityId).map((m) => {
      const u = raw.getUsers().find((x) => x.id === m.userId);
      return { userId: m.userId, username: u ? u.username : "Unknown user", email: u ? (u.email || "") : "", role: m.role, joinedAt: m.joinedAt,
        committees: [] };
    });
    const seats = by(Communities.KEY.COMMITTEE_MEMBERS).filter((r) => r.status === "active");
    members.forEach((m) => {
      m.committees = seats.filter((r) => r.userId === m.userId).map((r) => ({ name: (Communities.committee(r.committeeId) || {}).name || "?", position: r.position }));
    });
    const tasks = by("aa_tasks"), subs = by("aa_submissions"), evals = by("aa_evaluations").filter((e) => e.status !== "draft");
    const tally = (list, key) => list.reduce((o, x) => { o[x[key]] = (o[x[key]] || 0) + 1; return o; }, {});
    return {
      community: c,
      structure: communityStructure(communityId),
      members,
      committees: Communities.committeesOf(communityId),
      seasons: by("aa_seasons"),
      tasks: tasks.map((t) => Object.assign({}, t, { committee: (Communities.committee(t.committeeId) || {}).name || "" })),
      submissions: subs.map((x) => Object.assign({}, x, { by: uname(x.userId), taskTitle: (tasks.find((t) => t.id === x.taskId) || {}).title || "(deleted task)" })),
      evaluations: evals.map((e) => Object.assign({}, e, { subject: uname(e.subjectId), author: uname(e.authorId) })),
      events: by("aa_events"),
      announcements: by("aa_announcements"),
      communityRequests: by(Communities.KEY.COMMUNITY_REQUESTS).map((r) => Object.assign({}, r, { user: uname(r.userId) })),
      committeeRequests: by(Communities.KEY.JOIN_REQUESTS).map((r) => Object.assign({}, r, { user: uname(r.userId) })),
      analytics: {
        members: members.length, committees: Communities.committeesOf(communityId).length,
        membersWithoutCommittee: members.filter((m) => !m.committees.length).length,
        tasksByStatus: tally(tasks, "status"), submissionsByStatus: tally(subs, "status"), evaluationsByStatus: tally(evals, "status"),
      },
      audit: rd("aa_audit").filter((a) => a.communityId === communityId).slice(0, 100),
    };
  }

  /* ---------- platform accounts ---------- */
  function users() {
    if (!can("platform.users.manage") && !can("platform.view")) return [];
    const memberships = rd(Communities.KEY.MEMBERSHIPS).filter((m) => m.status === "active");
    return Store.listUsers().map((u) => Object.assign({}, u, {
      communities: memberships.filter((m) => m.userId === u.id).map((m) => ({ name: (Communities.get(m.communityId) || {}).name || "?", role: m.role })),
    })).sort((a, b) => a.username.localeCompare(b.username));
  }

  async function setUserStatus(userId, status) {
    const res = await Api.post("set_user_status", { userId, status });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  async function setSuperAdmin(userId, grant) {
    const res = await Api.post("set_super_admin", { userId, grant: !!grant });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* ---------- audit trail ---------- */
  /* filter: { communityId, q, action }. Platform log needs platform.audit.view;
     a community's own log needs audit.community in THAT community. The
     snapshot only contains rows the server allows this user to see. */
  function auditLog(filter) {
    const f = filter || {};
    const platform = can("platform.audit.view");
    if (f.communityId) {
      if (!platform && !Communities.can("audit.community", f.communityId)) return [];
    } else if (!platform) return [];
    const q = (f.q || "").trim().toLowerCase();
    return rd(Store.raw.KEYS.AUDIT_KEY)
      .filter((a) => !f.communityId || a.communityId === f.communityId)
      .filter((a) => !f.action || a.action.indexOf(f.action) === 0)
      .map((a) => Object.assign({}, a, {
        actorName: uname(a.actorId), targetName: a.targetId ? uname(a.targetId) : "",
        communityName: a.communityId ? (Communities.get(a.communityId) || {}).name || "(deleted)" : "",
      }))
      .filter((a) => !q || [a.action, a.actorName, a.targetName, a.communityName, a.detail, a.entity].join(" ").toLowerCase().includes(q))
      .sort((x, y) => y.at.localeCompare(x.at))
      .slice(0, 500);
  }

  return { inspect, overview, communityRows, communityStructure, users, setUserStatus, setSuperAdmin, auditLog, activeAdmins };
})();
