/* =====================================================================
   ui-kit.js — small shared building blocks for the management pages
   (tabs, tables, dialogs with forms, confirmations, empty states).
   Everything returns plain HTML strings or small objects, no framework.
   Always escape user text with Kit.esc().
   ===================================================================== */
const Kit = (() => {
  const esc = UI.escapeHtml;

  const fmtDate = (iso) => (iso ? new Date(iso).toLocaleDateString(I18n.locale(), { day: "numeric", month: "short", year: "numeric" }) : "—");
  const fmtDateTime = (iso) => (iso ? new Date(iso).toLocaleString(I18n.locale(), { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" }) : "—");
  /* Arabic counted nouns: [one, two, 3-10 / zero, 11+]. {n} = the number. */
  const AR_NOUNS = {
    member: ["عضو واحد", "عضوان", "{n} أعضاء", "{n} عضواً"],
    committee: ["لجنة واحدة", "لجنتان", "{n} لجان", "{n} لجنة"],
    community: ["مجتمع واحد", "مجتمعان", "{n} مجتمعات", "{n} مجتمعاً"],
    account: ["حساب واحد", "حسابان", "{n} حسابات", "{n} حساباً"],
    application: ["طلب تأسيس واحد", "طلبا تأسيس", "{n} طلبات تأسيس", "{n} طلب تأسيس"],
    request: ["طلب واحد", "طلبان", "{n} طلبات", "{n} طلباً"],
    "pending request": ["طلب معلّق واحد", "طلبان معلّقان", "{n} طلبات معلّقة", "{n} طلباً معلّقاً"],
    "join request": ["طلب انضمام واحد", "طلبا انضمام", "{n} طلبات انضمام", "{n} طلب انضمام"],
    "active membership": ["عضوية نشطة واحدة", "عضويتان نشطتان", "{n} عضويات نشطة", "{n} عضوية نشطة"],
    nomination: ["ترشيح واحد", "ترشيحان", "{n} ترشيحات", "{n} ترشيحاً"],
    "task submission": ["تسليم مهمة واحد", "تسليما مهمة", "{n} تسليمات مهام", "{n} تسليم مهمة"],
    submission: ["تسليم واحد", "تسليمان", "{n} تسليمات", "{n} تسليماً"],
    task: ["مهمة واحدة", "مهمتان", "{n} مهام", "{n} مهمة"],
    event: ["فعالية واحدة", "فعاليتان", "{n} فعاليات", "{n} فعالية"],
  };
  const plural = (n, word) => {
    if (I18n.isAr() && AR_NOUNS[word]) { const f = AR_NOUNS[word]; return (n === 1 ? f[0] : n === 2 ? f[1] : n <= 10 ? f[2] : f[3]).replace("{n}", n); }
    return `${n} ${word}${n === 1 ? "" : "s"}`;
  };

  const tag = (text, cls) => `<span class="tag${cls ? " " + cls : ""}">${esc(text)}</span>`;
  const pill = (text) => `<span class="role-pill">${esc(text)}</span>`;

  function empty(title, text, actionHtml) {
    return `<div class="empty"><img src="assets/images/brand/logo-white.png" alt=""><strong>${esc(title)}</strong><p>${esc(text || "")}</p>${actionHtml || ""}</div>`;
  }

  /* Person with their avatar. `u` = public user object. */
  function userChip(u) {
    if (!u) return '<span class="muted">Unknown user</span>';
    const a = avatarBySlug(u.avatar);
    return `<span class="user-chip">${a ? `<img src="${avatarSrc(a.slug)}" alt="">` : ""}<span>${esc(u.username)}</span></span>`;
  }

  /* cols: [{ label, html(row), cls }]. opts.empty = [title, text] */
  function table(cols, rows, opts) {
    const o = opts || {};
    if (!rows.length) return empty((o.empty || [])[0] || "Nothing here yet", (o.empty || [])[1] || "");
    return `<div class="table-wrap"><table class="data">
      <thead><tr>${cols.map((c) => `<th scope="col">${esc(c.label)}</th>`).join("")}</tr></thead>
      <tbody>${rows.map((r) => `<tr>${cols.map((c) => `<td class="${c.cls || ""}" data-label="${esc(c.label)}">${(() => { const h = c.html(r); return h === "" || h == null ? "" : `<div class="cell">${h}</div>`; })()}</td>`).join("")}</tr>`).join("")}</tbody>
    </table></div>`;
  }

  /* Delegated clicks: any element with data-act="name" inside root. */
  /* Re-rendering a tab calls on() again on the SAME panel element, so the
     previous handler is replaced. Otherwise every refresh would stack another
     listener and one click would run the action several times. */
  function on(root, handler) {
    if (root.__kitClick) root.removeEventListener("click", root.__kitClick);
    root.__kitClick = (e) => {
      const el = e.target.closest("[data-act]");
      if (el && root.contains(el) && !el.disabled) handler(el.dataset.act, el, e);
    };
    root.addEventListener("click", root.__kitClick);
  }

  /* Tabs. defs: [{ id, label, render(panelElement) }]. The active tab is
     kept in the URL hash (#tab=id). Returns { refresh() }. */
  function tabs(root, defs) {
    const fromHash = () => { const m = /tab=([\w-]+)/.exec(location.hash); return m ? m[1] : null; };
    let active = defs.some((d) => d.id === fromHash()) ? fromHash() : defs[0].id;
    const uid = "t" + Math.random().toString(36).slice(2, 7);
    root.innerHTML = `<div class="tabs" role="tablist"></div><div class="tab-panel" role="tabpanel" tabindex="0"></div>`;
    const bar = root.querySelector(".tabs");
    const panel = root.querySelector(".tab-panel");
    defs.forEach((d) => {
      const b = document.createElement("button");
      b.type = "button"; b.className = "tab"; b.setAttribute("role", "tab");
      b.id = `${uid}-tab-${d.id}`; b.setAttribute("aria-controls", `${uid}-panel`); b.dataset.tab = d.id; b.textContent = d.label;
      b.addEventListener("click", () => { active = d.id; history.replaceState(null, "", "#tab=" + d.id); draw(); });
      b.addEventListener("keydown", (e) => {
        const keys = ["ArrowLeft", "ArrowRight", "Home", "End"];
        if (!keys.includes(e.key)) return;
        e.preventDefault();
        const tabs = Array.from(bar.querySelectorAll(".tab"));
        let i = tabs.indexOf(b);
        const rtl = document.documentElement.getAttribute("dir") === "rtl";
        if (e.key === "Home") i = 0;
        else if (e.key === "End") i = tabs.length - 1;
        else {
          const step = e.key === "ArrowRight" ? (rtl ? -1 : 1) : (rtl ? 1 : -1);
          i = (i + step + tabs.length) % tabs.length;
        }
        tabs[i].focus();
        tabs[i].click();
      });
      bar.appendChild(b);
    });
    function draw() {
      bar.querySelectorAll(".tab").forEach((b) => {
        const on = b.dataset.tab === active;
        b.setAttribute("aria-selected", String(on));
        b.setAttribute("tabindex", on ? "0" : "-1");
      });
      panel.id = `${uid}-panel`;
      panel.setAttribute("aria-labelledby", `${uid}-tab-${active}`);
      panel.innerHTML = "";
      defs.find((d) => d.id === active).render(panel);
    }
    draw();
    return { refresh: draw, select(id) { active = id; draw(); } };
  }

  /* ---------- dialogs ---------- */
  let dialogSeq = 0;
  function openDialog(html, danger) {
    const dlg = document.createElement("dialog");
    dlg.className = "modal" + (danger ? " modal-danger" : "");
    dlg.innerHTML = html;
    const heading = dlg.querySelector("h2");
    if (heading) {
      heading.id = "dlg-title-" + (++dialogSeq);
      dlg.setAttribute("aria-labelledby", heading.id);
    }
    document.body.appendChild(dlg);
    dlg.addEventListener("close", () => dlg.remove());
    dlg.showModal();
    return dlg;
  }

  function fieldHtml(f) {
    const id = "kf-" + f.name;
    const errId = "kfe-" + f.name;
    const req = f.required ? ' <span class="muted">(required)</span>' : "";
    let control = "";
    const v = f.value === undefined || f.value === null ? "" : f.value;
    if (f.type === "textarea") {
      control = `<textarea class="input" id="${id}" name="${f.name}" rows="${f.rows || 4}" maxlength="${f.maxlength || 1000}" placeholder="${esc(f.placeholder || "")}" aria-describedby="${errId}">${esc(v)}</textarea>`;
    } else if (f.type === "select") {
      control = `<select class="input" id="${id}" name="${f.name}" aria-describedby="${errId}">${(f.options || []).map((o) => `<option value="${esc(o.value)}"${String(o.value) === String(v) ? " selected" : ""}>${esc(o.label)}</option>`).join("")}</select>`;
    } else if (f.type === "checkbox") {
      return `<div class="field"><label class="check"><input type="checkbox" id="${id}" name="${f.name}" aria-describedby="${errId}"${v ? " checked" : ""}> ${esc(f.label)}</label>${f.hint ? `<p class="field-hint">${esc(f.hint)}</p>` : ""}<p class="field-error" id="${errId}" data-err="${f.name}"></p></div>`;
    } else if (f.type === "checks") {
      const chosen = Array.isArray(v) ? v : [];
      control = `<div class="checks" id="${id}">${(f.options || []).map((o) => `<label class="check"><input type="checkbox" name="${f.name}" value="${esc(o.value)}" aria-describedby="${errId}"${chosen.includes(o.value) ? " checked" : ""}> ${esc(o.label)}</label>`).join("") || '<span class="muted">No options available.</span>'}</div>`;
    } else {
      control = `<input class="input" id="${id}" name="${f.name}" type="${f.type || "text"}" value="${esc(v)}" maxlength="${f.maxlength || 200}" placeholder="${esc(f.placeholder || "")}" aria-describedby="${errId}"${f.min !== undefined ? ` min="${f.min}"` : ""}${f.max !== undefined ? ` max="${f.max}"` : ""}>`;
    }
    return `<div class="field"><label for="${id}">${esc(f.label)}${req}</label>${control}${f.hint ? `<p class="field-hint">${esc(f.hint)}</p>` : ""}<p class="field-error" id="${errId}" data-err="${f.name}"></p></div>`;
  }

  function readValues(form, fields) {
    const out = {};
    fields.forEach((f) => {
      if (f.type === "checkbox") out[f.name] = form.elements[f.name].checked;
      else if (f.type === "checks") out[f.name] = Array.from(form.querySelectorAll(`input[name="${f.name}"]:checked`)).map((i) => i.value);
      else out[f.name] = form.elements[f.name].value;
    });
    return out;
  }

  /* Form in a dialog.
     o: { title, intro, fields, submitLabel, danger, onSubmit(values) -> result|Promise }
     onSubmit runs the data-layer call and returns (or resolves to)
     { ok, error?, field? }. The submit button is disabled while the server
     call is running so a double click cannot send the action twice.
     Resolves with the ok-result, or null when cancelled. */
  function form(o) {
    return new Promise((resolve) => {
      const dlg = openDialog(`
        <form novalidate>
          <h2>${esc(o.title)}</h2>
          ${o.intro ? `<p class="muted">${esc(o.intro)}</p>` : ""}
          <div class="form-alert error" hidden role="alert"></div>
          ${o.fields.map(fieldHtml).join("")}
          <div class="modal-actions">
            <button type="button" class="btn btn-ghost btn-sm" data-cancel>Cancel</button>
            <button type="submit" class="btn ${o.danger ? "btn-danger" : "btn-primary"} btn-sm">${esc(o.submitLabel || "Save")}</button>
          </div>
        </form>`, o.danger);
      const f = dlg.querySelector("form");
      const alertBox = f.querySelector(".form-alert");
      const submitBtn = f.querySelector("button[type=submit]");
      const cancelBtn = f.querySelector("[data-cancel]");
      let result = null;
      let busy = false;
      const setErr = (name, msg) => {
        const el = f.querySelector(`[data-err="${name}"]`);
        if (el) el.textContent = msg || "";
        f.querySelectorAll(`[name="${name}"]`).forEach((c) => {
          if (msg) c.setAttribute("aria-invalid", "true"); else c.removeAttribute("aria-invalid");
        });
      };
      dlg.addEventListener("close", () => resolve(result));
      cancelBtn.addEventListener("click", () => dlg.close());
      f.addEventListener("submit", async (e) => {
        e.preventDefault();
        if (busy) return;
        alertBox.hidden = true;
        o.fields.forEach((x) => setErr(x.name, ""));
        const values = readValues(f, o.fields);
        let bad = false;
        let firstBad = null;
        o.fields.forEach((x) => {
          const empty = x.type === "checks" ? !values[x.name].length : x.type === "checkbox" ? false : String(values[x.name]).trim() === "";
          if (x.required && empty) {
            setErr(x.name, "This field is required.");
            bad = true;
            if (!firstBad) firstBad = f.querySelector(`[name="${x.name}"]`);
          }
        });
        if (bad) { if (firstBad && firstBad.focus) firstBad.focus(); return; }
        busy = true;
        const label = submitBtn.textContent;
        submitBtn.disabled = true;
        submitBtn.textContent = "Working…";
        cancelBtn.disabled = true;
        let res;
        try {
          res = await o.onSubmit(values);
        } catch (err) {
          res = { ok: false, error: "Something went wrong. Please try again." };
        }
        busy = false;
        if (dlg.isConnected) {
          submitBtn.disabled = false;
          submitBtn.textContent = label;
          cancelBtn.disabled = false;
        }
        if (res && res.ok) { result = res; if (dlg.isConnected) dlg.close(); return; }
        if (!dlg.isConnected) return;
        const msg = (res && res.error) || "Something went wrong.";
        if (res && res.field && f.querySelector(`[data-err="${res.field}"]`)) setErr(res.field, msg);
        else { alertBox.textContent = msg; alertBox.hidden = false; }
      });
      const first = f.querySelector("input:not([type=checkbox]), select, textarea");
      if (first) first.focus();
    });
  }

  /* Yes/No. With typeToConfirm the person must type that exact text. */
  function confirm(o) {
    return new Promise((resolve) => {
      const dlg = openDialog(`
        <form novalidate>
          <h2>${esc(o.title)}</h2>
          <p class="muted">${esc(o.message || "")}</p>
          ${o.typeToConfirm ? `<div class="field"><label for="kc-type">Type <strong>${esc(o.typeToConfirm)}</strong> to confirm</label><input class="input" id="kc-type" autocomplete="off"></div>` : ""}
          <div class="modal-actions">
            <button type="button" class="btn btn-ghost btn-sm" data-cancel>Cancel</button>
            <button type="submit" class="btn ${o.danger ? "btn-danger" : "btn-primary"} btn-sm"${o.typeToConfirm ? " disabled" : ""}>${esc(o.confirmLabel || "Confirm")}</button>
          </div>
        </form>`, o.danger);
      const f = dlg.querySelector("form");
      const ok = f.querySelector("button[type=submit]");
      let answer = false;
      dlg.addEventListener("close", () => resolve(answer));
      f.querySelector("[data-cancel]").addEventListener("click", () => dlg.close());
      if (o.typeToConfirm) f.querySelector("#kc-type").addEventListener("input", (e) => { ok.disabled = e.target.value.trim() !== o.typeToConfirm; });
      f.addEventListener("submit", (e) => { e.preventDefault(); answer = true; dlg.close(); });
    });
  }

  /* Read-only dialog. */
  function info(title, html) {
    return new Promise((resolve) => {
      const dlg = openDialog(`<h2>${esc(title)}</h2>${html}<div class="modal-actions"><button type="button" class="btn btn-primary btn-sm" data-cancel>Close</button></div>`);
      dlg.querySelector("[data-cancel]").addEventListener("click", () => dlg.close());
      dlg.addEventListener("close", () => resolve());
    });
  }

  /* Show the outcome of a data-layer call as a toast; run `after` on success.
     Accepts either a plain result object or a Promise (API calls are async). */
  async function run(result, okMessage, after) {
    let res;
    try { res = await result; } catch (e) { res = { ok: false, error: "Something went wrong. Please try again." }; }
    if (!res || !res.ok) { UI.toast((res && res.error) || "Something went wrong."); return false; }
    if (okMessage) UI.toast(okMessage);
    if (after) { try { await after(res); } catch (e) { /* ignore */ } }
    return true;
  }

  const options = (list, valueKey, labelFn, placeholder) =>
    (placeholder !== undefined ? [{ value: "", label: placeholder }] : []).concat(list.map((x) => ({ value: x[valueKey], label: labelFn(x) })));

  /* Controlled LOCAL reset: explicit, typed confirmation, then clear this
     browser's leftover aa_* keys and reload. Accounts and records live on
     the server and are NOT deleted. Theme/language preferences are kept. */
  function resetData() {
    return confirm({
      title: "Clear this browser's saved data?",
      message: "This clears Avengers Assemble's leftover local keys in this browser (older saved data and the remembered active community). Your language and appearance choices are kept. Your account, communities and records are stored on the server and are NOT deleted. Other websites are not touched.",
      confirmLabel: "Clear browser data", danger: true, typeToConfirm: "RESET",
    }).then((yes) => {
      if (!yes) return false;
      Store.resetAll();
      location.href = (location.pathname.indexOf("/platform-admin/") !== -1 ? "../" : "") + "index.html?reset=1";
      return true;
    });
  }

  return { resetData, esc, fmtDate, fmtDateTime, plural, tag, pill, empty, userChip, table, on, tabs, form, confirm, info, run, options };
})();
