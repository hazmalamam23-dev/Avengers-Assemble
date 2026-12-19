/* Landing page: header, avatar teaser, and a logged-in-aware call to action. */
UI.init();
if (new URLSearchParams(location.search).get("reset") === "1") UI.toast("Browser data cleared. You are starting clean.");

const teaser = document.getElementById("avatar-teaser");
AVATARS.forEach((a) => {
  const d = document.createElement("div");
  d.innerHTML = `<img src="${avatarSrc(a.slug)}" alt="" loading="lazy">`;
  teaser.appendChild(d);
});

// If the visitor is already logged in, point the buttons to the dashboard.
if (Store.currentUser()) {
  document.getElementById("hero-actions").innerHTML =
    `<a class="btn btn-primary" href="dashboard.html">Go to dashboard ${UI.ICONS.arrow}</a>
     <a class="btn btn-ghost" href="profile.html">My profile</a>`;
  const cta = document.getElementById("cta-bottom");
  cta.href = "dashboard.html";
  cta.textContent = "Open your dashboard";
}
