/* Announcements: whole community or chosen committees. */
const ctx0 = UI.requireCommunity();
if (ctx0 && UI.requirePermission("announcements.view")) {
  UI.init();
  const esc = Kit.esc;
  const cid = ctx0.community.id;
  const root = document.getElementById("announcements-root");

  function form() {
    const t = Ops.targetable(cid);
    return Kit.form({
      title: "New announcement",
      fields: [
        { name: "title", label: "Title", required: true, maxlength: 80 },
        { name: "body", label: "Message", type: "textarea", rows: 5, required: true, maxlength: 2000 },
        { name: "committeeIds", label: "Who should see it?", type: "checks", options: t.committees.map((c) => ({ value: c.id, label: c.name })), hint: t.whole ? "Tick nothing to announce to the whole community." : "You can only announce to committees you lead." },
      ],
      submitLabel: "Publish", onSubmit: (v) => Ops.publish(Object.assign({ communityId: cid }, v)),
    });
  }
  function draw() {
    const list = Ops.announcements(cid), t = Ops.targetable(cid);
    root.innerHTML = `${t.whole || t.committees.length ? '<div class="toolbar"><span class="muted">Share news with the community or your committees.</span><button class="btn btn-primary btn-sm" data-act="new" type="button">New announcement</button></div>' : ""}<div class="stack" id="alist"></div>`;
    const host = root.querySelector("#alist");
    if (!list.length) { host.innerHTML = Kit.empty("No announcements", "Announcements for you appear here."); return; }
    list.forEach((a) => {
      const c = document.createElement("section");
      c.className = "card";
      c.innerHTML = `<div class="card-head"><h2>${esc(a.title)}</h2>${a.canManage ? `<button class="btn btn-danger btn-xs" data-act="del" data-id="${a.id}" type="button">Delete</button>` : ""}</div>
        <p style="white-space:pre-wrap">${esc(a.body)}</p><p class="muted">${esc(a.authorName)} · ${Kit.fmtDateTime(a.createdAt)} · For: ${esc(a.targetLabel)}</p>`;
      host.appendChild(c);
    });
  }
  Kit.on(root, (act, el) => {
    if (act === "new") form().then((r) => r && (UI.toast("Announcement published."), draw()));
    else if (act === "del") Kit.confirm({ title: "Delete announcement?", confirmLabel: "Delete", danger: true }).then((y) => y && Kit.run(Ops.deleteAnnouncement(el.dataset.id), "Deleted.", draw));
  });
  draw();
}
