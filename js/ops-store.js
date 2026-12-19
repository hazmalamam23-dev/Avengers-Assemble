/* =====================================================================
   ops-store.js — events (with registration + attendance) and
   announcements, both scoped to the whole community or to chosen
   committees.

   Reads come from the server snapshot; every change is a request to
   api.php (the server checks permissions, targets, times, capacity and
   attendance, and writes the audit entry).
   Scope: committeeIds = []  -> whole community (leaders only may target it)
          committeeIds = [..] -> only those committees
   Visibility: leaders see everything; everyone else sees whole-community
   items plus items targeted at a committee they belong to.
   Managing: leaders any item; a Head/Vice Head only items whose targets
   are ALL committees they lead (rule `targetsAllowed` in permissions.js).
   ===================================================================== */
const Ops = (() => {
  const { raw } = Store;
  const K = { E: "aa_events", R: "aa_event_regs", A: "aa_announcements" };
  const rd = (k) => raw.read(k, []);
  /* Event times are local "datetime-local" strings in the APP timezone
     reported by the server; compare them with the server's local now. */
  const nowLocal = () => Api.nowLocal();
  const DENIED = { ok: false, error: "You do not have permission to do that." };
  const fail = (error, field) => ({ ok: false, error, field });
  const me = () => Store.currentUser();
  const uname = (id) => (raw.getUsers().find((u) => u.id === id) || {}).username || "Unknown user";
  const can = (perm, cid, scope) => Communities.can(perm, cid, scope);
  const byId = (list, id) => list.find((x) => String(x.id) === String(id)) || null;
  const refresh = () => Api.refresh(true);
  const reload = async (key, id) => { await refresh(); return byId(rd(key), id); };

  function visible(item, a) {
    if (Permissions.isLeader(a)) return true;
    if (!item.committeeIds.length) return true;
    const mine = a.positions.map((p) => p.committeeId);
    return item.committeeIds.some((i) => mine.includes(i));
  }
  const targetNames = (ids) => (ids.length ? ids.map((i) => (Communities.committee(i) || {}).name || "(deleted)").join(", ") : "Whole community");

  /* ---------------- events ---------------- */
  async function createEvent({ communityId, committeeIds, title, description, location, startsAt, endsAt, capacity }) {
    const res = await Api.post("create_event", {
      communityId, committeeIds: committeeIds || [], title, description, location, startsAt,
      endsAt: endsAt || "", capacity: capacity === "" || capacity == null ? 0 : capacity,
    });
    if (!res.ok) return res;
    const event = res.eventId ? await reload(K.E, res.eventId) : null;
    return { ok: true, event };
  }
  async function updateEvent(id, v) {
    const res = await Api.post("update_event", {
      id, title: v.title, description: v.description, location: v.location, startsAt: v.startsAt,
      endsAt: v.endsAt || "", capacity: v.capacity === "" || v.capacity == null ? 0 : v.capacity,
      committeeIds: v.committeeIds || [],
    });
    if (!res.ok) return res;
    const event = await reload(K.E, id);
    return { ok: true, event };
  }
  async function setEventStatus(id, status) {
    const res = await Api.post("set_event_status", { id, status });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }
  async function deleteEvent(id) {
    const res = await Api.post("delete_event", { id });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }
  function decorateEvent(e, u) {
    const regs = rd(K.R).filter((r) => r.eventId === e.id && r.status !== "cancelled");
    const mine = u ? rd(K.R).find((r) => r.eventId === e.id && r.userId === u.id && r.status !== "cancelled") || null : null;
    const ended = (e.endsAt || e.startsAt) < nowLocal();
    return Object.assign({}, e, {
      targetLabel: targetNames(e.committeeIds), registered: regs.length, attended: regs.filter((r) => r.status === "attended").length, mine, ended,
      full: !!e.capacity && regs.length >= e.capacity,
      canManage: !!u && can("events.manage", e.communityId, { committeeIds: e.committeeIds }),
    });
  }
  function events(communityId) {
    const u = me();
    if (!u || !can("events.view", communityId)) return [];
    const a = Communities.actor(u, communityId);
    return rd(K.E).filter((e) => e.communityId === communityId && visible(e, a)).map((e) => decorateEvent(e, u)).sort((x, y) => x.startsAt.localeCompare(y.startsAt));
  }
  /* Registration: any member who can see the event, until it ends. */
  async function register(eventId) {
    const res = await Api.post("register_event", { eventId });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }
  async function unregister(eventId) {
    const res = await Api.post("unregister_event", { eventId });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }
  /* Attendance: only people who may manage that event. */
  function attendees(eventId) {
    const e = byId(rd(K.E), eventId);
    if (!me() || !e || !can("events.manage", e.communityId, { committeeIds: e.committeeIds })) return [];
    return rd(K.R).filter((r) => r.eventId === eventId && r.status !== "cancelled").map((r) => Object.assign({}, r, { user: Store.publicUser(raw.getUsers().find((x) => x.id === r.userId)) })).filter((r) => r.user);
  }
  async function markAttendance(registrationId, attended) {
    const res = await Api.post("mark_attendance", { registrationId, attended: !!attended });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* ---------------- announcements ---------------- */
  async function publish({ communityId, committeeIds, title, body }) {
    const res = await Api.post("publish_announcement", { communityId, committeeIds: committeeIds || [], title, body });
    if (!res.ok) return res;
    const announcement = res.announcementId ? await reload(K.A, res.announcementId) : null;
    return { ok: true, announcement };
  }
  async function deleteAnnouncement(id) {
    const res = await Api.post("delete_announcement", { id });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }
  function announcements(communityId) {
    const u = me();
    if (!u || !can("announcements.view", communityId)) return [];
    const act = Communities.actor(u, communityId);
    return rd(K.A).filter((a) => a.communityId === communityId && visible(a, act))
      .map((a) => Object.assign({}, a, { targetLabel: targetNames(a.committeeIds), authorName: uname(a.createdBy), canManage: can("announcements.publish", communityId, { committeeIds: a.committeeIds }) }))
      .sort((x, y) => y.createdAt.localeCompare(x.createdAt));
  }
  /* Committees the signed-in person may target (all for leaders; led ones for Head/VH). */
  function targetable(communityId) {
    const u = me();
    if (!u) return { whole: false, committees: [] };
    const a = Communities.actor(u, communityId);
    const whole = Permissions.isLeader(a);
    const all = Communities.committeesOf(communityId);
    return { whole, committees: whole ? all : all.filter((c) => Permissions.ledIds(a).includes(c.id)) };
  }

  return { createEvent, updateEvent, setEventStatus, deleteEvent, events, register, unregister, attendees, markAttendance, publish, deleteAnnouncement, announcements, targetable };
})();
