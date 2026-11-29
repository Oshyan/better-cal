// Sidebar mini-month: always-visible orientation plus one-click navigation
// (a Google Calendar staple). Follows the main view's visible month; the
// arrows step locally and re-sync when the main view moves. Clicking a day
// jumps the calendar there; clicking the title opens the jump popover.
// Days with events on visible calendars get a subtle dot. Desktop only:
// hidden in the mobile drawer via CSS.

import { html, useState, useMemo, useEffect } from '../../vendor/index.js';
import { useStore, set, state, shallowEq } from './store.js';
import { jumpToDate } from './actions.js';
import { monthWeeks, stepMonthOf, weekdayHeads } from '../lib/minimonth.js';
import {
  todayKey, dateOfDayKey, fmtMonthYear, fmtDayLong, pad,
  epochDayOfKey, keyOfEpochDay,
} from '../lib/dates.js';
import { occurrenceDaySpan } from '../ui/monthmath.js';
import { hidesCancelled } from '../ui/daysteps.js';
import { Icon } from '../ui/icons.js';
import { primeKeyboard } from '../lib/ioskeyboard.js';
import { withKeys } from './keycaps.js';

export function MiniMonth() {
  const s = useStore(
    (st) => ({
      anchor: st.anchor, visibleMonth: st.visibleMonth, visibleDays: st.visibleDays,
      occVersion: st.occVersion, calendars: st.calendars,
      // The grid and weekday heads read the week start from the date utils,
      // so a change to it (Settings, the welcome) has to redraw this too.
      weekStart: st.settings && st.settings.weekStart,
    }),
    shallowEq,
  );
  const anchorMonth = { year: Number(s.anchor.slice(0, 4)), month: Number(s.anchor.slice(5, 7)) };
  let base = s.visibleMonth || anchorMonth;
  // The selected day stays in view while it's on the calendar's screen: at
  // a month that starts on the week's first day, its last week isn't in the
  // next month's grid, and stepping through it with the arrows used to show
  // the next month with nothing selected.
  const vd = s.visibleDays;
  if (vd && s.anchor >= vd.start && s.anchor <= vd.end) {
    const grid = monthWeeks(base.year, base.month);
    if (s.anchor < grid[0][0] || s.anchor > grid[grid.length - 1][6]) base = anchorMonth;
  }
  const [disp, setDisp] = useState(null); // local stepping override

  // The main view moved: drop any local stepping and follow it again.
  useEffect(() => { setDisp(null); }, [base.year * 12 + base.month]); // eslint-disable-line

  const shown = disp || base;
  const weeks = useMemo(() => monthWeeks(shown.year, shown.month), [shown.year, shown.month, s.weekStart]);

  // Days (within the shown grid) that have at least one visible occurrence.
  const dotDays = useMemo(() => {
    const firstEd = epochDayOfKey(weeks[0][0]);
    const lastEd = epochDayOfKey(weeks[weeks.length - 1][6]);
    const visible = new Set(s.calendars.filter((c) => c.visible).map((c) => c.id));
    const hideCancelled = hidesCancelled(s.calendars);
    const dots = new Set();
    for (const occ of state.occ.values()) {
      if (!visible.has(occ.calendarId) || occ.attendance === 'hidden') continue;
      if (occ.status === 'cancelled' && hideCancelled.has(occ.calendarId)) continue;
      const { startKey, endKey } = occurrenceDaySpan(occ);
      let ed = Math.max(epochDayOfKey(startKey), firstEd);
      const end = Math.min(epochDayOfKey(endKey), lastEd);
      for (; ed <= end; ed++) dots.add(keyOfEpochDay(ed));
    }
    return dots;
  }, [weeks, s.occVersion, s.calendars]);

  const tKey = todayKey();
  const monthPrefix = shown.year + '-' + pad(shown.month);

  return html`<div class="bc-minimonth">
    <div class="bc-mm-head">
      <button
        type="button" class="bc-mm-title"
        title=${withKeys('Jump to date', 'jump')} aria-haspopup="dialog"
        onClick=${() => { primeKeyboard(); set({ jumpOpen: true }); }}
      >${fmtMonthYear(dateOfDayKey(monthPrefix + '-01'))}</button>
      <button type="button" class="bc-icon-btn bc-mm-step" aria-label="Previous month" onClick=${() => setDisp(stepMonthOf(shown.year, shown.month, -1))}><${Icon} name="chevronLeft" size=${13} /></button>
      <button type="button" class="bc-icon-btn bc-mm-step" aria-label="Next month" onClick=${() => setDisp(stepMonthOf(shown.year, shown.month, 1))}><${Icon} name="chevronRight" size=${13} /></button>
    </div>
    <div class="bc-mm-grid" role="grid" aria-label=${'Days of ' + fmtMonthYear(dateOfDayKey(monthPrefix + '-01'))}>
      ${weekdayHeads().map((w, i) => html`<span key=${'h' + i} class="bc-mm-dow" aria-hidden="true">${w}</span>`)}
      ${weeks.map((row) => row.map((key) => html`<button
        key=${key} type="button"
        class=${'bc-mm-day' +
          (key.startsWith(monthPrefix) ? '' : ' is-out') +
          (key === tKey ? ' is-today' : '') +
          (key === s.anchor ? ' is-sel' : '') +
          (dotDays.has(key) ? ' has-dot' : '')}
        aria-label=${'Go to ' + fmtDayLong(dateOfDayKey(key))}
        onClick=${() => { if (state.route !== 'calendar') set({ route: 'calendar' }); jumpToDate(key); }}
      >${Number(key.slice(8, 10))}</button>`))}
    </div>
  </div>`;
}
