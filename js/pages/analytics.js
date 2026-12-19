/* Analytics: self for everyone; committee for Head/VH; community for leaders + HR. Real data only. */
const ctx0 = UI.requireCommunity();
if (ctx0 && UI.requirePermission("analytics.any")) {
  UI.init();
  const esc = Kit.esc;
  const cid = ctx0.community.id;
  const tile = (label, v) => `<div class="stat"><b>${esc(v)}</b><span>${esc(label)}</span></div>`;
  const subTiles = (s) => tile("Submissions", s.total) + tile("Waiting for review", s.pending) + tile("Approved", s.approved) + tile("Needs changes", s.rejected);
  const pct = (a, b) => (b ? Math.round((a / b) * 100) + "%" : "—");
  const sections = [];

  const me = Analytics.self(cid);
  if (me) sections.push(`<section class="card"><h2>My progress</h2><div class="stat-row">${tile("My committees", me.committees)}${subTiles(me.submissions)}${tile("Events registered", me.events.registered)}${tile("Events attended", me.events.attended)}</div></section>`);

  const comm = Analytics.community(cid);
  if (comm) {
    sections.push(`<section class="card"><h2>Community</h2><div class="stat-row">${tile("Members", comm.members)}${tile("Committees", comm.committees)}${tile("Seasons", comm.seasons)}${tile("Tasks", comm.tasks.total)}${subTiles(comm.submissions)}</div>
      <div class="stat-row" style="margin-top:1rem">${tile("Events", comm.events.total)}${tile("Registrations", comm.events.registrations)}${tile("Attended", comm.events.attended)}${tile("Approved evaluations", comm.evaluations.approved)}${tile("Evaluations waiting", comm.evaluations.waiting)}${tile("Open join requests", comm.joinRequests.open)}</div></section>
      <section class="card"><h2>By committee</h2>${Kit.table([
        { label: "Committee", html: (b) => esc(b.committee.name) }, { label: "Members", html: (b) => b.members }, { label: "Tasks", html: (b) => b.tasks },
        { label: "Submissions", html: (b) => b.submissions.total }, { label: "Approved", html: (b) => b.submissions.approved }, { label: "Approval rate", html: (b) => pct(b.submissions.approved, b.submissions.approved + b.submissions.rejected) },
      ], comm.perCommittee, { empty: ["No committees yet", "Figures appear once committees exist."] })}</section>`);
  }
  if (!comm) {
    Communities.committeesOf(cid).filter((c) => UI.can("analytics.committee", { committeeId: c.id })).forEach((c) => {
      const b = Analytics.committee(c.id);
      if (!b) return;
      sections.push(`<section class="card"><h2>${esc(c.name)}</h2><div class="stat-row">${tile("Members", b.members)}${tile("Tasks", b.tasks)}${subTiles(b.submissions)}</div>
        <h3 style="font-size:1rem;margin-top:1rem">Members</h3>${Kit.table([{ label: "Member", html: (m) => esc(m.name) }, { label: "Submitted", html: (m) => m.total }, { label: "Approved", html: (m) => m.approved }, { label: "Needs changes", html: (m) => m.rejected }, { label: "Waiting", html: (m) => m.pending }], b.perMember, { empty: ["No members yet", ""] })}</section>`);
    });
  }
  document.getElementById("analytics-root").innerHTML = `<div class="stack">${sections.join("") || Kit.empty("No analytics available", "Your role has no analytics in this community yet.")}</div>`;
}
