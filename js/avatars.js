/* =====================================================================
   avatars.js — the 24 Marvel characters (cut from the supplied sheet)
   plus a reusable, accessible avatar picker.
   ===================================================================== */
const AVATARS = [
  { slug: "captain-america", name: "Captain America", team: "Avengers" },
  { slug: "iron-man", name: "Iron Man", team: "Avengers" },
  { slug: "thor", name: "Thor", team: "Avengers" },
  { slug: "hulk", name: "Hulk", team: "Avengers" },
  { slug: "black-widow", name: "Black Widow", team: "Avengers" },
  { slug: "hawkeye", name: "Hawkeye", team: "Avengers" },
  { slug: "war-machine", name: "War Machine", team: "Avengers" },
  { slug: "vision", name: "Vision", team: "Avengers" },
  { slug: "ant-man", name: "Ant-Man", team: "Avengers" },
  { slug: "wasp", name: "Wasp", team: "Avengers" },
  { slug: "falcon", name: "Falcon", team: "Avengers" },
  { slug: "black-panther", name: "Black Panther", team: "Avengers" },
  { slug: "spider-man", name: "Spider-Man", team: "Avengers" },
  { slug: "captain-marvel", name: "Captain Marvel", team: "Avengers" },
  { slug: "star-lord", name: "Star-Lord", team: "Guardians" },
  { slug: "gamora", name: "Gamora", team: "Guardians" },
  { slug: "rocket", name: "Rocket", team: "Guardians" },
  { slug: "groot", name: "Groot", team: "Guardians" },
  { slug: "drax", name: "Drax", team: "Guardians" },
  { slug: "yondu", name: "Yondu", team: "Guardians" },
  { slug: "nebula", name: "Nebula", team: "Guardians" },
  { slug: "nick-fury", name: "Nick Fury", team: "Others" },
  { slug: "doctor-strange", name: "Doctor Strange", team: "Others" },
  { slug: "deadpool", name: "Deadpool", team: "Others" },
];

const avatarBySlug = (slug) => AVATARS.find((a) => a.slug === slug) || null;
const avatarSrc = (slug) => `assets/images/avatars/${slug}.png`;

/* Renders a picker into `container`.
   options: { selected, onChange(slug), tall }
   Returns { get(), set(slug) }. */
function createAvatarPicker(container, options) {
  const opts = Object.assign({ selected: "", onChange: () => {}, tall: false }, options);
  let selected = opts.selected;
  let team = "All";

  container.innerHTML = `
    <div class="selected-hero is-empty" data-role="preview" aria-live="polite">
      <img src="assets/images/brand/logo-gold.png" alt="">
      <div><strong data-role="name">No hero chosen yet</strong><span class="muted" data-role="team">Pick a character below</span></div>
    </div>
    <div class="picker-filters" role="group" aria-label="Filter characters by team"></div>
    <div class="avatar-grid${opts.tall ? " is-tall" : ""}" role="radiogroup" aria-label="Choose your Marvel character"></div>`;

  const preview = container.querySelector('[data-role="preview"]');
  const filters = container.querySelector(".picker-filters");
  const grid = container.querySelector(".avatar-grid");

  ["All", "Avengers", "Guardians", "Others"].forEach((t) => {
    const b = document.createElement("button");
    b.type = "button";
    b.className = "chip";
    b.textContent = t;
    b.setAttribute("aria-pressed", String(t === team));
    b.addEventListener("click", () => {
      team = t;
      filters.querySelectorAll(".chip").forEach((c) => c.setAttribute("aria-pressed", String(c === b)));
      draw();
    });
    filters.appendChild(b);
  });

  function drawPreview() {
    const a = avatarBySlug(selected);
    preview.classList.toggle("is-empty", !a);
    preview.querySelector("img").src = a ? avatarSrc(a.slug) : "assets/images/brand/logo-gold.png";
    preview.querySelector('[data-role="name"]').textContent = a ? a.name : "No hero chosen yet";
    preview.querySelector('[data-role="team"]').textContent = a ? a.team : "Pick a character below";
  }

  function draw() {
    grid.innerHTML = "";
    const list = AVATARS.filter((a) => team === "All" || a.team === team);
    list.forEach((a) => {
      const b = document.createElement("button");
      b.type = "button";
      b.className = "avatar-option";
      b.setAttribute("role", "radio");
      b.setAttribute("aria-checked", String(a.slug === selected));
      b.setAttribute("aria-label", a.name);
      b.dataset.slug = a.slug;
      b.innerHTML = `<img src="${avatarSrc(a.slug)}" alt="" loading="lazy"><span>${a.name}</span>`;
      b.addEventListener("click", () => set(a.slug, true));
      grid.appendChild(b);
    });
    drawPreview();
  }

  function set(slug, notify) {
    selected = slug;
    grid.querySelectorAll(".avatar-option").forEach((b) => b.setAttribute("aria-checked", String(b.dataset.slug === slug)));
    drawPreview();
    if (notify) opts.onChange(slug);
  }

  draw();
  return { get: () => selected, set: (s) => set(s, false) };
}
