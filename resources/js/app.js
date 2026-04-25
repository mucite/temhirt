/**
 * Light JS layer.
 *   - Alpine.js for declarative interactivity (dropdowns, toggles, forms).
 *   - Theme toggle (system / light / dark) persisted in localStorage.
 *
 * Total bundle size after build: ≈ 15 kB minified+gzipped.
 */

import Alpine from "alpinejs";

// ── Theme: system / light / dark ──────────────────────────────
const THEME_KEY = "tmh-theme";
function applyTheme(t) {
  const dark = t === "dark" || (t === "system" && matchMedia("(prefers-color-scheme: dark)").matches);
  document.documentElement.classList.toggle("dark", dark);
}

window.tmhSetTheme = (t) => {
  localStorage.setItem(THEME_KEY, t);
  applyTheme(t);
};

const stored = localStorage.getItem(THEME_KEY) ?? "system";
applyTheme(stored);
matchMedia("(prefers-color-scheme: dark)").addEventListener("change", () => {
  if ((localStorage.getItem(THEME_KEY) ?? "system") === "system") applyTheme("system");
});

// ── Alpine ──────────────────────────────────────────────────
window.Alpine = Alpine;
Alpine.start();
