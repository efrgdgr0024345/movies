function setUpFilmStills(assetDirectory) {
  const screens = [...document.querySelectorAll(".projection")];
  const toggles = [...document.querySelectorAll(".projection-toggle")];
  const reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)");
  const stills = [
    null, // The opening frame is part of the hero artwork.
    "film-lebanon.webp",
    "film-india.webp",
    "film-vietnam.webp",
    "film-italy.webp",
    "film-samoa.webp",
    "film-ethiopia.webp",
  ];
  const holdTime = 5000;
  const fadeTime = 700;

  let paused = reducedMotion.matches;
  let current = 0;
  let visible = [];
  let timer;
  let generation = 0;

  function schedule() {
    clearTimeout(timer);
    const scheduled = ++generation;
    if (!paused && !document.hidden) {
      timer = setTimeout(() => showNext(scheduled), holdTime);
    }
  }

  async function showNext(scheduled) {
    const next = (current + 1) % stills.length;
    const file = stills[next];
    let incoming;
    if (file) {
      incoming = new Image();
      incoming.alt = "";
      incoming.className = "projection-frame";
      incoming.src = new URL(file, assetDirectory);
      try {
        await incoming.decode();
      } catch {
        if (scheduled === generation) {
          current = next;
          schedule();
        }
        return;
      }
    }

    if (scheduled !== generation) return;
    current = next;

    const frames = incoming ? screens.map(screen => {
      const frame = incoming.cloneNode();
      screen.append(frame);
      return frame;
    }) : [];
    requestAnimationFrame(() => {
      requestAnimationFrame(() => frames.forEach(frame => frame.classList.add("is-visible")));
    });
    for (const outgoing of visible) {
      outgoing.classList.remove("is-visible");
      setTimeout(() => outgoing.remove(), fadeTime);
    }
    visible = frames;
    schedule();
  }

  function setPaused(value) {
    paused = value;
    for (const toggle of toggles) {
      toggle.textContent = paused ? "Play film stills" : "Pause film stills";
    }
    schedule();
  }

  for (const toggle of toggles) {
    toggle.hidden = false;
    toggle.addEventListener("click", () => setPaused(!paused));
  }
  reducedMotion.addEventListener("change", (event) => setPaused(event.matches));
  document.addEventListener("visibilitychange", schedule);
  setPaused(paused);
}

if (CSS.supports("aspect-ratio", "1")) {
  setUpFilmStills(new URL(".", document.currentScript.src));
}
