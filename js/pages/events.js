/* Events: scoped to the community or chosen committees. */
const ctx0 = UI.requireCommunity();
if (ctx0 && UI.requirePermission("events.view")) {
  UI.init();
  const esc = Kit.esc;
  const cid = ctx0.community.id;
  const root = document.getElementById("events-root");
  const when = (e) => Kit.fmtDateTime(e.startsAt) + (e.endsAt ? " → " + Kit.fmtDateTime(e.endsAt) : "");

  function scopeFields(ev) {
    const t = Ops.targetable(cid);
    return [{ name: "committeeIds", label: "Who is it for?", type: "checks", options: t.committees.map((c) => ({ value: c.id, label: c.name })),
      hint: t.whole ? "Tick nothing to invite the whole community." : "You can only target committees you lead.", value: ev ? ev.committeeIds : [] }];
  }
  function eventForm(ev) {
    return Kit.form({
      title: ev ? "Edit event" : "New event",
      fields: [
        { name: "title", label: "Title", required: true, maxlength: 80, value: ev ? ev.title : "" },
        { name: "description", label: "Description", type: "textarea", rows: 3, maxlength: 600, value: ev ? ev.description : "" },
        { name: "location", label: "Location", maxlength: 80, value: ev ? ev.location : "" },
        { name: "startsAt", label: "Starts", type: "datetime-local", required: true, value: ev ? ev.startsAt : "" },
        { name: "endsAt", label: "Ends (optional)", type: "datetime-local", value: ev ? ev.endsAt : "" },
        { name: "capacity", label: "Capacity (0 = unlimited)", type: "number", value: ev ? ev.capacity : 0 },
        ...scopeFields(ev),
      ],
      submitLabel: ev ? "Save" : "Create event",
      onSubmit: (v) => (ev ? Ops.updateEvent(ev.id, v) : Ops.createEvent(Object.assign({ communityId: cid }, v))),
    });
  }
  function draw() {
    const list = Ops.events(cid), t = Ops.targetable(cid);
    const canCreate = UI.can("events.manage", { committeeIds: t.whole ? [] : t.committees.map((c) => c.id).slice(0, 1) }) && (t.whole || t.committees.length);
    root.innerHTML = `${canCreate ? '<div class="toolbar"><span class="muted">Create an event for everyone or for your committees.</span><button class="btn btn-primary btn-sm" data-act="new" type="button">New event</button></div>' : ""}<div class="stack" id="elist"></div>`;
    const host = root.querySelector("#elist");
    if (!list.length) { host.innerHTML = Kit.empty("No events yet", "Events you can attend appear here."); return; }
    list.forEach((e) => {
      const c = document.createElement("section");
      c.className = "card";
      c.innerHTML = `<div class="card-head"><h2>${esc(e.title)} ${e.status === "cancelled" ? Kit.tag("Cancelled", "tag-warn") : e.ended ? Kit.tag("Over") : ""}</h2>
        <div class="row-actions">
          ${e.status === "scheduled" && !e.ended && !e.mine ? `<button class="btn btn-primary btn-xs" data-act="reg" data-id="${e.id}" type="button"${e.full ? " disabled" : ""}>${e.full ? "Full" : "Register"}</button>` : ""}
          ${e.mine && !e.ended ? `<button class="btn btn-ghost btn-xs" data-act="unreg" data-id="${e.id}" type="button">Cancel registration</button>` : ""}
          ${e.canManage ? `<button class="btn btn-ghost btn-xs" data-act="people" data-id="${e.id}" type="button">Attendance</button><button class="btn btn-ghost btn-xs" data-act="edit" data-id="${e.id}" type="button">Edit</button><button class="btn btn-ghost btn-xs" data-act="${e.status === "scheduled" ? "cancel" : "restore"}" data-id="${e.id}" type="button">${e.status === "scheduled" ? "Cancel event" : "Restore"}</button><button class="btn btn-danger btn-xs" data-act="del" data-id="${e.id}" type="button">Delete</button>` : ""}
        </div></div>
        <p class="muted">${esc(e.description || "No description.")}</p>
        <dl class="kv"><dt>When</dt><dd>${when(e)}</dd><dt>Where</dt><dd>${esc(e.location || "—")}</dd><dt>For</dt><dd>${esc(e.targetLabel)}</dd>
        <dt>Registered</dt><dd>${e.registered}${e.capacity ? " / " + e.capacity : ""}${e.mine ? " · " + Kit.tag(e.mine.status === "attended" ? "You attended" : "You are registered", "tag-ok") : ""}</dd></dl>`;
      host.appendChild(c);
    });
  }
  Kit.on(root, async (act, el) => {
    const id = el.dataset.id, e = id ? Ops.events(cid).find((x) => x.id === id) : null;
    if (act === "new") eventForm(null).then((r) => r && (UI.toast("Event created."), draw()));
    else if (act === "edit") eventForm(e).then((r) => r && (UI.toast("Event updated."), draw()));
    else if (act === "reg") Kit.run(Ops.register(id), "You are registered.", draw);
    else if (act === "unreg") Kit.run(Ops.unregister(id), "Registration cancelled.", draw);
    else if (act === "cancel" || act === "restore") Kit.run(Ops.setEventStatus(id, act === "cancel" ? "cancelled" : "scheduled"), "Event updated.", draw);
    else if (act === "del") Kit.confirm({ title: "Delete event?", message: "Registrations are deleted too.", confirmLabel: "Delete", danger: true }).then((y) => y && Kit.run(Ops.deleteEvent(id), "Event deleted.", draw));
    else if (act === "people") {
      const rows = Ops.attendees(id);
      Kit.info("Attendance · " + e.title, Kit.table([
        { label: "Person", html: (r) => Kit.userChip(r.user) }, { label: "Status", html: (r) => Kit.tag(r.status === "attended" ? "Attended" : "Registered", r.status === "attended" ? "tag-ok" : "") },
        { label: "Mark", html: (r) => e.status === "cancelled" ? '<span class="muted">—</span>' : `<button class="btn btn-outline btn-xs" data-act="mark" data-id="${r.id}" data-on="${r.status === "attended" ? 0 : 1}" type="button">${r.status === "attended" ? "Clear" : "Mark attended"}</button>` },
      ], rows, { empty: ["Nobody registered", ""] }));
    } else if (act === "mark") { const r = await Ops.markAttendance(id, el.dataset.on === "1"); UI.toast(r.ok ? "Attendance updated." : r.error); draw(); }
  });
  draw();
}
