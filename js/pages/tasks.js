/* Tasks: committee tasks per stone; members submit; Head/Vice Head review. */
const ctx0 = UI.requireCommunity();
if (ctx0 && UI.requirePermission("tasks.view")) {
  UI.init();
  const esc = Kit.esc;
  const user = Store.currentUser();
  const cid = ctx0.community.id;
  const refresh = () => tabsApi.refresh();
  const actor = () => Communities.actor(user, cid);
  const ledCommittees = () => Communities.committeesOf(cid).filter((c) => UI.can("tasks.manage", { committeeId: c.id }));
  const SUBST = { submitted: ["Waiting for review", ""], approved: ["Approved", "tag-ok"], rejected: ["Needs changes", "tag-warn"] };

  const assignable = (cs) => cs.flatMap((c) => Communities.committeeMembers(c.id).filter((m) => m.position === "member").map((m) => ({ value: m.userId, label: m.user.username + " — " + c.name })));
  function editForm(t) {
    return Kit.form({
      title: "Edit task", intro: "Season, committee and stone cannot change after creation.",
      fields: [
        { name: "title", label: "Title", required: true, maxlength: 80, value: t.title },
        { name: "description", label: "Description", type: "textarea", rows: 3, maxlength: 600, value: t.description },
        { name: "dueDate", label: "Due date (optional)", type: "date", value: t.dueDate },
        { name: "assigneeIds", label: "Assign to (empty = whole committee)", type: "checks", options: assignable([Communities.committee(t.committeeId)]), value: t.assigneeIds },
      ],
      submitLabel: "Save", onSubmit: (v) => Seasons.updateTask(t.id, v),
    });
  }
  function taskForm() {
    const seasons = Seasons.seasons(cid), cs = ledCommittees();
    if (!seasons.length) { UI.toast("Create a season first (Seasons page)."); return Promise.resolve(null); }
    return Kit.form({
      title: "New task", intro: "A task belongs to one committee and one stone stage. Members can submit while that stage is active.",
      fields: [
        { name: "seasonId", label: "Season", type: "select", required: true, options: Kit.options(seasons, "id", (s) => s.name, "Choose…") },
        { name: "stone", label: "Stone stage", type: "select", required: true, options: Kit.options(STONES, "id", (s) => s.name, "Choose…") },
        { name: "committeeId", label: "Committee", type: "select", required: true, options: Kit.options(cs, "id", (c) => c.name, "Choose…") },
        { name: "title", label: "Title", required: true, maxlength: 80 },
        { name: "description", label: "Description", type: "textarea", rows: 3, maxlength: 600 },
        { name: "dueDate", label: "Due date (optional, inside the stage dates)", type: "date" },
        { name: "assigneeIds", label: "Assign to (optional)", type: "checks", options: assignable(cs), hint: "Leave empty to give the task to the whole committee. Tick only members of the committee you chose." },
      ],
      submitLabel: "Create task", onSubmit: (v) => Seasons.createTask(v),
    });
  }

  function renderTasks(panel) {
    const list = Seasons.tasks(cid), canMake = ledCommittees().length > 0;
    panel.innerHTML = `${canMake ? '<div class="toolbar"><span class="muted">Tasks for the committees you manage.</span><button class="btn btn-primary btn-sm" data-act="new" type="button">New task</button></div>' : ""}<div id="tt"></div>`;
    panel.querySelector("#tt").innerHTML = Kit.table([
      { label: "Task", html: (t) => `<span><strong>${esc(t.title)}</strong>${t.description ? "<br><span class='muted'>" + esc(t.description) + "</span>" : ""}${t.dueDate ? "<br><span class='muted'>Due " + Kit.fmtDate(t.dueDate) + "</span>" : ""}${t.assigneeNames.length ? "<br><span class='muted'>For: " + esc(t.assigneeNames.join(", ")) + "</span>" : ""}</span>` },
      { label: "Committee", html: (t) => esc(t.committeeName) },
      { label: "Stone", html: (t) => `<span class="user-chip"><img src="${stoneImg(t.stone)}" alt="" width="22" height="22"><span>${esc(stoneInfo(t.stone).name.replace(" Stone", ""))}</span></span>` },
      { label: "Stage", html: (t) => Kit.tag({ active: "Active", upcoming: "Not started", ended: "Ended" }[t.stageState], t.stageState === "active" ? "tag-ok" : "") + (t.status === "closed" ? " " + Kit.tag("Closed", "tag-warn") : "") },
      { label: "Your work", html: (t) => (t.mine ? Kit.tag(SUBST[t.mine.status][0], SUBST[t.mine.status][1]) + (t.mine.status === "rejected" && t.mine.feedback ? "<br><span class='muted'>" + esc(t.mine.feedback) + "</span>" : "") : "—") },
      { label: "Actions", html: (t) => `<div class="row-actions">${t.canSubmit ? `<button class="btn btn-primary btn-xs" data-act="submit" data-id="${t.id}" type="button">${t.mine ? "Resubmit" : "Submit work"}</button>` : ""}${UI.can("tasks.manage", { committeeId: t.committeeId }) ? `<button class="btn btn-ghost btn-xs" data-act="edit" data-id="${t.id}" type="button">Edit</button><button class="btn btn-ghost btn-xs" data-act="${t.status === "open" ? "close" : "reopen"}" data-id="${t.id}" type="button">${t.status === "open" ? "Close" : "Reopen"}</button><button class="btn btn-danger btn-xs" data-act="del" data-id="${t.id}" type="button">Delete</button>` : ""}</div>` },
    ], list, { empty: ["No tasks", "Tasks for your committees appear here when a Head, Vice Head or leader creates them."] });
  }

  function renderReview(panel) {
    const q = Seasons.toReview(cid), done = Seasons.reviewed(cid);
    panel.innerHTML = `<div class="stack"><section class="card"><h2>Waiting for your review</h2><p class="muted">Only the Head or Vice Head of a task's committee reviews its submissions.</p><div id="rq"></div></section><section class="card"><h2>Reviewed</h2><div id="rh"></div></section></div>`;
    panel.querySelector("#rq").innerHTML = Kit.table([
      { label: "Member", html: (s) => Kit.userChip(s.user) }, { label: "Task", html: (s) => esc(s.taskTitle) }, { label: "Committee", html: (s) => esc(s.committeeName) },
      { label: "Work", html: (s) => esc(s.content) }, { label: "Submitted", cls: "nowrap", html: (s) => Kit.fmtDateTime(s.submittedAt) },
      { label: "Actions", html: (s) => `<div class="row-actions"><button class="btn btn-primary btn-xs" data-act="ok" data-id="${s.id}" type="button">Approve</button><button class="btn btn-ghost btn-xs" data-act="no" data-id="${s.id}" type="button">Reject</button></div>` },
    ], q, { empty: ["Nothing to review", "New submissions from your committees appear here."] });
    panel.querySelector("#rh").innerHTML = Kit.table([
      { label: "Member", html: (s) => esc(s.userName) }, { label: "Task", html: (s) => esc(s.taskTitle) },
      { label: "Result", html: (s) => Kit.tag(SUBST[s.status][0], SUBST[s.status][1]) }, { label: "Feedback", html: (s) => esc(s.feedback || "—") },
      { label: "Reviewed by", html: (s) => esc(s.reviewerName || "—") }, { label: "When", cls: "nowrap", html: (s) => Kit.fmtDateTime(s.reviewedAt) },
    ], done, { empty: ["No reviews yet", ""] });
  }

  function renderMine(panel) {
    panel.innerHTML = Kit.table([
      { label: "Task", html: (s) => esc(s.taskTitle) }, { label: "Submitted", cls: "nowrap", html: (s) => Kit.fmtDateTime(s.submittedAt) },
      { label: "Status", html: (s) => Kit.tag(SUBST[s.status][0], SUBST[s.status][1]) }, { label: "Feedback", html: (s) => esc(s.feedback || "—") },
    ], Seasons.mySubmissions(cid), { empty: ["No submissions yet", "Work you submit for tasks is listed here."] });
  }

  const defs = [{ id: "tasks", label: "Tasks", render: renderTasks }];
  if (actor().positions.some((p) => p.position !== "member")) defs.push({ id: "review", label: "Review submissions", render: renderReview });
  defs.push({ id: "mine", label: "My submissions", render: renderMine });
  const tabsApi = Kit.tabs(document.getElementById("tasks-root"), defs);

  Kit.on(document.getElementById("tasks-root"), (act, el) => {
    const id = el.dataset.id;
    if (act === "new") taskForm().then((r) => r && (UI.toast("Task created."), refresh()));
    else if (act === "edit") editForm(Seasons.tasks(cid).find((x) => x.id === id)).then((r) => r && (UI.toast("Task updated."), refresh()));
    else if (act === "submit") Kit.form({ title: "Submit your work", fields: [{ name: "content", label: "What did you do?", type: "textarea", rows: 5, required: true, maxlength: 2000 }], submitLabel: "Submit", onSubmit: (v) => Seasons.submit(id, v.content) }).then((r) => r && (UI.toast("Submitted for review."), refresh()));
    else if (act === "close" || act === "reopen") Kit.run(Seasons.setTaskStatus(id, act === "close" ? "closed" : "open"), "Task updated.", refresh);
    else if (act === "del") Kit.confirm({ title: "Delete task?", message: "Tasks with submissions cannot be deleted; close them instead.", confirmLabel: "Delete", danger: true }).then((y) => y && Kit.run(Seasons.deleteTask(id), "Task deleted.", refresh));
    else if (act === "ok") Kit.run(Seasons.review(id, true, ""), "Approved.", refresh);
    else if (act === "no") Kit.form({ title: "Reject submission", intro: "Tell the member what to change.", fields: [{ name: "feedback", label: "Feedback", type: "textarea", rows: 3, required: true, maxlength: 500 }], submitLabel: "Reject", danger: true, onSubmit: (v) => Seasons.review(id, false, v.feedback) }).then((r) => r && (UI.toast("Rejected with feedback."), refresh()));
  });
}
