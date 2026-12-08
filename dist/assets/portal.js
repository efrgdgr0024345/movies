const entry = document.querySelector("[data-guest-entry]");
const guestForm = document.querySelector("[data-guest-form]");
const signupFields = document.querySelector("[data-signup-fields]");
const codeForm = document.querySelector("[data-code-form]");
const dashboard = document.querySelector("[data-dashboard]");
const profileForm = document.querySelector("[data-profile-form]");
const portalStatus = document.querySelector("[data-portal-status]");
const profileStatus = document.querySelector("[data-profile-status]");
const sendButton = document.querySelector("[data-send-code]");
const modeButton = document.querySelector("[data-sign-in-mode]");
const query = new URLSearchParams(location.search);
const options = {
  countries: ["Australia", "India", "Lebanon", "Vietnam", "Italy", "Samoa", "Ethiopia"],
  genres: ["Romantic comedy", "Comedy", "Drama", "Family", "Documentary", "Action"],
};
let mode = "join";
let state = { verificationReady: false };
let completeProfile = false;

function renderInterests(form, selected = {}) {
  for (const group of form.querySelectorAll("[data-interests]")) {
    const key = group.dataset.interests;
    const title = bookingClient.node("p", "preference-title", key === "countries" ? "Film countries" : "Genres");
    const choices = bookingClient.node("div", "preference-chips");
    for (const option of options[key]) {
      const chip = bookingClient.node("label", "preference-chip");
      const check = bookingClient.node("input", "visually-hidden");
      check.type = "checkbox";
      check.name = key;
      check.value = option;
      check.checked = (selected[key] || []).includes(option);
      chip.append(check, bookingClient.node("span", "", option));
      choices.append(chip);
    }
    group.replaceChildren(title, choices);
  }
}

function detailsFrom(form) {
  const fields = new FormData(form);
  return {
    name: fields.get("name"),
    countries: fields.getAll("countries"),
    genres: fields.getAll("genres"),
    marketing: fields.has("marketing"),
  };
}

function setMode(next) {
  mode = next;
  signupFields.hidden = mode !== "join";
  signupFields.disabled = mode !== "join";
  modeButton.textContent = mode === "join" ? "Already have an account? Sign in" : "Create an account";
  sendButton.disabled = !state.verificationReady && !completeProfile;
}

function renderPasses(container, tickets, history) {
  container.replaceChildren();
  if (tickets.length === 0) {
    container.append(bookingClient.node("p", "empty-state", history ? "Screenings you’ve checked into will appear here." : "You have no upcoming passes."));
  }
  for (const ticket of tickets) {
    const card = bookingClient.node("article", "portal-pass");
    card.append(bookingClient.node("h4", "", ticket.film));
    card.append(bookingClient.node("p", "", bookingClient.screeningTime(ticket.startsAt) + " · " + ticket.venue));
    if (!history) {
      card.append(bookingClient.node("strong", "entry-pass-code", ticket.code));
      card.append(bookingClient.node("p", "", ticket.total + " booked · " + (ticket.total - ticket.admitted) + " remaining"));
    } else {
      card.append(bookingClient.node("p", "", ticket.admitted + (ticket.admitted === 1 ? " guest checked in" : " guests checked in")));
    }
    container.append(card);
  }
}

