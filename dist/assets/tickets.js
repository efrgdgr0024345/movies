const picker = document.querySelector("[data-screening-picker]");
const element = name => picker.querySelector("[data-" + name + "]");
const { node, day, price, screeningTime } = bookingClient;
const assets = new URL(".", document.currentScript.src);
const query = new URLSearchParams(location.search);
const retry = /^[a-f0-9-]{36}$/.test(query.get("retry")) ? query.get("retry") : null;
const keyOf = date => date.toISOString().slice(0, 10);
const fromKey = key => new Date(key + "T12:00:00Z");
const today = day(Date.now());
const dateLabel = new Intl.DateTimeFormat("en-AU", {
  timeZone: "UTC", weekday: "long", day: "numeric", month: "long",
});
const monthLabel = new Intl.DateTimeFormat("en-AU", { timeZone: "UTC", month: "long", year: "numeric" });
const areas = { city: "Perth City", south: "South Perth", victoria: "Victoria Park", north: "Mount Lawley" };
const ticketTypes = ["adult", "child", "concession"];
const demoFilms = [
  { name: "Stories from Country", detail: "Australia · Documentary", image: "first-nations-screening.webp", link: "first-nations-stories" },
  { name: "After the Monsoon", detail: "India · Romantic comedy", image: "film-india.webp", link: "indian-cinema" },
  { name: "Lanterns at Dusk", detail: "Vietnam · Family", image: "film-vietnam.webp" },
  { name: "Sunday on the Coast", detail: "Italy · Drama", image: "film-italy.webp", link: "italian-cinema" },
];

function plusDays(key, offset) {
  const date = fromKey(key);
  date.setUTCDate(date.getUTCDate() + offset);
  return keyOf(date);
}

const nextSaturday = plusDays(today, (6 - fromKey(today).getUTCDay() + 7) % 7 || 7);
const demoVenues = [
  { venue: "Langley Park", area: "city" },
  { venue: "Sir James Mitchell Park", area: "south" },
  { venue: "GO Edwards Park", area: "victoria" },
  { venue: "Banks Reserve", area: "north" },
];
const demo = [
  [2, 3, today, "18:45"],
  [0, 0, nextSaturday, "18:30"],
  [1, 1, nextSaturday, "19:00"],
  [0, 2, plusDays(nextSaturday, 1), "18:30"],
  [2, 0, plusDays(nextSaturday, 1), "19:00"],
  [1, 2, plusDays(nextSaturday, 7), "18:30"],
  [3, 1, plusDays(nextSaturday, 7), "19:00"],
  [3, 3, plusDays(nextSaturday, 8), "18:45"],
].map(([film, venue, date, time], index) => ({
  id: "demo-" + index,
  film: demoFilms[film].name,
  ...demoVenues[venue],
  date,
  startsAt: Date.parse(date + "T" + time + ":00+08:00") / 1000,
  prices: { adult: 1800, child: 1000, concession: 1200 },
  remaining: 12,
}));

let live = [];
let guest;
let demoMode = true;
let browse = demo;
let filters = new Map();
let month = today.slice(0, 7);
let selected;
let pending = false;
let checkoutRequest;
const checkout = element("checkout-form");

function matches(session, choices) {
  return [...choices].every(([type, value]) => session[type] === value);
}

function compatible(except) {
  const choices = [...filters].filter(([type]) => type !== except);
  return browse.filter(session => matches(session, choices));
}

function changeFilter(type, value, toggle = true) {
  if (pending) return;
  const old = filters.get(type);
  filters.delete(type);
  if (toggle && old === value) {
    render();
    return;
  }
  // Keep the latest choice, then keep earlier choices that still have a matching screening.
  const next = new Map([[type, value]]);
  for (const [other, choice] of filters) {
    next.set(other, choice);
    if (!browse.some(session => matches(session, next))) next.delete(other);
  }
  filters = next;
  const matching = compatible();
  if (type === "date") {
    month = value.slice(0, 7);
  } else if (matching.length && !matching.some(session => session.date.startsWith(month))) {
    month = matching[0].date.slice(0, 7);
  }
  render();
}

function filterButton(className, label, type, value) {
  const button = node("button", className || "", label);
  button.type = "button";
  button.dataset.filter = type;
  button.dataset.value = value;
  button.setAttribute("aria-pressed", String(filters.get(type) === value));
  button.addEventListener("click", () => changeFilter(type, value));
  return button;
}

