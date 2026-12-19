/* Avatar selection page (logged-in members change their hero here). */
const user = UI.requireAuth();
if (user) {
  UI.init();

  const saveBtn = document.getElementById("save-btn");
  const note = document.getElementById("save-note");

  const picker = createAvatarPicker(document.getElementById("avatar-picker"), {
    selected: user.avatar,
    tall: true,
    onChange: (slug) => {
      const changed = slug !== user.avatar;
      saveBtn.disabled = !changed;
      note.textContent = changed ? `Selected: ${avatarBySlug(slug).name}` : "No changes yet.";
    },
  });

  saveBtn.addEventListener("click", async () => {
    saveBtn.disabled = true;
    const res = await Store.updateUser({ avatar: picker.get() });
    if (!res.ok) { saveBtn.disabled = false; UI.toast(res.error); return; }
    UI.toast("Avatar saved!");
    setTimeout(() => { location.href = "profile.html"; }, 700);
  });
}
