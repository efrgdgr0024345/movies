const menuToggle = document.querySelector(".menu-toggle");
const headerInner = document.querySelector(".header-inner");
const navigation = document.querySelector(".site-nav");

function setMenuOpen(open) {
  menuToggle.setAttribute("aria-expanded", String(open));
  navigation.classList.toggle("is-open", open);
}

headerInner.dataset.menuReady = "";
menuToggle.hidden = false;

menuToggle.addEventListener("click", () => {
  setMenuOpen(menuToggle.getAttribute("aria-expanded") !== "true");
});

document.addEventListener("keydown", (event) => {
  if (event.key === "Escape" && menuToggle.getAttribute("aria-expanded") === "true") {
    setMenuOpen(false);
    menuToggle.focus();
  }
});

document.addEventListener("pointerdown", (event) => {
  if (!navigation.contains(event.target) && !menuToggle.contains(event.target)) {
    setMenuOpen(false);
  }
});

window.addEventListener("resize", () => {
  if (!menuToggle.getClientRects().length) setMenuOpen(false);
});
