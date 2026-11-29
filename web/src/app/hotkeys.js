// Single source of truth for keyboard shortcuts. keyboard.js builds its
// dispatch from this table, and keycaps.js draws it for the cheat sheet, the
// command palette and every tooltip that names a key, so none of them can
// drift from the real bindings. Pure data (no imports) so the smoke test
// loads it in Node.
//
// Entry shape: {id, combos:[[...keys]], label, group, display?:[[...caps]]}
// combos are the entry's alternatives (any one of them does it), each a list
// of keys held together (#340). A key is an e.key value, or a modifier:
// 'Shift', 'Mod' (Cmd on a Mac, Ctrl elsewhere, chosen when it is drawn) or
// 'Alt'. A letter is matched whatever its case, and Shift decides which
// letter it is: ['Shift', 'H'] is not ['h'], with Caps Lock on or off (#341).
// display overrides how the entry is drawn, in the same shape, where the
// keys alone would not say it (a range, a key held while dragging).
// An entry with Mod works while typing (keyboard.js); every other one is
// ignored while a field has focus.

export const HOTKEY_GROUPS = ['Navigation', 'Views', 'Events', 'Overlays'];

export const MODIFIERS = ['Shift', 'Mod', 'Alt'];

export const HOTKEYS = [
  // Navigation
  { id: 'today', combos: [['t']], label: 'Go to today', group: 'Navigation' },
  { id: 'jump', combos: [['g']], label: 'Jump to date', group: 'Navigation' },
  // h j k l move like the arrows, for vi users (#141): j is down, so forward.
  { id: 'prevDay', combos: [['ArrowLeft'], ['h']], label: 'Back one day', group: 'Navigation' },
  { id: 'nextDay', combos: [['ArrowRight'], ['l']], label: 'Forward one day', group: 'Navigation' },
  { id: 'prevWeek', combos: [['ArrowUp'], ['k']], label: 'Back one week', group: 'Navigation' },
  { id: 'nextWeek', combos: [['ArrowDown'], ['j']], label: 'Forward one week', group: 'Navigation' },

  // Views
  { id: 'cycleView', combos: [['v']], label: 'Cycle through views', group: 'Views' },
  { id: 'relPlanned', combos: [['p']], label: 'Show or hide planned events', group: 'Views' },
  { id: 'relMaybe', combos: [['m']], label: 'Show or hide maybe events', group: 'Views' },
  { id: 'relAvailable', combos: [['a']], label: 'Show or hide available events', group: 'Views' },
  { id: 'relContext', combos: [['x']], label: 'Show or hide context (information) events', group: 'Views' },
  { id: 'setView', combos: [['1'], ['2'], ['3'], ['4'], ['5'], ['6'], ['7']], display: [['1-7']], label: 'Views in switcher order', group: 'Views' },
  { id: 'defaultView', combos: [['0']], label: 'Default view (reset filters, month, today)', group: 'Views' },
  { id: 'fitRows', combos: [['Shift', 'H']], label: 'Month rows: fit their days, or all the same height', group: 'Views' },

  // Events
  { id: 'quickAdd', combos: [['c']], label: 'Quick add (plain language)', group: 'Events' },
  { id: 'newEvent', combos: [['n']], label: 'New event (full editor)', group: 'Events' },
  { id: 'editEvent', combos: [['e']], label: 'Edit event (event open)', group: 'Events' },
  // The desktop panel already shows every detail; on a phone the sheet grows to full height.
  { id: 'fullDetails', combos: [['o']], label: 'Show all details (event sheet open on a phone)', group: 'Events' },
  { id: 'reschedule', combos: [['r']], label: 'Reschedule (event open)', group: 'Events' },
  { id: 'deleteEvent', combos: [['Delete'], ['Backspace']], label: 'Delete event (event open)', group: 'Events' },
  { id: 'detailPrev', combos: [['[']], label: 'Previous event that day (event open)', group: 'Events' },
  { id: 'detailNext', combos: [[']']], label: 'Next event that day (event open)', group: 'Events' },
  // Shown in the sheet only: a modifier held during a drag, read by DragController;
  // keyboard.js ignores any key pressed with Alt, so this binds nothing.
  { id: 'dragCopy', combos: [['Alt']], display: [['Option / Alt', 'drag']], label: 'Copy an event instead of moving it (hold while dragging)', group: 'Events' },
  // Shown in the sheet only: the editor handles it (EditorDrawer.js).
  { id: 'editorSave', combos: [['Mod', 'Enter']], label: 'Create or save (in the editor)', group: 'Events' },

  // Overlays
  { id: 'palette', combos: [['Mod', 'K']], label: 'Command palette', group: 'Overlays' },
  { id: 'search', combos: [['/']], label: 'Search all events', group: 'Overlays' },
  { id: 'filter', combos: [['f']], label: 'Filter visible events', group: 'Overlays' },
  { id: 'shortcuts', combos: [['?']], label: 'Keyboard shortcuts', group: 'Overlays' },
  { id: 'escape', combos: [['Escape']], label: 'Close open overlay', group: 'Overlays' },
];
