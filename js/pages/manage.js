/* Manage community: settings, leadership, audit trail. */
const ctx0 = UI.requireCommunity();
if (ctx0 && UI.requirePermission("community.settings.edit")) {
  UI.init();
  const esc = Kit.esc;
  const user = Store.currentUser();
  const cid = ctx0.community.id;
  const refresh = () => tabsApi.refresh();

  function renderSettings(panel) {
    const c = Communities.get(cid);
    panel.innerHTML = `<section class="card"><h2>Settings</h2><form id="sf" novalidate>
      <label for="s-name">Name</label><input class="input" id="s-name" maxlength="40" value="${esc(c.name)}">
      <label for="s-desc">Description</label><textarea class="input" id="s-desc" rows="3" maxlength="300">${esc(c.description || "")}</textarea>
      <p class="field-error" id="s-err" role="alert"></p>
      <button class="btn btn-primary btn-sm" type="submit">Save changes</button></form></section>`;
    panel.querySelector("#sf").addEventListener("submit", async (e) => {
      e.preventDefault();
      const btn = e.submitter || panel.querySelector("#sf button[type=submit]");
      if (btn) btn.disabled = true;
      const r = await Communities.updateCommunity(cid, { name: panel.querySelector("#s-name").value, description: panel.querySelector("#s-desc").value });
      if (btn && btn.isConnected) btn.disabled = false;
      if (r.ok) { UI.toast("Settings saved."); refresh(); } else panel.querySelector("#s-err").textContent = r.error;
    });
  }

  function renderLeadership(panel) {
    const m = Communities.activeMembers(cid);
    const vp = m.find((x) => x.role === "vice_president");
    const pres = m.find((x) => x.role === "president");
    const isPres = UI.can("community.vp.assign");
    panel.innerHTML = `<div class="stack"><section class="card"><h2>Executive Board</h2>
      <dl class="kv"><dt>President</dt><dd>${pres ? esc(Store.publicUser(pres.userId).username) : "—"}</dd><dt>Vice President</dt><dd>${vp ? esc(Store.publicUser(vp.userId).username) : '<span class="muted">Vacant</span>'}</dd></dl>
      ${isPres ? '<div class="row-actions"><button class="btn btn-primary btn-sm" data-act="vp" type="button">Choose Vice President</button>' + (vp ? '<button class="btn btn-ghost btn-sm" data-act="vp-clear" type="button">Remove Vice President</button>' : "") + "</div>" : '<p class="muted">Only the President can choose the Vice President, transfer the presidency or delete the community.</p>'}</section>
      ${isPres ? `<section class="card"><h2>Transfer presidency</h2><p class="muted">You become a regular member, or leave the community.</p><button class="btn btn-outline btn-sm" data-act="transfer" type="button">Transfer presidency</button></section>
      <section class="card"><h2>Delete community</h2><p class="muted">Permanently removes the community and all of its data.</p><button class="btn btn-danger btn-sm" data-act="delete" type="button">Delete community</button></section>` : ""}</div>`;
  }

  function renderAudit(panel) {
    const rows = Platform.auditLog({ communityId: cid });
    panel.innerHTML = Kit.table([
      { label: "When", cls: "nowrap", html: (a) => Kit.fmtDateTime(a.at) }, { label: "Who", html: (a) => esc(a.actorName || "—") },
      { label: "Action", html: (a) => esc(a.action) }, { label: "Details", html: (a) => esc(a.detail || a.entity || "") },
    ], rows, { empty: ["No activity yet", "Changes in this community are recorded here."] });
  }

  const defs = [{ id: "settings", label: "Settings", render: renderSettings }, { id: "leadership", label: "Leadership", render: renderLeadership }];
  if (UI.can("audit.community")) defs.push({ id: "audit", label: "Audit trail", render: renderAudit });
  const tabsApi = Kit.tabs(document.getElementById("manage-root"), defs);

  function candidates(excludeRole) {
    return Communities.activeMembers(cid).filter((x) => x.userId !== user.id && x.role !== excludeRole).map((x) => Store.publicUser(x.userId)).filter(Boolean);
  }

  Kit.on(document.getElementById("manage-root"), (act) => {
    if (act === "vp") Kit.form({ title: "Choose Vice President", fields: [{ name: "userId", label: "Member", type: "select", required: true, options: Kit.options(candidates(), "id", (u) => u.username, "Choose…") }], submitLabel: "Appoint", onSubmit: (v) => Communities.assignVicePresident(cid, v.userId) }).then((r) => r && (UI.toast("Vice President set."), refresh()));
    else if (act === "vp-clear") Kit.confirm({ title: "Remove Vice President?", confirmLabel: "Remove", danger: true }).then((y) => y && Kit.run(Communities.assignVicePresident(cid, null), "Vice President removed.", refresh));
    else if (act === "transfer") Kit.form({ title: "Transfer presidency", fields: [
      { name: "userId", label: "New President", type: "select", required: true, options: Kit.options(candidates(), "id", (u) => u.username, "Choose…") },
      { name: "previous", label: "Afterwards I will", type: "select", required: true, options: [{ value: "member", label: "Stay as a member" }, { value: "leave", label: "Leave the community" }] }],
      submitLabel: "Transfer", danger: true, onSubmit: (v) => Communities.assignPresident(cid, v.userId, v.previous) }).then((r) => r && (UI.toast("Presidency transferred."), location.href = "dashboard.html"));
    else if (act === "delete") Kit.confirm({ title: "Delete this community?", message: "This cannot be undone.", confirmLabel: "Delete forever", danger: true, typeToConfirm: ctx0.community.name })
      .then(async (y) => { if (!y) return; const r = await Communities.deleteCommunity(cid, ctx0.community.name); if (r.ok) location.href = "communities.html"; else UI.toast(r.error); });
  });
}
