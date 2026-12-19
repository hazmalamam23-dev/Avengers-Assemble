/**
 * Headless-Chrome end-to-end smoke test for Avengers Assemble.
 *
 * Uses only Node built-ins (Node 22+ with global WebSocket/fetch) and an
 * installed Chrome/Edge, driven through the Chrome DevTools Protocol.
 *
 * What it exercises over real HTTP against a throwaway aa_test_ui_* DB:
 *   - login page bootstrap (Api loaded/reachable, session snapshot)
 *   - register page -> president account creation via the real form
 *   - apply-community page -> application submit
 *   - header logout -> staff login (platform-admin/login.html) -> admin.html
 *   - Super Admin approves the application through the store/API
 *   - president login -> creates committees/season/task/event/announcement
 *   - loads every member/community page and checks content + zero JS errors
 *   - profile change-password form -> logout -> login with new password
 *   - forgot-password page -> server reset link (dev mailer, sent:false)
 *     -> reset form -> login with the reset password
 *
 * Never touches the real avengers_assemble database.
 * Usage:  node tests/browser_smoke.mjs
 * Env:    AA_TEST_CHROME (browser path), AA_TEST_MARIADB, AA_TEST_PHP
 */
import { spawn, spawnSync } from "node:child_process";
import fs from "node:fs";
import net from "node:net";
import os from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const PHP = process.env.AA_TEST_PHP || "C:/xampp/php/php.exe";
const MARIADB = process.env.AA_TEST_MARIADB || "C:/xampp/mysql/bin/mariadb.exe";
const CHROME = process.env.AA_TEST_CHROME || [
  "C:/Program Files/Google/Chrome/Application/chrome.exe",
  "C:/Program Files (x86)/Google/Chrome/Application/chrome.exe",
  "C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe",
  "C:/Program Files/Microsoft/Edge/Application/msedge.exe",
].find((p) => fs.existsSync(p));

if (!fs.existsSync(PHP)) { console.error("PHP binary not found:", PHP); process.exit(2); }
if (!fs.existsSync(MARIADB)) { console.error("MariaDB/MySQL client not found:", MARIADB); process.exit(2); }
if (!CHROME) { console.error("Chrome/Edge not found. Set AA_TEST_CHROME."); process.exit(2); }

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const dbName = "aa_test_ui_" + Date.now() + "_" + Math.floor(Math.random() * 9000 + 1000);
const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), "aa_ui_"));
const sessionDir = path.join(tempDir, "sessions");
const profileDir = path.join(tempDir, "chrome");
fs.mkdirSync(sessionDir, { recursive: true });
fs.mkdirSync(profileDir, { recursive: true });
const mailDir = path.join(ROOT, "backend", "storage", "mail");
const mailBefore = new Set(fs.existsSync(mailDir) ? fs.readdirSync(mailDir).map((f) => path.join(mailDir, f)) : []);

let PASS = 0;
let FAIL = 0;
const FAILS = [];
let currentStep = "setup";
let stepMark = 0;
const errors = [];

function startStep(name) {
  currentStep = name;
  stepMark = errors.length;
}

function check(label, cond, detail) {
  if (cond) {
    PASS++;
    console.log("  [PASS] " + label);
    return;
  }
  FAIL++;
  FAILS.push(currentStep + ": " + label);
  let suffix = "";
  if (detail !== undefined && detail !== null) {
    suffix = " :: " + (typeof detail === "string" ? detail : JSON.stringify(detail));
    if (suffix.length > 600) suffix = suffix.slice(0, 600) + "...";
  }
  console.log("  [FAIL] " + label + suffix);
}

function checkNoErrors(label) {
  const es = errors.slice(stepMark);
  check(label + " — no console/page errors", es.length === 0, es);
}

function mdb(args, input) {
  return spawnSync(MARIADB, ["--default-character-set=utf8mb4", "-uroot", "-h127.0.0.1", ...args], {
    input, encoding: "utf8", maxBuffer: 64 * 1024 * 1024,
  });
}

function freePort() {
  return new Promise((resolve, reject) => {
    const s = net.createServer();
    s.once("error", reject);
    s.listen(0, "127.0.0.1", () => {
      const { port } = s.address();
      s.close(() => resolve(port));
    });
  });
}

