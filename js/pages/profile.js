/* Member profile: summary card + edit form + account actions. */
let user = UI.requireAuth();
if (user) {
  UI.init();

  const $ = (id) => document.getElementById(id);
  const form = $("profile-form");
  const usernameInput = $("username");
  const bioInput = $("bio");
  const favSelect = $("favorite");

  AVATARS.forEach((a) => {
    const o = document.createElement("option");
    o.value = a.slug; o.textContent = a.name;
    favSelect.appendChild(o);
  });

  function renderSummary() {
    const a = avatarBySlug(user.avatar);
    const fav = avatarBySlug(user.favoriteHero);

    $("p-avatar").src = a ? avatarSrc(a.slug) : "assets/images/brand/logo-gold.png";
    $("p-avatar").alt = a ? a.name : "";
    $("p-username").textContent = user.username;
    const ctx = UI.ctx();
    const labels = [];
    if (Permissions.isSuper(Communities.actor(user, null))) labels.push("Platform Super Admin");
    if (ctx) labels.push(ctx.pill + " · " + ctx.community.name);
    $("p-role").textContent = labels.join(" | ") || "No community yet";
    const bio = $("p-bio");
    const hasBio = user.bio.trim().length > 0;
    bio.textContent = hasBio ? user.bio : "No bio yet. You can add one below (optional).";
    bio.classList.toggle("is-empty", !hasBio);
    $("p-email").textContent = user.email;
    $("p-dob").textContent = new Date(user.dob + "T00:00:00").toLocaleDateString(I18n.locale(), { day: "numeric", month: "long", year: "numeric" });
    $("p-hero").textContent = a ? a.name : "—";
    $("p-fav").textContent = fav ? fav.name : "Not chosen yet";
    $("p-since").textContent = new Date(user.createdAt).toLocaleDateString(I18n.locale(), { day: "numeric", month: "long", year: "numeric" });

  }

  function fillForm() {
    usernameInput.value = user.username;
    bioInput.value = user.bio;
    favSelect.value = user.favoriteHero;
    $("bio-count").textContent = `${bioInput.value.length}/200`;
  }

  bioInput.addEventListener("input", () => {
    $("bio-count").textContent = `${bioInput.value.length}/200`;
    UI.setError(bioInput, Validate.bio(bioInput.value));
  });
  usernameInput.addEventListener("input", () => UI.setError(usernameInput, ""));

  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    let msg = Validate.username(usernameInput.value);
    if (!msg && Store.usernameTaken(usernameInput.value.trim(), user.id)) msg = "That username is already taken.";
    const okName = UI.setError(usernameInput, msg);
    const okBio = UI.setError(bioInput, Validate.bio(bioInput.value));
    if (!okName) { usernameInput.focus(); return; }
    if (!okBio) { bioInput.focus(); return; }

    const btn = form.querySelector("button[type=submit]");
    if (btn) btn.disabled = true;
    const res = await Store.updateUser({
      username: usernameInput.value.trim(),
      bio: bioInput.value.trim(),
      favoriteHero: favSelect.value,
    });
    if (btn && btn.isConnected) btn.disabled = false;
    if (!res.ok) { UI.toast(res.error); return; }
    user = res.user;
    renderSummary();
    UI.toast("Profile saved!");
  });

  /* ---- change password (server verifies the current password and bumps the session version) ---- */
  const pwForm = $("password-form");
  const curPw = $("current-password"), newPw = $("new-password"), cfPw = $("confirm-new-password");
  newPw.addEventListener("input", () => {
    const r = Validate.passwordRules(newPw.value).rules;
    document.querySelectorAll("#profile-pw-rules li").forEach((li) => li.classList.toggle("ok", !!r[li.dataset.rule]));
    UI.setError(newPw, "");
  });
  [curPw, cfPw].forEach((el) => el.addEventListener("input", () => UI.setError(el, "")));
  pwForm.addEventListener("submit", async (e) => {
    e.preventDefault();
    const r = Validate.passwordRules(newPw.value).rules;
    const mCur = !curPw.value ? "Enter your current password." : "";
    const mNew = !newPw.value ? "Password is required." : newPw.value.length < 8 ? "Password must be at least 8 characters." : !r.case ? "Include both uppercase and lowercase letters." : !r.number ? "Include at least one number." : "";
    const mCf = !cfPw.value ? "Please confirm your new password." : cfPw.value !== newPw.value ? "Passwords do not match." : "";
    const a = UI.setError(curPw, mCur), b = UI.setError(newPw, mNew), c = UI.setError(cfPw, mCf);
    if (!a || !b || !c) { (!a ? curPw : !b ? newPw : cfPw).focus(); return; }
    const btn = $("password-submit");
    btn.disabled = true;
    const res = await Store.changePassword(curPw.value, newPw.value);
    btn.disabled = false;
    if (!res.ok) {
      const map = { currentPassword: curPw, newPassword: newPw };
      if (res.field && map[res.field]) { UI.setError(map[res.field], res.error); map[res.field].focus(); }
      else UI.toast(res.error || "Could not change the password.");
      return;
    }
    pwForm.reset();
    document.querySelectorAll("#profile-pw-rules li").forEach((li) => li.classList.remove("ok"));
    UI.toast("Password changed.");
  });

  // Account actions
  $("logout-2").addEventListener("click", async () => { await Store.logout(); location.href = "index.html"; });

  const dialog = $("delete-dialog");
  const confirmInput = $("del-confirm");
  const okBtn = $("del-ok");
  $("delete-btn").addEventListener("click", () => {
    confirmInput.value = ""; okBtn.disabled = true;
    dialog.showModal();
    confirmInput.focus();
  });
  confirmInput.addEventListener("input", () => { okBtn.disabled = confirmInput.value !== "DELETE"; });
  $("del-cancel").addEventListener("click", () => dialog.close());
  okBtn.addEventListener("click", async () => {
    okBtn.disabled = true;
    const res = await Store.deleteAccount();
    if (!res.ok) { okBtn.disabled = false; dialog.close(); UI.toast(res.error); return; }
    location.href = "index.html";
  });

  renderSummary();
  fillForm();
  if (location.hash === "#edit") usernameInput.focus({ preventScroll: false });
}
