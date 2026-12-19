/* Platform Super Admin console: overview, communities, users, audit trail. */
/* No session -> the separate admin door (not the member login). */
if (!Store.currentUser()) location.replace("platform-admin/login.html");
const user = Store.currentUser() ? UI.requirePermission("platform.view") : null;
if (user) {
  UI.init();
  const esc = Kit.esc;
  const root = document.getElementById("admin-root");
  const filters = { cq: "", uq: "", aq: "", aaction: "", acomm: "" };

  /* A Super Admin who also belongs to a community has a switcher/pill in the
     header, so reload after changes that could affect it. */
  function changed(message) {
    UI.toast(message);
    if (Communities.switchable(user).length) setTimeout(() => location.reload(), 700);
    else tabsApi.refresh();
  }
  const activeUsers = () => Store.listUsers().filter((u) => u.status !== "suspended");

  /* ---------------- Overview ---------------- */
  function renderOverview(panel) {
    const o = Platform.overview();
    const tiles = [
      ["Communities", o.communities], ["Suspended communities", o.suspendedCommunities], ["Accounts", o.users], ["Suspended accounts", o.suspendedUsers],
      ["Super Admins", o.superAdmins], ["Active memberships", o.memberships], ["Committees", o.committees], ["Seasons", o.seasons],
      ["Tasks", o.tasks], ["Submissions", o.submissions], ["Events", o.events], ["Announcements", o.announcements],
      ["Approved evaluations", o.approvedEvaluations],
    ];
    panel.innerHTML = `
      ${o.communities === 0 ? `<div class="callout info">No communities exist yet. Open the <strong>Communities</strong> tab to create the first one and choose its President.</div>` : ""}
      <div class="stat-row" style="grid-template-columns:repeat(auto-fill,minmax(170px,1fr))">
        ${tiles.map((t) => `<div class="stat"><b>${t[1]}</b><span>${esc(t[0])}</span></div>`).join("")}
      </div>
      <p class="muted">All numbers are counted from real records. Use the Inspector tab for read-only visibility into any community.</p>`;
  }

  /* ---------------- Communities ---------------- */
  function statusTag(c) { return c.status === "active" ? Kit.tag("Active", "tag-ok") : Kit.tag("Suspended", "tag-warn"); }

  function renderCommunities(panel) {
    const q = filters.cq.toLowerCase();
    const rows = Platform.communityRows().filter((r) => !q || r.community.name.toLowerCase().includes(q));
    panel.innerHTML = `
      <div class="toolbar">
        <div><label class="sr-only" for="c-search">Search communities</label><input class="input" id="c-search" type="search" placeholder="Search communities…" value="${esc(filters.cq)}"></div>
        <button class="btn btn-primary btn-sm" data-act="create" type="button">Create community</button>
      </div>
      <div id="c-table">${communityTable(rows)}</div>`;
    panel.querySelector("#c-search").addEventListener("input", (e) => {
      filters.cq = e.target.value;
      const r2 = Platform.communityRows().filter((r) => !e.target.value || r.community.name.toLowerCase().includes(e.target.value.toLowerCase()));
      panel.querySelector("#c-table").innerHTML = communityTable(r2);
    });
    Kit.on(panel, communityAction);
  }

  function communityTable(rows) {
    return Kit.table([
      { label: "Community", html: (r) => `<strong>${esc(r.community.name)}</strong><br><span class="muted">${esc(r.community.description || "")}</span>` },
      { label: "Status", html: (r) => statusTag(r.community) },
      { label: "President", html: (r) => esc(r.president || "—") },
      { label: "Vice President", html: (r) => esc(r.vicePresident || "—") },
      { label: "Members", html: (r) => r.members },
      { label: "Committees", html: (r) => r.committees },
      { label: "Actions", html: (r) => `<div class="row-actions">
          <button class="btn btn-ghost btn-xs" data-act="details" data-id="${r.community.id}" type="button">Details</button>
          <button class="btn btn-ghost btn-xs" data-act="edit" data-id="${r.community.id}" type="button">Edit</button>
          <button class="btn btn-ghost btn-xs" data-act="president" data-id="${r.community.id}" type="button">Change President</button>
          <button class="btn btn-ghost btn-xs" data-act="${r.community.status === "active" ? "suspend" : "reactivate"}" data-id="${r.community.id}" type="button">${r.community.status === "active" ? "Suspend" : "Reactivate"}</button>
          <button class="btn btn-danger btn-xs" data-act="delete" data-id="${r.community.id}" type="button">Delete</button>
        </div>` },
    ], rows, { empty: ["No communities yet", "Create the first community and choose its President."] });
  }

  function communityAction(act, el) {
    const id = el.dataset.id;
    const c = id ? Communities.get(id) : null;
    if (act === "create") {
      Kit.form({
        title: "Create community", intro: "The President you choose becomes the highest authority inside this community.",
        fields: [
          { name: "name", label: "Name", required: true, maxlength: 40 },
          { name: "category", label: "Category", type: "select", required: true, options: Kit.options(Communities.CATEGORIES.map((c) => ({ id: c })), "id", (c) => c.id, "Choose a category…") },
          { name: "description", label: "Description", type: "textarea", maxlength: 200, rows: 3 },
          { name: "president", label: "President", type: "select", required: true, options: Kit.options(activeUsers(), "id", (u) => `${u.username} (${u.email})`, "Choose a user…") },
        ],
        submitLabel: "Create",
        onSubmit: (v) => Communities.createCommunity({ name: v.name, description: v.description, category: v.category, presidentId: v.president }),
      }).then((r) => r && changed(`“${r.community.name}” created.`));
    } else if (act === "details") {
      const s = Platform.communityStructure(id);
      Kit.info(s.community.name, `
        <dl class="kv">
          <dt>Status</dt><dd>${statusTag(s.community)}</dd>
          <dt>President</dt><dd>${esc(s.president || "—")}</dd>
          <dt>Vice President</dt><dd>${esc(s.vicePresident || "—")}</dd>
          <dt>Members</dt><dd>${s.members}</dd>
        </dl>
        <h3 style="margin-top:1rem;font-size:1rem">Committees</h3>
        ${Kit.table([
          { label: "Committee", html: (r) => esc(r.committee.name) + (r.committee.isHR ? " " + Kit.tag("HR") : "") },
          { label: "Head", html: (r) => esc(r.head || "—") }, { label: "Vice Head", html: (r) => esc(r.viceHead || "—") }, { label: "Members", html: (r) => r.members },
        ], s.committees, { empty: ["No committees", "This community has not created committees yet."] })}`);
    } else if (act === "edit") {
      Kit.form({
        title: "Edit community", fields: [
          { name: "name", label: "Name", required: true, value: c.name, maxlength: 40 },
          { name: "description", label: "Description", type: "textarea", value: c.description, maxlength: 200, rows: 3 },
        ], submitLabel: "Save", onSubmit: (v) => Communities.updateCommunity(id, v),
      }).then((r) => r && changed("Community updated."));
    } else if (act === "president") {
      const cur = Communities.activeMembers(id).find((m) => m.role === "president");
      Kit.form({
        title: `Change President of ${c.name}`,
        intro: "The new President can be any active account. The previous President either stays as a plain member (they must be in a committee) or leaves.",
        fields: [
          { name: "president", label: "New President", type: "select", required: true, options: Kit.options(activeUsers().filter((u) => !cur || u.id !== cur.userId), "id", (u) => `${u.username} (${u.email})`, "Choose a user…") },
          { name: "previous", label: "Previous President", type: "select", options: [{ value: "member", label: "Stays as a community member" }, { value: "leave", label: "Leaves the community" }] },
        ], submitLabel: "Change President", danger: true,
        onSubmit: (v) => Communities.assignPresident(id, v.president, v.previous),
      }).then((r) => r && changed("President changed."));
    } else if (act === "suspend" || act === "reactivate") {
      Kit.confirm({
        title: act === "suspend" ? `Suspend ${c.name}?` : `Reactivate ${c.name}?`,
        message: act === "suspend" ? "Members keep their data but cannot act inside the community until it is reactivated." : "Members will be able to act in the community again.",
        confirmLabel: act === "suspend" ? "Suspend" : "Reactivate", danger: act === "suspend",
      }).then((yes) => yes && Kit.run(Communities.setCommunityStatus(id, act === "suspend" ? "suspended" : "active"), null, () => changed(act === "suspend" ? "Community suspended." : "Community reactivated.")));
    } else if (act === "delete") {
      Kit.form({
        title: `Delete ${c.name}`, intro: "This permanently deletes the community with all its committees, members, seasons, tasks, events and evaluations. It cannot be undone. The audit trail keeps a record.",
        fields: [{ name: "confirm", label: `Type the community name (${c.name}) to confirm`, required: true }],
        submitLabel: "Delete forever", danger: true, onSubmit: (v) => Communities.deleteCommunity(id, v.confirm),
      }).then((r) => r && changed("Community deleted."));
    }
  }

  /* ---------------- Users ---------------- */
  function renderUsers(panel) {
    panel.innerHTML = `
      <div class="toolbar"><div><label class="sr-only" for="u-search">Search accounts</label><input class="input" id="u-search" type="search" placeholder="Search by username or email…" value="${esc(filters.uq)}"></div></div>
      <div id="u-table"></div>`;
    const draw = () => {
      const q = filters.uq.toLowerCase();
      const rows = Platform.users().filter((u) => !q || u.username.toLowerCase().includes(q) || u.email.toLowerCase().includes(q));
      panel.querySelector("#u-table").innerHTML = Kit.table([
        { label: "Account", html: (u) => Kit.userChip(u) + `<br><span class="muted">${esc(u.email)}</span>` },
        { label: "Platform role", html: (u) => (u.platformRole === "super_admin" ? Kit.tag("Super Admin", "tag-gold") : Kit.tag("User")) },
        { label: "Status", html: (u) => (u.status === "suspended" ? Kit.tag("Suspended", "tag-warn") : Kit.tag("Active", "tag-ok")) },
        { label: "Communities", html: (u) => (u.communities.length ? u.communities.map((c) => `${esc(c.name)} ${Kit.tag(COMMUNITY_ROLES[c.role].label)}`).join("<br>") : '<span class="muted">None</span>') },
        { label: "Actions", html: (u) => (u.id === user.id ? '<span class="muted">You</span>' : `<div class="row-actions">
            <button class="btn btn-ghost btn-xs" data-act="${u.status === "suspended" ? "reactivate" : "suspend"}" data-id="${u.id}" type="button">${u.status === "suspended" ? "Reactivate" : "Suspend"}</button>
            <button class="btn btn-ghost btn-xs" data-act="${u.platformRole === "super_admin" ? "revoke" : "grant"}" data-id="${u.id}" type="button">${u.platformRole === "super_admin" ? "Revoke admin" : "Make Super Admin"}</button>
          </div>`) },
      ], rows, { empty: ["No accounts match", "Try a different search."] });
    };
    draw();
    panel.querySelector("#u-search").addEventListener("input", (e) => { filters.uq = e.target.value; draw(); });
    Kit.on(panel, (act, el) => {
      const u = Store.listUsers().find((x) => x.id === el.dataset.id);
      const verbs = { suspend: "Suspend", reactivate: "Reactivate", grant: "Make Super Admin", revoke: "Revoke admin from" };
      Kit.confirm({
        title: `${verbs[act]} ${u.username}?`,
        message: act === "suspend" ? "They will be signed out and cannot log in until reactivated."
          : act === "grant" ? "Super Admins manage the whole platform." : act === "revoke" ? "They lose all platform-level access." : "They will be able to log in again.",
        confirmLabel: verbs[act].replace(" from", ""), danger: act === "suspend" || act === "revoke",
      }).then((yes) => {
        if (!yes) return;
        const res = act === "suspend" ? Platform.setUserStatus(u.id, "suspended") : act === "reactivate" ? Platform.setUserStatus(u.id, "active") : Platform.setSuperAdmin(u.id, act === "grant");
        Kit.run(res, "Done.", () => tabsApi.refresh());
      });
    });
  }

  /* ---------------- Audit trail ---------------- */
  const ACTION_GROUPS = ["auth", "user", "admin", "community", "committee", "join", "member", "position", "nomination", "season", "task", "submission", "application", "community_request", "event", "announcement", "evaluation", "system"];
  function renderAudit(panel) {
    panel.innerHTML = `
      <div class="toolbar">
        <div style="display:flex;gap:.6rem;flex-wrap:wrap">
          <div><label class="sr-only" for="a-search">Search</label><input class="input" id="a-search" type="search" placeholder="Search the audit trail…" value="${esc(filters.aq)}"></div>
          <div><label class="sr-only" for="a-action">Action type</label><select class="input" id="a-action"><option value="">All actions</option>${ACTION_GROUPS.map((g) => `<option value="${g}"${filters.aaction === g ? " selected" : ""}>${g}</option>`).join("")}</select></div>
          <div><label class="sr-only" for="a-comm">Community</label><select class="input" id="a-comm"><option value="">All communities</option>${Communities.all().map((c) => `<option value="${c.id}"${filters.acomm === c.id ? " selected" : ""}>${esc(c.name)}</option>`).join("")}</select></div>
        </div>
        <span class="muted">Newest 500 entries</span>
      </div>
      <div id="a-table"></div>`;
    const draw = () => {
      const rows = Platform.auditLog({ q: filters.aq, action: filters.aaction, communityId: filters.acomm });
      panel.querySelector("#a-table").innerHTML = Kit.table([
        { label: "When", cls: "nowrap", html: (a) => Kit.fmtDateTime(a.at) },
        { label: "Actor", html: (a) => esc(a.actorName) },
        { label: "Action", html: (a) => `<code>${esc(a.action)}</code>` },
        { label: "Community", html: (a) => esc(a.communityName || "—") },
        { label: "Target", html: (a) => esc(a.targetName || a.entity || "—") },
        { label: "Details", html: (a) => esc([a.detail, a.changes ? JSON.stringify(a.changes) : ""].filter(Boolean).join(" ")) || "—" },
      ], rows, { empty: ["No audit entries", "Important actions are recorded here as they happen."] });
    };
    draw();
    panel.querySelector("#a-search").addEventListener("input", (e) => { filters.aq = e.target.value; draw(); });
    panel.querySelector("#a-action").addEventListener("change", (e) => { filters.aaction = e.target.value; draw(); });
    panel.querySelector("#a-comm").addEventListener("change", (e) => { filters.acomm = e.target.value; draw(); });
  }

  /* ---------------- Applications (President accounts asking to establish a community) ---------------- */
  function renderApplications(panel) {
    const apps = Communities.applications();
    const pending = apps.filter((a) => a.status === "pending").length;
    panel.innerHTML = `${pending ? `<div class="callout">${Kit.plural(pending, "application")} waiting for your decision. Approving creates the community and makes the applicant its initial President.</div>` : ""}
      <div id="app-table">${Kit.table([
        { label: "Community", html: (a) => `<strong>${esc(a.name)}</strong><br>${Kit.tag(a.category)}<br><span class="muted">${esc(a.description)}</span>${a.purpose ? `<br><span class="muted">${esc(a.purpose)}</span>` : ""}` },
        { label: "Applicant", html: (a) => a.applicant ? `${esc(a.applicant.username)}<br><span class="muted">${esc(a.applicant.email)}</span>` : "Deleted account" },
        { label: "Submitted", cls: "nowrap", html: (a) => Kit.fmtDate(a.submittedAt) },
        { label: "Status", html: (a) => ({ pending: Kit.tag("Pending", "tag-gold"), approved: Kit.tag("Approved", "tag-ok"), rejected: Kit.tag("Rejected", "tag-warn"), cancelled: Kit.tag("Cancelled") }[a.status]) + (a.decisionReason ? `<br><span class="muted">${esc(a.decisionReason)}</span>` : "") },
        { label: "Actions", html: (a) => a.status === "pending" ? `<button class="btn btn-primary btn-sm" data-act="app-approve" data-id="${a.id}" type="button">Approve</button> <button class="btn btn-ghost btn-sm" data-act="app-reject" data-id="${a.id}" type="button">Reject</button>` : "—" },
      ], apps, { empty: ["No applications", "When a President account applies to establish a community, the application appears here."] })}</div>`;
    Kit.on(panel, (act, el) => {
      const id = el.dataset.id, a = apps.find((x) => x.id === id);
      if (act === "app-approve") Kit.confirm({ title: `Approve “${a.name}”?`, message: `This creates the community and makes ${a.applicant ? a.applicant.username : "the applicant"} its initial President.`, confirmLabel: "Approve and create" })
        .then((y) => y && Kit.run(Communities.reviewApplication(id, true), "Approved. The community was created.", () => changed("Community created and President assigned.")));
      else if (act === "app-reject") Kit.form({ title: `Reject “${a.name}”`, intro: "The applicant sees this reason.", fields: [{ name: "reason", label: "Reason", type: "textarea", required: true, maxlength: 300, rows: 3 }], submitLabel: "Reject application", onSubmit: (v) => Communities.reviewApplication(id, false, v.reason) })
        .then((r) => r && changed("Application rejected."));
    });
  }

  /* ---------------- Inspector (read-only, platform-wide) ---------------- */
  const insp = { id: "", view: "members" };
  function renderInspector(panel) {
    const list = Communities.all();
    if (!list.length) { panel.innerHTML = Kit.empty("No communities to inspect", "Approve an application or create a community first."); return; }
    if (!list.some((c) => c.id === insp.id)) insp.id = list[0].id;
    const d = Platform.inspect(insp.id);
    const VIEWS = { members: "Members", committees: "Committees", tasks: "Tasks", submissions: "Submissions", evaluations: "Evaluations", analytics: "Analytics", requests: "Join requests", records: "Administrative records" };
    const T = (cols, rows, e) => Kit.table(cols, rows, { empty: [e, "Nothing recorded yet."] });
    const views = {
      members: () => T([{ label: "Member", html: (m) => `<strong>${esc(m.username)}</strong><br><span class="muted">${esc(m.email)}</span>` }, { label: "Role", html: (m) => esc(m.role.replace("_", " ")) },
        { label: "Committees", html: (m) => m.committees.length ? m.committees.map((c) => Kit.tag(c.name + (c.position !== "member" ? " · " + c.position.replace("_", " ") : ""))).join(" ") : '<span class="muted">None yet</span>' }, { label: "Joined", html: (m) => Kit.fmtDate(m.joinedAt) }], d.members, "No members"),
      committees: () => T([{ label: "Committee", html: (c) => `<strong>${esc(c.committee.name)}</strong>${c.committee.isHR ? " " + Kit.tag("HR") : ""}` }, { label: "Head", html: (c) => esc(c.head || "—") }, { label: "Vice Head", html: (c) => esc(c.viceHead || "—") }, { label: "Members", html: (c) => c.members }], d.structure.committees, "No committees"),
      tasks: () => T([{ label: "Task", html: (t) => `<strong>${esc(t.title)}</strong>` }, { label: "Committee", html: (t) => esc(t.committee || "—") }, { label: "Status", html: (t) => esc(t.status) }, { label: "Due", html: (t) => t.dueDate ? Kit.fmtDate(t.dueDate) : "—" }], d.tasks, "No tasks"),
      submissions: () => T([{ label: "Task", html: (x) => esc(x.taskTitle) }, { label: "By", html: (x) => esc(x.by) }, { label: "Status", html: (x) => esc(x.status) }, { label: "Submitted", html: (x) => x.submittedAt ? Kit.fmtDateTime(x.submittedAt) : "—" }], d.submissions, "No submissions"),
      evaluations: () => `<p class="muted">Drafts are private to their authors and are not shown.</p>` + T([{ label: "Member", html: (e) => esc(e.subject) }, { label: "Author", html: (e) => esc(e.author) }, { label: "Status", html: (e) => esc(e.status) }, { label: "Recommendation", html: (e) => esc(e.recommendation || "—") }], d.evaluations, "No evaluations"),
      analytics: () => { const a = d.analytics; const row = (o) => Object.keys(o).length ? Object.keys(o).map((k) => `${esc(k)}: <strong>${o[k]}</strong>`).join(" · ") : "—";
        return `<div class="stat-row" style="grid-template-columns:repeat(auto-fill,minmax(170px,1fr))"><div class="stat"><b>${a.members}</b><span>Members</span></div><div class="stat"><b>${a.committees}</b><span>Committees</span></div><div class="stat"><b>${a.membersWithoutCommittee}</b><span>Members without a committee</span></div></div>
        <p>Tasks — ${row(a.tasksByStatus)}</p><p>Submissions — ${row(a.submissionsByStatus)}</p><p>Evaluations — ${row(a.evaluationsByStatus)}</p>`; },
      requests: () => `<h3 style="font-size:1rem">Community join requests</h3>` + T([{ label: "Person", html: (r) => esc(r.user) }, { label: "Status", html: (r) => esc(r.status) }, { label: "Sent", html: (r) => Kit.fmtDate(r.requestedAt) }], d.communityRequests, "No community requests")
        + `<h3 style="font-size:1rem;margin-top:1.2rem">Committee join requests</h3>` + T([{ label: "Person", html: (r) => esc(r.user) }, { label: "Committee", html: (r) => esc((Communities.committee(r.committeeId) || {}).name || "?") }, { label: "Status", html: (r) => esc(r.status.replace("_", " ")) }], d.committeeRequests, "No committee requests"),
      records: () => T([{ label: "When", cls: "nowrap", html: (a) => Kit.fmtDateTime(a.at) }, { label: "Action", html: (a) => `<code>${esc(a.action)}</code>` }, { label: "Details", html: (a) => esc(a.detail || "—") }], d.audit, "No records"),
    };
    panel.innerHTML = `<div class="callout info">Read-only view. Platform administrators can see everything inside a community but do not review submissions or evaluations. That stays with committee Heads and Vice Heads.</div>
      <div class="filter-bar"><div><label class="sr-only" for="i-comm">Community</label><select class="input" id="i-comm">${list.map((c) => `<option value="${c.id}"${c.id === insp.id ? " selected" : ""}>${esc(c.name)}</option>`).join("")}</select></div>
      <div><label class="sr-only" for="i-view">Section</label><select class="input" id="i-view">${Object.keys(VIEWS).map((k) => `<option value="${k}"${k === insp.view ? " selected" : ""}>${VIEWS[k]}</option>`).join("")}</select></div></div>
      <div id="i-body">${views[insp.view]()}</div>`;
    panel.querySelector("#i-comm").addEventListener("change", (e) => { insp.id = e.target.value; renderInspector(panel); });
    panel.querySelector("#i-view").addEventListener("change", (e) => { insp.view = e.target.value; renderInspector(panel); });
  }

  const tabsApi = Kit.tabs(root, [
    { id: "overview", label: "Overview", render: renderOverview },
    { id: "communities", label: "Communities", render: renderCommunities },
    { id: "applications", label: "Applications", render: renderApplications },
    { id: "inspector", label: "Inspector", render: renderInspector },
    { id: "users", label: "Accounts", render: renderUsers },
    { id: "audit", label: "Audit trail", render: renderAudit },
  ]);
}
