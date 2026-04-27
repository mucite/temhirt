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

// ── Chart.js — admin profit curve ───────────────────────────
// Tree-shaken: only the controllers/elements we actually use, so the
// admin-only chart doesn't bloat every other page.
import {
  Chart, LineController, LineElement, PointElement,
  LinearScale, CategoryScale, Tooltip, Filler,
} from "chart.js";
Chart.register(
  LineController, LineElement, PointElement,
  LinearScale, CategoryScale, Tooltip, Filler,
);

/**
 * Initialize the admin profit-curve chart. Called from the dashboard
 * blade after the canvas is in the DOM.
 *
 * @param {string} canvasId
 * @param {{labels:string[], revenue:number[], totalCost:number[], net:number[]}} data
 */
window.tmhRenderProfitChart = function (canvasId, data) {
  const el = document.getElementById(canvasId);
  if (!el) return;

  // Pull theme colors from CSS vars so the chart re-tints under
  // light/dark without us hardcoding hex. Fallback to neutrals if a
  // var is missing — chart still renders.
  const css = (name, fallback) =>
    getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback;
  const success = css("--color-success", "#16a34a");
  const danger  = css("--color-danger",  "#dc2626");
  const accent  = css("--color-accent",  "#2563eb");
  const subtle  = css("--color-ink-subtle", "#94a3b8");
  const border  = css("--color-border",  "#e5e7eb");

  // ETB-formatted ticks + tooltips. Avoids "1234.56" — schools think
  // in thousands of birr, not pennies.
  const fmtEtb = (v) =>
    new Intl.NumberFormat("en-ET", { maximumFractionDigits: 0 }).format(v) + " ETB";

  new Chart(el, {
    type: "line",
    data: {
      labels: data.labels,
      datasets: [
        {
          label: "Revenue",
          data: data.revenue,
          borderColor: success,
          backgroundColor: success + "20",
          tension: 0.25,
          borderWidth: 2,
          pointRadius: 3,
          pointHoverRadius: 5,
          fill: false,
        },
        {
          label: "Total cost",
          data: data.totalCost,
          borderColor: danger,
          backgroundColor: danger + "20",
          tension: 0.25,
          borderWidth: 2,
          pointRadius: 3,
          pointHoverRadius: 5,
          fill: false,
        },
        {
          label: "Net",
          data: data.net,
          borderColor: accent,
          backgroundColor: accent + "30",
          tension: 0.25,
          borderWidth: 2.5,
          pointRadius: 4,
          pointHoverRadius: 6,
          fill: { target: "origin", above: accent + "10", below: danger + "10" },
        },
      ],
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      interaction: { mode: "index", intersect: false },
      plugins: {
        legend: { display: false },          // we render our own legend chip in Blade
        tooltip: {
          backgroundColor: "rgba(15,23,42,0.92)",
          titleFont: { weight: "600" },
          callbacks: { label: (ctx) => `${ctx.dataset.label}: ${fmtEtb(ctx.parsed.y)}` },
        },
      },
      scales: {
        x: {
          grid: { display: false },
          ticks: { color: subtle, font: { size: 11 } },
          border: { color: border },
        },
        y: {
          grid: { color: border + "60" },
          ticks: { color: subtle, font: { size: 11 }, callback: fmtEtb },
          border: { display: false },
        },
      },
    },
  });
};
