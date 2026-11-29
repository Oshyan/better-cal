// CreateDrawer: the generalized "New <thing>" surface — a titled slide-in
// panel from the right (same chrome as the event editor) for creating
// calendars, feed subscriptions, ICS imports, folders, and people. Replaces
// the old untitled inline form at the bottom of the sidebar: a modal drawer
// says clearly what it is creating and has room for more options as entity
// creation grows. Opened via store.createDrawer:
//   {kind: 'calendar'|'subscribe'|'import'|'folder'|'person', folderId?}

import { html, useState, useRef, useEffect } from '../../vendor/index.js';
import { useStore, set, state, toast } from './store.js';
import { api, entriesOf, loadCalendars, loadPeople } from './api.js';
import { createFolder } from './actions.js';
import { trapFocus } from '../ui/DayExpand.js';
import { PALETTE } from '../lib/color.js';
import { Icon } from '../ui/icons.js';
import { WorkerNote } from './system.js';
import { focusOnOpen } from './focusopen.js';
import { withKeys } from './keycaps.js';

const TITLES = {
  calendar: 'New calendar',
  subscribe: 'Subscribe to calendar feed',
  import: 'Import calendars',
  folder: 'New folder',
  person: 'New person',
};

export function CreateDrawer() {
  const req = useStore((s) => s.createDrawer);
  const panelRef = useRef(null);
  const fileRef = useRef(null);
  const [name, setName] = useState('');
  const [url, setUrl] = useState('');
  const [notes, setNotes] = useState('');
  const [color, setColor] = useState(null);
  const [folderId, setFolderId] = useState('');
  // Import: '' for a new calendar, or one of your own calendars' ids.
  const [into, setInto] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!req) return;
    setName('');
    setInto('');
    setUrl(req.url || '');
    setNotes('');
    setColor(PALETTE[state.calendars.length % PALETTE.length]);
    setFolderId(req.folderId != null ? String(req.folderId) : '');
    setBusy(false);
  }, [req]);

  // Its first field takes the cursor as the panel opens (#336).
  useEffect(() => { if (req) focusOnOpen(panelRef.current); }, [req]);

  useEffect(() => {
    const onKey = (e) => { if (e.key === 'Tab') trapFocus(panelRef.current, e); };
    if (req) document.addEventListener('keydown', onKey, true);
    return () => document.removeEventListener('keydown', onKey, true);
  }, [req]);

  if (!req) return null;

  const kind = req.kind;
  const close = () => set({ createDrawer: null, pendingImportFile: null });

  const submit = async (e) => {
    e.preventDefault();
    setBusy(true);
    try {
      if (kind === 'calendar') {
        // Filed as it's made: one save, one undo.
        const made = await api('/calendars', { method: 'POST', body: { name: name.trim() || 'New calendar', color, ...(folderId !== '' ? { folderIds: [Number(folderId)] } : {}) } });
        toast('Calendar created', { undo: entriesOf(made) });
        await loadCalendars();
      } else if (kind === 'subscribe') {
        await api('/calendars/subscribe', { method: 'POST', body: { url, name: name.trim() || undefined } });
        toast('Subscribed; first fetch running');
        await loadCalendars();
      } else if (kind === 'import') {
        // A file handed over by the OS (PWA file handler) wins over the picker.
        const file = state.pendingImportFile || (fileRef.current && fileRef.current.files[0]);
        if (!file) { setBusy(false); return; }
        const fd = new FormData();
        fd.append('ics', file);
        if (into) fd.append('calendarId', into);
        else if (name.trim()) fd.append('name', name.trim());
        const res = await api('/calendars/import', { method: 'POST', formData: fd });
        // A zip (Google Calendar's export, Takeout) comes back as one calendar
        // per file, with any it skipped and why (#136).
        if (res && Array.isArray(res.calendars)) {
          const n = res.calendars.length;
          const skipped = (res.skipped || []).length;
          toast(n === 0
            ? 'Nothing imported: ' + (res.skipped || []).map((s) => s.file + ' (' + s.reason + ')').join('; ')
            : 'Imported ' + (res.imported || 0) + ' events into ' + n + ' calendar' + (n === 1 ? '' : 's')
              + (skipped ? '; skipped ' + (res.skipped || []).map((s) => s.file + ' (' + s.reason + ')').join('; ') : ''),
          { error: n === 0, duration: skipped ? 15000 : undefined, undo: entriesOf(res) });
        } else {
          const again = (res && res.alreadyThere) || 0;
          // Events of the file that were removed from this calendar before
          // (deleted, or a day deleted off its repeating event) are left out,
          // and so are days moved to another calendar or kept as events of
          // their own by a change to all events, each said so.
          const gone = (res && res.deletedBefore) || 0;
          const moved = ((res && res.movedAway) || []).map((m) => '; ' + m.count + ' left out because ' + (m.count === 1 ? 'it is' : 'they are') + " now in '" + m.name + "'").join('');
          const own = (res && res.keptAsOwn) || 0;
          toast('Imported ' + ((res && res.imported) || 0) + ' events' + (into && res ? ' into ' + res.name : '')
            + (again ? '; ' + again + ' already there' : '')
            + (gone ? '; ' + gone + ' left out because you removed ' + (gone === 1 ? 'it' : 'them') + ' from this calendar before' : '')
            + moved
            + (own ? '; ' + own + ' left out because ' + (own === 1 ? 'it is now an event of its own' : 'they are now events of their own') : ''), { undo: entriesOf(res) });
        }
        const eventSkips = (res && res.skippedEvents) || ((res && res.calendars) || []).flatMap(c => c.skippedEvents || []);
        if (eventSkips.length) toast(eventSkips.length + ' event(s) skipped. ' + eventSkips.slice(0, 3).map(s => (s.title || 'Untitled event') + ': ' + s.reason).join('; ') + '. Correct their dates, then import the corrected .ics file into its existing calendar.', { error: true, duration: 20000 });
        await loadCalendars();
      } else if (kind === 'folder') {
        await createFolder(name.trim() || 'New folder');
      } else if (kind === 'person') {
        const person = await api('/people', {
          method: 'POST',
          body: { name: name.trim(), notes: notes.trim() || null },
        });
        toast(person.created ? `Added ${person.name}` : `${person.name} already exists`, { undo: entriesOf(person) });
        // The People page auto-expands whoever peopleFocus names once the
        // refreshed list lands.
        set({ peopleFocus: person.name });
        await loadPeople();
      }
      close();
    } catch (err) {
      toast('Failed: ' + err.message, { error: true });
    }
    setBusy(false);
  };

  const canSubmit = !busy && (
    (kind === 'calendar' || kind === 'folder' || kind === 'import') ||
    (kind === 'subscribe' && url.trim() !== '') ||
    (kind === 'person' && name.trim() !== '')
  );

  return html`<div class="bc-drawer-backdrop" data-layer="" onClick=${(e) => { if (e.target === e.currentTarget) close(); }}>
    <form class="bc-drawer bc-drawer-slim" ref=${panelRef} onSubmit=${submit} role="dialog" aria-modal="true" aria-label=${TITLES[kind]}>
      <div class="bc-drawer-head">
        <h2>${TITLES[kind]}</h2>
        <button type="button" class="bc-icon-btn" aria-label="Close" title=${withKeys('Close', 'escape')} onClick=${close}><${Icon} name="close" size=${15} /></button>
      </div>

      ${kind === 'import' && html`<label class="bc-field">
        <span>Into</span>
        <select value=${into} onChange=${(e) => setInto(e.target.value)} aria-label="Import into">
          <option value="">A new calendar</option>
          ${state.calendars.filter((c) => c.kind === 'local').map((c) => html`<option key=${c.id} value=${String(c.id)}>${c.name}</option>`)}
        </select>
        ${into && html`<span class="bc-field-hint">Events the calendar already has (the same event, from an earlier import) are left as they are. A zip always makes a new calendar per file.</span>`}
      </label>`}

      ${!(kind === 'import' && into) && html`<label class="bc-field">
        <span>Name${kind === 'subscribe' || kind === 'import' ? ' (optional)' : ''}${kind === 'import' ? ', for a single file' : ''}</span>
        <input
          value=${name} required=${kind === 'person' || kind === 'folder'}
          placeholder=${kind === 'person' ? "Person's name" : ''}
          onInput=${(e) => setName(e.target.value)}
        />
      </label>`}

      ${kind === 'subscribe' && html`<label class="bc-field">
        <span>ICS URL</span>
        <input type="url" required placeholder="https://example.com/calendar.ics" value=${url} onInput=${(e) => setUrl(e.target.value)} />
      </label>`}
      ${kind === 'subscribe' && html`<${WorkerNote} what="Subscribed calendars, to stay up to date," />`}

      ${kind === 'import' && html`<label class="bc-field">
        <span>Calendar file (.ics), or a zip of them</span>
        ${state.pendingImportFile
          ? html`<span class="bc-badge" title="Opened from your device">${state.pendingImportFile.name}</span>`
          : html`<input type="file" accept=".ics,.zip,text/calendar,application/zip" ref=${fileRef} required />`}
      </label>`}

      ${kind === 'calendar' && html`<div class="bc-field">
        <span>Color</span>
        <div class="bc-colorrow" role="radiogroup" aria-label="Calendar color">
          ${PALETTE.map((c) => html`<button
            key=${c} type="button" role="radio"
            class="bc-colorswatch${color === c ? ' is-on' : ''}"
            style=${`background:${c}`}
            aria-checked=${color === c} aria-label=${'Color ' + c}
            onClick=${() => setColor(c)}
          ></button>`)}
        </div>
      </div>`}

      ${kind === 'calendar' && state.folders.length > 0 && html`<label class="bc-field">
        <span>Folder</span>
        <select value=${folderId} onChange=${(e) => setFolderId(e.target.value)}>
          <option value="">No folder</option>
          ${state.folders.map((f) => html`<option key=${f.id} value=${String(f.id)}>${f.name}</option>`)}
        </select>
      </label>`}

      ${kind === 'person' && html`<label class="bc-field">
        <span>Notes (optional)</span>
        <textarea
          rows="3" value=${notes}
          placeholder="How you met, birthday, preferences..."
          onInput=${(e) => setNotes(e.target.value)}
        ></textarea>
      </label>`}

      <div class="bc-drawer-actions">
        <button type="submit" class="bc-btn bc-btn-primary" disabled=${!canSubmit}>${busy ? 'Working' : 'Create'}</button>
        <button type="button" class="bc-btn" onClick=${close}>Cancel</button>
      </div>
    </form>
  </div>`;
}
