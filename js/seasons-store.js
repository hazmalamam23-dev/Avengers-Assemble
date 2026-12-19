/* =====================================================================
   seasons-store.js — seasons, the six scheduled stone stages, committee
   tasks and task submissions.

   Reads come from the server snapshot; every change is a request to
   api.php (the server validates dates, order, overlaps, assignments and
   permissions, and writes the audit entry).
   Rules:
   - A season has six stages, one per stone, in the fixed STONES order.
     Each has start/end dates; stages are sequential and cannot overlap.
   - The ACTIVE stage is decided only by today's date vs. that schedule.
   - A task belongs to one committee and one stone stage.
   - Members of that committee submit while the task's stage is active.
   - ONLY the Head or Vice Head of the task's committee reviews a
     submission (President/VP do not). Rejection needs feedback.
   ===================================================================== */
const Seasons = (() => {
  const { raw } = Store;
  const K = { S: "aa_seasons", T: "aa_tasks", SUB: "aa_submissions", CM: "aa_committee_members" };
  const rd = (k) => raw.read(k, []);
  const DENIED = { ok: false, error: "You do not have permission to do that." };
  const fail = (error, field) => ({ ok: false, error, field });
  const me = () => Store.currentUser();
  const uname = (id) => (raw.getUsers().find((u) => u.id === id) || {}).username || "Unknown user";
  const can = (perm, cid, scope) => Communities.can(perm, cid, scope);
  const isDate = (s) => /^\d{4}-\d{2}-\d{2}$/.test(s || "") && !isNaN(new Date(s + "T00:00:00Z"));
  const active = (cid) => { const c = Communities.get(cid); return !!c && c.status === "active"; };
  const byId = (list, id) => list.find((x) => String(x.id) === String(id)) || null;
  const refresh = () => Api.refresh(true);
  const reload = async (key, id) => { await refresh(); return byId(rd(key), id); };

  /* ---------------- seasons ---------------- */
  function validateStages(stages) {
    if (!Array.isArray(stages) || stages.length !== STONES.length) return "A season needs exactly six stages.";
    let prevEnd = null;
    for (let i = 0; i < STONES.length; i++) {
      const g = stages[i], name = STONES[i].name;
      if (!g || !isDate(g.start) || !isDate(g.end)) return `${name}: choose a start and end date.`;
      if (g.end < g.start) return `${name}: the end date is before the start date.`;
      if (prevEnd && g.start <= prevEnd) return `${name} must start after the previous stage ends (${prevEnd}).`;
      prevEnd = g.end;
    }
    return null;
  }
  const normStages = (stages) => STONES.map((s, i) => ({ stone: s.id, start: stages[i].start, end: stages[i].end }));

  async function createSeason({ communityId, name, stages }) {
    const res = await Api.post("create_season", { communityId, name, stages: normStages(stages) });
    if (!res.ok) return res;
    const season = res.seasonId ? await reload(K.S, res.seasonId) : null;
    return { ok: true, season };
  }

  async function updateSeason(id, { name, stages }) {
    const res = await Api.post("update_season", { id, name, stages: normStages(stages) });
    if (!res.ok) return res;
    const season = await reload(K.S, id);
    return { ok: true, season };
  }

  async function deleteSeason(id) {
    const res = await Api.post("delete_season", { id });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* Stage status computed from the schedule only. */
  function stageState(stage, today) {
    const t = today || Store.today();
    return t < stage.start ? "upcoming" : t > stage.end ? "ended" : "active";
  }
  function seasons(communityId) {
    if (!can("seasons.view", communityId)) return [];
    return rd(K.S).filter((s) => s.communityId === communityId)
      .map((s) => {
        const stages = s.stages.map((g) => Object.assign({}, g, { state: stageState(g) }));
        // Overall season dates are the span of its six stages (assumption, see docs).
        const startDate = stages[0].start, endDate = stages[5].end, t = Store.today();
        const status = t < startDate ? "upcoming" : t > endDate ? "completed" : "running";
        return Object.assign({}, s, { stages, startDate, endDate, status });
      })
      .sort((a, b) => b.stages[0].start.localeCompare(a.stages[0].start));
  }
  /* The season/stage running today, or null (honest "nothing scheduled"). */
  function current(communityId) {
    for (const s of seasons(communityId)) {
      const i = s.stages.findIndex((g) => g.state === "active");
      if (i >= 0) return { season: s, stage: s.stages[i], index: i };
    }
    return null;
  }
  /* Next stage that has not started yet (for the dashboard). */
  function next(communityId) {
    let best = null;
    seasons(communityId).forEach((s) => s.stages.forEach((g, i) => { if (g.state === "upcoming" && (!best || g.start < best.stage.start)) best = { season: s, stage: g, index: i }; }));
    return best;
  }

  /* ---------------- tasks ---------------- */
  /* Assignees: [] = every member of the committee; otherwise only the listed plain members of it. */
  function createTask({ seasonId, committeeId, stone, title, description, dueDate, assigneeIds }) {
    return Api.post("create_task", {
      seasonId, committeeId, stone, title, description,
      dueDate: dueDate || "", assigneeIds: assigneeIds || [],
    }).then(async (res) => {
      if (!res.ok) return res;
      const task = res.taskId ? await reload(K.T, res.taskId) : null;
      return { ok: true, task };
    });
  }

  /* Edit text, due date and assignees. Season, committee and stone are fixed once created. */
  async function updateTask(id, { title, description, dueDate, assigneeIds }) {
    const res = await Api.post("update_task", {
      id, title, description, dueDate: dueDate || "", assigneeIds: assigneeIds || [],
    });
    if (!res.ok) return res;
    const task = await reload(K.T, id);
    return { ok: true, task };
  }

  async function setTaskStatus(id, status) {
    const res = await Api.post("set_task_status", { id, status });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  async function deleteTask(id) {
    const res = await Api.post("delete_task", { id });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  const isAssigned = (t, userId) => isCommitteeMember(userId, t.committeeId) && (!(t.assigneeIds || []).length || t.assigneeIds.includes(userId));
  const isCommitteeMember = (userId, committeeId) => rd(K.CM).some((r) => r.committeeId === committeeId && r.userId === userId && r.status === "active" && r.position === "member");

  function decorateTask(t, u) {
    const season = rd(K.S).find((s) => s.id === t.seasonId);
    const stage = season ? season.stages.find((g) => g.stone === t.stone) : null;
    const state = stage ? stageState(stage) : "ended";
    const subs = rd(K.SUB).filter((s) => s.taskId === t.id);
    const mine = u ? subs.filter((s) => s.userId === u.id).sort((a, b) => b.submittedAt.localeCompare(a.submittedAt))[0] || null : null;
    return Object.assign({}, t, {
      seasonName: season ? season.name : "(deleted)", stage, stageState: state,
      committeeName: (Communities.committee(t.committeeId) || {}).name || "(deleted)",
      submissionCount: subs.length, pendingCount: subs.filter((s) => s.status === "submitted").length, mine,
      assigneeIds: t.assigneeIds || [], assigneeNames: (t.assigneeIds || []).map(uname),
      canSubmit: !!u && t.status === "open" && state === "active" && isAssigned(t, u.id) && (!mine || mine.status === "rejected"),
    });
  }
  /* Leaders see every task; others see tasks of committees they belong to. */
  function tasks(communityId) {
    const u = me();
    if (!u || !can("tasks.view", communityId)) return [];
    const a = Communities.actor(u, communityId);
    const leader = Permissions.isLeader(a);
    const mineIds = a.positions.map((p) => p.committeeId);
    const led = Permissions.ledIds(a);
    return rd(K.T).filter((t) => t.communityId === communityId && (leader || led.includes(t.committeeId) || (mineIds.includes(t.committeeId) && (!(t.assigneeIds || []).length || t.assigneeIds.includes(u.id)))))
      .map((t) => decorateTask(t, u)).sort((x, y) => y.createdAt.localeCompare(x.createdAt));
  }

  /* ---------------- submissions ---------------- */
  async function submit(taskId, content) {
    const res = await Api.post("submit_task", { taskId, content });
    if (!res.ok) return res;
    const submission = res.submissionId ? await reload(K.SUB, res.submissionId) : null;
    return { ok: true, submission };
  }

  /* Only the Head / Vice Head of the TASK'S committee (enforced server-side). */
  async function review(submissionId, approve, feedback) {
    const res = await Api.post("review_submission", { id: submissionId, approve: !!approve, feedback: feedback || "" });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  const decorateSub = (s) => {
    const t = rd(K.T).find((x) => x.id === s.taskId) || {};
    return Object.assign({}, s, { userName: uname(s.userId), taskTitle: t.title || "(deleted)", stone: t.stone, committeeName: (Communities.committee(s.committeeId) || {}).name || "(deleted)", reviewerName: s.reviewedBy ? uname(s.reviewedBy) : null, user: Store.publicUser(raw.getUsers().find((x) => x.id === s.userId)) });
  };
  /* Submissions the signed-in Head/VH may review (their committees only). */
  function toReview(communityId) {
    const u = me();
    if (!u) return [];
    const a = Communities.actor(u, communityId);
    return rd(K.SUB).filter((s) => s.communityId === communityId && s.status === "submitted" && Permissions.can(a, "submissions.review", { committeeId: s.committeeId })).map(decorateSub)
      .sort((x, y) => x.submittedAt.localeCompare(y.submittedAt));
  }
  /* Reviewed + pending history for committees the person leads. */
  function reviewed(communityId) {
    const u = me();
    if (!u) return [];
    const a = Communities.actor(u, communityId);
    return rd(K.SUB).filter((s) => s.communityId === communityId && s.status !== "submitted" && Permissions.can(a, "submissions.review", { committeeId: s.committeeId })).map(decorateSub)
      .sort((x, y) => (y.reviewedAt || "").localeCompare(x.reviewedAt || ""));
  }
  function mySubmissions(communityId) {
    const u = me();
    return u ? rd(K.SUB).filter((s) => s.communityId === communityId && s.userId === u.id).map(decorateSub).sort((x, y) => y.submittedAt.localeCompare(x.submittedAt)) : [];
  }

  return { validateStages, createSeason, updateSeason, deleteSeason, seasons, current, next, stageState, createTask, updateTask, setTaskStatus, deleteTask, tasks, submit, review, toReview, reviewed, mySubmissions };
})();
