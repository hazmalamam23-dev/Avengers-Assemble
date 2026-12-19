/* Dashboard: a different experience for Super Admin, President, Vice President,
   Committee Head / Vice Head, HR and Member. Everything is computed from real records. */
const user = UI.requireAuth();
if (user) {
  UI.init();
  const esc = Kit.esc;
  const $ = (id) => document.getElementById(id);

  if (new URLSearchParams(location.search).get("denied")) {
    $("denied-notice").hidden = false;
    $("denied-close").addEventListener("click", () => { $("denied-notice").hidden = true; history.replaceState(null, "", "dashboard.html"); });
  }

  const avatar = avatarBySlug(user.avatar);
  $("dash-avatar").src = avatar ? avatarSrc(avatar.slug) : "assets/images/brand/logo-gold.png";
  $("dash-avatar").alt = avatar ? avatar.name : "";
  $("dash-name").textContent = user.username;

  const ctx = UI.ctx();
  const isSuper = Permissions.isSuper(Communities.actor(user, null));
  const mine = Communities.mine(user.id);

  // role badges
  const roles = [];
  if (isSuper) roles.push("Platform Super Admin");
  if (ctx) roles.push(...ctx.experiences);
  $("dash-roles").innerHTML = roles.map((r) => `<span class="rank-badge">${esc(r)}</span>`).join("") || `<span class="muted">No community yet</span>`;

  // stats (real counts only)
  const stats = [["Communities", mine.memberships.length]];
  if (ctx) stats.push(["My committees here", Communities.actor(user, ctx.community.id).positions.length]);
  stats.push(["Open requests", mine.requests.length]);
  let awaiting = 0, nominationsPending = 0;
  if (ctx) {
    const req = Communities.requestsFor(ctx.community.id);
    awaiting = req.awaitingHead.length + req.awaitingFinal.length + Communities.communityRequestsFor(ctx.community.id).length;
    nominationsPending = Communities.nominations(ctx.community.id).filter((n) => n.status === "pending" && UI.can("nominations.decide")).length;
    if (UI.can("joinrequests.final_review") || UI.can("joinrequests.head_review") || UI.can("community.requests.review")) stats.push(["Awaiting your approval", awaiting]);
  }
  stats.push(["Member since", new Date(user.createdAt).toLocaleDateString(I18n.locale(), { month: "short", year: "numeric" })]);
  $("stat-row").innerHTML = stats.map((s) => `<div class="stat"><b>${esc(s[1])}</b><span>${esc(s[0])}</span></div>`).join("");

  const root = $("dash-root");
  const cards = [];

  /* ---- Super Admin card ---- */
  if (isSuper) {
    const o = Platform.overview();
    cards.push(`<section class="card"><div class="card-head"><h2>Platform</h2><a class="btn btn-outline btn-sm" href="admin.html">Open Platform Admin</a></div>
      <p class="muted">${o.communities ? `${Kit.plural(o.communities, "community")}, ${Kit.plural(o.users, "account")}, ${Kit.plural(o.memberships, "active membership")}.` : "No communities exist yet. Create the first one in Platform Admin."}</p></section>`);
  }

  /* ---- Community card ---- */
  if (!ctx) {
    const reqs = Communities.myCommunityRequests(user.id).filter((r) => r.status === "pending");
    const apps = Communities.myApplications(user.id);
    const pend = apps.find((x) => x.status === "pending");
    const last = apps[0];
    if (user.accountType === "president" && !isSuper) {
      cards.push(`<section class="card"><div class="card-head"><h2>Your community application</h2><a class="btn btn-outline btn-sm" href="apply-community.html">${pend ? "View status" : "Apply"}</a></div>
        ${!last ? '<p class="muted">You registered as a President. You have no President controls until a Platform Super Admin approves a community application.</p>'
          : `<p>${esc(last.name)} — ${Kit.tag({ pending: "Pending review", approved: "Approved", rejected: "Rejected", cancelled: "Cancelled" }[last.status], last.status === "rejected" ? "tag-warn" : last.status === "approved" ? "tag-ok" : "tag-gold")}</p>${last.decisionReason ? `<p class="muted">${esc(last.decisionReason)}</p>` : ""}`}</section>`);
    }
    cards.push(`<section class="card"><div class="card-head"><h2>Your community</h2></div>${Kit.empty("You are not in a community yet", isSuper ? "Super Admins do not need a community. Join one only if you want to take part in it." : reqs.length ? `You have ${Kit.plural(reqs.length, "pending request")}. You get access once a President or Vice President approves.` : "Explore communities and send a join request. You get access after approval.", '<a class="btn btn-primary btn-sm" href="explore.html">Explore communities</a>')}</section>`);
  } else {
    const a = ctx.actor;
    const perms = Permissions.describe(a).filter((p) => p.indexOf("platform") !== 0 && !/^(Create, edit, suspend|Assign or change|Suspend and reactivate|Grant or revoke|View the platform)/.test(p));
    const attention = [];
    if (awaiting) attention.push(`<li><a href="committees.html#tab=approvals">${Kit.plural(awaiting, "join request")}</a> waiting for your approval</li>`);
    if (nominationsPending) attention.push(`<li><a href="appointments.html#tab=nominations">${Kit.plural(nominationsPending, "nomination")}</a> waiting for your decision</li>`);
    const toReview = Seasons.toReview(ctx.community.id).length;
    if (toReview) attention.push(`<li><a href="tasks.html#tab=review">${Kit.plural(toReview, "task submission")}</a> waiting for your review</li>`);
    cards.push(`<section class="card context-card">
      <div class="card-head"><h2>${esc(ctx.community.name)}</h2>${Kit.pill(ctx.pill)}</div>
      ${ctx.community.status !== "active" ? '<div class="callout warn">This community is suspended by a platform administrator. You can look around, but no changes are possible.</div>' : ""}
      <p class="muted">${esc(ctx.community.description || "No description yet.")}</p>
      ${Communities.needsCommittee(user.id, ctx.community.id) ? '<div class="callout">You are not in a committee yet. Every member belongs to at least one. <a href="communities.html">Request a committee</a>.</div>' : ""}
      <h3 style="font-size:1rem;margin-top:1rem">Needs your attention</h3>
      ${attention.length ? `<ul class="perm-list" style="grid-template-columns:1fr">${attention.join("")}</ul>` : '<p class="muted">Nothing is waiting for you.</p>'}
      <h3 style="font-size:1rem;margin-top:1.2rem">What you can do here</h3>
      <ul class="perm-list">${perms.map((p) => `<li>${esc(p)}</li>`).join("")}</ul>
    </section>`);
    {
      const cur = Seasons.current(ctx.community.id), nxt = Seasons.next(ctx.community.id);
      const body = cur
        ? `<div class="user-chip"><img src="${stoneImg(cur.stage.stone)}" alt="" width="40" height="40"><span><strong>${esc(stoneInfo(cur.stage.stone).name)}</strong> · stage ${cur.index + 1} of 6 · ${esc(cur.season.name)}<br><span class="muted">Until ${Kit.fmtDate(cur.stage.end)}</span></span></div>`
        : Kit.empty("No stone is active today", nxt ? `${stoneInfo(nxt.stage.stone).name} starts ${Kit.fmtDate(nxt.stage.start)}.` : "No season has been scheduled yet.");
      cards.push(`<section class="card"><div class="card-head"><h2>Current stage</h2><a class="btn btn-ghost btn-sm" href="seasons.html">All seasons</a></div>${body}</section>`);
    }
    {
      const nowL = Api.nowLocal();
      const evs = Ops.events(ctx.community.id).filter((e) => e.status === "scheduled" && (e.endsAt || e.startsAt) >= nowL).slice(0, 3);
      const news = Ops.announcements(ctx.community.id).slice(0, 3);
      cards.push(`<section class="card"><div class="card-head"><h2>Coming up</h2><a class="btn btn-ghost btn-sm" href="events.html">All events</a></div>${evs.length ? `<ul class="perm-list" style="grid-template-columns:1fr">${evs.map((e) => `<li><strong>${esc(e.title)}</strong> · ${Kit.fmtDateTime(e.startsAt)} · ${esc(e.targetLabel)}</li>`).join("")}</ul>` : '<p class="muted">No upcoming events.</p>'}</section>`);
      cards.push(`<section class="card"><div class="card-head"><h2>Latest announcements</h2><a class="btn btn-ghost btn-sm" href="announcements.html">All</a></div>${news.length ? `<ul class="perm-list" style="grid-template-columns:1fr">${news.map((a) => `<li><strong>${esc(a.title)}</strong> · ${esc(a.targetLabel)} · ${Kit.fmtDate(a.createdAt)}</li>`).join("")}</ul>` : '<p class="muted">No announcements.</p>'}</section>`);
    }
  }

  /* ---- My open join requests ---- */
  if (mine.requests.length) {
    cards.push(`<section class="card"><div class="card-head"><h2>My requests</h2><a class="btn btn-ghost btn-sm" href="communities.html">Manage</a></div>
      <ul class="perm-list" style="grid-template-columns:1fr">${mine.requests.map((r) => `<li>${esc(r.communityName)} · ${esc(r.committeeName)} — ${r.status === "pending_head" ? "waiting for the committee" : "waiting for final confirmation"}</li>`).join("")}</ul></section>`);
  }

  root.innerHTML = `<div class="stack">${cards.join("")}</div>`;
}