class CDP {
  constructor(wsUrl) {
    this.ws = new WebSocket(wsUrl);
    this.nextId = 1;
    this.pending = new Map();
    this.waiters = [];
    this.opened = new Promise((resolve, reject) => {
      this.ws.addEventListener("open", resolve);
      this.ws.addEventListener("error", (e) => reject(new Error("CDP socket error: " + (e.message || "unknown"))));
    });
    this.ws.addEventListener("message", (ev) => {
      const msg = JSON.parse(typeof ev.data === "string" ? ev.data : Buffer.from(ev.data).toString("utf8"));
      if (msg.id) {
        const p = this.pending.get(msg.id);
        if (p) {
          this.pending.delete(msg.id);
          if (msg.error) p.reject(new Error(msg.error.message || JSON.stringify(msg.error)));
          else p.resolve(msg.result);
        }
        return;
      }
      for (let i = this.waiters.length - 1; i >= 0; i--) {
        if (this.waiters[i].method === msg.method) {
          const w = this.waiters.splice(i, 1)[0];
          clearTimeout(w.timer);
          w.resolve(msg.params);
        }
      }
      this.onEvent(msg.method, msg.params || {});
    });
  }

  onEvent(method, params) {
    if (method === "Runtime.exceptionThrown") {
      const d = params.exceptionDetails || {};
      const text = (d.exception && (d.exception.description || d.exception.value)) || d.text || "Uncaught exception";
      errors.push({ step: currentStep, kind: "exception", text: String(text) });
    } else if (method === "Runtime.consoleAPICalled" && params.type === "error") {
      const text = (params.args || []).map((a) => a.value !== undefined ? String(a.value) : (a.description || a.type)).join(" ");
      errors.push({ step: currentStep, kind: "console.error", text });
    } else if (method === "Log.entryAdded") {
      const e = params.entry || {};
      if (e.level === "error") {
        const url = String(e.url || "");
        if (/fonts\.googleapis\.com|fonts\.gstatic\.com/.test(url)) return; // external font, offline-safe
        errors.push({ step: currentStep, kind: "log", text: String(e.text || "") + (url ? " @ " + url : "") });
      }
    }
  }

  async send(method, params = {}) {
    await this.opened;
    const id = this.nextId++;
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => {
        this.pending.delete(id);
        reject(new Error("CDP timeout: " + method));
      }, 30000);
      this.pending.set(id, {
        resolve: (v) => { clearTimeout(timer); resolve(v); },
        reject: (e) => { clearTimeout(timer); reject(e); },
      });
      this.ws.send(JSON.stringify({ id, method, params }));
    });
  }

  waitEvent(method, timeoutMs = 15000) {
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => {
        const i = this.waiters.findIndex((w) => w.resolve === resolve);
        if (i >= 0) this.waiters.splice(i, 1);
        reject(new Error("Timed out waiting for " + method));
      }, timeoutMs);
      this.waiters.push({ method, resolve, reject, timer });
    });
  }

  close() {
    try { this.ws.close(); } catch { /* ignore */ }
  }
}

