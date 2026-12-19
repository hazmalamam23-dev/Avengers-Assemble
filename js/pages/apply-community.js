/* President account: apply to establish a community, and track the application.
   Submitting grants NOTHING. Only a Super Admin's approval creates the community. */
const user = UI.requireAuth();
if (user) {
  UI.init();
  const esc = Kit.esc;
  const root = document.getElementById("apply-root");

  function statusCard(a) {
    const tag = { pending: Kit.tag("Pending review", "tag-gold"), approved: Kit.tag("Approved", "tag-ok"), rejected: Kit.tag("Rejected", "tag-warn"), cancelled: Kit.tag("Cancelled") }[a.status];
    const note = {
      pending: "A Platform Super Admin is reviewing this application. You have no President controls yet.",
      approved: "Approved. You are the initial President of this community.",
      rejected: "Not approved. You have no access to this community. You may submit a new application.",
      cancelled: "You cancelled this application.",
    }[a.status];
    return `<article class="community-row"><div class="community-info">
      <h3>${esc(a.name)} ${tag}</h3>
      <p class="muted">${esc(a.description)}</p>
      <p class="meta">${Kit.tag(a.category)} <span>Submitted ${Kit.fmtDate(a.submittedAt)}${a.decidedAt && a.status !== "pending" ? " · decided " + Kit.fmtDate(a.decidedAt) : ""}</span></p>
      <p>${esc(note)}</p>
      ${a.decisionReason ? `<p class="muted"><strong>Reason:</strong> ${esc(a.decisionReason)}</p>` : ""}
    </div><div class="community-actions">
      ${a.status === "pending" ? `<button class="btn btn-ghost btn-sm" data-act="cancel" data-id="${a.id}" type="button">Cancel application</button>` : ""}
      ${a.status === "approved" && a.communityId ? `<button class="btn btn-primary btn-sm" data-act="open" data-id="${a.communityId}" type="button">Open my community</button>` : ""}
    </div></article>`;
  }

  function render() {
    if (user.platformRole === "super_admin") {
      root.innerHTML = `<div class="callout">Platform administrators create communities directly in <a href="admin.html">Platform Admin</a>.</div>`;
      return;
    }
    if (user.accountType !== "president") {
      root.innerHTML = Kit.empty("This page is for President accounts", "Your account is a Member account. You can browse communities and send join requests.", '<a class="btn btn-primary btn-sm" href="explore.html">Explore communities</a>');
      return;
    }
    const apps = Communities.myApplications(user.id);
    const pending = apps.find((a) => a.status === "pending");
    root.innerHTML = `<div class="stack">
      ${pending ? "" : `<section class="card"><div class="card-head"><h2>${apps.length ? "Submit a new application" : "Your community application"}</h2></div>
        <form id="app-form" novalidate>
          <div class="field"><label for="a-name">Community name</label><input class="input" id="a-name" maxlength="40" autocomplete="off"><p class="field-error" id="a-name-error"></p></div>
          <div class="field"><label for="a-cat">Category</label><select class="input" id="a-cat"><option value="">Choose a category…</option>${Communities.CATEGORIES.map((c) => `<option>${esc(c)}</option>`).join("")}</select><p class="field-error" id="a-cat-error"></p></div>
          <div class="field"><label for="a-desc">Description (20–200 characters)</label><textarea class="input" id="a-desc" rows="3" maxlength="200"></textarea><p class="field-error" id="a-desc-error"></p></div>
          <div class="field"><label for="a-purpose">Additional details (optional)</label><textarea class="input" id="a-purpose" rows="4" maxlength="500" placeholder="Goals, who it is for, planned committees…"></textarea><p class="field-error" id="a-purpose-error"></p></div>
          <button class="btn btn-primary" type="submit" id="a-submit">Submit application</button>
        </form></section>`}
      <section class="card"><div class="card-head"><h2>Application status</h2></div>
        <div class="community-list">${apps.length ? apps.map(statusCard).join("") : Kit.empty("No applications yet", "Submit one above. It stays pending until a Platform Super Admin decides.")}</div></section>
    </div>`;

    const form = root.querySelector("#app-form");
    if (form) form.addEventListener("submit", async (e) => {
      e.preventDefault();
      const f = { name: form.querySelector("#a-name").value, category: form.querySelector("#a-cat").value, description: form.querySelector("#a-desc").value, purpose: form.querySelector("#a-purpose").value };
      const fields = { name: "a-name", category: "a-cat", description: "a-desc", purpose: "a-purpose" };
      Object.values(fields).forEach((id) => UI.setError(form.querySelector("#" + id), ""));
      const btn = form.querySelector("#a-submit");
      if (btn) btn.disabled = true;
      const res = await Communities.submitApplication(f);
      if (btn && btn.isConnected) btn.disabled = false;
      if (!res.ok) {
        const el = res.field && form.querySelector("#" + fields[res.field]);
        if (el) { UI.setError(el, res.error); el.focus(); } else UI.toast(res.error);
        return;
      }
      UI.toast("Application submitted. It is pending review.");
      render();
    });
  }

  Kit.on(root, (act, el) => {
    if (act === "cancel") Kit.confirm({ title: "Cancel this application?", message: "You can submit a new one later.", confirmLabel: "Cancel application", danger: true })
      .then((y) => y && Kit.run(Communities.cancelApplication(el.dataset.id), "Application cancelled.", render));
    else if (act === "open") { Communities.setCurrent(user, el.dataset.id); location.href = "dashboard.html"; }
  });

  render();
}
