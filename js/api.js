/* =====================================================================
   api.js — thin client for the PHP backend (api.php).

   On load it performs ONE synchronous bootstrap request that returns:
     - the signed-in user (or null),
     - a CSRF token for writes,
     - the server's today / timezone / local "now",
     - the read snapshot the pages render from (already filtered by role).

   Reads come from that in-memory snapshot (so the existing synchronous
   store/page code keeps working). Every write goes through Api.post(),
   which sends JSON + the CSRF header and returns { ok, ... } or
   { ok:false, error, field }. After a write the stores call Api.refresh()
   to reload the snapshot.
   ===================================================================== */
const Api = (() => {
  const BASE = (location.pathname.indexOf("/platform-admin/") !== -1 ? "../" : "") + "api.php";

  const TABLES = [
    "users", "communities", "memberships", "committees", "committee_members",
    "join_requests", "positions", "nominations", "community_requests",
    "community_applications", "seasons", "tasks", "submissions", "events",
    "event_regs", "announcements", "evaluations", "audit",
  ];
  const emptyData = () => TABLES.reduce((o, k) => { o[k] = []; return o; }, {});

  const state = {
    me: null,
    csrf: "",
    today: "",
    timezone: "UTC",
    now: "",
    accountCount: 0,
    data: emptyData(),
    error: null,
    reachable: false,
    loaded: false,
  };

  const PUBLIC_ACTIONS = new Set(["login", "register", "forgot_password", "reset_password"]);

  function parse(text) {
    try { const j = JSON.parse(text); return j && typeof j === "object" ? j : null; } catch (e) { return null; }
  }

  function apply(json) {
    state.me = json.me || null;
    state.csrf = typeof json.csrf === "string" ? json.csrf : "";
    state.today = typeof json.today === "string" ? json.today : "";
    state.timezone = typeof json.timezone === "string" ? json.timezone : "UTC";
    state.now = typeof json.now === "string" ? json.now : "";
    state.accountCount = Number(json.accountCount) || 0;
    const data = emptyData();
    const incoming = json.data && typeof json.data === "object" ? json.data : {};
    TABLES.forEach((k) => { if (Array.isArray(incoming[k])) data[k] = incoming[k]; });
    state.data = data;
    state.error = null;
    state.reachable = true;
    state.loaded = true;
  }

  /* Synchronous bootstrap: runs once while the page's scripts load. */
  function bootstrapSync() {
    try {
      const xhr = new XMLHttpRequest();
      xhr.open("GET", BASE + "?action=bootstrap", false);
      xhr.withCredentials = true;
      xhr.setRequestHeader("Accept", "application/json");
      xhr.send(null);
      const json = parse(xhr.responseText);
      if (xhr.status >= 200 && xhr.status < 300 && json && json.ok) { apply(json); return; }
      state.error = (json && json.error) || "The server returned an unexpected response. Make sure the PHP backend and database are set up.";
      state.reachable = !!json;
    } catch (e) {
      state.error = "Cannot reach the server. Check that Apache and MySQL are running, then reload.";
      state.reachable = false;
    }
  }

  /* Async refresh of the snapshot (after login/logout and after every write). */
  async function refresh(silent) {
    try {
      const res = await fetch(BASE + "?action=bootstrap", {
        method: "GET",
        credentials: "same-origin",
        cache: "no-store",
        headers: { "Accept": "application/json" },
      });
      const json = parse(await res.text());
      if (res.ok && json && json.ok) { apply(json); return true; }
      state.error = (json && json.error) || "The server returned an unexpected response.";
      state.reachable = !!json;
    } catch (e) {
      state.error = "Cannot reach the server. Check that Apache and MySQL are running, then reload.";
      state.reachable = false;
    }
    if (!silent) {
      try { window.dispatchEvent(new CustomEvent("aa-api-error")); } catch (e) { /* ignore */ }
    }
    return false;
  }

  function localNow() {
    const d = new Date();
    const p = (n) => String(n).padStart(2, "0");
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`;
  }

  /* POST a JSON action. Never throws; always resolves to an envelope. */
  async function post(action, params) {
    const body = JSON.stringify(params || {});
    const send = () => fetch(BASE + "?action=" + encodeURIComponent(action), {
      method: "POST",
      credentials: "same-origin",
      cache: "no-store",
      headers: {
        "Content-Type": "application/json",
        "Accept": "application/json",
        "X-CSRF-Token": state.csrf,
      },
      body,
    });

    let res;
    try { res = await send(); } catch (e) {
      return { ok: false, error: "Cannot reach the server. Check your connection and try again.", status: 0 };
    }
    let json = parse(await res.text());

    /* CSRF token rotated/expired: reload the bootstrap once and retry. */
    if (res.status === 419) {
      await refresh(true);
      try { res = await send(); } catch (e) {
        return { ok: false, error: "Cannot reach the server. Check your connection and try again.", status: 0 };
      }
      json = parse(await res.text());
    }

    /* Signed out mid-session (expired / suspended / password changed). */
    if (res.status === 401 && !PUBLIC_ACTIONS.has(action)) {
      try { window.dispatchEvent(new CustomEvent("aa-session-expired")); } catch (e) { /* ignore */ }
    }

    if (json) {
      if (json.ok) return json;
      return {
        ok: false,
        error: json.error || "Something went wrong. Please try again.",
        field: json.field || null,
        status: res.status,
      };
    }
    return {
      ok: false,
      error: res.status === 419 ? "Your security token expired. Please try again." : "Something went wrong. Please try again.",
      status: res.status,
    };
  }

  bootstrapSync();

  return {
    base: BASE,
    TABLES,
    table(key) { return state.data[key] || []; },
    me() { return state.me; },
    csrf() { return state.csrf; },
    today() { return state.today || localNow().slice(0, 10); },
    timezone() { return state.timezone; },
    nowLocal() { return state.now || localNow(); },
    accountCount() { return state.accountCount; },
    error() { return state.error; },
    reachable() { return state.reachable; },
    loaded() { return state.loaded; },
    post,
    refresh,
  };
})();
