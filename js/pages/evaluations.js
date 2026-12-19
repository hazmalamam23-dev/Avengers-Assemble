/* Evaluations: members see their own record; Head/VH write; HR reviews
   (or, when HR wrote the evaluation, the Head/VH of the member's committee
   reviews); approved list for leaders + HR. */
const ctx0 = UI.requireCommunity();
if (ctx0 && UI.requirePermission("evaluations.any")) {
  UI.init();
  const esc = Kit.esc;
  const cid = ctx0.community.id;
  const refresh = () => tabsApi.refresh();
  const ST = { draft: ["Draft", ""], submitted: ["Waiting for review", ""], revision_requested: ["Revision requested", "tag-warn"], approved: ["Approved", "tag-ok"], rejected: ["Rejected", "tag-warn"] };
  const body = (e) => `<dl class="kv"><dt>Member</dt><dd>${esc(e.subjectName)} · ${esc(e.committeeName)}</dd><dt>Written by</dt><dd>${esc(e.authorName)}</dd><dt>Strengths</dt><dd style="white-space:pre-wrap">${esc(e.strengths)}</dd><dt>To improve</dt><dd style="white-space:pre-wrap">${esc(e.improvements)}</dd><dt>Recommendation</dt><dd style="white-space:pre-wrap">${esc(e.recommendation || "—")}</dd></dl>
    <h3 style="font-size:1rem;margin-top:1rem">History</h3>${Kit.table([{ label: "When", cls: "nowrap", html: (h) => Kit.fmtDateTime(h.at) }, { label: "Who", html: (h) => esc(h.byName) }, { label: "Action", html: (h) => esc(h.action.replace("_", " ")) }, { label: "Note", html: (h) => esc(h.note || "—") }], e.history)}`;
  const textFields = (e) => [
    { name: "strengths", label: "Strengths", type: "textarea", rows: 4, required: true, maxlength: 1500, value: e ? e.strengths : "" },
    { name: "improvements", label: "Areas to improve", type: "textarea", rows: 4, required: true, maxlength: 1500, value: e ? e.improvements : "" },
    { name: "recommendation", label: "Recommendation (optional)", type: "textarea", rows: 2, maxlength: 600, value: e ? e.recommendation : "" },
  ];

  /* The signed-in member's own evaluations (submitted/decided; never someone else's draft). */
  function renderMine(panel) {
    panel.innerHTML = `<p class="muted">Feedback written about you. Drafts stay private to their author.</p><div id="mt"></div>`;
    panel.querySelector("#mt").innerHTML = Kit.table([
      { label: "Committee", html: (e) => esc(e.committeeName) }, { label: "Written by", html: (e) => esc(e.authorName) },
      { label: "Status", html: (e) => Kit.tag(ST[e.status][0], ST[e.status][1]) + (e.reviewNote && ["revision_requested", "rejected", "approved"].includes(e.status) ? "<br><span class='muted'>" + esc(e.reviewNote) + "</span>" : "") },
      { label: "Date", cls: "nowrap", html: (e) => Kit.fmtDate(e.createdAt) },
      { label: "", html: (e) => `<button class="btn btn-ghost btn-xs" data-act="view" data-id="${e.id}" type="button">Read</button>` },
    ], Hr.mine(cid), { empty: ["No evaluations yet", "Evaluations about you appear here once they are submitted."] });
  }

  function renderWrite(panel) {
    const who = Hr.evaluable(cid), authored = Hr.authored(cid);
    panel.innerHTML = `<div class="toolbar"><span class="muted">Evaluate members of the committees you lead. HR reviews before it counts; if HR writes an evaluation, the Head or Vice Head of the member's committee reviews it instead.</span>${who.length ? '<button class="btn btn-primary btn-sm" data-act="new" type="button">New evaluation</button>' : ""}</div><div id="wt"></div>`;
    panel.querySelector("#wt").innerHTML = Kit.table([
      { label: "Member", html: (e) => esc(e.subjectName) }, { label: "Committee", html: (e) => esc(e.committeeName) },
      { label: "Status", html: (e) => Kit.tag(ST[e.status][0], ST[e.status][1]) + (e.status === "revision_requested" || e.status === "rejected" ? "<br><span class='muted'>" + esc(e.reviewNote) + "</span>" : "") },
      { label: "Actions", html: (e) => `<div class="row-actions"><button class="btn btn-ghost btn-xs" data-act="view" data-id="${e.id}" type="button">View</button>${["draft", "revision_requested"].includes(e.status) ? `<button class="btn btn-outline btn-xs" data-act="edit" data-id="${e.id}" type="button">Edit</button><button class="btn btn-primary btn-xs" data-act="submit" data-id="${e.id}" type="button">Submit to HR</button>` : ""}${e.status === "draft" ? `<button class="btn btn-danger btn-xs" data-act="del" data-id="${e.id}" type="button">Delete</button>` : ""}</div>` },
    ], authored, { empty: ["No evaluations yet", who.length ? "Start one for a member of your committee." : "You have no members to evaluate yet."] });
  }
  function renderReview(panel) {
    panel.innerHTML = `<div class="stack"><section class="card"><h2>Waiting for review</h2><p class="muted">You cannot review an evaluation you wrote or one about you. HR-written evaluations are reviewed by the Head or Vice Head of the evaluated member's committee.</p><div id="rq"></div></section><section class="card"><h2>Your decisions</h2><div id="rd"></div></section></div>`;
    panel.querySelector("#rq").innerHTML = Kit.table([
      { label: "Member", html: (e) => esc(e.subjectName) }, { label: "Committee", html: (e) => esc(e.committeeName) }, { label: "Written by", html: (e) => esc(e.authorName) },
      { label: "Actions", html: (e) => `<div class="row-actions"><button class="btn btn-ghost btn-xs" data-act="view" data-id="${e.id}" type="button">Read</button><button class="btn btn-primary btn-xs" data-act="approve" data-id="${e.id}" type="button">Approve</button><button class="btn btn-outline btn-xs" data-act="revise" data-id="${e.id}" type="button">Request revision</button><button class="btn btn-danger btn-xs" data-act="reject" data-id="${e.id}" type="button">Reject</button></div>` },
    ], Hr.toReview(cid), { empty: ["Nothing waiting", "Submitted evaluations appear here."] });
    panel.querySelector("#rd").innerHTML = Kit.table([
      { label: "Member", html: (e) => esc(e.subjectName) }, { label: "Result", html: (e) => Kit.tag(ST[e.status][0], ST[e.status][1]) }, { label: "Note", html: (e) => esc(e.reviewNote || "—") },
      { label: "", html: (e) => `<button class="btn btn-ghost btn-xs" data-act="view" data-id="${e.id}" type="button">View</button>` },
    ], Hr.decidedByMe(cid), { empty: ["No decisions yet", ""] });
  }
  function renderApproved(panel) {
    panel.innerHTML = Kit.table([
      { label: "Member", html: (e) => esc(e.subjectName) }, { label: "Committee", html: (e) => esc(e.committeeName) }, { label: "Written by", html: (e) => esc(e.authorName) },
      { label: "Approved by", html: (e) => esc(e.reviewerName || "—") }, { label: "", html: (e) => `<button class="btn btn-ghost btn-xs" data-act="view" data-id="${e.id}" type="button">Read</button>` },
    ], Hr.approved(cid), { empty: ["No approved evaluations", "Evaluations approved by HR appear here."] });
  }
  const all = () => [...Hr.authored(cid), ...Hr.mine(cid), ...Hr.toReview(cid), ...Hr.decidedByMe(cid), ...Hr.approved(cid)];

  const defs = [];
  /* A committee Head / Vice Head may receive HR-written evaluations to review
     even without the HR `evaluations.review` permission. */
  const canReview = UI.can("evaluations.review") || ctx0.actor.positions.some((p) => p.position !== "member") || Hr.toReview(cid).length > 0 || Hr.decidedByMe(cid).length > 0;
  if (UI.can("evaluations.create")) defs.push({ id: "write", label: "Written by me", render: renderWrite });
  if (canReview) defs.push({ id: "review", label: "Review", render: renderReview });
  if (UI.can("evaluations.view_approved")) defs.push({ id: "approved", label: "Approved", render: renderApproved });
  defs.push({ id: "mine", label: "My evaluations", render: renderMine });
  const tabsApi = Kit.tabs(document.getElementById("evaluations-root"), defs);

  Kit.on(document.getElementById("evaluations-root"), (act, el) => {
    const id = el.dataset.id, e = id ? all().find((x) => x.id === id) : null;
    if (act === "view") Kit.info("Evaluation · " + e.subjectName, body(e));
    else if (act === "new") {
      const who = Hr.evaluable(cid);
      Kit.form({ title: "New evaluation", intro: "Written feedback only. It stays a draft until you submit it to HR.", fields: [
        { name: "key", label: "Member", type: "select", required: true, options: who.map((w) => ({ value: w.committee.id + "|" + w.user.id, label: w.user.username + " — " + w.committee.name })) }, ...textFields(null)],
        submitLabel: "Save draft", onSubmit: (v) => { const [committeeId, subjectId] = v.key.split("|"); return Hr.create({ committeeId, subjectId, strengths: v.strengths, improvements: v.improvements, recommendation: v.recommendation }); } })
        .then((r) => r && (UI.toast("Draft saved."), refresh()));
    } else if (act === "edit") Kit.form({ title: "Edit evaluation", fields: textFields(e), submitLabel: "Save", onSubmit: (v) => Hr.update(id, v) }).then((r) => r && (UI.toast("Saved."), refresh()));
    else if (act === "submit") Kit.confirm({ title: "Submit to HR?", message: "You cannot edit it while HR reviews it.", confirmLabel: "Submit" }).then((y) => y && Kit.run(Hr.submit(id), "Submitted to HR.", refresh));
    else if (act === "del") Kit.confirm({ title: "Delete draft?", confirmLabel: "Delete", danger: true }).then((y) => y && Kit.run(Hr.deleteDraft(id), "Draft deleted.", refresh));
    else if (act === "approve") Kit.confirm({ title: "Approve this evaluation?", message: "It becomes visible to the Executive Board and HR.", confirmLabel: "Approve" }).then((y) => y && Kit.run(Hr.review(id, "approve", ""), "Approved.", refresh));
    else if (act === "revise" || act === "reject") Kit.form({ title: act === "revise" ? "Request a revision" : "Reject evaluation", intro: "Explain your decision to the author.", fields: [{ name: "note", label: "Note", type: "textarea", rows: 3, required: true, maxlength: 500 }], submitLabel: act === "revise" ? "Request revision" : "Reject", danger: act === "reject", onSubmit: (v) => Hr.review(id, act, v.note) }).then((r) => r && (UI.toast("Decision recorded."), refresh()));
  });
}
