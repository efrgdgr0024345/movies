const bookingForm = document.querySelector("#booking-form");
const screening = document.querySelector("#screening");
const selectionName = document.querySelector("#selection-name");
const selectionTotal = document.querySelector("#selection-total");
const reviewButton = bookingForm.querySelector(".review-button");
const reviewDialog = document.querySelector("#review-dialog");
const reviewScreening = document.querySelector("#review-screening");
const reviewDetails = document.querySelector("#review-details");
const quantities = [...bookingForm.querySelectorAll("input[type='number']")];
const currency = new Intl.NumberFormat("en-AU", {
  style: "currency",
  currency: "AUD",
  currencyDisplay: "narrowSymbol"
});

const requestedScreening = new URLSearchParams(location.search).get("screening");
if ([...screening.options].some((option) => option.value === requestedScreening)) {
  screening.value = requestedScreening;
}

function updateSummary() {
  let ticketCount = 0;
  let price = 0;

  for (const input of quantities) {
    const quantity = input.validity.valid ? input.valueAsNumber : 0;
    ticketCount += quantity;
    price += quantity * Number(input.dataset.price);

    const stepper = input.closest("[data-stepper]");
    stepper.querySelector("[data-step='-1']").disabled = quantity <= Number(input.min);
    stepper.querySelector("[data-step='1']").disabled = quantity >= Number(input.max);
  }

  selectionName.textContent = screening.selectedOptions[0].textContent;
  selectionTotal.value = `A${currency.format(price)}`;
  reviewButton.disabled = ticketCount === 0 || quantities.some((input) => !input.validity.valid);
}

for (const input of quantities) {
  const stepper = input.closest("[data-stepper]");
  stepper.addEventListener("click", (event) => {
    const button = event.target.closest("button[data-step]");
    if (!button) return;

    const current = input.validity.valid ? input.valueAsNumber : Number(input.min);
    const next = current + Number(button.dataset.step);
    input.value = Math.max(Number(input.min), Math.min(Number(input.max), next));
    updateSummary();
  });
}

bookingForm.addEventListener("input", updateSummary);
screening.addEventListener("change", updateSummary);

bookingForm.addEventListener("submit", (event) => {
  event.preventDefault();
  if (reviewButton.disabled) return;

  const breakdown = quantities
    .filter((input) => input.valueAsNumber > 0)
    .map((input) => {
      const quantity = input.valueAsNumber;
      return `${quantity} ${input.name} ticket${quantity === 1 ? "" : "s"}`;
    })
    .join(" and ");

  reviewScreening.textContent = selectionName.textContent;
  reviewDetails.textContent = `${breakdown} · ${selectionTotal.value} AUD`;
  reviewDialog.showModal();
});

updateSummary();
