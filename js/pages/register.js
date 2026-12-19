/* Registration page: validation, password strength, avatar picker, submit. */
if (!UI.redirectIfLoggedIn()) {
  UI.init();

  const form = document.getElementById("register-form");
  const f = {
    email: document.getElementById("email"),
    username: document.getElementById("username"),
    password: document.getElementById("password"),
    confirm: document.getElementById("confirm"),
    dob: document.getElementById("dob"),
  };
  const avatarError = document.getElementById("avatar-error");
  const btn = document.getElementById("submit-btn");

  // Date of birth cannot be in the future.
  const t = new Date();
  f.dob.max = `${t.getFullYear()}-${String(t.getMonth() + 1).padStart(2, "0")}-${String(t.getDate()).padStart(2, "0")}`;

  const picker = createAvatarPicker(document.getElementById("avatar-picker"), {
    onChange: () => { avatarError.textContent = ""; },
  });

  /* ---- one validation function per field ---- */
  const checks = {
    email: () => UI.setError(f.email, Validate.email(f.email.value)),
    username: () => UI.setError(f.username, Validate.username(f.username.value)),
    password: () => UI.setError(f.password, Validate.password(f.password.value)),
    confirm: () => UI.setError(f.confirm, Validate.confirm(f.confirm.value, f.password.value)),
    dob: () => UI.setError(f.dob, Validate.dob(f.dob.value)),
  };
  function checkAvatar() {
    const msg = Validate.avatar(picker.get());
    avatarError.textContent = msg;
    return !msg;
  }

  // Validate a field when the user leaves it, then re-check live while they fix it.
  Object.keys(checks).forEach((name) => {
    const el = f[name];
    el.addEventListener("blur", () => { if (el.value !== "" || el.dataset.touched) checks[name](); });
    el.addEventListener("input", () => {
      el.dataset.touched = "1";
      if (el.classList.contains("is-invalid") || el.classList.contains("is-valid")) checks[name]();
    });
  });
  f.dob.addEventListener("change", checks.dob);

  /* ---- password strength meter ---- */
  const strength = document.getElementById("strength");
  const strengthLabel = document.getElementById("strength-label");
  const LABELS = ["—", "Weak", "Fair", "Good", "Strong"];
  f.password.addEventListener("input", () => {
    const { rules, score } = Validate.passwordRules(f.password.value);
    strength.dataset.score = f.password.value ? score : 0;
    strengthLabel.textContent = "Strength: " + (f.password.value ? LABELS[score] : "—");
    document.querySelectorAll("#pw-rules li").forEach((li) => li.classList.toggle("ok", !!rules[li.dataset.rule]));
    if (f.confirm.value) checks.confirm();
  });

  /* ---- submit ---- */
  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    UI.showAlert(form, "");

    // Run every check (no short-circuit) so all errors show at once.
    const results = Object.keys(checks).map((k) => ({ k, ok: checks[k]() }));
    const avatarOk = checkAvatar();
    const firstBad = results.find((r) => !r.ok);
    if (firstBad) { f[firstBad.k].focus(); return; }
    if (!avatarOk) { document.getElementById("avatar-field").scrollIntoView({ behavior: "smooth", block: "center" }); return; }

    btn.disabled = true;
    btn.textContent = "Assembling…";
    const res = await Store.register({
      email: f.email.value,
      username: f.username.value,
      password: f.password.value,
      dob: f.dob.value,
      avatar: picker.get(),
      accountType: (form.querySelector('input[name="accountType"]:checked') || {}).value || "member",
    });

    if (!res.ok) {
      btn.disabled = false;
      btn.textContent = "Join the Avengers";
      if (res.field && f[res.field]) { UI.setError(f[res.field], res.error); f[res.field].focus(); }
      else UI.showAlert(form, res.error);
      return;
    }
    location.href = res.user.accountType === "president" ? "apply-community.html" : "explore.html";
  });
}
