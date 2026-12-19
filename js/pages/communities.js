/* Communities page: my communities, my open requests, discover + request a committee. */
const user = UI.requireAuth();
if (user) {
  UI.init();
  const esc = Kit.esc;
  const root = document.getElementById("communities-root");
  const state = { q: "" };

  if (new URLSearchParams(location.search).get("need")) {
    root.insertAdjacentHTML("beforebegin", '<div class="callout info">That page needs a community. Explore communities to find one to join.</div>');
  }

  const STAGE_TEXT = {
    pending_head: "Waiting for the committee’s Head or Vice Head",
    pending_final: "Approved by the committee. Waiting for the President or Vice President",
  };

  function render() {
    const mine = Communities.mine(user.id);
    const joinedIds = new Set(mine.memberships.map((m) => m.communityId));
    const ctx = UI.ctx();

    root.innerHTML = `
      ${Permissions.isSuper(Communities.actor(user, null)) ? '<div class="callout">You are a Platform Super Admin. Create and manage communities in <a href="admin.html">Platform Admin</a>. You do not need to join a community to administer the platform.</div>' : ""}
      <div class="stack">
        <section class="card"><div class="card-head"><h2>My communities</h2></div><div class="community-list" id="mine"></div></section>
        <section class="card" id="req-card" hidden><div class="card-head"><h2>My open requests</h2></div><div class="community-list" id="reqs"></div></section>
        <section class="card"><div class="card-head"><h2>Looking for more?</h2><a class="btn btn-outline btn-sm" href="explore.html">Explore communities</a></div><p class="muted">Search every active community and send a join request. Community requests are reviewed by the President or Vice President.</p></section>
      </div>`;

    // --- mine ---
    const list = root.querySelector("#mine");
    if (!mine.memberships.length) list.innerHTML = Kit.empty("You have not joined any community", "Explore communities and send a join request.", '<a class="btn btn-primary btn-sm" href="explore.html">Explore communities</a>');
    mine.memberships.forEach((m) => {
      const c = m.community;
      const a = Communities.actor(user, c.id);
      const isCurrent = ctx && ctx.community.id === c.id;
      const row = document.createElement("article");
      row.className = "community-row";
      row.innerHTML = `
        <div class="community-info">
          <h3>${esc(c.name)} ${isCurrent ? Kit.tag("Active", "tag-gold") : ""} ${c.status !== "active" ? Kit.tag("Suspended", "tag-warn") : ""}</h3>
          <p class="muted">${esc(c.description || "No description.")}</p>
          ${Communities.needsCommittee(user.id, c.id) ? '<p><span class="tag tag-warn">Needs a committee</span> Every member belongs to at least one committee.</p>' : ""}
          <p class="meta">${Kit.pill(Permissions.pillLabel(a))}
            ${m.committees.map((x) => Kit.tag(`${x.committee.name}${x.position !== "member" ? " · " + (x.position === "head" ? "Head" : "Vice Head") : ""}`)).join(" ")}
            <span>${Kit.plural(Communities.memberCount(c.id), "member")} · joined ${Kit.fmtDate(m.joinedAt)}</span></p>
        </div>
        <div class="community-actions">
          ${Communities.committeesOf(c.id).length ? `<button class="btn btn-outline btn-sm" data-act="join" data-id="${c.id}" type="button">Request a committee</button>` : ""}
          ${isCurrent ? "" : `<button class="btn btn-primary btn-sm" data-act="switch" data-id="${c.id}" type="button">Switch to it</button>`}
          ${m.role === "president" ? "" : `<button class="btn btn-ghost btn-sm" data-act="leave" data-id="${c.id}" type="button">Leave</button>`}
        </div>`;
      list.appendChild(row);
    });

    // --- open requests ---
    root.querySelector("#req-card").hidden = !mine.requests.length;
    root.querySelector("#reqs").innerHTML = mine.requests.map((r) => `
      <article class="community-row"><div class="community-info">
        <h3>${esc(r.communityName)} · ${esc(r.committeeName)}</h3>
        <p class="meta">${Kit.tag(STAGE_TEXT[r.status] || r.status, r.status === "pending_final" ? "tag-ok" : "")} <span>Requested ${Kit.fmtDate(r.requestedAt)}${r.headApprover ? " · first approval by " + esc(r.headApprover) : ""}</span></p>
      </div><div class="community-actions"><button class="btn btn-ghost btn-sm" data-act="cancel" data-id="${r.id}" type="button">Cancel request</button></div></article>`).join("");

  }

  Kit.on(root, (act, el) => {
    const id = el.dataset.id;
    if (act === "switch") { Communities.setCurrent(user, id); location.href = "dashboard.html"; }
    else if (act === "cancel") Kit.run(Communities.cancelRequest(id), "Request cancelled.", render);
    else if (act === "leave") {
      Kit.confirm({ title: "Leave this community?", message: "You will lose your committee seats here. You can ask to join again later.", confirmLabel: "Leave", danger: true })
        .then((yes) => yes && Kit.run(Communities.leaveCommunity(id), "You left the community.", () => location.reload()));
    } else if (act === "join") {
      const cms = Communities.committeesOf(id);
      Kit.form({
        title: "Request a committee", intro: "The committee's Head or Vice Head reviews first. Then the President or Vice President gives the final confirmation. You get the committee seat only after both approvals.",
        fields: [{ name: "committee", label: "Committee", type: "select", required: true, options: Kit.options(cms, "id", (c) => c.name, "Choose a committee…") }],
        submitLabel: "Send request", onSubmit: (v) => Communities.requestJoin(id, v.committee),
      }).then((r) => { if (r) { UI.toast("Request sent."); render(); } });
    }
  });

  render();
}
