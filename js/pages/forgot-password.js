/* Forgot password: server-issued single-use reset token (see js/recovery.js).
   There is no separate token-validation route: a ?token= link shows the reset
   form and the token is checked and consumed when the new password is saved.
   Mail delivery in development is a file-based dev mailer (no real email). */
if (!UI.redirectIfLoggedIn()) {
  UI.init();
  const $ = (id) => document.getElementById(id);
  const show = (id) => ["step-request", "step-sent", "step-invalid", "step-reset"].forEach((s) => { $(s).hidden = s !== id; });
  const params = new URLSearchParams(location.search);

  (async () => {
    if (params.get("token")) {
      const v = await Recovery.validateToken(params.get("token"));
      if (v.valid) show("step-reset"); else show("step-invalid");
    }
  })();

  /* Steps 1–2: validate the address, then show ONE generic message (the
     server never reveals whether an account exists). */
  $("request-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const email = $("email");
    const msg = email.value.trim() ? (Recovery.validEmail(email.value) ? "" : "Enter a valid email address.") : "Email is required.";
    if (!UI.setError(email, msg)) { email.focus(); return; }
    const btn = $("submit-btn"); btn.disabled = true;
    const res = await Recovery.requestReset(email.value);
    btn.disabled = false;
    if (res && res.ok === false) { UI.showAlert($("request-form"), res.error); return; }
    show("step-sent");
  });
  $("email").addEventListener("input", () => UI.setError($("email"), ""));

  /* Step 4: password rules + confirmation. The server validates the token and
     returns "This reset link is invalid or has expired." when it is wrong,
     already used or older than one hour. */
  const pw = $("new-password"), cf = $("confirm-password");
  pw.addEventListener("input", () => {
    const r = Validate.passwordRules(pw.value).rules;
    document.querySelectorAll("#pw-rules li").forEach((li) => li.classList.toggle("ok", !!r[li.dataset.rule]));
    UI.setError(pw, "");
  });
  cf.addEventListener("input", () => UI.setError(cf, ""));
  $("reset-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    UI.showAlert($("reset-form"), "");
    const r = Validate.passwordRules(pw.value).rules;
    const m1 = !pw.value ? "Password is required." : pw.value.length < 8 ? "Password must be at least 8 characters." : !r.case ? "Include both uppercase and lowercase letters." : !r.number ? "Include at least one number." : "";
    const m2 = !cf.value ? "Please confirm your password." : cf.value !== pw.value ? "Passwords do not match." : "";
    const a = UI.setError(pw, m1), b = UI.setError(cf, m2);
    if (!a || !b) { (a ? cf : pw).focus(); return; }
    const btn = $("reset-btn"); btn.disabled = true; btn.textContent = "Saving…";
    const res = await Recovery.resetPassword(params.get("token"), pw.value);
    if (res.ok) { $("reset-form").hidden = true; $("reset-done").hidden = false; return; }
    btn.disabled = false; btn.textContent = "Save new password";
    UI.showAlert($("reset-form"), res.error || "This reset link is invalid or has expired.");
  });
}
