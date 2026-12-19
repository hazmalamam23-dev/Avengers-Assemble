/* =====================================================================
   i18n.js — one central localization engine (English default, Arabic).
   - Dictionaries are registered with I18n.add({...}) from js/i18n-ar.js.
     Keys are the ENGLISH source text. A key containing {0}, {1}... is a
     pattern ("Sent {0}"): captured parts are translated too if known.
   - In Arabic mode the engine translates the DOM once on load and keeps
     translating anything the pages insert later (MutationObserver):
     text nodes, placeholder, aria-label, title and alt.
   - Language switches reload the page (see Prefs.setLang), so nothing
     needs "un-translating".
   - Never translated: storage keys, ids, API field names, user-written
     content cannot be told apart from UI text, so a user value that is
     exactly equal to a dictionary key would be translated (known limit).
   - Mark any element data-no-i18n to skip it.
   
   ===================================================================== */
const I18n = (() => {
  const exact = new Map();
  const patterns = [];
  const isAr = () => document.documentElement.getAttribute("lang") === "ar";
  const esc = (s) => s.replace(/[.*+?^$()|[\]\\]/g, "\\$&");

  function add(map) {
    Object.keys(map).forEach((k) => {
      if (!/\{(\d|n)\}/.test(k)) { exact.set(k, map[k]); return; }
      const parts = k.split(/\{(\d|n)\}/);                  // text, token, text, token, text...
      let src = "^";
      const order = [];                                     // capture-group order of the tokens
      parts.forEach((p, i) => {
        if (i % 2 === 0) { src += esc(p); return; }
        order.push(p);
        src += p === "n" ? "(\\d[\\d,.]*)" : "([\\s\\S]+?)";
      });
      src += "$";
      patterns.push({ re: new RegExp(src), tpl: map[k], len: k.length, order });
      patterns.sort((a, b) => b.len - a.len);                // most specific first
    });
  }

  /* Translate a trimmed string, or return null when unknown. */
  function tr(s, depth) {
    if (exact.has(s)) return exact.get(s);
    if ((depth || 0) > 2) return null;
    /* Composite strings such as "6 members · 2 committees" or
       "Bob — 12 May 2026 — For: Everyone": translate each part. */
    if ((depth || 0) < 1) {
      const seps = [" · ", " — "];
      for (let sIdx = 0; sIdx < seps.length; sIdx++) {
        const sep = seps[sIdx];
        if (s.indexOf(sep) === -1) continue;
        const bits = s.split(sep); let hit = false;
        const outBits = bits.map((b) => { const x = tr(b, 2); if (x) hit = true; return x || b; });
        if (hit) return outBits.join(sep);
      }
    }
    for (let i = 0; i < patterns.length; i++) {
      const p = patterns[i];
      const m = p.re.exec(s);
      if (m) {
        return p.tpl.replace(/\{(\d|n)\}/g, (_, n) => {
          const idx = p.order.indexOf(n) + 1;
          const c = m[idx];
          return tr(c, (depth || 0) + 1) || c;
        });
      }
    }
    return null;
  }

  /* For strings built in JS (dialogs etc.): t("Sent {0}", [date]) */
  function t(s, args) {
    let out = isAr() ? (tr(s) || s) : s;
    if (args) out = out.replace(/\{(\d)\}/g, (_, n) => (args[+n] === undefined ? "" : args[+n]));
    return out;
  }

  const SKIP = { SCRIPT: 1, STYLE: 1, TEXTAREA: 1, CODE: 1, PRE: 1 };
  const ATTRS = ["placeholder", "aria-label", "title", "alt"];

  function textNode(n) {
    const p = n.parentNode;
    if (!p || SKIP[p.nodeName] || (p.closest && p.closest("[data-no-i18n]"))) return;
    const v = n.nodeValue;
    if (!v || !/[A-Za-z]/.test(v)) return;
    const core = v.trim();
    const out = tr(core.replace(/\s+/g, " "));
    if (out && out !== core) n.nodeValue = v.replace(core, out);
  }
  function attrs(el) {
    if (el.closest && el.closest("[data-no-i18n]")) return;
    ATTRS.forEach((a) => {
      const v = el.getAttribute && el.getAttribute(a);
      if (v && /[A-Za-z]/.test(v)) { const out = tr(v.trim()); if (out && out !== v) el.setAttribute(a, out); }
    });
  }
  function walk(root) {
    if (root.nodeType === 3) { textNode(root); return; }
    if (root.nodeType !== 1 && root.nodeType !== 9 && root.nodeType !== 11) return;
    if (root.nodeType === 1) attrs(root);
    const w = document.createTreeWalker(root, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT);
    let n;
    while ((n = w.nextNode())) { if (n.nodeType === 3) textNode(n); else attrs(n); }
  }

  let observer = null;
  function start() {
    if (!isAr() || observer) return;
    observer = new MutationObserver((list) => {
      list.forEach((m) => {
        if (m.type === "childList") m.addedNodes.forEach(walk);
        else if (m.type === "characterData") textNode(m.target);
        else if (m.type === "attributes") attrs(m.target);
      });
    });
    observer.observe(document.documentElement, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ATTRS });
  }
  /* Observer starts at once (head); the full pass waits until the dictionary
     (loaded right after this file) and the whole document exist. */
  const run = () => { try { start(); } catch (e) { /* never break the page */ } };
  const full = () => { try { if (isAr()) walk(document); } catch (e) { /* ignore */ } };
  run();
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", full); else full();

  const locale = () => (isAr() ? "ar-EG-u-nu-latn" : undefined); // Arabic month names, Western digits
  return { add, t, tr, locale, isAr, walk };
})();
