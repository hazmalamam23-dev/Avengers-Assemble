/* =====================================================================
   ui.js — shared UI: header, community sub-navigation, footer, password
   toggles, toast, page guards and form helpers. Loaded on every page.
   Permission checks here only decide what is SHOWN; the PHP backend
   enforces the same rules (backend/lib/permissions.php).
   ===================================================================== */
const ICONS = {
  eye: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>',
  eyeOff: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.9 10.9 0 0 1 12 19c-7 0-11-7-11-7a19.8 19.8 0 0 1 5.06-5.94M9.9 4.24A10.9 10.9 0 0 1 12 4c7 0 11 7 11 7a19.7 19.7 0 0 1-3.17 4.19M14.12 14.12a3 3 0 1 1-4.24-4.24"/><path d="M1 1l22 22"/></svg>',
  menu: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M3 6h18M3 12h18M3 18h18"/></svg>',
  close: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>',
  arrow: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg>',
};

const UI = (() => {
  const PAGE = (location.pathname.split("/").pop() || "index.html").toLowerCase();

  function escapeHtml(s) {
    return String(s === undefined || s === null ? "" : s).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  }

  /* ---- Navigation registries ----
     `perm` = permission needed to SEE the item (see permissions.js).
     A new module adds one line here. Items the person may not use are
     simply not rendered. */
  const NAV_ITEMS = [
    { href: "dashboard.html", label: "Dashboard" },
    { href: "admin.html", label: "Platform Admin", perm: "platform.view" },
    { href: "explore.html", label: "Explore" },
    { href: "communities.html", label: "My communities" },
    { href: "profile.html", label: "Profile" },
    { href: "settings.html", label: "Settings" },
  ];
  /* Shown in a second bar once the person is inside a community. */
  const COMMUNITY_NAV = [
    { href: "committees.html", label: "Committees", perm: "committees.view" },
    { href: "members.html", label: "Members", perm: "members.view" },
    { href: "seasons.html", label: "Seasons", perm: "seasons.view" },
    { href: "tasks.html", label: "Tasks", perm: "tasks.view" },
    { href: "events.html", label: "Events", perm: "events.view" },
    { href: "announcements.html", label: "News", perm: "announcements.view" },
    { href: "evaluations.html", label: "Evaluations", perm: "evaluations.any" },
    { href: "analytics.html", label: "Analytics", perm: "analytics.any" },
    { href: "appointments.html", label: "Appointments", perm: "appointments.any" },
    { href: "manage.html", label: "Manage", perm: "community.settings.edit" },
  ];

  const user = () => Store.currentUser();
  const ctx = () => { const u = user(); return u ? Communities.context(u) : null; };

  /* The actor used for UI checks: the active community if there is one,
     otherwise just the person (enough for platform permissions). */
  function actor() {
    const u = user();
    if (!u) return null;
    const c = ctx();
    return c ? c.actor : Communities.actor(u, null);
  }
  function can(perm, scope) {
    const a = actor();
    return !!a && Permissions.can(a, perm, scope);
  }
  function visibleNav(items) {
    return items.filter((i) => !i.perm || can(i.perm));
  }

  /* Page guard: logged in AND allowed, otherwise back to the dashboard. */
  function requirePermission(perm, scope) {
    const u = UI.requireAuth();
    if (!u) return null;
    if (!can(perm, scope)) { location.replace("dashboard.html?denied=1"); return null; }
    return u;
  }

  /* Guard for pages that only make sense inside a community. */
  function requireCommunity() {
    const u = UI.requireAuth();
    if (!u) return null;
    const c = ctx();
    if (!c) { location.replace("communities.html?need=1"); return null; }
    return c;
  }

  /* ---- Header / footer ---- */
  function link(href, label, extraClass) {
    const cur = PAGE === href ? ' aria-current="page"' : "";
    return `<a href="${href}"${cur}${extraClass ? ` class="${extraClass}"` : ""}>${label}</a>`;
  }

  function switcherHtml() {
    const c = ctx();
    if (!c) return "";
    const options = Communities.switchable(user())
      .map((o) => `<option value="${o.community.id}"${o.community.id === c.community.id ? " selected" : ""}>${escapeHtml(o.community.name)}${o.community.status !== "active" ? " " + I18n.t("(suspended)") : ""}</option>`)
      .join("");
    return `<div class="switcher">
      <label class="sr-only" for="community-switcher">Active community</label>
      <select id="community-switcher" class="switcher-select">${options}</select>
      <span class="role-pill" title="${escapeHtml(c.experiences.join(" · "))}">${escapeHtml(c.pill)}</span>
    </div>`;
  }

  function renderHeader() {
    const host = document.getElementById("site-header");
    if (!host) return;
    const u = user();
    let nav;
    if (u) {
      const a = avatarBySlug(u.avatar);
      nav =
        switcherHtml() +
        visibleNav(NAV_ITEMS).map((i) => link(i.href, i.label)).join("") +
        `<span class="nav-user">${a ? `<img src="${avatarSrc(a.slug)}" alt="${escapeHtml(a.name)} avatar">` : ""}</span>` +
        `<button type="button" class="nav-link" id="logout-btn">Log out</button>`;
    } else {
      nav = link("index.html", "Home") + link("login.html", "Log in") +
        `<a class="btn btn-primary btn-sm" href="register.html"${PAGE === "register.html" ? ' aria-current="page"' : ""}>Join now</a>`;
    }
    host.outerHTML = `
      <header class="site-header" id="site-header">
        <div class="container">
          <a class="brand" href="${u ? "dashboard.html" : "index.html"}" aria-label="Avengers Assemble home">
            <img src="assets/images/brand/logo-gold.png" alt="">
            <span class="brand-name">Avengers <b>Assemble</b></span>
          </a>
          ${Prefs.controlsHtml()}
          <button class="nav-toggle" type="button" aria-label="Open menu" aria-expanded="false" aria-controls="main-nav">${ICONS.menu}</button>
          <nav class="nav" id="main-nav" aria-label="Main">${nav}</nav>
        </div>
      </header>`;

    Prefs.bindControls(document);
    const toggle = document.querySelector(".nav-toggle");
    const navEl = document.getElementById("main-nav");
    toggle.addEventListener("click", () => {
      const open = navEl.classList.toggle("open");
      toggle.setAttribute("aria-expanded", String(open));
      toggle.setAttribute("aria-label", open ? "Close menu" : "Open menu");
      toggle.innerHTML = open ? ICONS.close : ICONS.menu;
    });
    /* Escape or a click outside closes the mobile menu. Escape returns focus
       to the toggle button. */
    const closeMenu = (refocus) => {
      if (!navEl.classList.contains("open")) return;
      navEl.classList.remove("open");
      toggle.setAttribute("aria-expanded", "false");
      toggle.setAttribute("aria-label", "Open menu");
      toggle.innerHTML = ICONS.menu;
      if (refocus) toggle.focus();
    };
    document.addEventListener("keydown", (e) => { if (e.key === "Escape") closeMenu(true); });
    document.addEventListener("click", (e) => {
      if (navEl.classList.contains("open") && !navEl.contains(e.target) && !toggle.contains(e.target)) closeMenu(false);
    });
    const out = document.getElementById("logout-btn");
    if (out) out.addEventListener("click", async () => {
      out.disabled = true;
      try { await Store.logout(); } catch (e) { /* redirect anyway */ }
      location.href = "index.html";
    });

    const sw = document.getElementById("community-switcher");
    if (sw) sw.addEventListener("change", () => {
      Communities.setCurrent(u, sw.value);
      location.reload();
    });

    renderSubnav();
  }

  /* Second bar: pages of the active community, filtered by permission. */
  function renderSubnav() {
    if (!user() || !ctx()) return;
    const items = visibleNav(COMMUNITY_NAV);
    if (!items.length) return;
    const bar = document.createElement("nav");
    bar.className = "subnav";
    bar.setAttribute("aria-label", "Community");
    bar.innerHTML = `<div class="container"><span class="subnav-name">${escapeHtml(ctx().community.name)}</span>${items.map((i) => link(i.href, i.label)).join("")}</div>`;
    document.getElementById("site-header").insertAdjacentElement("afterend", bar);
  }

  function renderFooter() {
    const host = document.getElementById("site-footer");
    if (!host) return;
    host.outerHTML = `
      <footer class="site-footer">
        <div class="container">
          <p>Avengers Assemble &middot; a fan-made university project. Marvel characters are property of Marvel.</p>
          <div class="stone-dots" aria-hidden="true">
            <i style="--c:var(--stone-power)"></i><i style="--c:var(--stone-space)"></i><i style="--c:var(--stone-reality)"></i>
            <i style="--c:var(--stone-soul)"></i><i style="--c:var(--stone-mind)"></i><i style="--c:var(--stone-time)"></i>
          </div>
        </div>
      </footer>`;
  }

  /* ---- Guards ---- */
  function requireAuth() {
    const u = Store.currentUser();
    if (!u) { location.replace("login.html"); return null; }
    return u;
  }
  function redirectIfLoggedIn() {
    if (Store.currentUser()) { location.replace("dashboard.html"); return true; }
    return false;
  }

  /* ---- Password toggles: any <button data-toggle-pw="inputId"> ---- */
  function initPasswordToggles() {
    document.querySelectorAll("[data-toggle-pw]").forEach((btn) => {
      const input = document.getElementById(btn.dataset.togglePw);
      if (!input) return;
      btn.innerHTML = ICONS.eye;
      btn.setAttribute("aria-label", "Show password");
      btn.setAttribute("aria-pressed", "false");
      btn.addEventListener("click", () => {
        const show = input.type === "password";
        input.type = show ? "text" : "password";
        btn.innerHTML = show ? ICONS.eyeOff : ICONS.eye;
        btn.setAttribute("aria-label", show ? "Hide password" : "Show password");
        btn.setAttribute("aria-pressed", String(show));
      });
    });
  }

  /* ---- Toast ---- */
  let toastTimer;
  function toast(message) {
    let el = document.getElementById("toast");
    if (!el) {
      el = document.createElement("div");
      el.id = "toast"; el.className = "toast"; el.setAttribute("role", "status"); el.setAttribute("aria-live", "polite");
      document.body.appendChild(el);
    }
    el.textContent = message;
    el.classList.add("show");
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => el.classList.remove("show"), 3200);
  }

  /* ---- Form helpers: each field has <input id="x"> and <p id="x-error"> ---- */
  function setError(input, message) {
    const err = document.getElementById(input.id + "-error");
    input.classList.toggle("is-invalid", !!message);
    input.classList.toggle("is-valid", !message && input.value !== "");
    if (message) input.setAttribute("aria-invalid", "true"); else input.removeAttribute("aria-invalid");
    if (err) {
      err.textContent = message || "";
      /* Keep any existing description (e.g. password rules) and wire the
         error element so screen readers announce it with the field. */
      const ids = (input.getAttribute("aria-describedby") || "").split(/\s+/).filter((x) => x && x !== err.id);
      if (message && err.id) ids.push(err.id);
      if (ids.length) input.setAttribute("aria-describedby", ids.join(" ")); else input.removeAttribute("aria-describedby");
      if (message) err.setAttribute("aria-live", "polite");
    }
    return !message;
  }
  function showAlert(form, message) {
    let box = form.querySelector(".form-alert");
    if (!message) { if (box) box.hidden = true; return; }
    if (!box) {
      box = document.createElement("div");
      box.className = "form-alert error"; box.setAttribute("role", "alert");
      form.prepend(box);
    }
    box.textContent = message;
    box.hidden = false;
  }

  /* Browser storage can be blocked (private mode) or full. Accounts and
     records live on the server now; only display preferences and the
     remembered active community use localStorage. */
  function storageBanner() {
    if (document.getElementById("storage-banner")) return;
    const b = document.createElement("div");
    b.id = "storage-banner"; b.className = "callout warn"; b.setAttribute("role", "alert");
    b.style.cssText = "margin:0;border-radius:0;text-align:center";
    b.textContent = "This browser blocks local storage, so your theme, language and remembered community cannot be saved. Your account data is stored on the server and is not affected.";
    document.body.prepend(b);
  }
  function checkStorage() {
    try { localStorage.setItem("aa_probe", "1"); localStorage.removeItem("aa_probe"); } catch (e) { storageBanner(); }
    window.addEventListener("aa-storage-error", storageBanner);
  }

  /* The PHP backend could not be reached while loading the page snapshot. */
  function apiBanner() {
    if (document.getElementById("api-banner")) return;
    const b = document.createElement("div");
    b.id = "api-banner"; b.className = "callout warn"; b.setAttribute("role", "alert");
    b.style.cssText = "margin:0;border-radius:0;text-align:center";
    b.textContent = (typeof Api !== "undefined" && Api.error && Api.error()) || "Cannot reach the server. Check that Apache and MySQL are running, then reload.";
    document.body.prepend(b);
  }
  function checkApi() {
    if (typeof Api === "undefined") { apiBanner(); return; }
    if (!Api.reachable() || Api.error()) apiBanner();
    window.addEventListener("aa-api-error", apiBanner);
  }

  /* The server rejected our session mid-use (expired, suspended, password
     changed). Go back to the right login page with a short notice. */
  function onSessionExpired() {
    if (PAGE === "login.html" || PAGE === "admin-login.html" || PAGE === "register.html" || PAGE === "forgot-password.html" || PAGE === "index.html") return;
    const target = PAGE === "admin.html" ? "platform-admin/login.html?expired=1" : "login.html?expired=1";
    location.replace(target);
  }

  function init() {
    checkStorage();
    checkApi();
    window.addEventListener("aa-session-expired", onSessionExpired);
    renderHeader();
    renderFooter();
    initPasswordToggles();
  }

  return {
    init, requireAuth, requirePermission, requireCommunity, redirectIfLoggedIn, toast, setError, showAlert, escapeHtml, ICONS,
    can, actor, ctx, visibleNav, NAV_ITEMS, COMMUNITY_NAV,
  };
})();
