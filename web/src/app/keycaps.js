// Drawing a shortcut (#340, #339). One reading of a hotkeys.js entry for
// every place that shows one: the ? sheet, the command palette, and every
// tooltip that names a key. An entry's alternatives are separated by a slash,
// keys held together are joined by a plus, and the platform's modifier is
// chosen when it is drawn (⌘ on a Mac, Ctrl elsewhere). A tooltip is its
// control's label followed by the shortcut, read from the table by id, so a
// key is never typed by hand beside a control.

import { html } from '../../vendor/index.js';
import { HOTKEYS } from './hotkeys.js';

export function isMac() {
  try { return /Mac|iPhone|iPad/.test(navigator.platform || ''); } catch { return false; }
}

const CAPS = { ArrowLeft: '←', ArrowRight: '→', ArrowUp: '↑', ArrowDown: '↓', Escape: 'Esc', Delete: 'Del', ' ': 'Space' };

// One key as it is drawn.
export function keyCap(key, mac = isMac()) {
  if (key === 'Mod') return mac ? '⌘' : 'Ctrl';
  return CAPS[key] || key;
}

export function hotkey(id) {
  return HOTKEYS.find((h) => h.id === id) || null;
}

// The alternatives of an entry, each a list of drawn keys held together.
export function keyCaps(entry, mac = isMac()) {
  if (!entry) return [];
  return entry.display || entry.combos.map((combo) => combo.map((k) => keyCap(k, mac)));
}

// "← / h", "Shift+H", "⌘+K": an entry as text.
export function keysText(id, mac = isMac()) {
  return keyCaps(hotkey(id), mac).map((alt) => alt.join('+')).join(' / ');
}

// A control's tooltip: its label, then its shortcut in brackets.
export function withKeys(label, id, mac = isMac()) {
  const keys = keysText(id, mac);
  return keys ? label + ' (' + keys + ')' : label;
}

// An entry as key caps, for the sheet and the palette.
export function KeyCaps({ entry }) {
  return keyCaps(entry).map((alt, i) => html`${i > 0 && html`<span class="bc-keys-sep">/</span>`}${alt.map((k, j) => html`${j > 0 && html`<span class="bc-keys-sep">+</span>`}<kbd>${k}</kbd>`)}`);
}
