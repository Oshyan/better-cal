// Filters management: list, create/edit (scope/type/config/action),
// enable/disable toggle, delete. The server applies enabled filters to the
// events window and search; hide removes occurrences, dim mutes them,
// highlight underlines them in its colour. Keyword/regex match inline
// (over title/description/location and, opt-in, tag names); prompt filters
// are evaluated by the AI in the background (worker) and their cached
// verdicts applied on the next load. Form is type-first: pick the filter
// type, then the relevant fields show. The top form only creates; editing
// expands the same form inline beneath the filter's own row (one at a time,
// Esc cancels). Each card says what its filter matches (lib/filterwords.js).

import { html, useState, useEffect } from '../../vendor/index.js';
import { useStore, state, toast, shallowEq } from './store.js';
import { useOwnList, superseded } from './lists.js';
import { api, entriesOf, refreshWindow } from './api.js';
import { PageShell, EmptyState, Skeleton } from './PageShell.js';
import { PALETTE } from '../lib/color.js';
import { fmtSince } from '../lib/since.js';
import { Icon } from '../ui/icons.js';
import { focusField } from './focusopen.js';
import { DEFAULT_FIELDS, filterMatchText, defaultAppliesTo, appliesToOf, actionChip } from '../lib/filterwords.js';

// An AI prompt filter on everything judges every event on every subscribed
// calendar, including feeds added later, against one description. Fine when
// meant; easy to miss when the prompt was written with one calendar in mind.
const BROAD_PROMPT_NOTE = 'Judges every event on every subscribed and Google calendar, including ones you add later.';
const broadPrompt = (type, scope) => type === 'prompt' && scope === 'global';

const FIELD_OPTIONS = ['title', 'description', 'location', 'tags'];
// Saved filters without a field list match DEFAULT_FIELDS (legacy); a new
// filter starts on the title alone (server: Filters::NEW_FILTER_FIELDS).
const NEW_FILTER_FIELDS = ['title'];
const TYPE_LABELS = { keyword: 'Keyword', regex: 'Regex', prompt: 'AI prompt' };
// Action and Which events read as one sentence: "Dim events | that don't match".
const SIDES = [['match', 'that match'], ['nonmatch', "that don't match"]];

