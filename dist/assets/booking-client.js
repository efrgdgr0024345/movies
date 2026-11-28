const bookingClient = (() => {
  const endpoint = document.currentScript.dataset.bookingUrl;
  const perth = "Australia/Perth";
  const dayFormat = new Intl.DateTimeFormat("en-CA", {
    timeZone: perth, year: "numeric", month: "2-digit", day: "2-digit",
  });
  const sessionFormat = new Intl.DateTimeFormat("en-AU", {
    timeZone: perth, weekday: "short", day: "numeric", month: "short", hour: "numeric", minute: "2-digit",
  });
  const priceFormat = new Intl.NumberFormat("en-AU", { style: "currency", currency: "AUD" });
  let csrf;

  async function request(fields, params = {}) {
    const url = new URL(endpoint, location.href);
    for (const [name, value] of Object.entries(params)) url.searchParams.set(name, value);
    const response = await fetch(url, fields ? {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ ...fields, csrf }),
    } : undefined);
    if (!response.headers.get("Content-Type")?.includes("application/json")) {
      throw new Error("The booking service is temporarily unavailable.");
    }
    const payload = await response.json();
    if (!response.ok) {
      const error = new Error(payload.error || "The booking service is unavailable.");
      error.status = response.status;
      throw error;
    }
    if (payload.csrf) csrf = payload.csrf;
    return payload;
  }

  function day(timestamp) {
    const parts = Object.fromEntries(dayFormat.formatToParts(timestamp).map(part => [part.type, part.value]));
    return parts.year + "-" + parts.month + "-" + parts.day;
  }

  function node(tag, className, text) {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
  }

  return {
    request, node, day,
    price: cents => priceFormat.format(cents / 100),
    screeningTime: timestamp => sessionFormat.format(timestamp * 1000),
  };
})();