async function main() {
  console.log("Avengers Assemble browser smoke test");
  console.log("DB: " + dbName);

  let code = mdb(["-e", "CREATE DATABASE `" + dbName + "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"]);
  if (code.status !== 0) throw new Error("CREATE DATABASE failed: " + code.stderr);
  for (const file of ["database/schema.sql", "database/migrations/003_b2_platform.sql"]) {
    const r = mdb([dbName], fs.readFileSync(path.join(ROOT, file), "utf8"));
    if (r.status !== 0) throw new Error("Import failed (" + file + "): " + r.stderr);
  }

  const env = {
    ...process.env,
    AA_DB_HOST: "127.0.0.1", AA_DB_PORT: "3306", AA_DB_NAME: dbName,
    AA_DB_USER: "root", AA_DB_PASS: "", AA_ENV: "testing", AA_TIMEZONE: "UTC",
    AA_SESSION_SAVE_PATH: sessionDir, AA_DEV_SHOW_RESET_LINK: "1", AA_MAIL_TRANSPORT: "dev",
  };
  const seed = spawnSync(PHP, ["backend/seed_super_admin.php", "--email=admin@example.com", "--username=admin", "--password=AdminPass123"], {
    cwd: ROOT, env, encoding: "utf8",
  });
  if (seed.status !== 0 || !/Created Super Admin/.test(seed.stdout || "")) {
    throw new Error("Super Admin seeding failed: " + (seed.stdout || "") + (seed.stderr || ""));
  }

  const port = await freePort();
  const base = "http://127.0.0.1:" + port;
  const serverLog = fs.openSync(path.join(tempDir, "php_server.log"), "a");
  const server = spawn(PHP, ["-S", "127.0.0.1:" + port, "-t", ROOT], {
    cwd: ROOT, env, stdio: ["ignore", serverLog, serverLog],
  });

  let chrome = null;
  let cdp = null;
  try {
    let ready = false;
    for (let i = 0; i < 80; i++) {
      try {
        const r = await fetch(base + "/api.php?action=bootstrap");
        const j = await r.json();
        if (r.ok && j.ok) { ready = true; break; }
      } catch { /* not up yet */ }
      await sleep(150);
    }
    if (!ready) throw new Error("PHP server did not become ready");

    chrome = spawn(CHROME, [
      "--headless=new", "--disable-gpu", "--no-first-run", "--no-default-browser-check",
      "--disable-extensions", "--disable-background-networking", "--window-size=1366,900",
      "--user-data-dir=" + profileDir, "--remote-debugging-port=0", "about:blank",
    ], { stdio: "ignore" });

    const portFile = path.join(profileDir, "DevToolsActivePort");
    for (let i = 0; i < 80 && !fs.existsSync(portFile); i++) await sleep(150);
    if (!fs.existsSync(portFile)) throw new Error("Chrome did not expose DevToolsActivePort");
    const [cdpPort] = fs.readFileSync(portFile, "utf8").trim().split(/\r?\n/);
    const newTarget = await fetch("http://127.0.0.1:" + cdpPort + "/json/new?about:blank", { method: "PUT" });
    const target = await newTarget.json();
    cdp = new CDP(target.webSocketDebuggerUrl);
    await cdp.opened;
    await cdp.send("Page.enable");
    await cdp.send("Runtime.enable");
    await cdp.send("Log.enable");

    const evaluate = async (expression) => {
      const r = await cdp.send("Runtime.evaluate", { expression, awaitPromise: true, returnByValue: true });
      if (r.exceptionDetails) {
        const d = r.exceptionDetails;
        throw new Error("page exception: " + ((d.exception && (d.exception.description || d.exception.value)) || d.text));
      }
      return r.result ? r.result.value : undefined;
    };
    const run = (codeStr) => evaluate("(async () => { " + codeStr + " })()");

    const waitFor = async (expression, label, timeoutMs = 12000) => {
      const start = Date.now();
      for (;;) {
        try {
          const v = await evaluate(expression);
          if (v) return v;
        } catch { /* navigation in flight */ }
        if (Date.now() - start > timeoutMs) {
          try {
            const dump = await evaluate("document.body ? document.body.innerText.slice(0, 700) : ''");
            console.log("  [DEBUG] timeout waiting for " + (label || expression) + " :: " + JSON.stringify(dump) + " :: errors=" + JSON.stringify(errors.slice(stepMark)));
          } catch { /* ignore */ }
          throw new Error("Timed out waiting for " + (label || expression));
        }
        await sleep(120);
      }
    };

    const navigate = async (rel) => {
      const loaded = cdp.waitEvent("Page.loadEventFired", 15000);
      await cdp.send("Page.navigate", { url: base + rel });
      await loaded;
      await sleep(300);
    };

    const setField = (id, value) => {
      return run(
        "const el = document.getElementById(" + JSON.stringify(id) + ");" +
        "if (!el) throw new Error('missing field " + id + "');" +
        "el.value = " + JSON.stringify(value) + ";" +
        "el.dispatchEvent(new Event('input', { bubbles: true }));" +
        "el.dispatchEvent(new Event('change', { bubbles: true }));" +
        "return true;"
      );
    };

    /* ------------------------------------------------ 1. login page */
    startStep("login page");
    await navigate("/login.html");
    const boot = await run("return { api: typeof Api !== 'undefined', loaded: Api.loaded(), reachable: Api.reachable(), csrf: !!Api.csrf(), today: Api.today(), noAccountsHidden: document.getElementById('no-accounts').hidden, error: Api.error() };");
    check("Api bootstrap loaded and reachable", boot.api && boot.loaded && boot.reachable, boot);
    check("CSRF token and server date are present", boot.csrf && /^\d{4}-\d{2}-\d{2}$/.test(boot.today), boot);
    check("login page shows accounts exist (empty-state hidden)", boot.noAccountsHidden === true);
    checkNoErrors("login page");

    /* ------------------------------------------- 2. register president */
    startStep("register president");
    await navigate("/register.html");
    await setField("email", "pres@example.com");
    await setField("username", "pres_smoke");
    await setField("password", "PresPass123");
    await setField("confirm", "PresPass123");
    await setField("dob", "1990-05-05");
    const reg = await run(
      "const rd = document.querySelector('input[name=accountType][value=president]');" +
      "if (!rd) throw new Error('no president radio');" +
      "rd.checked = true; rd.dispatchEvent(new Event('change', { bubbles: true }));" +
      "const av = document.querySelector('#avatar-picker .avatar-option');" +
      "if (!av) throw new Error('no avatar option');" +
      "av.click();" +
      "document.getElementById('register-form').requestSubmit();" +
      "return true;"
    );
    await waitFor("location.pathname.endsWith('/apply-community.html') && document.readyState === 'complete' && typeof Store !== 'undefined'", "register redirect to apply-community");
    const regUser = await run("const u = Store.currentUser(); return u ? { email: u.email, username: u.username, accountType: u.accountType, platformRole: u.platformRole } : null;");
    check("registration signs in a President account", reg && regUser && regUser.email === "pres@example.com" && regUser.accountType === "president" && regUser.platformRole === "user", regUser);
    checkNoErrors("register president");

    /* ------------------------------------------ 3. submit application */
    startStep("apply-community");
    await setField("a-name", "Smoke Test Community");
    await setField("a-cat", "Technology");
    await setField("a-desc", "A community used by the automated browser smoke test.");
    await setField("a-purpose", "Smoke test purpose");
    await run("document.getElementById('app-form').requestSubmit(); return true;");
    await waitFor("Communities.myApplications(Store.currentUser().id).some((a) => a.status === 'pending')", "pending application");
    await waitFor("document.getElementById('apply-root').innerText.toLowerCase().includes('pending review')", "pending application render");
    const applyText = await evaluate("document.getElementById('apply-root').innerText");
    check("application appears as Pending review", /Pending review/i.test(applyText) && /Smoke Test Community/i.test(applyText), applyText.slice(0, 300));
    checkNoErrors("apply-community");

    /* ------------------------------------------------ 4. header logout */
    startStep("header logout");
    await run("document.getElementById('logout-btn').click(); return true;");
    await waitFor("location.pathname.endsWith('/index.html') && document.readyState === 'complete' && typeof Store !== 'undefined'", "logout redirect to index");
    const afterLogout = await run("return { user: Store.currentUser(), count: Api.accountCount() };");
    check("header logout clears the session", !afterLogout.user && afterLogout.count >= 2, afterLogout);
    checkNoErrors("header logout");

    /* --------------------------------------------- 5. admin login page */
    startStep("platform admin login");
    await navigate("/platform-admin/login.html");
    const adminBoot = await run("return { loaded: Api.loaded(), reachable: Api.reachable(), base: Api.base };");
    check("admin page loads bootstrap via ../api.php", adminBoot.loaded && adminBoot.reachable && adminBoot.base === "../api.php", adminBoot);
    await setField("identifier", "admin@example.com");
    await setField("password", "AdminPass123");
    await run("document.getElementById('admin-form').requestSubmit(); return true;");
    await waitFor("location.pathname.endsWith('/admin.html') && typeof Platform !== 'undefined'", "admin redirect to admin.html");
    await waitFor("document.getElementById('admin-root').innerText.length > 20", "admin console render");
    const adminState = await run("const o = Platform.overview(); return { user: Store.currentUser() && Store.currentUser().platformRole, communities: o.communities, apps: Communities.applications().length, text: document.getElementById('admin-root').innerText.slice(0, 400) };");
    check("Super Admin signed in at admin console", adminState.user === "super_admin" && adminState.communities === 0 && adminState.apps === 1, adminState);
    checkNoErrors("admin console");

    /* -------------------------------------- 6. approve the application */
    startStep("approve application");
    const approved = await run(
      "const app = Communities.applications().find((a) => a.status === 'pending');" +
      "if (!app) return { ok: false, error: 'no pending application' };" +
      "const r = await Communities.reviewApplication(app.id, true, 'Approved in smoke test');" +
      "return { ok: r.ok, communityId: r.communityId, error: r.error };"
    );
    check("Super Admin approves application into a community", approved.ok && !!approved.communityId, approved);
    await run("await Store.logout(); return true;");
    checkNoErrors("approve application");

    /* ----------------------------------------- 7. president login */
    startStep("president login");
    await navigate("/login.html");
    await setField("identifier", "pres@example.com");
    await setField("password", "PresPass123");
    await run("document.getElementById('login-form').requestSubmit(); return true;");
    await waitFor("location.pathname.endsWith('/dashboard.html') && document.readyState === 'complete' && typeof Store !== 'undefined'", "president login redirect");
    await waitFor("document.body.innerText.toLowerCase().includes('smoke test community')", "dashboard community render");
    const presCtx = await run("const c = Communities.context(Store.currentUser()); return { username: Store.currentUser().username, community: c && c.community.name, role: c && c.membership.role };");
    check("President lands on dashboard with the community context", presCtx.username === "pres_smoke" && presCtx.community === "Smoke Test Community" && presCtx.role === "president", presCtx);
    checkNoErrors("president dashboard");

    /* ------------------------------------------- 8. create data via stores */
    startStep("create community data");
    const setup = await run(
      "const me = Store.currentUser();" +
      "const cid = Communities.context(me).community.id;" +
      "const c1 = await Communities.createCommittee({ communityId: cid, name: 'Operations', description: 'Handles smoke operations.', isHR: false });" +
      "if (!c1.ok) return { step: 'committee1', c1 };" +
      "const c2 = await Communities.createCommittee({ communityId: cid, name: 'People', description: 'HR committee for smoke.', isHR: true });" +
      "if (!c2.ok) return { step: 'committee2', c2 };" +
      "const today = Api.today();" +
      "const addDays = (s, n) => { const d = new Date(s + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); };" +
      "const stages = [];" +
      "let start = addDays(today, -2);" +
      "for (let i = 0; i < 6; i++) { const end = addDays(start, 5); stages.push({ start, end }); start = addDays(end, 3); }" +
      "const s = await Seasons.createSeason({ communityId: cid, name: 'Smoke Season', stages });" +
      "if (!s.ok) return { step: 'season', s };" +
      "const season = Seasons.seasons(cid)[0];" +
      "const activeStage = season.stages.find((g) => g.state === 'active');" +
      "if (!activeStage) return { step: 'activeStage', season };" +
      "const task = await Seasons.createTask({ seasonId: season.id, committeeId: c1.committee.id, stone: activeStage.stone, title: 'Smoke Task', description: 'A task created by the browser smoke test.', dueDate: activeStage.end, assigneeIds: [] });" +
      "if (!task.ok) return { step: 'task', task, activeStage };" +
      "const day = Api.nowLocal().slice(0, 10);" +
      "const ev = await Ops.createEvent({ communityId: cid, committeeIds: [], title: 'Smoke Event', description: 'Event created by smoke test.', location: 'Hall', startsAt: day + 'T10:00', endsAt: day + 'T12:00', capacity: 10 });" +
      "if (!ev.ok) return { step: 'event', ev };" +
      "const ann = await Ops.publish({ communityId: cid, committeeIds: [], title: 'Smoke Announcement', body: 'Announcement created by the browser smoke test.' });" +
      "if (!ann.ok) return { step: 'announcement', ann };" +
      "return { ok: true, cid, committeeId: c1.committee.id, hrId: c2.committee.id, seasonId: season.id, stone: activeStage.stone, taskId: task.task && task.task.id, eventId: ev.event && ev.event.id, announcementId: ann.announcement && ann.announcement.id };"
    );
    check("committees, season, task, event, announcement created via stores", setup.ok === true && setup.taskId && setup.eventId && setup.announcementId, setup);
    checkNoErrors("create community data");

    /* ------------------------------------------- 9. page sweep */
    const pageExpectations = [
      ["/dashboard.html", "Dashboard", ["Smoke Test Community"]],
      ["/explore.html", "Explore communities", ["Smoke Test Community"]],
      ["/communities.html", "Communities", ["Smoke Test Community"]],
      ["/committees.html", "Committees", ["Operations", "People"]],
      ["/members.html", "Members", ["pres_smoke"]],
      ["/seasons.html", "Seasons", ["Smoke Season"]],
      ["/tasks.html", "Tasks", ["Smoke Task"]],
      ["/events.html", "Events", ["Smoke Event"]],
      ["/announcements.html", "Announcements", ["Smoke Announcement"]],
      ["/appointments.html", "Appointments", ["Appointments"]],
      ["/evaluations.html", "Evaluations", ["Member evaluations"]],
      ["/analytics.html", "Analytics", ["My progress", "Community"]],
      ["/manage.html", "Manage community", ["Manage community"]],
      ["/profile.html", "Your profile", ["Your profile", "Change password"]],
      ["/avatar.html", "Choose your hero", ["Choose your hero"]],
      ["/settings.html", "Settings", ["Settings"]],
    ];
    for (const [rel, expectedPath, keywords] of pageExpectations) {
      startStep("page " + rel);
      await navigate(rel);
      await sleep(150);
      const info = await run("return { path: location.pathname, text: document.body.innerText, title: document.title, user: Store.currentUser() && Store.currentUser().username };");
      const pathOk = info.path.endsWith(expectedPath === "Dashboard" ? "/dashboard.html" : rel);
      const missing = keywords.filter((k) => !info.text.toLowerCase().includes(k.toLowerCase()));
      check(rel + " renders its content (" + keywords.join(", ") + ")", pathOk && missing.length === 0 && info.user === "pres_smoke", { path: info.path, missing });
      checkNoErrors("page " + rel);
    }

    /* ------------------------------------------- 10. profile password change */
    /* ------------------------------------------- 9b. stored XSS escaping */
    startStep("stored xss escaping");
    const xssPayload = '<img src=x onerror="window.__xss=1"> & <script>window.__xss=2</script>';
    const xssSaved = await run(
      "const r = await Store.updateUser({ bio: " + JSON.stringify(xssPayload) + " });" +
      "return { ok: r.ok, error: r.error || '' };"
    );
    await navigate("/profile.html");
    await sleep(150);
    const xssRendered = await run(
      "const bio = document.getElementById('p-bio');" +
      "return { fired: window.__xss !== undefined, injectedImg: !!bio.querySelector('img'), injectedScript: !!bio.querySelector('script'), text: bio.textContent };"
    );
    check("stored XSS payload in profile bio renders as plain text", xssSaved.ok && xssRendered.fired === false && xssRendered.injectedImg === false && xssRendered.injectedScript === false && xssRendered.text.includes("<img") && xssRendered.text.includes("<script>"), { xssSaved, xssRendered });
    checkNoErrors("stored xss escaping");

    startStep("profile change password");
    await navigate("/profile.html");
    await setField("current-password", "PresPass123");
    await setField("new-password", "NewPresPass456");
    await setField("confirm-new-password", "NewPresPass456");
    await run("document.getElementById('password-form').requestSubmit(); return true;");
    await waitFor("document.getElementById('new-password').value === '' && !document.getElementById('password-submit').disabled", "password form reset after change");
    const pwToast = await run("const t = document.getElementById('toast'); return { toast: t ? t.textContent : '', cur: document.getElementById('current-password').value, newPw: document.getElementById('new-password').value };");
    check("change-password form completes, shows confirmation and resets", /Password changed/i.test(pwToast.toast) && pwToast.cur === "" && pwToast.newPw === "", pwToast);
    checkNoErrors("profile change password");

    await run("document.getElementById('logout-btn').click(); return true;");
    await waitFor("location.pathname.endsWith('/index.html') && document.readyState === 'complete' && typeof Store !== 'undefined'", "logout after password change");
    await navigate("/login.html");
    await setField("identifier", "pres@example.com");
    await setField("password", "NewPresPass456");
    await run("document.getElementById('login-form').requestSubmit(); return true;");
    await waitFor("location.pathname.endsWith('/dashboard.html') && document.readyState === 'complete' && typeof Store !== 'undefined'", "login with new password");
    check("login with the changed password succeeds", await run("return Store.currentUser() && Store.currentUser().username === 'pres_smoke';"));
    checkNoErrors("login with changed password");
    await run("document.getElementById('logout-btn').click(); return true;");
    await waitFor("location.pathname.endsWith('/index.html') && document.readyState === 'complete' && typeof Store !== 'undefined'", "logout after changed-password login");

    /* ------------------------------------------- 11. forgot/reset password */
    startStep("forgot password");
    await navigate("/forgot-password.html");
    await setField("email", "pres@example.com");
    await run("document.getElementById('request-form').requestSubmit(); return true;");
    await waitFor("!document.getElementById('step-sent').hidden", "forgot-password sent step");
    const sentText = await evaluate("document.getElementById('step-sent').innerText");
    check("forgot-password shows generic sent message", /If an account exists/i.test(sentText) && /sent to it/i.test(sentText), sentText);
    checkNoErrors("forgot password");

    startStep("reset password");
    const linkRes = await run("const r = await Recovery.requestReset('pres@example.com'); return { ok: r.ok, link: r.dev_reset_link || '', transport: r.mail && r.mail.transport, sent: r.mail && r.mail.sent, message: r.message || '' };");
    check("dev mailer reports no email sent and provides a dev reset link", linkRes.ok && linkRes.transport === "dev" && linkRes.sent === false && /token=/.test(linkRes.link), linkRes);
    const token = new URL(linkRes.link).searchParams.get("token");
    await navigate("/forgot-password.html?token=" + encodeURIComponent(token));
    await waitFor("!document.getElementById('step-reset').hidden", "reset form visible for token");
    const previewNote = await evaluate("!!document.getElementById('preview-note')");
    check("reset form opens for a token link with no preview notice", previewNote === false);
    await setField("new-password", "ResetPass789");
    await setField("confirm-password", "ResetPass789");
    await run("document.getElementById('reset-form').requestSubmit(); return true;");
    await waitFor("!document.getElementById('reset-done').hidden", "reset completion message");
    const doneText = await evaluate("document.getElementById('reset-done').innerText");
    check("reset completion confirms the password was updated", /password has been updated/i.test(doneText), doneText);
    checkNoErrors("reset password");

    await navigate("/login.html");
    await setField("identifier", "pres@example.com");
    await setField("password", "ResetPass789");
    await run("document.getElementById('login-form').requestSubmit(); return true;");
    await waitFor("location.pathname.endsWith('/dashboard.html') && document.readyState === 'complete' && typeof Store !== 'undefined'", "login with reset password");
    check("login with the reset password succeeds", await run("return Store.currentUser() && Store.currentUser().username === 'pres_smoke';"));
    checkNoErrors("login with reset password");
  } finally {
    if (cdp) cdp.close();
    if (chrome) { try { chrome.kill(); } catch { /* ignore */ } }
    if (server) { try { server.kill(); } catch { /* ignore */ } }
    await sleep(400);
    try { fs.closeSync(serverLog); } catch { /* ignore */ }
    try { mdb(["-e", "DROP DATABASE IF EXISTS `" + dbName + "`"]); } catch { /* ignore */ }
    try { fs.rmSync(tempDir, { recursive: true, force: true }); } catch { /* ignore */ }
    try {
      if (fs.existsSync(mailDir)) {
        for (const f of fs.readdirSync(mailDir)) {
          const full = path.join(mailDir, f);
          if (!mailBefore.has(full)) fs.rmSync(full, { force: true });
        }
      }
    } catch { /* ignore */ }
  }
}

try {
  await main();
} catch (e) {
  FAIL++;
  FAILS.push("fatal: " + (e && e.stack ? e.stack : String(e)));
  console.log("  [FATAL] " + (e && e.message ? e.message : e));
}

console.log("\n==================================================");
console.log("TOTAL: " + (PASS + FAIL) + "  PASSED: " + PASS + "  FAILED: " + FAIL);
if (FAIL > 0) {
  console.log("FAILED CHECKS:");
  for (const f of FAILS) console.log("  - " + f);
  process.exit(1);
}
process.exit(0);
