/* Members directory: search, filter by committee, profile card, removal (leaders). */
const ctx0 = UI.requireCommunity();
if (ctx0 && UI.requirePermission("members.view")) {
  UI.init();
  const esc = Kit.esc;
  const user = Store.currentUser();
  const cid = ctx0.community.id;
  const root = document.getElementById("members-root");
  const f = { q: "", committee: "" };

  const roleTag = (m) => Kit.tag(COMMUNITY_ROLES[m.role].label, m.role !== "member" ? "tag-gold" : "");

  function canRemove(m) {
    if (!UI.can("members.remove") || m.userId === user.id || m.role === "president") return false;
    return m.role !== "vice_president" || UI.can("community.vp.assign");
  }

  function draw() {
    const rows = Communities.directory(cid).filter((m) =>
      (!f.q || m.user.username.toLowerCase().includes(f.q.toLowerCase())) && (!f.committee || m.committees.some((c) => c.committee.id === f.committee)));
    root.querySelector("#table").innerHTML = Kit.table([
      { label: "Member", html: (m) => Kit.userChip(m.user) },
      { label: "Role", html: roleTag },
      { label: "Committees", html: (m) => (m.committees.length ? m.committees.map((c) => Kit.tag(c.committee.name + (c.position !== "member" ? " · " + (c.position === "head" ? "Head" : "Vice Head") : ""), c.position !== "member" ? "tag-gold" : "")).join(" ") : '<span class="muted">Executive Board</span>') },
      { label: "Joined", cls: "nowrap", html: (m) => Kit.fmtDate(m.joinedAt) },
      { label: "Actions", html: (m) => `<div class="row-actions"><button class="btn btn-ghost btn-xs" data-act="view" data-user="${m.userId}" type="button">View</button>${canRemove(m) ? `<button class="btn btn-danger btn-xs" data-act="remove" data-user="${m.userId}" type="button">Remove</button>` : ""}</div>` },
    ], rows, { empty: [f.q || f.committee ? "No matches" : "No members yet", f.q || f.committee ? "Try a different search or filter." : "Members appear after a committee join request is fully approved."] });
    root.querySelector("#count").textContent = Kit.plural(rows.length, "member");
  }

  root.innerHTML = `
    <div class="toolbar">
      <div style="display:flex;gap:.6rem;flex-wrap:wrap">
        <div><label class="sr-only" for="m-search">Search members</label><input class="input" id="m-search" type="search" placeholder="Search by username…"></div>
        <div><label class="sr-only" for="m-committee">Committee</label><select class="input" id="m-committee"><option value="">All committees</option>${Communities.committeesOf(cid).map((c) => `<option value="${c.id}">${esc(c.name)}</option>`).join("")}</select></div>
      </div><span class="muted" id="count"></span>
    </div>
    <div id="table"></div>`;
  root.querySelector("#m-search").addEventListener("input", (e) => { f.q = e.target.value; draw(); });
  root.querySelector("#m-committee").addEventListener("change", (e) => { f.committee = e.target.value; draw(); });

  Kit.on(root, (act, el) => {
    const m = Communities.directory(cid).find((x) => x.userId === el.dataset.user);
    if (!m) return;
    if (act === "remove") {
      Kit.confirm({ title: `Remove ${m.user.username}?`, message: "They leave the community and all its committees. This is recorded in the audit trail.", confirmLabel: "Remove", danger: true })
        .then((y) => y && Kit.run(Communities.removeFromCommunity(cid, m.userId), "Member removed.", draw));
      return;
    }
    if (act !== "view") return;
    const history = Communities.positionHistory(cid, { memberId: m.userId });
    const fav = avatarBySlug(m.user.favoriteHero);
    Kit.info(m.user.username, `
      <dl class="kv">
        <dt>Role</dt><dd>${roleTag(m)}</dd>
        <dt>Joined</dt><dd>${Kit.fmtDate(m.joinedAt)}</dd>
        ${UI.can("members.remove") && m.user.email ? `<dt>Email</dt><dd>${esc(m.user.email)}</dd>` : ""}
        <dt>Favourite hero</dt><dd>${fav ? esc(fav.name) : "—"}</dd>
        <dt>Bio</dt><dd>${esc(m.user.bio || "—")}</dd>
      </dl>
      <h3 style="font-size:1rem;margin-top:1rem">Position history</h3>
      ${Kit.table([
        { label: "Date", cls: "nowrap", html: (p) => Kit.fmtDate(p.at) }, { label: "Committee", html: (p) => esc(p.committeeName) },
        { label: "Change", html: (p) => `${esc(p.previous)} → ${esc(p.next)}` }, { label: "Decided by", html: (p) => esc(p.decidedByName) },
      ], history, { empty: ["No changes yet", "Appointments and demotions appear here."] })}`);
  });
  draw();
}