function displayOptions(container, items, available, makeOption, otherLabel) {
  const primary = items.filter(item => available.has(item));
  container.replaceChildren(...primary.map(makeOption));
  const other = items.filter(item => !available.has(item));
  if (!primary.length) container.append(node("p", "empty-state", "No matches with these filters."));
  if (!other.length) return;
  const disclosure = node("details", "other-options");
  disclosure.append(node("summary", "", otherLabel + " (" + other.length + ")"));
  const list = node("div", "other-options-list");
  list.append(...other.map(makeOption));
  disclosure.append(list);
  container.append(disclosure);
}

function renderFilms() {
  const films = [...new Set(browse.map(session => session.film))];
  const available = new Set(compatible("film").map(session => session.film));
  displayOptions(element("film-options"), films, available, film => {
    const button = filterButton("film-option", undefined, "film", film);
    const detail = demoMode && demoFilms.find(item => item.name === film);
    if (detail) {
      const still = node("img", "film-thumb");
      still.src = new URL(detail.image, assets);
      still.alt = "";
      still.width = 96;
      still.height = 60;
      still.loading = "lazy";
      button.append(still);
    }
    const label = node("span", "option-label");
    label.append(node("strong", "", film));
    if (detail) label.append(node("small", "", detail.detail));
    button.append(label);
    return button;
  }, "Other films");
}

function moveMonth(offset) {
  const first = fromKey(month + "-01");
  first.setUTCMonth(first.getUTCMonth() + offset);
  month = keyOf(first).slice(0, 7);
  renderCalendar();
}

function renderCalendar() {
  const first = fromKey(month + "-01");
  const offset = (first.getUTCDay() + 6) % 7;
  const last = new Date(first);
  last.setUTCMonth(last.getUTCMonth() + 1, 0);
  element("calendar-month").textContent = monthLabel.format(first);
  const dates = new Set(browse.map(session => session.date));
  const available = new Set(compatible("date").map(session => session.date));
  const cells = [];
  for (let gap = 0; gap < offset; gap++) cells.push(node("span"));
  for (let number = 1; number <= last.getUTCDate(); number++) {
    const key = month + "-" + String(number).padStart(2, "0");
    const hasScreening = dates.has(key);
    const isSelected = filters.get("date") === key;
    const cell = hasScreening || isSelected
      ? filterButton("calendar-date", String(number), "date", key)
      : node("span", "calendar-date", String(number));
    if (key === today) {
      cell.setAttribute("aria-current", "date");
      cell.classList.add("is-today");
      cell.append(node("span", "visually-hidden", ", today"));
    }
    if (hasScreening) {
      cell.classList.add("has-screening");
      if (available.has(key)) cell.classList.add("is-compatible");
    }
    if (cell.tagName === "BUTTON") {
      const description = [dateLabel.format(fromKey(key))];
      if (key === today) description.push("today");
      if (hasScreening) description.push(available.has(key) ? "matching screenings" : "other screenings");
      cell.setAttribute("aria-label", description.join(", "));
    }
    cells.push(cell);
  }
  element("calendar-dates").replaceChildren(...cells);
}

function renderVenues() {
  const venues = new Map(browse.map(session => [session.venue, session.area]));
  const available = new Set(compatible("venue").map(session => session.venue));
  const options = element("venue-options");
  displayOptions(options, [...venues.keys()], available, venue => {
    const button = filterButton("venue-option", undefined, "venue", venue);
    const label = node("span", "option-label");
    label.append(node("strong", "", venue), node("small", "", areas[venues.get(venue)]));
    button.append(label);
    return button;
  }, "Other venues");

  const pins = element("map-pins");
  pins.replaceChildren();
  for (const [area, label] of Object.entries(areas)) {
    const local = [...available].filter(venue => venues.get(venue) === area);
    if (!local.length) continue;
    const pin = local.length === 1
      ? filterButton("venue-pin", label, "venue", local[0])
      : node("button", "venue-pin", label + " · " + local.length);
    pin.type = "button";
    pin.dataset.area = area;
    if (local.length === 1) {
      pin.setAttribute("aria-label", local[0] + ", " + label);
    } else {
      pin.addEventListener("click", () => {
        const optionsInArea = [...options.querySelectorAll("button")].filter(button => local.includes(button.dataset.value));
        optionsInArea[0]?.focus();
      });
    }
    pins.append(pin);
  }
  pins.parentElement.hidden = pins.childElementCount === 0;
}

