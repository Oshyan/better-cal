// Focus on open (#336). The HTML autofocus attribute is honoured once in a
// page's life, for the first such element, so a panel or field drawn later
// (a create drawer, Save current as, a rename) never got the cursor. Every
// surface that opens for typing goes through focusOnOpen instead: pass it as
// the field's ref, or call it with the panel once the panel is drawn, and its
// first field takes focus with the caret at the end of what it holds.
//
// These surfaces open because a person asked to type (New person, Rename,
// Edit note), so they focus on a phone too and the keyboard comes up. The
// event editor keeps its one exception, an edit on a phone, where the panel
// opens to be read and a keyboard nobody asked for would cover it
// (EditorDrawer.js); it uses focusField for the focusing itself.

const FIELDS = 'input, select, textarea';
const usable = (el) => !el.disabled && el.type !== 'hidden';

// Focus one field without scrolling to it; the caret at the end, or the whole
// value selected when `select` is asked for (a duplicate's date, typed over).
export function focusField(el, { select = false } = {}) {
  if (!el || typeof el.focus !== 'function') return;
  el.focus({ preventScroll: true });
  try {
    if (select) el.select();
    else el.setSelectionRange(el.value.length, el.value.length);
  } catch { /* a select, a file or email box: no caret to place */ }
}

// A field, or a panel whose first field takes focus. As a ref it runs once,
// when the element is drawn (a module-level function keeps its identity, so
// a re-render does not move the cursor back).
export function focusOnOpen(el) {
  if (!el) return;
  const field = el.matches && el.matches(FIELDS) ? el : [...(el.querySelectorAll ? el.querySelectorAll(FIELDS) : [])].find(usable);
  if (field) focusField(field);
}
