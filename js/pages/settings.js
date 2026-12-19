/* Settings: language, appearance, account shortcuts, data reset. */
const user = UI.requireAuth();
if (user) {
  UI.init();
  const root = document.getElementById("settings-root");
  const esc = Kit.esc;
  const lang = Prefs.lang(), theme = Prefs.theme();

  const choice = (name, value, label, hint, checked, extra) => `
    <label class="type-choice"><input type="radio" name="${name}" value="${value}"${checked ? " checked" : ""}>
      <span><strong${extra || ""}>${label}</strong>${hint ? `<small>${hint}</small>` : ""}</span></label>`;

  root.innerHTML = `<div class="stack">
    <section class="card setting-group" aria-labelledby="set-lang">
      <div class="card-head"><h2 id="set-lang">Language</h2></div>
      <p class="muted">The whole site switches language and reading direction.</p>
      <fieldset class="field" style="border:0;padding:0;margin:0"><legend class="sr-only">Language</legend>
        <div class="choice-row">
          ${choice("lang", "en", "English", "", lang === "en", ' data-no-i18n')}
          ${choice("lang", "ar", "العربية", "", lang === "ar", ' data-no-i18n')}
        </div></fieldset>
    </section>

    <section class="card setting-group" aria-labelledby="set-theme">
      <div class="card-head"><h2 id="set-theme">Appearance</h2></div>
      <p class="muted">System follows your device setting.</p>
      <fieldset class="field" style="border:0;padding:0;margin:0"><legend class="sr-only">Appearance</legend>
        <div class="choice-row">
          ${choice("theme", "light", "Light", "", theme === "light")}
          ${choice("theme", "dark", "Dark", "", theme === "dark")}
          ${choice("theme", "system", "System", "", theme === "system")}
        </div></fieldset>
    </section>

    <section class="card setting-group" aria-labelledby="set-acc">
      <div class="card-head"><h2 id="set-acc">Account</h2><a class="btn btn-outline btn-sm" href="profile.html">Edit profile</a></div>
      <p><strong data-no-i18n>${esc(user.username)}</strong><br><span class="muted" data-no-i18n>${esc(user.email)}</span></p>
      <p class="muted">Accounts, communities and records are stored on the server.</p>
    </section>

    <section class="card setting-group danger-zone" aria-labelledby="set-data">
      <div class="card-head"><h2 id="set-data">Application data</h2></div>
      <p class="muted">This clears Avengers Assemble's leftover local keys in this browser (older saved data and the remembered active community). Your language and appearance choices are kept. Your account, communities and records are stored on the server and are NOT deleted. Other websites are not touched.</p>
      <div><button type="button" class="btn btn-danger btn-sm" id="reset-data">Clear browser data</button></div>
    </section>
  </div>`;

  root.addEventListener("change", (e) => {
    if (e.target.name === "theme") { Prefs.setTheme(e.target.value); UI.toast("Settings saved."); }
    if (e.target.name === "lang") Prefs.setLang(e.target.value);
  });
  document.getElementById("reset-data").addEventListener("click", () => Kit.resetData());
}
