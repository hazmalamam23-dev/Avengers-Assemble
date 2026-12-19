/* =====================================================================
   stones.js — the six Infinity Stones.

   A stone is NOT a skill, a task category or a committee. The six stones
   are the six SEQUENTIAL STAGES of a season. Each season gives every
   stone its own start and end date (see seasons-store.js). Whether a
   stone is available is decided ONLY by that schedule and today's date.
   Nothing about a profile, avatar, bio or login streak unlocks a stone.

   Stage order below follows the order of the supplied stones image
   (Power, Space, Reality, Soul, Mind, Time). Change the array to change
   the order; nothing else depends on it.
   ===================================================================== */
const STONES = [
  { id: "power",   name: "Power Stone",   cls: "s-power" },
  { id: "space",   name: "Space Stone",   cls: "s-space" },
  { id: "reality", name: "Reality Stone", cls: "s-reality" },
  { id: "soul",    name: "Soul Stone",    cls: "s-soul" },
  { id: "mind",    name: "Mind Stone",    cls: "s-mind" },
  { id: "time",    name: "Time Stone",    cls: "s-time" },
];

const stoneInfo = (id) => STONES.find((s) => s.id === id) || null;
const stoneImg = (id) => `assets/images/stones/${id}.png`;
