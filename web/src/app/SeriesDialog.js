// The series change panel (docs/design/series-model.md, Preview and
// Confirm): what a change to all events of a series will do, from its plan,
// with its readings as choices, before anything is written. One panel for
// every plan, from a drag or from the editor, in its lane (.bc-sd-lane: the
// window less the editor drawer or the event panel beside it): docked at
// the lane's bottom right where the lane holds it at its full width, else
// the bottom sheet, on a phone and beside the drawer in a narrow window
// alike. Where it sits and how tall it may be are app.css's alone: this
// component writes no layout and measures nothing. The blocks come from lib/seriesplan.js and every
// sentence in them from lib/planwords.js; the flow is serieschange.js.
// Enter confirms, Esc or Cancel cancels, a press outside only dismisses
// (ui/outside.js). The action stays disabled until the plan is there: the
// answer enables it, never a timer.

import { html, useEffect, useRef, useState } from '../../vendor/index.js';
import { useStore } from './store.js';
import { planView, foldRows, FOLD_OVER } from '../lib/seriesplan.js';
import { COARSE_QUERY } from '../lib/breakpoints.js';
import { onOutsidePress, insideAny } from '../ui/outside.js';
import { attachScrollRail } from '../ui/scrollrail.js';
import { SCOPE_LABELS, listSummary } from '../lib/planwords.js';
import {
  confirmSeriesChange, cancelSeriesChange, onlyThisOne, pickSeriesOption, changeSeriesScope, setSeriesScope,
} from './serieschange.js';

/** host: 'calendar' draws drags and resizes, 'editor' an editor save. */
export function SeriesDialog({ host = 'calendar' }) {
  const sc = useStore((s) => s.seriesChange);
  if (!sc || sc.hidden) return null;
  if ((host === 'editor') !== (sc.kind === 'editor')) return null;
  return html`<${SeriesPanel} key=${sc.id} sc=${sc} />`;
}