function renderChips() {
  element("filter-chips").replaceChildren(...[...filters].map(([type, value]) => {
    const label = type === "date" ? dateLabel.format(fromKey(value)) : value;
    const button = filterButton("filter-chip", label, type, value);
    button.append(node("span", "", "×"));
    button.lastChild.setAttribute("aria-hidden", "true");
    button.setAttribute("aria-label", "Clear " + label);
    button.removeAttribute("aria-pressed");
    return button;
  }));
  element("clear-filters").hidden = filters.size === 0;
}

function renderResults() {
  const results = compatible();
  const summary = results.length === 1 ? "1 screening" : results.length + " screenings";
  element("filter-status").textContent = results.length ? summary : "No screenings match. Try another date, film or venue.";
  const cards = results.map(session => {
    const card = node("article", "screening-result");
    const info = node("div");
    const label = screeningTime(session.startsAt) + " · " + session.venue;
    info.append(node("h4", "", session.film), node("p", "", label));
    if (!demoMode && session.remaining > 0 && session.remaining <= 12) {
      info.append(node("small", "", session.remaining + " seats left"));
    }
    const button = node("button", "result-button", session.remaining ? "Select screening" : "Sold out");
    button.type = "button";
    button.disabled = session.remaining === 0;
    button.dataset.screeningId = session.id;
    button.setAttribute("aria-pressed", String(selected?.id === session.id));
    button.setAttribute("aria-label", (session.remaining ? "Select " : "Sold out, ") + session.film + ", " + label);
    button.addEventListener("click", () => {
      if (pending) return;
      selectScreening(session);
      renderResults();
      element("selection-heading").focus();
      checkout.scrollIntoView({ block: "nearest" });
    });
    card.append(info, button);
    return card;
  });
  element("screening-results").replaceChildren(...cards);
}

function selectScreening(session) {
  selected = session;
  checkoutRequest = undefined;
  checkout.hidden = !session;
  if (!session) return;
  checkout.reset();
  element("checkout-status").textContent = "";
  element("selected-screening").textContent = session.film + " · " + screeningTime(session.startsAt) + " · " + session.venue;
  for (const type of ticketTypes) {
    checkout.querySelector('[data-price="' + type + '"]').textContent = price(session.prices[type]);
    checkout.elements[type].max = Math.min(12, session.remaining);
  }
  updateTotal();
}

function render() {
  const focused = document.activeElement;
  const type = focused.dataset.filter;
  const value = focused.dataset.value;
  if (selected && !matches(selected, filters)) selectScreening(undefined);
  renderChips();
  renderFilms();
  renderCalendar();
  renderVenues();
  renderResults();
  if (type && !focused.isConnected) {
    const replacement = [...picker.querySelectorAll("button[data-filter]")].find(button =>
      button.dataset.filter === type && button.dataset.value === value && button.classList[0] === focused.classList[0]
      && !button.closest("details:not([open])"));
    const group = type === "film" ? "film-options" : type === "date" ? "calendar-dates" : "venue-options";
    const fallback = element(group).querySelector("button, summary") || element("next-saturday");
    (replacement || fallback).focus({ preventScroll: true });
  }
}

function amounts() {
  const counts = Object.fromEntries(ticketTypes.map(type => [type, Number(checkout.elements[type].value)]));
  const group = Object.values(counts).reduce((total, count) => total + count, 0);
  const total = ticketTypes.reduce((sum, type) => sum + counts[type] * selected.prices[type], 0);
  return { counts, group, total };
}

function updateTotal() {
  const { group, total } = amounts();
  const over = group > Math.min(12, selected.remaining);
  const submit = element("booking-submit");
  element("checkout-total").value = price(total);
  submit.textContent = demoMode ? "Preview entry pass" : guest?.member ? "Pay securely" : "Continue with my phone";
  submit.disabled = pending || group < 1 || over || (!demoMode && !guest?.checkoutReady);
  const status = element("checkout-status");
  status.textContent = over
    ? "Choose up to " + Math.min(12, selected.remaining) + " tickets for this screening."
    : !demoMode && !guest?.checkoutReady ? "Online ticket sales will open when payment and SMS are connected." : "";
}

