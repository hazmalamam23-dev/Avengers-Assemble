/* =====================================================================
   prefs.js — theme (dark / light / system) and language (en / ar).
   Loaded in <head> on every page so the right theme, language and text
   direction are set BEFORE the page paints (no flash).

   Stored under aa_pref_* keys in this browser/device. Data reset
   (Store.resetAll) keeps these two preferences; they are display settings,
   not application data.
   ===================================================================== */
const Prefs = (() => {
  const THEME_KEY = "aa_pref_theme";   // "dark" | "light" | "system"
  const LANG_KEY = "aa_pref_lang";     // "en" | "ar"
  const THEMES = ["dark", "light", "system"];
  const LANGS = ["en", "ar"];
  const media = window.matchMedia ? window.matchMedia("(prefers-color-scheme: light)") : null;

  const read = (k) => { try { return localStorage.getItem(k); } catch (e) { return null; } };
  const write = (k, v) => { try { localStorage.setItem(k, v); return true; } catch (e) { return false; } };

  const theme = () => { const t = read(THEME_KEY); return THEMES.includes(t) ? t : "system"; };
  const resolved = () => { const t = theme(); return t === "system" ? (media && media.matches ? "light" : "dark") : t; };
  const lang = () => { const l = read(LANG_KEY); return LANGS.includes(l) ? l : "en"; };

  function applyTheme() {
    const root = document.documentElement;
    root.setAttribute("data-theme", resolved());
    root.setAttribute("data-theme-pref", theme());
    root.style.colorScheme = resolved();
  }
  function applyLang() {
    const root = document.documentElement;
    root.setAttribute("lang", lang());
    root.setAttribute("dir", lang() === "ar" ? "rtl" : "ltr");
  }
  function setTheme(t) {
    if (!THEMES.includes(t)) return false;
    write(THEME_KEY, t); applyTheme();
    document.dispatchEvent(new CustomEvent("aa-theme", { detail: resolved() }));
    return true;
  }
  /* Language changes reload the page: every string is translated once, on load. */
  function setLang(l, reload) {
    if (!LANGS.includes(l)) return false;
    write(LANG_KEY, l);
    if (reload !== false) location.reload(); else applyLang();
    return true;
  }
  /* Header button: dark <-> light (an explicit choice replaces "system"). */
  const toggleTheme = () => setTheme(resolved() === "dark" ? "light" : "dark");

  if (media && media.addEventListener) media.addEventListener("change", () => { if (theme() === "system") applyTheme(); });
  applyTheme(); applyLang();

  /* Header / floating controls: theme toggle + language switch. */
  const SUN = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>';
  const MOON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>';
  function controlsHtml() {
    const dark = resolved() === "dark";
    return `<div class="prefs" data-prefs>
      <button type="button" class="pref-btn" data-pref="theme" aria-label="${dark ? "Switch to light mode" : "Switch to dark mode"}" title="${dark ? "Switch to light mode" : "Switch to dark mode"}">${dark ? SUN : MOON}</button>
      <button type="button" class="pref-btn" data-pref="lang" lang="${lang() === "ar" ? "en" : "ar"}" aria-label="${lang() === "ar" ? "Switch language to English" : "Switch language to Arabic"}">${lang() === "ar" ? "EN" : "عربي"}</button>
    </div>`;
  }
  function bindControls(root) {
    root.querySelectorAll("[data-prefs]").forEach((box) => {
      box.addEventListener("click", (e) => {
        const b = e.target.closest("[data-pref]"); if (!b) return;
        if (b.dataset.pref === "theme") {
          toggleTheme();
          const nb = document.createElement("div"); nb.innerHTML = controlsHtml();
          box.replaceWith(nb.firstElementChild); bindControls(document);
        } else setLang(lang() === "ar" ? "en" : "ar");
      });
    });
  }

  return { controlsHtml, bindControls, theme, resolved, lang, setTheme, setLang, toggleTheme, THEMES, LANGS, THEME_KEY, LANG_KEY, isRTL: () => lang() === "ar" };
})();