function SeriesPanel({ sc }) {
  const rootRef = useRef(null);
  const bodyRef = useRef(null);
  // The groups of edited days opened to show their days.
  const [openGroups, setOpenGroups] = useState(() => new Set());
  // The one long list shown in full ('edited' or 'skipped'), if any.
  const [openList, setOpenList] = useState(null);
  const toggleGroup = (key) => setOpenGroups((was) => {
    const next = new Set(was);
    if (next.has(key)) next.delete(key); else next.add(key);
    return next;
  });
  // The series' calendar, for the header's second line.
  const calendar = useStore((s) => (s.calendars || []).find((c) => sc.occ && c.id === sc.occ.calendarId) || null);
  // Every sentence is the client's (lib/planwords.js), in the user's format.
  const view = planView(sc.plan, {
    kind: sc.kind, title: sc.title, calendar: calendar ? calendar.name : '', scope: sc.scope, choices: sc.choices,
    fields: sc.fields, edits: Object.keys(sc.body || {}), newTitle: (sc.body && sc.body.title) || '',
    changed: sc.changed, refYear: new Date().getFullYear(), moved: sc.moved,
  });
  // A drag or a resize chooses its scope here, by a switch; any other change
  // chose it where it was made, and "Change scope" goes back there.
  const scopes = sc.scopes && sc.scopes.length > 1 ? sc.scopes : null;
  const busy = sc.status === 'loading' || sc.status === 'refreshing' || sc.status === 'committing';
  const canConfirm = !busy && view.canConfirm;

  // Keys: Enter confirms (a button keeps its own Enter), Esc cancels.
  useEffect(() => {
    const onKey = (e) => {
      if (e.key === 'Escape') { e.stopPropagation(); e.preventDefault(); cancelSeriesChange(); return; }
      if (e.key !== 'Enter') return;
      const t = e.target;
      if (t && t.closest && t.closest('button, a, textarea, select')) return;
      if (!rootRef.current || !(rootRef.current.contains(t) || t === document.body)) return;
      e.stopPropagation(); e.preventDefault();
      confirmSeriesChange();
    };
    const stop = onOutsidePress(insideAny(rootRef), () => cancelSeriesChange());
    document.addEventListener('keydown', onKey, true);
    return () => { stop(); document.removeEventListener('keydown', onKey, true); };
  }, []);

  // Focus: the panel, so Enter confirms once the plan is there (a Google
  // series' change undoes like a local one's).
  useEffect(() => {
    const el = rootRef.current;
    if (el) el.focus({ preventScroll: true });
  }, []);

  // The drawn scroll rail on touch screens, where the sheet scrolls.
  useEffect(() => {
    const el = bodyRef.current;
    if (!el || !window.matchMedia(COARSE_QUERY).matches) return undefined;
    return attachScrollRail(el);
  }, []);

  return html`<div class="bc-sd-lane" data-layer=""><div class=${'bc-sd' + (scopes ? ' bc-sd-over' : '')} ref=${rootRef} role="dialog" aria-label=${view.heading} tabIndex="-1">
    <div class="bc-sd-head">
      <div class="bc-sd-head-row">
        <span class="bc-sd-title">${view.title}</span>
        ${!scopes && html`<button type="button" class="bc-btn bc-sd-small" onClick=${() => changeSeriesScope()}>Change scope</button>`}
      </div>
      <div class="bc-sd-series" title=${view.series}>
        <span class="bc-cal-dot bc-sd-disc" style=${calendar && calendar.color ? '--cal:' + calendar.color : ''}></span>
        <span class="bc-sd-series-text">${view.series}</span>
      </div>
      ${scopes && html`<div class="bc-seg bc-sd-scopes" role="group" aria-label="Which events">
        ${scopes.map((s) => html`<button key=${s} type="button" class=${'bc-seg-btn' + (sc.scope === s ? ' is-active' : '')}
          aria-pressed=${sc.scope === s ? 'true' : 'false'} disabled=${sc.status === 'committing'}
          onClick=${() => setSeriesScope(s)}>${SCOPE_LABELS[s]}</button>`)}
      </div>`}
      ${scopes && sc.why && html`<div class="bc-sd-r2">${sc.why}</div>`}
      ${/* Under the switch: a plan's "Started from" line comes and goes with the scope, and the switch must not move. */''}
      ${view.started && html`<div class="bc-sd-started">${view.started}</div>`}
    </div>
    <div class="bc-sd-body bc-scroll-edges" ref=${bodyRef}>
      ${view.only ? html`<div class="bc-sd-plan">
          <${Block} label="Change">${view.change && html`<div class="bc-sd-r1 bc-sd-dates">${view.change}</div>`}<//>
          <${Block} label="Note">${view.notes.map((n) => html`<div key=${n} class="bc-sd-r2">${n}</div>`)}<//>
        </div>`
        : !sc.plan ? html`<p class="bc-sd-working" role="status">${view.working}</p>`
        : html`<${PlanBlocks} view=${view} openGroups=${openGroups} onToggle=${toggleGroup} working=${busy} openList=${openList} onOpenList=${setOpenList} />`}
    </div>
    <div class="bc-sd-actions">
      ${sc.status === 'refreshing' && html`<span class="bc-sd-status" role="status">${view.working}</span>`}
      ${sc.status === 'committing' && html`<span class="bc-sd-status" role="status">${view.saving}</span>`}
      <button type="button" class="bc-btn" onClick=${() => cancelSeriesChange()}>Cancel</button>
      ${view.refused
        ? html`<button type="button" class="bc-btn bc-btn-primary" onClick=${() => onlyThisOne()}>${view.onlyThis}</button>`
        : html`<button type="button" class="bc-btn bc-btn-primary" disabled=${!canConfirm} onClick=${() => confirmSeriesChange()}>${view.action}</button>`}
    </div>
  </div></div>`;
}

// A block: its label in the left column, its content in the right one.
const Block = ({ label, children }) => html`<div class="bc-sd-block">
  <div class="bc-sd-lab">${label}</div>
  <div class="bc-sd-rows">${children}</div>
</div>`;

// A choice: its lead and its reason, then each option on a line of its own,
// with its dates and consequence under its label when it has them.
function Choice({ choice }) {
  return html`<div class="bc-sd-choice">
    ${choice.lead && html`<div class="bc-sd-r1">${choice.lead}</div>`}
    ${choice.reason && html`<div class="bc-sd-r2">${choice.reason}</div>`}
    <div class="bc-sd-radios" role="radiogroup" aria-label=${choice.reason || choice.lead || 'Choice'}>
      ${choice.options.map((o) => html`<label key=${o.id} class=${'bc-sd-opt' + (o.disabled ? ' is-disabled' : '')}>
        <input type="radio" name=${'sd-' + choice.id} checked=${o.selected} disabled=${o.disabled}
          onChange=${() => pickSeriesOption(choice.id, o.id)} />
        <span class="bc-sd-opt-text">
          <span class="bc-sd-r1">${o.label}</span>
          ${o.disabled ? html`<span class="bc-sd-r2">${o.reason}</span>`
            : html`${o.dates && html`<span class="bc-sd-r2 bc-sd-dates">${o.dates}</span>`}${o.note && html`<span class="bc-sd-r2">${o.note}</span>`}`}
        </span>
      </label>`)}
    </div>
  </div>`;
}