// One form for both places: the create card at the top (no initial) and the
// inline editor beneath a row (initial = the filter being edited).
export function FilterForm({ calendars, folders, initial, inline, busy, onSave, onCancel }) {
  const [scope, setScope] = useState(initial ? initial.scope : 'global');
  const [scopeId, setScopeId] = useState(initial && initial.scopeId ? String(initial.scopeId) : '');
  const [type, setType] = useState(initial ? initial.type : 'keyword');
  const [action, setAction] = useState(initial ? initial.action : 'hide');
  // Which events the action takes. Untouched on a new filter, it follows
  // the type's default (an AI description says what to keep); once chosen,
  // or on an edit, it stays put whatever the type or action does.
  const [chosenSide, setSide] = useState(initial ? appliesToOf(initial) : null);
  const appliesTo = chosenSide || defaultAppliesTo(type);
  const [pattern, setPattern] = useState(initial && initial.type !== 'prompt' ? (initial.config.pattern || '') : '');
  const [fields, setFields] = useState(() => (initial && initial.type !== 'prompt'
    ? Object.fromEntries(FIELD_OPTIONS.map((x) => [x, (initial.config.fields || DEFAULT_FIELDS).includes(x)]))
    : Object.fromEntries(FIELD_OPTIONS.map((x) => [x, NEW_FILTER_FIELDS.includes(x)]))));
  const [prompt, setPrompt] = useState(initial && initial.type === 'prompt' ? (initial.config.prompt || '') : '');
  const [negativePrompt, setNegativePrompt] = useState(initial && initial.type === 'prompt' ? (initial.config.negativePrompt || '') : '');
  const [color, setColor] = useState((initial && initial.config && initial.config.color) || '');

  const isPrompt = type === 'prompt';
  const canSubmit = isPrompt ? prompt.trim() : pattern.trim();

  const submit = (e) => {
    e.preventDefault();
    const config = isPrompt
      ? { prompt, ...(negativePrompt.trim() ? { negativePrompt } : {}) }
      : { pattern, fields: FIELD_OPTIONS.filter((f) => fields[f]) };
    // Only meaningful for highlight, but kept on the object whatever the
    // action is so flipping to Dim and back does not lose the choice.
    if (color) config.color = color;
    const body = { scope, type, action, appliesTo, config };
    if (scope === 'calendar') body.scopeId = Number(scopeId || (calendars[0] && calendars[0].id));
    if (scope === 'folder') body.scopeId = Number(scopeId || (folders[0] && folders[0].id));
    onSave(body);
  };

  return html`<form class="bc-mgmt-form${inline ? ' is-inline' : ''}" onSubmit=${submit}>
    <div class="bc-form-row">
      <label class="bc-field">
        <span>Type</span>
        <select value=${type} onChange=${(e) => setType(e.target.value)}>
          <option value="keyword">Keyword</option>
          <option value="regex">Regex</option>
          <option value="prompt">AI prompt</option>
        </select>
      </label>
      ${!isPrompt && html`<label class="bc-field grow">
        <span>${type === 'regex' ? 'Pattern (case-insensitive regex)' : 'Keyword (case-insensitive)'}</span>
        <input
          placeholder=${type === 'regex' ? 'e.g. webinar|livestream' : 'e.g. webinar'}
          value=${pattern} onInput=${(e) => setPattern(e.target.value)} required
        />
      </label>`}
      ${!isPrompt && html`<div class="bc-field">
        <span>Match in</span>
        <span class="bc-filter-fields" role="group" aria-label="Fields to match">
          ${FIELD_OPTIONS.map((f) => html`<label key=${f} class="bc-check">
            <input type="checkbox" checked=${fields[f]} onChange=${() => setFields({ ...fields, [f]: !fields[f] })} />
            <span>${f}</span>
          </label>`)}
        </span>
      </div>`}
    </div>
    ${isPrompt && html`<div class="bc-form-row">
      <label class="bc-field grow">
        <span>Describe the events</span>
        <textarea
          placeholder="e.g. outdoor events and family activities"
          value=${prompt} onInput=${(e) => setPrompt(e.target.value)} required rows="2"
        ></textarea>
      </label>
      <label class="bc-field grow">
        <span>Exclude (optional)</span>
        <textarea
          placeholder="e.g. no online-only sessions"
          value=${negativePrompt} onInput=${(e) => setNegativePrompt(e.target.value)} rows="2"
        ></textarea>
      </label>
    </div>`}
    <div class="bc-form-row">
      <label class="bc-field">
        <span>Applies to</span>
        <select value=${scope} onChange=${(e) => { setScope(e.target.value); setScopeId(''); }}>
          <option value="global">Everything</option>
          <option value="folder">One folder</option>
          <option value="calendar">One calendar</option>
        </select>
        ${broadPrompt(type, scope) && html`<span class="bc-filter-broad"><${Icon} name="warning" size=${13} />${BROAD_PROMPT_NOTE}</span>`}
      </label>
      ${scope === 'folder' && html`<label class="bc-field">
        <span>Folder</span>
        <select value=${scopeId} onChange=${(e) => setScopeId(e.target.value)}>
          ${folders.map((f) => html`<option key=${f.id} value=${f.id}>${f.name}</option>`)}
        </select>
      </label>`}
      ${scope === 'calendar' && html`<label class="bc-field">
        <span>Calendar</span>
        <select value=${scopeId} onChange=${(e) => setScopeId(e.target.value)}>
          ${calendars.map((c) => html`<option key=${c.id} value=${c.id}>${c.name}</option>`)}
        </select>
      </label>`}
      <div class="bc-field">
        <span aria-hidden="true">Action</span>
        <span class="bc-filter-action">
          <select value=${action} aria-label="Action" onChange=${(e) => setAction(e.target.value)}>
            <option value="hide">Hide events</option>
            <option value="dim">Dim events</option>
            <option value="highlight">Highlight events</option>
          </select>
          <span class="bc-seg" role="group" aria-label="Which events">
            ${SIDES.map(([v, label]) => html`<button
              key=${v} type="button" class=${'bc-seg-btn' + (appliesTo === v ? ' is-active' : '')}
              aria-pressed=${appliesTo === v} onClick=${() => setSide(v)}
            >${label}</button>`)}
          </span>
        </span>
      </div>
      ${action === 'highlight' && html`<label class="bc-field bc-hlcolor-field">
        <span>Highlight colour</span>
        <div class="bc-hlcolor" role="radiogroup" aria-label="Highlight colour">
          <button
            type="button" role="radio" aria-checked=${!color}
            class="bc-hlcolor-swatch is-default${!color ? ' is-sel' : ''}"
            title="Default (accent)" onClick=${() => setColor('')}
          ></button>
          ${PALETTE.map((c) => html`<button
            key=${c} type="button" role="radio" aria-checked=${color === c}
            class="bc-hlcolor-swatch${color === c ? ' is-sel' : ''}"
            style=${`--sw:${c}`} title=${c} aria-label=${'Highlight colour ' + c}
            onClick=${() => setColor(c)}
          ></button>`)}
        </div>
      </label>`}
      <div class="bc-field bc-form-actions">
        <span aria-hidden="true"> </span>
        <div class="bc-form-btnrow">
          <button type="submit" class="bc-btn bc-btn-primary" disabled=${busy || !canSubmit}>
            ${inline ? 'Save' : 'Add filter'}
          </button>
          ${inline && html`<button type="button" class="bc-btn" onClick=${onCancel}>Cancel</button>`}
        </div>
      </div>
    </div>
    ${isPrompt && html`<p class="bc-page-note bc-filter-hint">Prompt filters run in the background: new and updated events are judged within a few minutes of arriving, so results appear shortly rather than instantly. ${filterMatchText({ type, action, appliesTo, config: {} }).join(' ')}</p>`}
  </form>`;
}

