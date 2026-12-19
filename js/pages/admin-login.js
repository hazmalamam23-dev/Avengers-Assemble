/* Platform Administrator login (separate from the member login).
   Only an account whose platform role is Super Admin can sign in here.
   The server checks the role and returns the admin session; Super Admin
   accounts are created with the PHP seeder (backend/seed_super_admin.php)
   or promoted by another Super Admin. */
(() => {
  const fp = document.createElement("div"); fp.className = "floating-prefs"; fp.innerHTML = Prefs.controlsHtml(); document.body.appendChild(fp); Prefs.bindControls(document);
  const existing = Store.currentUser();
  if (existing && existing.platformRole === "super_admin") { location.replace("../admin.html"); return; }

  const form = document.getElementById("admin-form");
  const idInput = document.getElementById("identifier");
  const pwInput = document.getElementById("password");
  const btn = document.getElementById("submit-btn");
  if (new URLSearchParams(location.search).get("expired") === "1") UI.showAlert(form, "Your administrator session ended. Please sign in again.");

  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    UI.showAlert(form, "");
    const okId = UI.setError(idInput, idInput.value.trim() ? "" : "Enter your administrator email.");
    const okPw = UI.setError(pwInput, pwInput.value ? "" : "Enter your password.");
    if (!okId || !okPw) { (okId ? pwInput : idInput).focus(); return; }
    btn.disabled = true; btn.textContent = "Verifying…";
    const res = await Store.login(idInput.value, pwInput.value, false, "admin");
    if (res.ok) { location.href = "../admin.html"; return; }
    btn.disabled = false; btn.textContent = "Sign in";
    UI.showAlert(form, res.error);
    pwInput.value = ""; pwInput.focus();
  });
  [idInput, pwInput].forEach((el) => el.addEventListener("input", () => UI.setError(el, "")));
})();