// A row: its sentence, then every choice about it, each by its own id. A
// row of several days has their dates and a button that opens the days
// under it, as rows of the same shape.
function Row({ row, open = false, onToggle = null }) {
  return html`<div class="bc-sd-row">
    ${row.line1 && html`<div class="bc-sd-r1">${row.line1}</div>`}
    ${row.line2 && html`<div class="bc-sd-r2">${row.line2}</div>`}
    ${row.days && html`<div class="bc-sd-r2 bc-sd-range">${row.range} · <button type="button" class="bc-btn bc-sd-small bc-sd-toggle"
      aria-expanded=${open ? 'true' : 'false'} onClick=${onToggle}>${row.toggle(open)}</button></div>`}
    ${(row.choices || []).map((c) => html`<${Choice} key=${c.id} choice=${c} />`)}
    ${row.days && open && html`<div class="bc-sd-days">${row.days.map((x) => html`<${Row} key=${x.key} row=${x} />`)}</div>`}
  </div>`;
}

// A list of days (edited, or removed): short, every row; long, one line
// saying how many with a button that shows them. A row that asks something
// is never folded away. Only one long list is open at a time (`openList`),
// so the panel stays near one screen however old the repeating event is.
function DayList({ kind, rows, openList, onOpenList, renderRow }) {
  const { asks, plain, count } = foldRows(rows);
  if (plain.length <= FOLD_OVER) return rows.map(renderRow);
  const open = openList === kind;
  return html`
    <div class="bc-sd-r1 bc-sd-range">${listSummary(kind, count)} <button type="button" class="bc-btn bc-sd-small bc-sd-toggle"
      aria-expanded=${open ? 'true' : 'false'} onClick=${() => onOpenList(open ? null : kind)}>${open ? 'Hide them' : 'Show them'}</button></div>
    ${open && html`<div class="bc-sd-days">${plain.map(renderRow)}</div>`}
    ${asks.map(renderRow)}`;
}

function PlanBlocks({ view, openGroups, onToggle, working, openList, onOpenList }) {
  return html`<div class=${'bc-sd-plan' + (working ? ' is-stale' : '')} aria-busy=${working ? 'true' : 'false'}>
    ${view.changed && html`<p class="bc-sd-changed" role="status">${view.changed}</p>`}
    <${Block} label="Change">
      ${view.fields.map((f) => html`<div key=${f} class="bc-sd-r1">${f}</div>`)}
      ${!view.refused && view.split && html`<div class="bc-sd-r1">${view.split}</div>`}
      ${view.refused ? html`<div class="bc-sd-r1" role="alert">${view.refused}</div>`
        : view.change && html`<div class="bc-sd-r1">${view.change}</div>`}
      ${view.readings.map((c) => html`<${Choice} key=${c.id} choice=${c} />`)}
    <//>
    ${view.comingUp && html`<${Block} label="Coming up"><div class="bc-sd-r1 bc-sd-dates bc-sd-oneline" title=${view.comingUp}>${view.comingUp}</div><//>`}
    ${(view.affects || view.classes.length > 0) && html`<${Block} label="Affects">
      ${view.affects && html`<div class="bc-sd-r1">${view.affects}</div>`}
      ${view.classes.map((c) => html`<div key=${c} class="bc-sd-r1">${c}</div>`)}
    <//>`}
    ${view.edited.length > 0 && html`<${Block} label="Edited days">
      <${DayList} kind="edited" rows=${view.edited} openList=${openList} onOpenList=${onOpenList}
        renderRow=${(r) => html`<${Row} key=${r.key} row=${r} open=${!!r.days && openGroups.has(r.key)} onToggle=${() => onToggle(r.key)} />`} />
    <//>`}
    ${view.skipped.length > 0 && html`<${Block} label="Removed days">
      <${DayList} kind="skipped" rows=${view.skipped} openList=${openList} onOpenList=${onOpenList}
        renderRow=${(r) => html`<${Row} key=${r.key} row=${r} />`} />
    <//>`}
    ${view.notes.length > 0 && html`<${Block} label="Note">${view.notes.map((n) => html`<div key=${n} class="bc-sd-r2">${n}</div>`)}<//>`}
  </div>`;
}