function showPortal(next) {
  state = next;
  completeProfile = !state.member && Boolean(state.verifiedPhone);
  entry.hidden = Boolean(state.member);
  dashboard.hidden = !state.member;
  guestForm.hidden = false;
  codeForm.hidden = true;
  modeButton.hidden = completeProfile;
  const phone = guestForm.elements.phone;
  phone.readOnly = completeProfile;
  if (completeProfile) phone.value = state.verifiedPhone;
  sendButton.textContent = completeProfile ? "Save and open my portal" : "Text me a code";
  setMode(completeProfile ? "join" : mode);
  if (!state.member) {
    if (completeProfile) {
      portalStatus.textContent = "Your number is verified. Add your name to open your portal.";
      guestForm.elements.name.focus();
    } else if (!state.verificationReady) {
      portalStatus.textContent = "Text verification opens when the SMS service is connected.";
    }
    return;
  }
  const member = state.member;
  document.querySelector("[data-greeting]").textContent = "Welcome, " + member.name;
  document.querySelector("[data-member-phone]").textContent = member.phone;
  profileForm.elements.name.value = member.name;
  profileForm.elements.marketing.checked = member.marketing;
  renderInterests(profileForm, member);
  const now = Date.now() / 1000;
  renderPasses(document.querySelector("[data-passes]"), state.tickets.filter(ticket => ticket.startsAt + 6 * 3600 > now), false);
  renderPasses(document.querySelector("[data-history]"), state.tickets.filter(ticket => ticket.admitted > 0 && ticket.startsAt <= now), true);

  if (query.get("next") === "tickets") {
    const link = document.querySelector("[data-find-tickets]");
    const selection = new URLSearchParams();
    for (const key of ["screening", "adult", "child", "concession"]) {
      if (query.has(key)) selection.set(key, query.get(key));
    }
    link.href = "../tickets/" + (selection.size ? "?" + selection : "");
    link.textContent = "Return to your booking";
  }
}

async function submit(form, action, success, status = portalStatus) {
  const button = form.querySelector('button[type="submit"]');
  button.disabled = true;
  status.textContent = "";
  try {
    const result = await bookingClient.request(action);
    success(result);
  } catch (error) {
    status.textContent = error.message;
  } finally {
    button.disabled = form === guestForm && !state.verificationReady && !completeProfile;
  }
}

modeButton.addEventListener("click", () => {
  setMode(mode === "join" ? "sign-in" : "join");
  guestForm.elements.phone.focus();
});
guestForm.addEventListener("submit", event => {
  event.preventDefault();
  const fields = detailsFrom(guestForm);
  if (completeProfile) {
    submit(guestForm, { action: "save-profile", ...fields }, showPortal);
    return;
  }
  submit(guestForm, { action: "send-code", mode, phone: guestForm.elements.phone.value, ...fields }, result => {
    guestForm.hidden = true;
    codeForm.hidden = false;
    document.querySelector("[data-code-instructions]").textContent = "We sent a verification code to " + result.phone + ".";
    codeForm.elements.code.focus();
  });
});
codeForm.addEventListener("submit", event => {
  event.preventDefault();
  submit(codeForm, { action: "verify-code", code: codeForm.elements.code.value }, showPortal);
});
document.querySelector("[data-change-phone]").addEventListener("click", () => {
  guestForm.hidden = false;
  codeForm.hidden = true;
  codeForm.reset();
  guestForm.elements.phone.focus();
});
profileForm.addEventListener("submit", event => {
  event.preventDefault();
  submit(profileForm, { action: "save-profile", ...detailsFrom(profileForm) }, result => {
    showPortal(result);
    profileStatus.textContent = "Preferences saved.";
  }, profileStatus);
});
document.querySelector("[data-signout]").addEventListener("click", async () => {
  try {
    const result = await bookingClient.request({ action: "signout" });
    guestForm.reset();
    showPortal(result);
    portalStatus.textContent = "Signed out.";
  } catch (error) {
    portalStatus.textContent = error.message;
  }
});

async function openPortal() {
  renderInterests(guestForm);
  try {
    showPortal(await bookingClient.request());
  } catch {
    portalStatus.textContent = "Text verification opens when the SMS service is connected.";
    return;
  }
  const returnedOrder = query.get("order");
  if (!state.member || !returnedOrder || !/^[a-f0-9]{64}$/.test(returnedOrder)) return;
  for (let attempt = 0; attempt < 6; attempt++) {
    if (state.tickets.some(ticket => ticket.id === returnedOrder)) {
      portalStatus.textContent = "Payment confirmed. Your entry code is in My entry passes.";
      return;
    }
    portalStatus.textContent = "Checking your payment confirmation…";
    await new Promise(resolve => setTimeout(resolve, 2000));
    try {
      showPortal(await bookingClient.request());
    } catch {
      break;
    }
  }
  portalStatus.textContent = "Your entry pass appears here after Stripe confirms payment. Refresh to check again.";
}

openPortal();
