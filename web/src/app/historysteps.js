// History steps back that are still on their way (#164).
//
// history.back() and history.go() are asynchronous: the step lands later,
// with a popstate. A surface that pushes its own entry in the meantime
// (a page opening as the welcome closes, the welcome coming back as a page
// closes) pushes onto the entry being left, and the step that then lands
// goes back from the new one instead. Entries get stepped over and Back
// bounces between surfaces.
//
// So every step back the app takes goes through stepBack(), and surfaces
// that hand over to each other push their entries inside
// afterHistorySettles(), which runs at once
// when nothing is in flight and otherwise right after the step's popstate.

let inFlight = 0;

/**
 * Steps back this app asked for that have not landed yet. Every step back
 * the app takes goes through stepBack, so this is the one count of them: a
 * reload begun before one lands is cancelled by it (drafts.js, whatWouldBeLost).
 */
export const stepsInFlight = () => inFlight;

let listening = null; // the window listened on
function listen() {
  if (typeof window === 'undefined' || listening === window) return;
  listening = window;
  window.addEventListener('popstate', () => { if (inFlight > 0) inFlight -= 1; });
}
// Registered at module load, so it runs before the listeners below (and
// again at a step, for a window that was not there at load: the tests'
// stand-in pages).
listen();

// Step back n entries. Only for entries this app knows are there: a step
// past the start never lands, and nothing would ever settle.
export function stepBack(n = 1) {
  if (n < 1) return;
  listen();
  inFlight += 1;
  history.go(-n);
}

// Run fn once no step back is on its way. Returns a cancel function, for a
// useEffect cleanup.
//
// It looks only after the current round of effects has run (a microtask):
// the surface closing in the same render (the welcome as a page opens, a
// page as the welcome comes back) may run its cleanup, and start its step
// back, after the effect that called this.
export function afterHistorySettles(fn) {
  let done = false;
  const on = () => {
    if (done || inFlight > 0) return;
    done = true;
    window.removeEventListener('popstate', on);
    fn();
  };
  queueMicrotask(() => {
    if (done) return;
    if (inFlight === 0) on();
    else window.addEventListener('popstate', on);
  });
  return () => { done = true; window.removeEventListener('popstate', on); };
}

// --- entries a person comes back to (#331) ----------------------------------
//
// Search, the event sheet and the editor each hold a history entry while
// open on a phone, and each can be opened over another and come back to it
// (an event from search, Edit from an event). One rule for all of them: the
// one opened over keeps its entry, and the opener stacks its own above it,
// recording the entry it covers (`over`). Back then always lands on an entry
// that is still there, and the surface coming back adopts it; nothing adds
// an entry while a Back is landing. Chrome on Android skips an entry a page
// added without a tap or swipe, so one pushed from inside a Back sent the
// next Back out of the app. Replace stays only for hand-overs that never
// return (an overlay's bcHandoff, drawer to page, search to quick add).

const RETURNABLE = ['bcSearch', 'bcSheet', 'bcEditor'];
const returnable = (st) => !!st && !st.bcHandoff && RETURNABLE.some((k) => st[k]);

/** How many entries of surfaces that come back are stacked at the top, `st` among them. */
export function stackDepth(st = history.state) {
  let n = 0;
  for (let e = st; returnable(e); e = e.over) n++;
  return n;
}

/**
 * A surface's entry as it opens: called once no step back is on its way
 * (afterHistorySettles), so a surface closing over it has taken its own
 * entries off. An entry that is already this surface's (`mine`: Back landed
 * on it, or a reload) is adopted; one an overlay handed over is taken by
 * replace; otherwise this surface's entry is pushed over what is there.
 * Returns the entry it now holds.
 */
export function holdEntry(mark, mine) {
  const st = history.state;
  if (st && st.bcHandoff) { history.replaceState(mark, ''); return mark; }
  if (st && mine(st)) return st;
  const entry = { ...mark, over: returnable(st) ? st : null };
  history.pushState(entry, '');
  return entry;
}
