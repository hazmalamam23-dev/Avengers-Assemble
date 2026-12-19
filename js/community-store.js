/* =====================================================================
   community-store.js — communities, committees, memberships, the
   two-step committee join workflow, positions, nominations.

   Reads come from the server snapshot loaded by api.js. Every change is
   a request to api.php: the server re-checks the acting user, the
   community/committee ids, the permission and every business rule, writes
   an audit entry in the same transaction and returns { ok, ... } or
   { ok:false, error, field }. The functions below then refresh the
   snapshot and return the new row for the page to display.

   Separate relationships (as required):
     memberships       user <-> community   role: president | vice_president | member
     committee_members user <-> committee   position: head | vice_head | member
   An active community "member" must always have >= 1 active committee.
   The President and Vice President (Executive Board) are leaders and are
   not required to sit in a committee.
   ===================================================================== */
const Communities = (() => {
  const { raw } = Store;
  const KEY = {
    COMMUNITIES: "aa_communities",
    MEMBERSHIPS: "aa_memberships",
    COMMITTEES: "aa_committees",
    COMMITTEE_MEMBERS: "aa_committee_members",
    JOIN_REQUESTS: "aa_join_requests",
    POSITIONS: "aa_positions",
    NOMINATIONS: "aa_nominations",
    COMMUNITY_REQUESTS: "aa_community_requests",   // request to join a COMMUNITY (reviewed by President / VP)
    APPLICATIONS: "aa_community_applications",     // request to ESTABLISH a community (reviewed by a Super Admin)
  };
  const CATEGORIES = ["Technology", "Academic", "Arts & Culture", "Sports", "Volunteering", "Business", "Other"];
  const COMMUNITY_TABLES = [
    KEY.MEMBERSHIPS, KEY.COMMITTEES, KEY.COMMITTEE_MEMBERS, KEY.JOIN_REQUESTS, KEY.POSITIONS, KEY.NOMINATIONS, KEY.COMMUNITY_REQUESTS,
    "aa_seasons", "aa_tasks", "aa_submissions", "aa_events", "aa_event_regs", "aa_announcements", "aa_evaluations",
  ];

  const rd = (k) => raw.read(k, []);
  const DENIED = { ok: false, error: "You do not have permission to do that." };
  const fail = (error, field) => ({ ok: false, error, field });
  const me = () => Store.currentUser();
  const getUser = (id) => raw.getUsers().find((u) => u.id === id) || null;
  const uname = (id) => (getUser(id) || {}).username || "Unknown user";
  const publicUser = (id) => Store.publicUser(getUser(id));
  const byId = (list, id) => list.find((x) => String(x.id) === String(id)) || null;
  const refresh = () => Api.refresh(true);
  const reload = async (listKey, id) => { await refresh(); return byId(rd(listKey), id); };

  /* ---------------- reading ---------------- */
  const all = () => rd(KEY.COMMUNITIES);
  const get = (id) => byId(all(), id);
  const committee = (id) => byId(rd(KEY.COMMITTEES), id);
  const membershipOf = (userId, communityId) =>
    rd(KEY.MEMBERSHIPS).find((m) => m.userId === userId && m.communityId === communityId) || null;
  const activeMembers = (communityId) =>
    rd(KEY.MEMBERSHIPS).filter((m) => m.communityId === communityId && m.status === "active");
  const memberCount = (communityId) => activeMembers(communityId).length;
  const committeesOf = (communityId) =>
    rd(KEY.COMMITTEES).filter((c) => c.communityId === communityId).sort((a, b) => a.name.localeCompare(b.name));
  const activeCommitteeRows = (userId, communityId) =>
    rd(KEY.COMMITTEE_MEMBERS).filter((r) => r.userId === userId && r.communityId === communityId && r.status === "active");
  const activeCommitteeCount = (userId, communityId) => activeCommitteeRows(userId, communityId).length;

  /* Who is acting, in which community (see permissions.js). */
  function actor(user, communityId) {
    if (!user) return null;
    const community = communityId ? get(communityId) : null;
    const membership = community ? membershipOf(user.id, communityId) : null;
    let positions = [];
    if (community && membership && membership.status === "active") {
      positions = activeCommitteeRows(user.id, communityId).map((r) => {
        const c = committee(r.committeeId);
        return { committeeId: r.committeeId, position: r.position, isHR: !!(c && c.isHR), committeeName: c ? c.name : "" };
      });
    }
    return { user, community, membership, positions };
  }
  function can(perm, communityId, scope) {
    const u = me();
    return !!u && Permissions.can(actor(u, communityId), perm, scope);
  }
  const guard = (perm, communityId, scope) => (can(perm, communityId, scope) ? null : DENIED);

  /* ---------------- active community (remembered per user) ---------------- */
  const ctxKey = (userId) => "aa_ctx_" + userId;
  function setCurrent(user, communityId) {
    try { localStorage.setItem(ctxKey(user.id), communityId); } catch (e) { /* ignore */ }
  }
  function switchable(user) {
    if (!user) return [];
    return rd(KEY.MEMBERSHIPS)
      .filter((m) => m.userId === user.id && m.status === "active")
      .map((m) => ({ community: get(m.communityId), membership: m }))
      .filter((o) => o.community)
      .sort((a, b) => a.community.name.localeCompare(b.community.name));
  }
  /* { community, membership, actor, pill, experiences } or null.
     A Super Admin who belongs to no community simply has no context. */
  function context(user) {
    const options = switchable(user);
    if (!options.length) return null;
    let saved = null;
    try { saved = localStorage.getItem(ctxKey(user.id)); } catch (e) { /* ignore */ }
    const pick = options.find((o) => String(o.community.id) === String(saved)) || options[0];
    const a = actor(user, pick.community.id);
    return { community: pick.community, membership: pick.membership, actor: a, pill: Permissions.pillLabel(a), experiences: Permissions.experiences(a) };
  }

  /* =====================================================================
     COMMUNITIES (Super Admin creates/edits/suspends/deletes; leaders edit info)
     ===================================================================== */
  async function createCommunity({ name, description, presidentId, category }) {
    const res = await Api.post("create_community", { name, description, category, presidentId });
    if (!res.ok) return res;
    const id = res.community ? res.community.id : null;
    const community = id ? (await reload(KEY.COMMUNITIES, id)) : null;
    return { ok: true, community: community || res.community };
  }

  async function updateCommunity(id, { name, description, category }) {
    const res = await Api.post("update_community", { id, name, description, category });
    if (!res.ok) return res;
    const community = res.community ? (await reload(KEY.COMMUNITIES, res.community.id)) : get(id);
    return { ok: true, community: community || res.community || null };
  }

  async function setCommunityStatus(id, status) {
    const res = await Api.post("set_community_status", { id, status });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  async function deleteCommunity(id, confirmName) {
    const res = await Api.post("delete_community", { id, confirmName });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* ---------------- President / Vice President ---------------- */
  async function assignPresident(communityId, newUserId, previous) {
    const res = await Api.post("assign_president", { communityId, userId: newUserId, previous });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* Only the President chooses the Vice President (a single seat). userId = null empties it. */
  async function assignVicePresident(communityId, userId) {
    const res = await Api.post("assign_vice_president", { communityId, userId: userId || null });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* ---------------- committees ---------------- */
  async function createCommittee({ communityId, name, description, isHR }) {
    const res = await Api.post("create_committee", { communityId, name, description, isHR: !!isHR });
    if (!res.ok) return res;
    const row = res.committee ? await reload(KEY.COMMITTEES, res.committee.id) : null;
    return { ok: true, committee: row || res.committee };
  }

  async function updateCommittee(id, { name, description, isHR }) {
    const res = await Api.post("update_committee", { id, name, description, isHR: !!isHR });
    if (!res.ok) return res;
    const row = await reload(KEY.COMMITTEES, id);
    return { ok: true, committee: row };
  }

  async function deleteCommittee(id) {
    const res = await Api.post("delete_committee", { id });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* Members of one committee (visible to every member of that community). */
  function committeeMembers(committeeId) {
    const t = committee(committeeId);
    if (!t || !can("committees.view", t.communityId)) return [];
    const order = { head: 0, vice_head: 1, member: 2 };
    return rd(KEY.COMMITTEE_MEMBERS)
      .filter((r) => r.committeeId === committeeId && r.status === "active")
      .map((r) => Object.assign({}, r, { user: publicUser(r.userId) }))
      .filter((r) => r.user)
      .sort((a, b) => order[a.position] - order[b.position] || a.user.username.localeCompare(b.user.username));
  }

  async function removeFromCommittee(committeeId, userId) {
    const res = await Api.post("remove_committee_member", { committeeId, userId });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  async function leaveCommittee(committeeId) {
    const res = await Api.post("leave_committee", { committeeId });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* ---------------- community members ---------------- */
  /* Directory: every active member with their committees. Needs members.view. */
  function directory(communityId) {
    if (!can("members.view", communityId)) return [];
    const rows = rd(KEY.COMMITTEE_MEMBERS).filter((r) => r.communityId === communityId && r.status === "active");
    const cms = committeesOf(communityId);
    return activeMembers(communityId)
      .map((m) => {
        const mine = rows.filter((r) => r.userId === m.userId).map((r) => ({ position: r.position, committee: cms.find((c) => c.id === r.committeeId) })).filter((x) => x.committee);
        return Object.assign({}, m, { user: publicUser(m.userId), committees: mine });
      })
      .filter((m) => m.user)
      .sort((a, b) => a.user.username.localeCompare(b.user.username));
  }

  async function removeFromCommunity(communityId, userId) {
    const res = await Api.post("remove_member", { communityId, userId });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  async function leaveCommunity(communityId) {
    const res = await Api.post("leave_community", { communityId });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* =====================================================================
     JOINING A COMMITTEE — two approvals (Head/Vice Head, then President/VP)
     status: pending_head -> pending_final -> approved   (or rejected / cancelled)
     Only the final approval creates the membership, so an active member
     can never exist without a committee.
     ===================================================================== */
  const OPEN = ["pending_head", "pending_final"];

  async function requestJoin(communityId, committeeId) {
    const res = await Api.post("request_join", { communityId, committeeId });
    if (!res.ok) return res;
    const request = res.request ? await reload(KEY.JOIN_REQUESTS, res.request.id) : null;
    return { ok: true, request: request || res.request };
  }

  async function cancelRequest(requestId) {
    const res = await Api.post("cancel_join", { id: requestId });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* Step 1: the committee's own Head or Vice Head. */
  async function headReview(requestId, approve, reason) {
    const res = await Api.post("head_review", { id: requestId, approve: !!approve, reason: reason || "" });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* Step 2: President or Vice President. Must be a different person than step 1. */
  async function finalReview(requestId, approve, reason) {
    const res = await Api.post("final_review", { id: requestId, approve: !!approve, reason: reason || "" });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  function decorateRequest(r) {
    const t = committee(r.committeeId);
    return Object.assign({}, r, {
      user: publicUser(r.userId), committeeName: t ? t.name : "(deleted committee)", communityName: (get(r.communityId) || {}).name || "",
      headApprover: r.headApproval ? uname(r.headApproval.by) : null, finalApprover: r.finalApproval ? uname(r.finalApproval.by) : null,
      rejecter: r.rejection ? uname(r.rejection.by) : null,
    });
  }

  /* What THIS person may act on right now, in a community. */
  function requestsFor(communityId) {
    const u = me();
    const a = actor(u, communityId);
    const reqs = rd(KEY.JOIN_REQUESTS).filter((r) => r.communityId === communityId);
    return {
      awaitingHead: reqs.filter((r) => r.status === "pending_head" && Permissions.can(a, "joinrequests.head_review", { committeeId: r.committeeId })).map(decorateRequest),
      awaitingFinal: reqs.filter((r) => r.status === "pending_final" && Permissions.can(a, "joinrequests.final_review")).map(decorateRequest),
    };
  }
  /* All of the signed-in user's own requests (any community). */
  function myRequests(userId) {
    return rd(KEY.JOIN_REQUESTS).filter((r) => r.userId === userId).map(decorateRequest).sort((a, b) => b.requestedAt.localeCompare(a.requestedAt));
  }
  /* Full request history of a community (leaders only): both approvals and approvers. */
  function requestHistory(communityId) {
    if (!can("joinrequests.final_review", communityId)) return [];
    return rd(KEY.JOIN_REQUESTS).filter((r) => r.communityId === communityId).map(decorateRequest).sort((a, b) => b.requestedAt.localeCompare(a.requestedAt));
  }

  /* Memberships + open requests of one user (communities page). */
  function mine(userId) {
    const memberships = rd(KEY.MEMBERSHIPS)
      .filter((m) => m.userId === userId && m.status === "active")
      .map((m) => Object.assign({}, m, { community: get(m.communityId), committees: activeCommitteeRows(userId, m.communityId).map((r) => ({ position: r.position, committee: committee(r.committeeId) })).filter((x) => x.committee) }))
      .filter((m) => m.community);
    return { memberships, requests: myRequests(userId).filter((r) => OPEN.includes(r.status)) };
  }

  /* =====================================================================
     COMMUNITY JOIN REQUESTS (member -> community, reviewed by President / VP)
     Membership of a COMMUNITY is not membership of a COMMITTEE. Approval here
     makes the person a community member with NO committee yet; they then
     request a committee (two-stage approval, unchanged).
     ===================================================================== */
  function decorateCR(r) {
    return Object.assign({}, r, {
      user: publicUser(r.userId), communityName: (get(r.communityId) || {}).name || "",
      decider: r.decidedBy ? uname(r.decidedBy) : null,
    });
  }
  /* How the signed-in person relates to a community right now. */
  function relationTo(userId, communityId) {
    const m = membershipOf(userId, communityId);
    if (m && m.status === "active") return { state: "member", role: m.role, committees: activeCommitteeCount(userId, communityId) };
    if (m && m.status === "removed") return { state: "removed" };
    const reqs = rd(KEY.COMMUNITY_REQUESTS).filter((r) => r.userId === userId && r.communityId === communityId)
      .sort((a, b) => b.requestedAt.localeCompare(a.requestedAt));
    if (reqs[0] && reqs[0].status === "pending") return { state: "pending", request: reqs[0] };
    if (reqs[0] && reqs[0].status === "rejected") return { state: "rejected", request: reqs[0] };
    return { state: "none" };
  }
  async function requestCommunity(communityId) {
    const res = await Api.post("request_community", { communityId });
    if (!res.ok) return res;
    const request = res.request ? await reload(KEY.COMMUNITY_REQUESTS, res.request.id) : null;
    return { ok: true, request: request || res.request };
  }
  async function cancelCommunityRequest(requestId) {
    const res = await Api.post("cancel_community_request", { id: requestId });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }
  async function reviewCommunityRequest(requestId, approve, reason) {
    const res = await Api.post("review_community_request", { id: requestId, approve: !!approve, reason: reason || "" });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }
  /* Pending requests the signed-in President / VP may decide. */
  function communityRequestsFor(communityId) {
    if (!can("community.requests.review", communityId)) return [];
    return rd(KEY.COMMUNITY_REQUESTS).filter((r) => r.communityId === communityId && r.status === "pending").map(decorateCR);
  }
  function communityRequestHistory(communityId) {
    if (!can("community.requests.review", communityId)) return [];
    return rd(KEY.COMMUNITY_REQUESTS).filter((r) => r.communityId === communityId).map(decorateCR).sort((a, b) => b.requestedAt.localeCompare(a.requestedAt));
  }
  function myCommunityRequests(userId) {
    return rd(KEY.COMMUNITY_REQUESTS).filter((r) => r.userId === userId).map(decorateCR).sort((a, b) => b.requestedAt.localeCompare(a.requestedAt));
  }
  /* Active member with no committee yet (needs to request one). */
  const needsCommittee = (userId, communityId) => {
    const m = membershipOf(userId, communityId);
    return !!(m && m.status === "active" && activeCommitteeCount(userId, communityId) < 1);
  };

  /* =====================================================================
     COMMUNITY APPLICATIONS (President account -> Super Admin)
     Submitting grants NOTHING. Only approval by a Super Admin creates the
     community and makes the applicant its initial President.
     ===================================================================== */
  function decorateApp(a) {
    return Object.assign({}, a, { applicant: publicUser(a.applicantId), decider: a.decidedBy ? uname(a.decidedBy) : null });
  }
  async function submitApplication(fields) {
    const res = await Api.post("submit_application", {
      name: fields.name, description: fields.description, category: fields.category, purpose: fields.purpose,
    });
    if (!res.ok) return res;
    const app = res.application ? await reload(KEY.APPLICATIONS, res.application.id) : null;
    return { ok: true, application: app || res.application };
  }
  async function cancelApplication(id) {
    const res = await Api.post("cancel_application", { id });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }
  async function reviewApplication(id, approve, reason) {
    const res = await Api.post("review_application", { id, approve: !!approve, reason: reason || "" });
    if (!res.ok) return res;
    await refresh();
    return { ok: true, communityId: res.communityId || null };
  }
  function applications() {
    const u = me();
    if (!u || !Permissions.can(actor(u, null), "platform.applications.review")) return [];
    return rd(KEY.APPLICATIONS).map(decorateApp).sort((a, b) => b.submittedAt.localeCompare(a.submittedAt));
  }
  function myApplications(userId) {
    return rd(KEY.APPLICATIONS).filter((x) => x.applicantId === userId).map(decorateApp).sort((a, b) => b.submittedAt.localeCompare(a.submittedAt));
  }

  /* =====================================================================
     APPOINTMENTS — only the President / Vice President decide
     ===================================================================== */
  async function appoint({ committeeId, userId, position, reason, nominationId }) {
    const res = await Api.post("appoint", {
      committeeId, userId, position, reason: reason || "", nominationId: nominationId || null,
    });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  async function demote({ committeeId, userId, reason }) {
    const res = await Api.post("demote", { committeeId, userId, reason: reason || "" });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* Position history. Leaders see everything; a Head/Vice Head sees their own
     committees; every member sees their own history. */
  function positionHistory(communityId, filter) {
    const u = me();
    const a = actor(u, communityId);
    if (!Permissions.can(a, "community.view", null)) return [];
    const leader = Permissions.isLeader(a);
    const led = Permissions.ledIds(a);
    const f = filter || {};
    return rd(KEY.POSITIONS)
      .filter((p) => p.communityId === communityId)
      .filter((p) => leader || p.memberId === u.id || (p.committeeId && led.includes(p.committeeId)))
      .filter((p) => !f.memberId || p.memberId === f.memberId)
      .filter((p) => !f.committeeId || p.committeeId === f.committeeId)
      .map((p) => Object.assign({}, p, {
        memberName: uname(p.memberId), decidedByName: p.decidedBy ? uname(p.decidedBy) : "System",
        committeeName: p.committeeId ? (committee(p.committeeId) || {}).name || "(deleted)" : "Community",
      }))
      .sort((x, y) => y.at.localeCompare(x.at));
  }

  /* ---------------- nominations (recommendations only) ---------------- */
  async function nominate({ committeeId, nomineeId, position, reason }) {
    const res = await Api.post("nominate", { committeeId, nomineeId, position, reason: reason || "" });
    if (!res.ok) return res;
    const nomination = res.nomination ? await reload(KEY.NOMINATIONS, res.nomination.id) : null;
    return { ok: true, nomination: nomination || res.nomination };
  }

  /* President / VP decide. A nomination is only a recommendation. */
  async function decideNomination(id, accept, reason) {
    const res = await Api.post("decide_nomination", { id, accept: !!accept, reason: reason || "" });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  function nominations(communityId) {
    const u = me();
    const a = actor(u, communityId);
    const leader = Permissions.isLeader(a);
    const led = Permissions.ledIds(a);
    return rd(KEY.NOMINATIONS)
      .filter((n) => n.communityId === communityId && (leader || led.includes(n.committeeId)))
      .map((n) => Object.assign({}, n, { nomineeName: uname(n.nomineeId), nominatedByName: uname(n.nominatedBy), decidedByName: n.decidedBy ? uname(n.decidedBy) : null, committeeName: (committee(n.committeeId) || {}).name || "(deleted)" }))
      .sort((x, y) => y.createdAt.localeCompare(x.createdAt));
  }

  /* ---------------- account deletion rules ----------------
     The server enforces these on delete_account. Kept for the profile page's
     friendly pre-check. */
  function accountDeleteBlocker(user) {
    const pres = rd(KEY.MEMBERSHIPS).find((m) => m.userId === user.id && m.role === "president" && m.status === "active");
    if (pres) return `You are the President of “${(get(pres.communityId) || {}).name}”. Transfer the presidency before deleting your account.`;
    const admins = raw.getUsers().filter((x) => x.platformRole === "super_admin" && x.status !== "suspended");
    if (user.platformRole === "super_admin" && admins.length <= 1) return "You are the only Super Admin. Grant Super Admin to another account before deleting yours.";
    return null;
  }
  /* No browser data to purge: the server marks the account deleted. */
  function purgeUser() { /* server-side */ }

  return {
    KEY, COMMUNITY_TABLES,
    all, get, committee, committeesOf, committeeMembers, membershipOf, activeMembers, memberCount, directory,
    actor, can, guard, setCurrent, switchable, context, mine,
    createCommunity, updateCommunity, setCommunityStatus, deleteCommunity, assignPresident, assignVicePresident,
    createCommittee, updateCommittee, deleteCommittee, removeFromCommittee, leaveCommittee, removeFromCommunity, leaveCommunity,
    CATEGORIES, relationTo, requestCommunity, cancelCommunityRequest, reviewCommunityRequest, communityRequestsFor, communityRequestHistory, myCommunityRequests, needsCommittee,
    submitApplication, cancelApplication, reviewApplication, applications, myApplications,
    requestJoin, cancelRequest, headReview, finalReview, requestsFor, myRequests, requestHistory,
    appoint, demote, positionHistory, nominate, decideNomination, nominations,
    accountDeleteBlocker, purgeUser, activeCommitteeCount, uname,
  };
})();