checkout.addEventListener("input", () => {
  checkoutRequest = undefined;
  updateTotal();
});
checkout.addEventListener("click", event => {
  const step = event.target.closest("[data-quantity-step]");
  if (!step || pending) return;
  const input = checkout.elements[step.dataset.quantityStep];
  if (step.dataset.direction === "up") input.stepUp(); else input.stepDown();
  input.dispatchEvent(new Event("input", { bubbles: true }));
});

function continueByPhone(counts) {
  const returnTo = new URLSearchParams({ next: "tickets", screening: selected.id, ...counts });
  location.assign("../portal/?" + returnTo);
}

checkout.addEventListener("submit", async event => {
  event.preventDefault();
  if (!selected || pending || element("booking-submit").disabled) return;
  const { counts, group, total } = amounts();
  if (demoMode) {
    element("preview-details").textContent = group + (group === 1 ? " guest" : " guests") + " · " + price(total) + " · " + selected.film;
    element("preview-dialog").showModal();
    return;
  }
  if (!guest.member) {
    continueByPhone(counts);
    return;
  }
  checkoutRequest ||= crypto.randomUUID();
  pending = true;
  updateTotal();
  element("checkout-status").textContent = "Opening secure checkout…";
  try {
    const result = await bookingClient.request({ action: "checkout", request: checkoutRequest, screening: selected.id, ...counts });
    location.assign(result.checkoutUrl);
  } catch (error) {
    pending = false;
    if (error.status === 401) {
      continueByPhone(counts);
      return;
    }
    if (error.status === 409) checkoutRequest = undefined;
    updateTotal();
    element("checkout-status").textContent = error.message;
  }
});

function openMode(useDemo) {
  if (pending) return;
  demoMode = useDemo;
  browse = useDemo ? demo : live;
  filters.clear();
  selectScreening(undefined);
  month = today.slice(0, 7);
  const link = query.get("screening");
  const screening = !useDemo && browse.find(session => session.id === link);
  const sample = useDemo && demoFilms.find(film => film.link === link);
  if (screening) {
    filters.set("film", screening.film);
    filters.set("date", screening.date);
    filters.set("venue", screening.venue);
    month = screening.date.slice(0, 7);
    if (screening.remaining) {
      selectScreening(screening);
      if (ticketTypes.every(type => /^\d{1,2}$/.test(query.get(type)))) {
        for (const type of ticketTypes) checkout.elements[type].value = query.get(type);
        const { group } = amounts();
        if (!checkout.checkValidity() || group < 1 || group > Math.min(12, screening.remaining)) {
          checkout.reset();
        } else if (retry) {
          checkoutRequest = retry;
        }
        updateTotal();
      }
    }
  } else if (sample) {
    filters.set("film", sample.name);
    month = compatible()[0].date.slice(0, 7);
  }
  element("picker-mode").textContent = demoMode
    ? "Sample films, dates and places for trying the booking tools."
    : "Choose a film, date or venue to find a bookable screening.";
  const switcher = element("mode-switch");
  switcher.hidden = live.length === 0;
  switcher.textContent = demoMode ? "See bookable screenings" : "Try the demo";
  render();
}

element("mode-switch").addEventListener("click", () => openMode(!demoMode));
element("today-label").textContent = "Today is " + dateLabel.format(fromKey(today)) + ".";
element("next-saturday").addEventListener("click", () => changeFilter("date", nextSaturday, false));
for (const arrow of picker.querySelectorAll("[data-shift-month]")) {
  arrow.addEventListener("click", () => moveMonth(Number(arrow.dataset.shiftMonth)));
}
element("clear-filters").addEventListener("click", () => {
  if (pending) return;
  filters.clear();
  month = today.slice(0, 7);
  selectScreening(undefined);
  render();
  element("film-options").querySelector("button")?.focus({ preventScroll: true });
});

openMode(true);
bookingClient.request(undefined, retry ? { retry } : {}).then(state => {
  guest = state;
  live = state.screenings.map(session => ({ ...session, date: day(session.startsAt * 1000) }));
  if (live.length) {
    if (filters.size || selected) {
      element("mode-switch").hidden = false;
      element("mode-switch").textContent = "See bookable screenings";
    } else {
      openMode(false);
    }
  }
}).catch(() => {
  // The static preview runs without the cPanel booking service.
});
