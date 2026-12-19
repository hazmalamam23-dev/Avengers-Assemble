/* Committees: list, members, joining (two approvals), and approvals queue. */
const ctx0 = UI.requireCommunity();
if (ctx0 && UI.requirePermission("committees.view")) {
  UI.init();
  const esc = Kit.esc;
  const user = Store.currentUser();
  const cid = ctx0.community.id;
  const expanded = new Set();
  const refresh = () => tabsApi.refresh();

  function committeeForm(c) {
    const editing = !!c;
    return Kit.form({
      title: editing ? "Edit committee" : "New committee",
      fields: [
        { name: "name", label: "Name", required: true, maxlength: 40, value: c ? c.name : "" },
        { name: "description", label: "Description", type: "textarea", rows: 3, maxlength: 200, value: c ? c.description : "" },
        { name: "isHR", label: "This is the HR committee", type: "checkbox", value: c ? c.isHR : false, hint: "The Head and Vice Head of the HR committee review member evaluations and can see community-wide analytics. A community has at most one." },
      ],
      submitLabel: editing ? "Save" : "Create",
      onSubmit: (v) => (editing ? Communities.updateCommittee(c.id, v) : Communities.createCommittee({ communityId: cid, name: v.name, description: v.description, isHR: v.isHR })),
    });
  }

  /* ---------------- Committees tab ---------------- */
  function renderCommittees(panel) {
    const list = Communities.committeesOf(cid);
    const me = Communities.actor(user, cid);
    const myRows = new Map(me.positions.map((p) => [p.committeeId, p.position]));
    const openReqs = new Set(Communities.myRequests(user.id).filter((r) => ["pending_head", "pending_final"].includes(r.status)).map((r) => r.committeeId));

    panel.innerHTML = `
      ${UI.can("committees.manage") ? '<div class="toolbar"><span class="muted">Create the committees your community works through.</span><button class="btn btn-primary btn-sm" data-act="new" type="button">New committee</button></div>' : ""}
      <div class="stack" id="clist"></div>`;
    const host = panel.querySelector("#clist");
    if (!list.length) {
      host.innerHTML = Kit.empty("No committees yet", UI.can("committees.manage") ? "Create the first committee, then appoint its Head in Appointments." : "The leadership has not created committees yet.");
      return;
    }
    list.forEach((c) => {
      const members = Communities.committeeMembers(c.id);
      const head = members.find((m) => m.position === "head"), vice = members.find((m) => m.position === "vice_head");
      const mine = myRows.get(c.id);
      const open = expanded.has(c.id);
      const card = document.createElement("section");
      card.className = "card";
      card.innerHTML = `
        <div class="card-head"><h2>${esc(c.name)} ${c.isHR ? Kit.tag("HR", "tag-gold") : ""}</h2>
          <div class="row-actions">
            ${mine ? Kit.tag(mine === "member" ? "You are a member" : "You are " + (mine === "head" ? "Head" : "Vice Head"), "tag-ok") : ""}
            ${!mine && !openReqs.has(c.id) ? `<button class="btn btn-outline btn-xs" data-act="join" data-id="${c.id}" type="button">Request to join</button>` : ""}
            ${!mine && openReqs.has(c.id) ? Kit.tag("Request pending") : ""}
            ${mine === "member" ? `<button class="btn btn-ghost btn-xs" data-act="leave" data-id="${c.id}" type="button">Leave committee</button>` : ""}
            <button class="btn btn-ghost btn-xs" data-act="toggle" data-id="${c.id}" type="button">${open ? "Hide members" : "Show members"}</button>
            ${UI.can("committees.manage") ? `<button class="btn btn-ghost btn-xs" data-act="edit" data-id="${c.id}" type="button">Edit</button><button class="btn btn-danger btn-xs" data-act="delete" data-id="${c.id}" type="button">Delete</button>` : ""}
          </div></div>
        <p class="muted">${esc(c.description || "No description.")}</p>
        <dl class="kv"><dt>Head</dt><dd>${head ? esc(head.user.username) : '<span class="muted">Vacant</span>'}</dd><dt>Vice Head</dt><dd>${vice ? esc(vice.user.username) : '<span class="muted">Vacant</span>'}</dd><dt>Members</dt><dd>${members.length}</dd></dl>
        ${open ? `<div style="margin-top:1rem">${Kit.table([
          { label: "Member", html: (m) => Kit.userChip(m.user) },
          { label: "Position", html: (m) => Kit.tag(POSITIONS[m.position].label.replace("Committee ", ""), m.position !== "member" ? "tag-gold" : "") },
          { label: "Joined", html: (m) => Kit.fmtDate(m.joinedAt) },
          { label: "Actions", html: (m) => (m.position === "member" && m.userId !== user.id && UI.can("committee.members.remove", { committeeId: c.id })
              ? `<button class="btn btn-ghost btn-xs" data-act="remove" data-id="${c.id}" data-user="${m.userId}" type="button">Remove from committee</button>` : "") },
        ], members, { empty: ["No members yet", "People join through the two-step approval."] })}</div>` : ""}`;
      host.appendChild(card);
    });
  }

  /* ---------------- Approvals tab ---------------- */
  function renderApprovals(panel) {
    const r = Communities.requestsFor(cid);
    const rejectForm = (title, fn, id) => Kit.form({
      title, intro: "Optionally tell the person why.", fields: [{ name: "reason", label: "Reason", type: "textarea", rows: 3, maxlength: 300 }],
      submitLabel: "Reject", danger: true, onSubmit: (v) => fn(id, false, v.reason),
    });
    panel.innerHTML = `
      <div class="stack">
        ${UI.can("community.requests.review") ? `<section class="card"><h2>Community join requests</h2><p class="muted">People asking to join the community itself. Approving makes them a community member. They then request a committee.</p><div id="s0"></div></section>` : ""}
        ${UI.can("joinrequests.head_review") ? `<section class="card"><h2>Step 1 · Waiting for the committee</h2><p class="muted">Requests for committees you lead. After you approve, the President or Vice President gives the final confirmation.</p><div id="s1"></div></section>` : ""}
        ${UI.can("joinrequests.final_review") ? `<section class="card"><h2>Step 2 · Final confirmation</h2><p class="muted">Already approved by the committee. You cannot confirm a request you approved yourself in step 1.</p><div id="s2"></div></section>` : ""}
      </div>`;
    const s0 = panel.querySelector("#s0");
    if (s0) s0.innerHTML = Kit.table([
      { label: "Person", html: (x) => Kit.userChip(x.user) }, { label: "Requested", html: (x) => Kit.fmtDate(x.requestedAt) },
      { label: "Actions", html: (x) => `<div class="row-actions"><button class="btn btn-primary btn-xs" data-act="c-ok" data-id="${x.id}" type="button">Approve</button><button class="btn btn-ghost btn-xs" data-act="c-no" data-id="${x.id}" type="button">Reject</button></div>` },
    ], Communities.communityRequestsFor(cid), { empty: ["Nothing waiting", "New community join requests appear here."] });
    const s1 = panel.querySelector("#s1"), s2 = panel.querySelector("#s2");
    if (s1) s1.innerHTML = Kit.table([
      { label: "Person", html: (x) => Kit.userChip(x.user) }, { label: "Committee", html: (x) => esc(x.committeeName) }, { label: "Requested", html: (x) => Kit.fmtDate(x.requestedAt) },
      { label: "Actions", html: (x) => `<div class="row-actions"><button class="btn btn-primary btn-xs" data-act="h-ok" data-id="${x.id}" type="button">Approve</button><button class="btn btn-ghost btn-xs" data-act="h-no" data-id="${x.id}" type="button">Reject</button></div>` },
    ], r.awaitingHead, { empty: ["Nothing waiting", "New requests for your committees appear here."] });
    if (s2) s2.innerHTML = Kit.table([
      { label: "Person", html: (x) => Kit.userChip(x.user) }, { label: "Committee", html: (x) => esc(x.committeeName) }, { label: "First approval", html: (x) => esc(x.headApprover || "—") + "<br><span class='muted'>" + Kit.fmtDate(x.headApproval && x.headApproval.at) + "</span>" },
      { label: "Actions", html: (x) => `<div class="row-actions"><button class="btn btn-primary btn-xs" data-act="f-ok" data-id="${x.id}" type="button">Confirm</button><button class="btn btn-ghost btn-xs" data-act="f-no" data-id="${x.id}" type="button">Reject</button></div>` },
    ], r.awaitingFinal, { empty: ["Nothing waiting", "Requests approved by a committee appear here."] });
    Kit.on(panel, (act, el) => {
      const id = el.dataset.id;
      if (act === "c-ok") Kit.run(Communities.reviewCommunityRequest(id, true), "Approved. They are now a community member and can request a committee.", refresh);
      else if (act === "c-no") rejectForm("Reject community request", Communities.reviewCommunityRequest, id).then((x) => x && (UI.toast("Request rejected."), refresh()));
      else if (act === "h-ok") Kit.run(Communities.headReview(id, true), "First approval recorded. It now needs final confirmation.", refresh);
      else if (act === "f-ok") Kit.run(Communities.finalReview(id, true), "Confirmed. The person is now in the committee.", refresh);
      else if (act === "h-no") rejectForm("Reject request", Communities.headReview, id).then((x) => x && (UI.toast("Request rejected."), refresh()));
      else if (act === "f-no") rejectForm("Reject request", Communities.finalReview, id).then((x) => x && (UI.toast("Request rejected."), refresh()));
    });
  }

  /* ---------------- History tab (leaders) ---------------- */
  const STATUS = { pending_head: ["Waiting for committee", ""], pending_final: ["Waiting for final", "tag-ok"], approved: ["Approved", "tag-ok"], rejected: ["Rejected", "tag-warn"], cancelled: ["Cancelled", ""] };
  function renderHistory(panel) {
    panel.innerHTML = Kit.table([
      { label: "Person", html: (x) => Kit.userChip(x.user) }, { label: "Committee", html: (x) => esc(x.committeeName) },
      { label: "Status", html: (x) => Kit.tag(STATUS[x.status][0], STATUS[x.status][1]) },
      { label: "Requested", html: (x) => Kit.fmtDate(x.requestedAt) },
      { label: "First approval", html: (x) => (x.headApprover ? `${esc(x.headApprover)}<br><span class="muted">${Kit.fmtDate(x.headApproval.at)}</span>` : "—") },
      { label: "Final approval / rejection", html: (x) => (x.finalApprover ? `${esc(x.finalApprover)}<br><span class="muted">${Kit.fmtDate(x.finalApproval.at)}</span>`
          : x.rejecter ? `Rejected by ${esc(x.rejecter)} (${x.rejection.stage === "head" ? "committee" : "final"})${x.rejection.reason ? "<br><span class='muted'>" + esc(x.rejection.reason) + "</span>" : ""}` : "—") },
    ], Communities.requestHistory(cid), { empty: ["No requests yet", "Every request and both approvals will be recorded here."] });
  }

  const defs = [{ id: "committees", label: "Committees", render: renderCommittees }];
  if (UI.can("joinrequests.head_review") || UI.can("joinrequests.final_review") || UI.can("community.requests.review")) defs.push({ id: "approvals", label: "Join approvals", render: renderApprovals });
  if (UI.can("joinrequests.final_review")) defs.push({ id: "history", label: "Request history", render: renderHistory });
  const tabsApi = Kit.tabs(document.getElementById("committees-root"), defs);

  Kit.on(document.getElementById("committees-root"), (act, el) => {
    const id = el.dataset.id;
    const c = id ? Communities.committee(id) : null;
    if (act === "new") committeeForm(null).then((r) => r && (UI.toast("Committee created."), refresh()));
    else if (act === "edit") committeeForm(c).then((r) => r && (UI.toast("Committee updated."), refresh()));
    else if (act === "toggle") { expanded.has(id) ? expanded.delete(id) : expanded.add(id); refresh(); }
    else if (act === "delete") Kit.confirm({ title: `Delete ${c.name}?`, message: "Only empty committees can be deleted.", confirmLabel: "Delete", danger: true }).then((y) => y && Kit.run(Communities.deleteCommittee(id), "Committee deleted.", refresh));
    else if (act === "join") Kit.confirm({ title: `Request to join ${c.name}?`, message: "The committee's Head or Vice Head reviews first, then the President or Vice President confirms.", confirmLabel: "Send request" }).then((y) => y && Kit.run(Communities.requestJoin(cid, id), "Request sent.", refresh));
    else if (act === "leave") Kit.confirm({ title: `Leave ${c.name}?`, message: "You stay in the community and in your other committees.", confirmLabel: "Leave", danger: true }).then((y) => y && Kit.run(Communities.leaveCommittee(id), "You left the committee.", refresh));
    else if (act === "remove") Kit.confirm({ title: "Remove from committee?", message: "They stay in the community and in any other committee.", confirmLabel: "Remove", danger: true }).then((y) => y && Kit.run(Communities.removeFromCommittee(id, el.dataset.user), "Removed from the committee.", refresh));
  });
}
