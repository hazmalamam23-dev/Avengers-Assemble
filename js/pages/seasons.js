/* Seasons: six scheduled stone stages. Leaders schedule; everyone sees. */
const ctx0 = UI.requireCommunity();
if (ctx0 && UI.requirePermission("seasons.view")) {
  UI.init();
  const esc = Kit.esc;
  const cid = ctx0.community.id;
  const root = document.getElementById("seasons-root");
  const manage = UI.can("seasons.manage");
  const STATE = { active: ["Active now", "tag-ok"], upcoming: ["Upcoming", ""], ended: ["Ended", "tag-warn"] };

  function seasonForm(s) {
    const fields = [{ name: "name", label: "Season name", required: true, maxlength: 40, value: s ? s.name : "" }];
    STONES.forEach((st, i) => {
      fields.push({ name: st.id + "_start", label: `${i + 1}. ${st.name} — starts`, type: "date", required: true, value: s ? s.stages[i].start : "" });
      fields.push({ name: st.id + "_end", label: `${st.name} — ends`, type: "date", required: true, value: s ? s.stages[i].end : "" });
    });
    return Kit.form({
      title: s ? "Edit season" : "New season",
      intro: "Stages run in order. Each must start after the previous one ends. Only the dates decide which stone is active.",
      fields, submitLabel: s ? "Save" : "Create season",
      onSubmit: (v) => {
        const stages = STONES.map((st) => ({ start: v[st.id + "_start"], end: v[st.id + "_end"] }));
        return s ? Seasons.updateSeason(s.id, { name: v.name, stages }) : Seasons.createSeason({ communityId: cid, name: v.name, stages });
      },
    });
  }

  function draw() {
    const cur = Seasons.current(cid), nxt = Seasons.next(cid), list = Seasons.seasons(cid);
    const banner = cur
      ? `<div class="callout info"><strong>${esc(stoneInfo(cur.stage.stone).name)}</strong> is active in <strong>${esc(cur.season.name)}</strong> (stage ${cur.index + 1} of 6, until ${Kit.fmtDate(cur.stage.end)}).</div>`
      : `<div class="callout warn">No stone is active today.${nxt ? ` Next: ${esc(stoneInfo(nxt.stage.stone).name)} starts ${Kit.fmtDate(nxt.stage.start)}.` : " No season is scheduled yet."}</div>`;
    root.innerHTML = `${banner}${manage ? '<div class="toolbar"><span class="muted">Schedule the six stages for a season.</span><button class="btn btn-primary btn-sm" data-act="new" type="button">New season</button></div>' : ""}<div class="stack" id="slist"></div>`;
    const host = root.querySelector("#slist");
    if (!list.length) { host.innerHTML = Kit.empty("No seasons yet", manage ? "Create the first season and schedule its six stones." : "The leadership has not scheduled a season yet."); return; }
    list.forEach((s) => {
      const c = document.createElement("section");
      c.className = "card";
      c.innerHTML = `<div class="card-head"><h2>${esc(s.name)} ${Kit.tag({ upcoming: "Not started", running: "Running", completed: "Completed" }[s.status], s.status === "running" ? "tag-ok" : "")}</h2>${manage ? `<div class="row-actions"><button class="btn btn-ghost btn-xs" data-act="edit" data-id="${s.id}" type="button">Edit</button><button class="btn btn-danger btn-xs" data-act="delete" data-id="${s.id}" type="button">Delete</button></div>` : ""}</div>
        <p class="muted">Season runs ${Kit.fmtDate(s.startDate)} → ${Kit.fmtDate(s.endDate)} (from its first stage start to its last stage end). Dates are compared with today's date in the application's time zone.</p>
        ${Kit.table([
          { label: "Stage", html: (g) => `<span class="user-chip"><img src="${stoneImg(g.stone)}" alt="" width="28" height="28"><span>${s.stages.indexOf(g) + 1}. ${esc(stoneInfo(g.stone).name)}</span></span>` },
          { label: "Starts", cls: "nowrap", html: (g) => Kit.fmtDate(g.start) }, { label: "Ends", cls: "nowrap", html: (g) => Kit.fmtDate(g.end) },
          { label: "Status", html: (g) => Kit.tag(STATE[g.state][0], STATE[g.state][1]) },
        ], s.stages)}`;
      host.appendChild(c);
    });
  }

  Kit.on(root, (act, el) => {
    const s = el.dataset.id ? Seasons.seasons(cid).find((x) => x.id === el.dataset.id) : null;
    if (act === "new") seasonForm(null).then((r) => r && (UI.toast("Season created."), draw()));
    else if (act === "edit") seasonForm(s).then((r) => r && (UI.toast("Season updated."), draw()));
    else if (act === "delete") Kit.confirm({ title: `Delete ${s.name}?`, message: "A season with tasks cannot be deleted.", confirmLabel: "Delete", danger: true }).then((y) => y && Kit.run(Seasons.deleteSeason(s.id), "Season deleted.", draw));
  });
  draw();
}
