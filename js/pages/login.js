/* Login page */
if (!UI.redirectIfLoggedIn()) {
  UI.init();
  document.getElementById("reset-data").addEventListener("click", () => Kit.resetData());

  const form = document.getElementById("login-form");
  const idInput = document.getElementById("identifier");
  const pwInput = document.getElementById("password");
  const btn = document.getElementById("submit-btn");

  // Honest empty state: no account exists on the server yet.
  document.getElementById("no-accounts").hidden = Store.hasAnyAccount();
  if (new URLSearchParams(location.search).get("expired") === "1") UI.showAlert(form, "Your session ended. Please log in again.");

  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    UI.showAlert(form, "");

    const okId = UI.setError(idInput, idInput.value.trim() ? "" : "Enter your email or username.");
    const okPw = UI.setError(pwInput, pwInput.value ? "" : "Enter your password.");
    if (!okId || !okPw) { (okId ? pwInput : idInput).focus(); return; }

    btn.disabled = true;
    btn.textContent = "Checking…";
    const res = await Store.login(idInput.value, pwInput.value, document.getElementById("remember").checked, "public");
    if (res.ok) {
      location.href = "dashboard.html";
      return;
    }
    btn.disabled = false;
    btn.textContent = "Log in";
    UI.showAlert(form, res.error);
    pwInput.value = "";
    pwInput.focus();
  });

  [idInput, pwInput].forEach((el) => el.addEventListener("input", () => UI.setError(el, "")));
}