export function FiltersPage() {
  const { calendars, folders } = useStore(
    (s) => ({ calendars: s.calendars, folders: s.folders }),
    shallowEq,
  );
  const health = useStore((s) => s.systemHealth);
  const [filters, setFilters] = useState(null);
  const [editingId, setEditingId] = useState(null);
  const [busy, setBusy] = useState(false);
  const [createSeq, setCreateSeq] = useState(0); // remounts the create form after a successful add
  const [undoSeq, latest] = useOwnList();

  const load = async () => {
    try {
      const data = await latest(api('/filters'));
      setFilters(data.filters || []);
    } catch (e) {
      if (superseded(e)) return;
      toast('Failed to load filters: ' + e.message, { error: true });
      setFilters([]);
    }
  };

  useEffect(() => { load(); }, [undoSeq]);

  // Esc anywhere cancels the inline edit (capture, so grid hotkeys never see it).
  useEffect(() => {
    if (editingId === null) return undefined;
    const onKey = (e) => {
      if (e.key === 'Escape') {
        e.stopPropagation();
        setEditingId(null);
      }
    };
    document.addEventListener('keydown', onKey, true);
    return () => document.removeEventListener('keydown', onKey, true);
  }, [editingId]);

  const create = async (body) => {
    setBusy(true);
    try {
      const saved = await api('/filters', { method: 'POST', body });
      toast(body.type === 'prompt' ? 'Filter created; evaluating in the background' : 'Filter created', { title: body.name || null, undo: entriesOf(saved) });
      setCreateSeq((n) => n + 1);
      await load();
      refreshWindow();
    } catch (err) {
      toast('Failed: ' + err.message, { error: true });
    }
    setBusy(false);
  };

  const saveEdit = async (id, body) => {
    setBusy(true);
    try {
      const saved = await api('/filters/' + id, { method: 'PATCH', body });
      toast('Filter updated', { title: body.name || null, undo: entriesOf(saved) });
      setEditingId(null);
      await load();
      refreshWindow();
    } catch (err) {
      toast('Failed: ' + err.message, { error: true });
    }
    setBusy(false);
  };

  const toggle = async (f) => {
    try {
      const saved = await api('/filters/' + f.id, { method: 'PATCH', body: { enabled: !f.enabled } });
      toast(f.enabled ? 'Filter disabled' : 'Filter enabled', { title: f.name || null, undo: entriesOf(saved) });
      await load();
      refreshWindow();
    } catch (err) {
      toast('Failed: ' + err.message, { error: true });
    }
  };

  const remove = async (f) => {
    if (f.id === editingId) setEditingId(null);
    try {
      const saved = await api('/filters/' + f.id, { method: 'DELETE' });
      toast('Filter deleted', { title: f.name || null, undo: entriesOf(saved) });
      await load();
      refreshWindow();
    } catch (err) {
      toast('Failed: ' + err.message, { error: true });
    }
  };

  const scopeLabel = (f) => {
    if (f.scope === 'global') return 'Global';
    if (f.scope === 'folder') {
      const folder = state.folders.find((x) => x.id === f.scopeId);
      return 'Folder: ' + ((folder && folder.name) || f.scopeId);
    }
    const cal = state.calendars.find((x) => x.id === f.scopeId);
    return 'Calendar: ' + ((cal && cal.name) || f.scopeId);
  };

  const focusForm = () => {
    focusField(document.querySelector('.bc-mgmt-form select'));
  };

  const evalFailing = ((health && health.rows) || []).find((r) => r.subject === 'job:filter_eval' && r.status === 'failing');
  return html`<${PageShell}
    title="Filters"
    note="Filters hide, dim, or highlight the events you choose, in every view and in search."
  >
    ${evalFailing && html`<div class="bc-syswarn" role="alert">
      Prompt filters are not being evaluated (failing since ${fmtSince(evalFailing.firstFailedAt)}${evalFailing.lastError ? ': ' + evalFailing.lastError : ''}). Keyword filters still apply; events a prompt filter would hide may be showing.
    </div>`}
    <${FilterForm}
      key=${'create' + createSeq}
      calendars=${calendars} folders=${folders}
      busy=${busy} onSave=${create}
    />

    ${filters === null && html`<${Skeleton} rows=${4} />`}
    ${filters !== null && filters.length === 0 && html`<${EmptyState}
      text="No filters yet. A filter hides, dims, or highlights events by a keyword, a regex, or a plain-language description."
      actionLabel="Create your first filter" onAction=${focusForm}
    />`}
    ${filters !== null && filters.length > 0 && html`<div class="bc-card-list">
      ${filters.map((f) => html`<div key=${f.id} class="bc-card-item">
        <div class="bc-card${f.enabled ? '' : ' is-off'}${f.id === editingId ? ' is-editing' : ''}">
          <div class="bc-card-main">
            <div class="bc-card-badges">
              <span class="bc-badge bc-badge-type">${TYPE_LABELS[f.type] || f.type}</span>
              <span class="bc-badge bc-badge-action">${actionChip(f)}</span>
              <span class="bc-badge">${scopeLabel(f)}</span>
            </div>
            <div class="bc-card-body">${f.type === 'prompt' ? f.config.prompt : f.config.pattern}</div>
            ${f.type === 'prompt' && f.config.negativePrompt && html`<div class="bc-card-sub">Excludes: ${f.config.negativePrompt}</div>`}
            ${broadPrompt(f.type, f.scope) && html`<div class="bc-filter-broad"><${Icon} name="warning" size=${13} />${BROAD_PROMPT_NOTE}</div>`}
            ${filterMatchText(f).map((line, i) => html`<div key=${i} class="bc-card-sub">${line}</div>`)}
          </div>
          <label class="bc-switch">
            <input type="checkbox" checked=${f.enabled} onChange=${() => toggle(f)} />
            <span class="bc-switch-track" aria-hidden="true"></span>
            <span class="bc-switch-label">Enabled</span>
          </label>
          <div class="bc-card-actions">
            <button type="button" class="bc-btn" onClick=${() => setEditingId(editingId === f.id ? null : f.id)}>
              ${editingId === f.id ? 'Close' : 'Edit'}
            </button>
            <button type="button" class="bc-btn bc-btn-danger" onClick=${() => remove(f)}>Delete</button>
          </div>
        </div>
        ${f.id === editingId && html`<${FilterForm}
          key=${'edit' + f.id}
          inline initial=${f}
          calendars=${calendars} folders=${folders}
          busy=${busy}
          onSave=${(body) => saveEdit(f.id, body)}
          onCancel=${() => setEditingId(null)}
        />`}
      </div>`)}
    </div>`}
  <//>`;
}
