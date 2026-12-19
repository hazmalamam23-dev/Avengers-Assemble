/* =====================================================================
   hr-store.js — member evaluations (HR workflow) and analytics.

   Reads come from the server snapshot; every change is a request to
   api.php (the server checks the workflow rules and writes history/audit).

   Evaluation workflow (see backend/actions/hr.php and docs/API.md):
     Default: Head/Vice Head of the member's committee writes it (draft)
     and submits -> an HR Head/Vice Head approves, requests a revision or
     rejects.
     Prompt overrides:
       - Members can view their own evaluations (every submitted/decided
         one, never someone else's draft). `Hr.mine()`.
       - An HR-written evaluation (author is an active Head/Vice Head of an
         HR committee) is reviewed by a Head/Vice Head of the evaluated
         member's committee (the committee the evaluation belongs to).
     Reviewers can never be the author or the person evaluated.
   - Free-text only: no scoring criteria, no invented numbers.
   Analytics are computed ONLY from real stored records; nothing is
   estimated. Empty data shows as zero/empty, never as demo values.
   ===================================================================== */
const Hr = (() => {
  const { raw } = Store;
  const K = { EV: "aa_evaluations", CM: "aa_committee_members", C: "aa_committees", T: "aa_tasks", SUB: "aa_submissions", E: "aa_events", R: "aa_event_regs", J: "aa_join_requests" };
  const rd = (k) => raw.read(k, []);
  const DENIED = { ok: false, error: "You do not have permission to do that." };
  const me = () => Store.currentUser();
  const uname = (id) => (raw.getUsers().find((u) => u.id === id) || {}).username || "Unknown user";
  const can = (perm, cid, scope) => Communities.can(perm, cid, scope);
  const byId = (list, id) => list.find((x) => String(x.id) === String(id)) || null;
  const refresh = () => Api.refresh(true);
  const reload = async (id) => { await refresh(); return byId(rd(K.EV), id); };

  /* ---------------- writing (Head / Vice Head) ---------------- */
  async function create({ committeeId, subjectId, strengths, improvements, recommendation }) {
    const res = await Api.post("create_evaluation", {
      committeeId, subjectId, strengths, improvements, recommendation: recommendation || "",
    });
    if (!res.ok) return res;
    const evaluation = res.evaluationId ? await reload(res.evaluationId) : null;
    return { ok: true, evaluation };
  }
  async function update(id, v) {
    const res = await Api.post("update_evaluation", {
      id, strengths: v.strengths, improvements: v.improvements, recommendation: v.recommendation || "",
    });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }
  async function submit(id) {
    const res = await Api.post("submit_evaluation", { id });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }
  async function deleteDraft(id) {
    const res = await Api.post("delete_draft", { id });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* ---------------- review (server decides who may review) ---------------- */
  async function review(id, decision, note) {
    const res = await Api.post("review_evaluation", { id, decision, note: note || "" });
    if (!res.ok) return res;
    await refresh();
    return { ok: true };
  }

  /* ---------------- reading ---------------- */
  const decorate = (e) => Object.assign({}, e, {
    subjectName: uname(e.subjectId), authorName: uname(e.authorId), reviewerName: e.reviewerId ? uname(e.reviewerId) : null,
    committeeName: (Communities.committee(e.committeeId) || {}).name || "(deleted)",
    history: (e.history || []).map((h) => Object.assign({}, h, { byName: uname(h.by) })),
  });
  /* Members the signed-in Head/VH may evaluate. */
  function evaluable(communityId) {
    const u = me();
    if (!u) return [];
    const out = [];
    Communities.committeesOf(communityId).filter((c) => can("evaluations.create", communityId, { committeeId: c.id })).forEach((c) =>
      Communities.committeeMembers(c.id).filter((m) => m.position === "member" && m.userId !== u.id).forEach((m) => out.push({ committee: c, user: m.user })));
    return out;
  }

  /* Is this evaluation written by an active Head/Vice Head of an HR committee? */
  function isHRWritten(e) {
    const hrComms = new Set(rd(K.C).filter((c) => c.communityId === e.communityId && c.isHR).map((c) => c.id));
    if (!hrComms.size) return false;
    return rd(K.CM).some((r) =>
      r.communityId === e.communityId && r.userId === e.authorId && r.status === "active" &&
      (r.position === "head" || r.position === "vice_head") && hrComms.has(r.committeeId));
  }
  /* May the signed-in user review this evaluation right now? Mirrors the
     server rule: author/subject never; HR-written -> Head/VH of the
     evaluation's committee; otherwise -> HR Head/VH (`evaluations.review`). */
  function canReview(e) {
    const u = me();
    if (!u || !e || e.status !== "submitted") return false;
    if (e.authorId === u.id || e.subjectId === u.id) return false;
    const a = Communities.actor(u, e.communityId);
    if (isHRWritten(e)) return Permissions.leads(a, e.committeeId);
    return Permissions.can(a, "evaluations.review");
  }

  const authored = (communityId) => { const u = me(); return u ? rd(K.EV).filter((e) => e.communityId === communityId && e.authorId === u.id).map(decorate).sort((a, b) => b.createdAt.localeCompare(a.createdAt)) : []; };
  /* Evaluations about the signed-in member (their own record; never drafts). */
  function mine(communityId) {
    const u = me();
    return u ? rd(K.EV).filter((e) => e.communityId === communityId && e.subjectId === u.id && e.status !== "draft").map(decorate).sort((a, b) => b.createdAt.localeCompare(a.createdAt)) : [];
  }
  /* Review queue: submitted evaluations this person may actually review. */
  function toReview(communityId) {
    const u = me();
    if (!u) return [];
    return rd(K.EV).filter((e) => e.communityId === communityId && e.status === "submitted" && canReview(e)).map(decorate).sort((a, b) => a.createdAt.localeCompare(b.createdAt));
  }
  /* Approved evaluations: Executive Board and HR only. */
  function approved(communityId) {
    if (!me() || !can("evaluations.view_approved", communityId)) return [];
    return rd(K.EV).filter((e) => e.communityId === communityId && e.status === "approved").map(decorate).sort((a, b) => b.createdAt.localeCompare(a.createdAt));
  }
  /* Decisions this person made (any review route, including the HR-written override). */
  function decidedByMe(communityId) {
    const u = me();
    return u ? rd(K.EV).filter((e) => e.communityId === communityId && e.reviewerId === u.id && e.status !== "submitted").map(decorate).sort((a, b) => (b.createdAt || "").localeCompare(a.createdAt || "")) : [];
  }

  return { create, update, submit, deleteDraft, review, evaluable, authored, mine, toReview, approved, decidedByMe, isHRWritten, canReview };
})();

/* =====================================================================
   Analytics — computed from real records only.
   ===================================================================== */
const Analytics = (() => {
  const { raw } = Store;
  const rd = (k) => raw.read(k, []);
  const me = () => Store.currentUser();
  const can = (perm, cid, scope) => Communities.can(perm, cid, scope);
  const uname = (id) => (raw.getUsers().find((u) => u.id === id) || {}).username || "Unknown user";
  const count = (list, f) => list.filter(f).length;
  const submissionStats = (subs) => ({ total: subs.length, pending: count(subs, (s) => s.status === "submitted"), approved: count(subs, (s) => s.status === "approved"), rejected: count(subs, (s) => s.status === "rejected") });
  const committeeBlock = (c, tasks, subs, cms) => {
    const t = tasks.filter((x) => x.committeeId === c.id), s = subs.filter((x) => x.committeeId === c.id);
    return { committee: c, members: count(cms, (r) => r.committeeId === c.id && r.status === "active"), tasks: t.length, openTasks: count(t, (x) => x.status === "open"), submissions: submissionStats(s) };
  };

  /* Whole community: Executive Board and HR. */
  function community(communityId) {
    if (!me() || !can("analytics.community", communityId)) return null;
    const cms = rd("aa_committee_members").filter((r) => r.communityId === communityId);
    const tasks = rd("aa_tasks").filter((x) => x.communityId === communityId), subs = rd("aa_submissions").filter((x) => x.communityId === communityId);
    const events = rd("aa_events").filter((x) => x.communityId === communityId), regs = rd("aa_event_regs").filter((x) => x.communityId === communityId && x.status !== "cancelled");
    const evals = rd("aa_evaluations").filter((x) => x.communityId === communityId), reqs = rd("aa_join_requests").filter((x) => x.communityId === communityId);
    return {
      members: Communities.memberCount(communityId), committees: Communities.committeesOf(communityId).length,
      seasons: rd("aa_seasons").filter((x) => x.communityId === communityId).length,
      tasks: { total: tasks.length, open: count(tasks, (x) => x.status === "open") }, submissions: submissionStats(subs),
      events: { total: events.length, registrations: regs.length, attended: count(regs, (r) => r.status === "attended") },
      evaluations: { approved: count(evals, (x) => x.status === "approved"), waiting: count(evals, (x) => x.status === "submitted") },
      joinRequests: { open: count(reqs, (x) => ["pending_head", "pending_final"].includes(x.status)), approved: count(reqs, (x) => x.status === "approved"), rejected: count(reqs, (x) => x.status === "rejected") },
      perCommittee: Communities.committeesOf(communityId).map((c) => committeeBlock(c, tasks, subs, cms)),
    };
  }
  /* One committee: its Head/Vice Head, the Executive Board and HR. */
  function committee(committeeId) {
    const c = Communities.committee(committeeId);
    if (!me() || !c || !can("analytics.committee", c.communityId, { committeeId })) return null;
    const cms = rd("aa_committee_members").filter((r) => r.committeeId === committeeId && r.status === "active");
    const tasks = rd("aa_tasks").filter((x) => x.committeeId === committeeId), subs = rd("aa_submissions").filter((x) => x.committeeId === committeeId);
    const block = committeeBlock(c, tasks, subs, cms);
    block.perMember = cms.filter((r) => r.position === "member").map((r) => {
      const mine = subs.filter((s) => s.userId === r.userId);
      return Object.assign({ userId: r.userId, name: uname(r.userId) }, submissionStats(mine));
    }).sort((a, b) => b.approved - a.approved || a.name.localeCompare(b.name));
    return block;
  }
  /* The signed-in member's own figures. */
  function self(communityId) {
    const u = me();
    if (!u || !can("analytics.self", communityId)) return null;
    const subs = rd("aa_submissions").filter((s) => s.communityId === communityId && s.userId === u.id);
    const regs = rd("aa_event_regs").filter((r) => r.communityId === communityId && r.userId === u.id && r.status !== "cancelled");
    return { submissions: submissionStats(subs), events: { registered: regs.length, attended: count(regs, (r) => r.status === "attended") }, committees: Communities.actor(u, communityId).positions.length };
  }
  return { community, committee, self };
})();
