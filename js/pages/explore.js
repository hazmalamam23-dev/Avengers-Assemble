/* Explore communities: search, category filter, details, join request, tracking. */
const user = UI.requireAuth();
if (user) {
  UI.init();
  const esc = Kit.esc;
  const root = document.getElementById("explore-root");
  const isSuper = user.platformRole === "super_admin";
  const state = { q: "", cat: "" };

  const people = (id) => {
    const m = Communities.activeMembers(id);
    const nm = (role) => { const x = m.find((r) => r.role === role); return x ? Communities.uname(x.userId) : null; };
    return { president: nm("president"), vp: nm("vice_president") };
  };

  function statusFor(c) {
    const rel = Communities.relationTo(user.id, c.id);
    if (isSuper) return { tag: Kit.tag("Admin view"), actions: `<a class="btn btn-outline btn-sm" href="admin.html#tab=communities">Open in Platform Admin</a>` };
    switch (rel.state) {
      case "member":
        return { tag: Kit.tag("Member", "tag-ok"), actions: `<button class="btn btn-primary btn-sm" data-act="open" data-id="${c.id}" type="button">Open community</button>` };
      case "pending":
        return { tag: Kit.tag("Request pending", "tag-gold"), actions: `<button class="btn btn-ghost btn-sm" data-act="cancel" data-id="${rel.request.id}" type="button">Cancel request</button>` };
      case "rejected":
        return { tag: Kit.tag("Request declined", "tag-warn"), actions: `<button class="btn btn-outline btn-sm" data-act="join" data-id="${c.id}" type="button">Request again</button>` };
      case "removed":
        return { tag: Kit.tag("Removed", "tag-warn"), actions: '<span class="muted">Contact the leadership</span>' };
      default:
        return { tag: "", actions: `<button class="btn btn-primary btn-sm" data-act="join" data-id="${c.id}" type="button">Join community</button>` };
    }
  }

  function render() {
    const all = Communities.all().filter((c) => c.status === "active");
    const q = state.q.trim().toLowerCase();
    const found = all.filter((c) => (!q || c.name.toLowerCase().includes(q) || (c.description || "").toLowerCase().includes(q)) && (!state.cat || (c.category || "Other") === state.cat));
    const mine = isSuper ? [] : Communities.myCommunityRequests(user.id);
    const needs = isSuper ? [] : Communities.mine(user.id).memberships.filter((m) => Communities.needsCommittee(user.id, m.communityId));

    root.innerHTML = `
      <div class="stack">
        ${needs.length ? `<div class="callout">You are a member of ${needs.map((m) => `<strong>${esc(m.community.name)}</strong>`).join(", ")} but not in a committee yet. Every member belongs to at least one committee. <a href="communities.html">Request a committee</a>.</div>` : ""}
        ${mine.length ? `<section class="card"><div class="card-head"><h2>Your requests</h2></div><div class="community-list">${mine.map((r) => `
          <article class="community-row"><div class="community-info"><h3>${esc(r.communityName)}</h3>
            <p class="meta">${r.status === "pending" ? Kit.tag("Pending review", "tag-gold") : r.status === "approved" ? Kit.tag("Approved", "tag-ok") : r.status === "rejected" ? Kit.tag("Declined", "tag-warn") : Kit.tag("Cancelled")}
            <span>Sent ${Kit.fmtDate(r.requestedAt)}${r.decidedAt && r.status !== "pending" ? " · decided " + Kit.fmtDate(r.decidedAt) : ""}${r.reason ? " · " + esc(r.reason) : ""}</span></p></div></article>`).join("")}</div></section>` : ""}
        <section class="card">
          <div class="filter-bar">
            <div style="flex:1;min-width:min(240px,100%)"><label class="sr-only" for="ex-search">Search communities</label><input class="input" id="ex-search" type="search" style="max-width:none" placeholder="Search by name or description…" value="${esc(state.q)}"></div>
            <div><label class="sr-only" for="ex-cat">Filter by category</label><select class="input" id="ex-cat"><option value="">All categories</option>${Communities.CATEGORIES.map((c) => `<option ${state.cat === c ? "selected" : ""}>${esc(c)}</option>`).join("")}</select></div>
          </div>
          <div class="explore-grid" id="grid"></div>
        </section>
      </div>`;

    const grid = root.querySelector("#grid");
    if (!all.length) grid.innerHTML = Kit.empty("No communities exist yet", "Communities appear here once a President application is approved by a platform administrator.");
    else if (!found.length) grid.innerHTML = Kit.empty("No matches", "Try a different search or category.");
    else grid.innerHTML = found.map((c) => {
      const st = statusFor(c), p = people(c.id);
      return `<article class="explore-card">
        <div class="meta">${Kit.tag(c.category || "Other")} ${st.tag}</div>
        <h3>${esc(c.name)}</h3>
        <p class="muted grow">${esc(c.description || "No description yet.")}</p>
        <p class="meta"><span>${Kit.plural(Communities.memberCount(c.id), "member")} · ${Kit.plural(Communities.committeesOf(c.id).length, "committee")}</span></p>
        ${p.president ? `<p class="muted" style="font-size:.85rem">President: ${esc(p.president)}</p>` : ""}
        <div class="explore-actions"><button class="btn btn-ghost btn-sm" data-act="details" data-id="${c.id}" type="button">Details</button>${st.actions}</div>
      </article>`;
    }).join("");

    root.querySelector("#ex-search").addEventListener("input", (e) => { state.q = e.target.value; const pos = e.target.selectionStart; render(); const el = root.querySelector("#ex-search"); el.focus(); el.setSelectionRange(pos, pos); });
    root.querySelector("#ex-cat").addEventListener("change", (e) => { state.cat = e.target.value; render(); });
  }

  Kit.on(root, (act, el) => {
    const id = el.dataset.id;
    if (act === "open") { Communities.setCurrent(user, id); location.href = "dashboard.html"; }
    else if (act === "cancel") Kit.run(Communities.cancelCommunityRequest(id), "Request cancelled.", render);
    else if (act === "join") {
      const c = Communities.get(id);
      Kit.confirm({ title: `Join ${c.name}?`, message: "Your request goes to the community’s President or Vice President. You get access only after one of them approves it. After that you can ask to join a committee.", confirmLabel: "Send request" })
        .then((yes) => yes && Kit.run(Communities.requestCommunity(id), "Request sent. It is now pending review.", render));
    } else if (act === "details") {
      const c = Communities.get(id), p = people(id), cms = Communities.committeesOf(id);
      Kit.info(c.name, `
        <p>${Kit.tag(c.category || "Other")}</p>
        <p>${esc(c.description || "No description yet.")}</p>
        <p class="muted">${Kit.plural(Communities.memberCount(id), "member")} · ${Kit.plural(cms.length, "committee")}</p>
        <p class="muted">President: ${esc(p.president || "—")}${p.vp ? " · Vice President: " + esc(p.vp) : ""}</p>
        ${cms.length ? `<h3 style="font-size:1rem">Committees</h3><p class="meta">${cms.map((x) => Kit.tag(x.name)).join(" ")}</p>` : '<p class="muted">No committees yet.</p>'}`);
    }
  });

  render();
}
