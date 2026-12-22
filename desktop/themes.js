"use strict";

/**
 * Window themes for the desktop app: the title bar, the window background,
 * the Windows minimise / maximise / close buttons and the splash screen.
 * The CRM pages themselves keep their own light / dark mode.
 *
 * Chosen from the title bar (Theme) or View → Theme, and saved in the
 * user-data folder (window-theme.json). See docs/desktop-app.md#window-themes.
 */

const fs = require("node:fs");
const path = require("node:path");

const THEMES = Object.freeze([
  {
    id: "itol",
    name: "ITOL Teal",
    description: "Deep navy with the ITOL teal accent (default)",
    bar: "#101820",
    text: "#e6edf3",
    muted: "#8b98a5",
    accent: "#00b2a9",
    accent2: "#745ca5",
    hover: "rgba(255, 255, 255, 0.08)",
    border: "rgba(255, 255, 255, 0.07)",
    window: "#101820",
    dark: true,
  },
  {
    id: "midnight",
    name: "Midnight",
    description: "Near-black with a soft violet accent",
    bar: "#0b0d17",
    text: "#e5e7f5",
    muted: "#8a8fb3",
    accent: "#8b5cf6",
    accent2: "#38bdf8",
    hover: "rgba(255, 255, 255, 0.07)",
    border: "rgba(139, 92, 246, 0.18)",
    window: "#0b0d17",
    dark: true,
  },
  {
    id: "cloud",
    name: "Cloud",
    description: "Light and bright, for daytime work",
    bar: "#f3f5f8",
    text: "#1f2937",
    muted: "#6b7280",
    accent: "#00a39b",
    accent2: "#6366f1",
    hover: "rgba(15, 23, 42, 0.07)",
    border: "rgba(15, 23, 42, 0.09)",
    window: "#f3f5f8",
    dark: false,
  },
  {
    id: "forest",
    name: "Forest",
    description: "Calm deep green with a mint accent",
    bar: "#0f2a22",
    text: "#e3f2ea",
    muted: "#8fb3a1",
    accent: "#34d399",
    accent2: "#a3e635",
    hover: "rgba(255, 255, 255, 0.08)",
    border: "rgba(52, 211, 153, 0.16)",
    window: "#0f2a22",
    dark: true,
  },
  {
    id: "ember",
    name: "Ember",
    description: "Warm charcoal with a sunset orange accent",
    bar: "#1f1612",
    text: "#f5e9e2",
    muted: "#b39a8c",
    accent: "#f97316",
    accent2: "#f43f5e",
    hover: "rgba(255, 255, 255, 0.08)",
    border: "rgba(249, 115, 22, 0.18)",
    window: "#1f1612",
    dark: true,
  },
]);

const DEFAULT_THEME_ID = "itol";

/** The theme with this id, or the default for anything unknown. */
function getTheme(id) {
  return THEMES.find((t) => t.id === id) || THEMES.find((t) => t.id === DEFAULT_THEME_ID);
}

function isThemeId(id) {
  return typeof id === "string" && THEMES.some((t) => t.id === id);
}

/** The saved theme id from window-theme.json, or the default. Never throws. */
function loadThemeId(file) {
  try {
    const saved = JSON.parse(fs.readFileSync(file, "utf8"));
    return isThemeId(saved?.theme) ? saved.theme : DEFAULT_THEME_ID;
  } catch {
    return DEFAULT_THEME_ID;
  }
}

/** Save the theme id. Returns false (and saves nothing) for an unknown id. */
function saveThemeId(file, id) {
  if (!isThemeId(id)) return false;
  try {
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, JSON.stringify({ theme: id }, null, 2));
    return true;
  } catch {
    return false;
  }
}

/** Only the values a page needs (colours and names), safe to send over IPC. */
function publicTheme(theme) {
  const { id, name, description, bar, text, muted, accent, accent2, hover, border, window: win, dark } = theme;
  return { id, name, description, bar, text, muted, accent, accent2, hover, border, window: win, dark };
}

module.exports = { THEMES, DEFAULT_THEME_ID, getTheme, isThemeId, loadThemeId, saveThemeId, publicTheme };
