/* Appointments: nominations (Head/VH recommend, leaders decide), positions, history. */
const ctx0 = UI.requireCommunity();
if (ctx0 && UI.requirePermission("appointments.any")) {
  UI.init();
  const esc = Kit.esc;
  const user = Store.currentUser();
  const cid = ctx0.community.id;
  const refresh = () => tabsApi.refresh();
  const isLeader = UI.can("positions.manage");
  const POS = { head: "Head", vice_head: "Vice Head", member: "Member" };

  /* ---------- Nominations ---------- */
  function renderNominations(panel) {
    const mine = Communities.actor(user, cid).positions.filter((p) => p.position !== "member");
    const list = Communities.nominations(cid);
    panel.innerHTML = `
      ${UI.can("nominations.create") && mine.length ? '<div class="toolbar"><span class="muted">A nomination is only a recommendation. The President or Vice President decides.</span><button class="btn btn-primary btn-sm" data-act="nominate" type="button">New nomination</button></div>' : ""}
      <div id="ntable"></div>`;
    panel.querySelector("#ntable").innerHTML = Kit.table([
      { label: "Nominee", html: (n) => esc(n.nomineeName) },
      { label: "Committee", html: (n) => esc(n.committeeName) },
      { label: "For position", html: (n) => esc(POS[n.position] || n.position) },
      { label: "Nominated by", html: (n) => esc(n.nominatedByName) },
      { label: "Reason", html: (n) => esc(n.reason || "—") },
      { label: "Status", html: (n) => Kit.tag(n.status === "pending" ? "Pending" : n.status === "accepted" ? "Accepted" : "Declined", n.status === "accepted" ? "tag-ok" : n.status === "declined" ? "tag-warn" : "") },
      { label: "Actions", html: (n) => (n.status === "pending" && UI.can("nominations.decide")
          ? `<div class="row-actions"><button class="btn btn-primary btn-xs" data-act="accept" data-id="${n.id}" type="button">Accept & appoint</button><button class="btn btn-ghost btn-xs" data-act="decline" data-id="${n.id}" type="button">Decline</button></div>` : "") },
    ], list, { empty: ["No nominations", "Heads and Vice Heads can recommend members for positions here."] });
  }

  /* ---------- Positions ---------- */
  function renderPositions(panel) {
    const rows = [];
    Communities.committeesOf(cid).forEach((c) => Communities.committeeMembers(c.id).forEach((m) => rows.push({ c, m })));
    panel.innerHTML = '<div class="toolbar"><span class="muted">Each committee has one Head and one Vice Head.</span><button class="btn btn-primary btn-sm" data-act="appoint" type="button">Appoint</button></div><div id="ptable"></div>';
    panel.querySelector("#ptable").innerHTML = Kit.table([
      { label: "Person", html: (r) => Kit.userChip(r.m.user) },
      { label: "Committee", html: (r) => esc(r.c.name) },
      { label: "Position", html: (r) => Kit.tag(POS[r.m.position], r.m.position !== "member" ? "tag-gold" : "") },
      { label: "Actions", html: (r) => (r.m.position === "member"
          ? `<button class="btn btn-outline btn-xs" data-act="promote" data-c="${r.c.id}" data-u="${r.m.userId}" type="button">Promote</button>`
          : `<button class="btn btn-ghost btn-xs" data-act="demote" data-c="${r.c.id}" data-u="${r.m.userId}" type="button">Demote to member</button>`) },
    ], rows, { empty: ["No committee members", "Create committees and appoint a Head first."] });
  }

  function appointForm(pre) {
    const committees = Communities.committeesOf(cid);
    const users = Store.listUsers().filter((u) => u.status !== "suspended");
    return Kit.form({
      title: "Appoint to a position",
      intro: "Any active user can be appointed. The previous holder of the position becomes a member.",
      fields: [
        { name: "committeeId", label: "Committee", type: "select", required: true, value: pre && pre.committeeId, options: Kit.options(committees, "id", (c) => c.name, "Choose…") },
        { name: "userId", label: "Person", type: "select", required: true, value: pre && pre.userId, options: Kit.options(users, "id", (u) => u.username, "Choose…") },
        { name: "position", label: "Position", type: "select", required: true, value: (pre && pre.position) || "head", options: [{ value: "head", label: "Head" }, { value: "vice_head", label: "Vice Head" }] },
        { name: "reason", label: "Reason", type: "textarea", rows: 2, maxlength: 300 },
      ],
      submitLabel: "Appoint",
      onSubmit: (v) => Communities.appoint(v),
    });
  }

  /* ---------- History ---------- */
  function renderHistory(panel) {
    panel.innerHTML = Kit.table([
      { label: "Date", cls: "nowrap", html: (p) => Kit.fmtDateTime(p.at) },
      { label: "Person", html: (p) => esc(p.memberName) },
      { label: "Committee", html: (p) => esc(p.committeeName) },
      { label: "Change", html: (p) => `${esc(p.previous)} → ${esc(p.next)}` },
      { label: "Decided by", html: (p) => esc(p.decidedByName) },
      { label: "Reason", html: (p) => esc(p.reason || "—") },
    ], Communities.positionHistory(cid), { empty: ["No position changes yet", "Every appointment and demotion is recorded here."] });
  }

  const defs = [{ id: "nominations", label: "Nominations", render: renderNominations }];
  if (isLeader) defs.push({ id: "positions", label: "Positions", render: renderPositions }, { id: "history", label: "Position history", render: renderHistory });
  const tabsApi = Kit.tabs(document.getElementById("appointments-root"), defs);

  Kit.on(document.getElementById("appointments-root"), (act, el) => {
    const id = el.dataset.id;
    if (act === "nominate") {
      const led = Communities.actor(user, cid).positions.filter((p) => p.position !== "member");
      const cs = led.map((p) => Communities.committee(p.committeeId));
      const members = cs.flatMap((c) => Communities.committeeMembers(c.id).filter((m) => m.position === "member").map((m) => m.user)).filter((u, i, a) => a.findIndex((x) => x.id === u.id) === i);
      Kit.form({
        title: "Nominate a member",
        fields: [
          { name: "committeeId", label: "Committee", type: "select", required: true, options: Kit.options(cs, "id", (c) => c.name, "Choose…") },
          { name: "nomineeId", label: "Nominee", type: "select", required: true, options: Kit.options(members, "id", (u) => u.username, "Choose…") },
          { name: "position", label: "Recommended position", type: "select", required: true, options: [{ value: "head", label: "Head" }, { value: "vice_head", label: "Vice Head" }] },
          { name: "reason", label: "Reason", type: "textarea", rows: 3, maxlength: 300 },
        ],
        submitLabel: "Submit nomination",
        onSubmit: (v) => Communities.nominate(v),
      }).then((r) => r && (UI.toast("Nomination submitted."), refresh()));
    } else if (act === "accept") Kit.confirm({ title: "Accept nomination?", message: "The nominee is appointed immediately and the change is recorded.", confirmLabel: "Accept & appoint" }).then((y) => y && Kit.run(Communities.decideNomination(id, true), "Nominee appointed.", refresh));
    else if (act === "decline") Kit.confirm({ title: "Decline nomination?", confirmLabel: "Decline", danger: true }).then((y) => y && Kit.run(Communities.decideNomination(id, false), "Nomination declined.", refresh));
    else if (act === "appoint") appointForm(null).then((r) => r && (UI.toast("Appointed."), refresh()));
    else if (act === "promote") appointForm({ committeeId: el.dataset.c, userId: el.dataset.u }).then((r) => r && (UI.toast("Appointed."), refresh()));
    else if (act === "demote") Kit.confirm({ title: "Demote to member?", message: "Recorded in position history.", confirmLabel: "Demote", danger: true }).then((y) => y && Kit.run(Communities.demote({ committeeId: el.dataset.c, userId: el.dataset.u }), "Demoted.", refresh));
  });
}
