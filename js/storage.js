/* =====================================================================
   storage.js — API-backed data facade.

   There is NO browser-side account or application database any more.
   Everything is read from the server snapshot loaded by api.js and every
   change is a request to api.php (the server enforces every rule).

   The Store surface stays the same so existing pages keep working:
     - currentUser() / today() read from the snapshot synchronously,
     - login / register / logout / updateUser / changePassword /
       deleteAccount are async and return { ok, error?, user? },
     - raw.read(key) maps the old localStorage key names to snapshot
       tables (read-only).
   ===================================================================== */
const Store = (() => {
  const KEYS = {
    USERS_KEY: "aa_users",
    COMMUNITIES_KEY: "aa_communities",
    MEMBERSHIPS_KEY: "aa_memberships",
    COMMITTEES_KEY: "aa_committees",
    COMMITTEE_MEMBERS_KEY: "aa_committee_members",
    JOIN_REQUESTS_KEY: "aa_join_requests",
    POSITIONS_KEY: "aa_positions",
    NOMINATIONS_KEY: "aa_nominations",
    COMMUNITY_REQUESTS_KEY: "aa_community_requests",
    COMMUNITY_APPLICATIONS_KEY: "aa_community_applications",
    SEASONS_KEY: "aa_seasons",
    TASKS_KEY: "aa_tasks",
    SUBMISSIONS_KEY: "aa_submissions",
    EVENTS_KEY: "aa_events",
    EVENT_REGS_KEY: "aa_event_regs",
    ANNOUNCEMENTS_KEY: "aa_announcements",
    EVALUATIONS_KEY: "aa_evaluations",
    AUDIT_KEY: "aa_audit",
  };
  const KEY_TO_TABLE = {
    aa_users: "users",
    aa_communities: "communities",
    aa_memberships: "memberships",
    aa_committees: "committees",
    aa_committee_members: "committee_members",
    aa_join_requests: "join_requests",
    aa_positions: "positions",
    aa_nominations: "nominations",
    aa_community_requests: "community_requests",
    aa_community_applications: "community_applications",
    aa_seasons: "seasons",
    aa_tasks: "tasks",
    aa_submissions: "submissions",
    aa_events: "events",
    aa_event_regs: "event_regs",
    aa_announcements: "announcements",
    aa_evaluations: "evaluations",
    aa_audit: "audit",
  };

  /* Legacy key -> snapshot table. Always a read-only copy. */
  function read(key, fallback) {
    const table = KEY_TO_TABLE[key];
    if (!table) return fallback;
    const list = Api.table(table);
    return Array.isArray(list) ? list.slice() : fallback;
  }
  /* Application data lives on the server; browser writes are not allowed. */
  function write(key) {
    if (typeof console !== "undefined" && console.warn) {
      console.warn("Store.raw.write is disabled: application data is stored on the server (" + key + ").");
    }
    return false;
  }
  const getUsers = () => Api.table("users");

  function today() {
    return Api.today();
  }

  /* A copy of a user record that is safe to show (never contains secrets). */
  function publicUser(u) {
    if (!u) return null;
    const { salt, passwordHash, password_hash, ...safe } = u;
    return safe;
  }
  const listUsers = () => getUsers().map(publicUser);

  const emailTaken = (email, exceptId) =>
    getUsers().some((u) => (u.email || "").toLowerCase() === String(email || "").toLowerCase() && u.id !== exceptId);
  const usernameTaken = (name, exceptId) =>
    getUsers().some((u) => String(u.username || "").toLowerCase() === String(name || "").toLowerCase() && u.id !== exceptId);

  function currentUser() {
    const me = Api.me();
    if (!me) return null;
    // A suspended account is treated as logged out immediately.
    return me.status !== "suspended" ? me : null;
  }

  /* Kept for old call sites: the session is now an HttpOnly server cookie. */
  function setSession() { /* no-op: server session */ }

  /* Audit entries are written by the server inside the same transaction. */
  function audit() { /* no-op: server-side audit log */ }

  const hasAnyAccount = () => Api.accountCount() > 0;

  /* ---- Accounts (all server-side) ---- */
  async function register({ email, username, password, dob, avatar, accountType }) {
    const res = await Api.post("register", {
      email, username, password, dob, avatar,
      accountType: accountType === undefined ? "member" : accountType,
    });
    if (!res.ok) return res;
    await Api.refresh(true);
    return { ok: true, user: currentUser() || res.user || null };
  }

  /* audience "public" = member login page (Super Admin accounts refused).
     audience "admin"  = Platform Admin login (only Super Admin accounts pass).
     Both get the same generic error so neither page reveals which accounts exist. */
  async function login(identifier, password, remember, audience) {
    const res = await Api.post("login", {
      identifier,
      password,
      audience: audience === "admin" ? "admin" : "public",
      remember: !!remember,
    });
    if (!res.ok) return res;
    await Api.refresh(true);
    return { ok: true, user: currentUser() || res.user || null };
  }

  async function logout() {
    const res = await Api.post("logout", {});
    await Api.refresh(true);
    return res.ok ? { ok: true } : res;
  }

  async function updateUser(patch) {
    const me = currentUser();
    if (!me) return { ok: false, error: "You are not logged in." };
    const p = patch || {};
    const keys = Object.keys(p);
    let res;
    if (keys.length === 1 && keys[0] === "avatar") {
      res = await Api.post("update_avatar", { avatar: p.avatar });
    } else if (keys.every((k) => ["username", "bio", "favoriteHero"].includes(k))) {
      res = await Api.post("update_profile", {
        username: p.username !== undefined ? p.username : me.username,
        bio: p.bio !== undefined ? p.bio : (me.bio || ""),
        favoriteHero: p.favoriteHero !== undefined ? p.favoriteHero : (me.favoriteHero || ""),
      });
    } else {
      return { ok: false, error: "Those profile details cannot be changed here." };
    }
    if (!res.ok) return res;
    await Api.refresh(true);
    return { ok: true, user: currentUser() || res.user || null };
  }

  async function changePassword(currentPassword, newPassword) {
    const res = await Api.post("change_password", { currentPassword, newPassword });
    if (!res.ok) return res;
    await Api.refresh(true);
    return { ok: true };
  }

  async function deleteAccount() {
    const me = currentUser();
    if (!me) return { ok: false, error: "You are not logged in." };
    const res = await Api.post("delete_account", {});
    if (!res.ok) return res;
    await Api.refresh(true);
    return { ok: true };
  }

  /* ---- Controlled LOCAL data reset -----------------------------------
     Only clears this browser's leftover aa_* keys (older saved data plus
     active-community markers). Display preferences ("aa_pref_") are kept.
     Server accounts and records are NOT deleted. */
  const NAMESPACE = "aa_";
  const KEEP_PREFIX = "aa_pref_";
  const isAppKey = (k) => typeof k === "string" && k.indexOf(NAMESPACE) === 0 && k.indexOf(KEEP_PREFIX) !== 0;
  function appDataKeys() {
    const found = [];
    [["localStorage", localStorage], ["sessionStorage", sessionStorage]].forEach(([area, store]) => {
      try { for (let i = 0; i < store.length; i++) { const k = store.key(i); if (isAppKey(k)) found.push({ area, key: k }); } } catch (e) { /* blocked */ }
    });
    return found;
  }
  function resetAll() {
    const keys = appDataKeys();
    keys.forEach(({ area, key }) => { try { (area === "localStorage" ? localStorage : sessionStorage).removeItem(key); } catch (e) { /* ignore */ } });
    return { ok: true, removed: keys.length };
  }

  return {
    register, login, logout, currentUser, updateUser, changePassword, deleteAccount,
    emailTaken, usernameTaken, hasAnyAccount, setSession, appDataKeys, resetAll,
    listUsers, publicUser, audit, today,
    raw: { read, write, getUsers, KEYS },
  };
})();
