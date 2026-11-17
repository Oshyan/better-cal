// Review: everything waiting on your decision, in one list.
//
//   invite_new     a first-time emailed invitation or booking, held before creation.
//   invite_change  an organizer emailed a change (or a cancellation) to an
//                  invitation already on your calendar. An emailed change is
//                  an unauthenticated message, so it is HELD, shown here with
//                  exactly what it would change, and applied only when you
//                  accept it.
//   mail_limit     public-mail automation reached a safety/cost limit.
//   model_limit    prompt-filter model work reached a rolling capacity limit.
//   rsvp           an invitation you have not answered.
//   proposal       a plan one of your plugins suggests.
//   duplicate      two events that might be the same event, or a linked pair
//                  whose copies moved apart in time.
//   subscription   a feed whose automatic updates need your decision.
//   plugin         a plugin turned off because the API key that enabled it was revoked.
//   google_read_only, google_not_shown  a Google calendar Google now lets this account only view,
//                  or no longer shows: read-only here until that changes (notices, dismissible).
//
// The rule that makes it trustworthy, stated in the UI: an emailed change or a
// suggested plan is not on the calendar until accepted. A paused feed keeps its
// saved events while the owner decides whether it should update again.
//
// Every item carries its own `actions` from the server ({label, method, path,
// body}); this page runs them as given and does not need to know what a kind's
// endpoints are. Kinds only differ in how their detail is drawn.

import { html, useState, useEffect } from '../../vendor/index.js';
import { set, toast, invalidateRecords } from './store.js';
import { useOwnList, superseded, pageItems, pageFailed } from './lists.js';
import { api, entriesOf, refreshWindow, loadReviewCount, loadCalendars } from './api.js';
import { openOccurrence } from './push.js';
import { PageShell, EmptyState, Skeleton } from './PageShell.js';
import { Icon } from '../ui/icons.js';
import { ProposalCard } from './ProposalCard.js';
import { rsvpOutcome } from './actions.js';
import { adoptSettings } from './settings.js';
import { usePasswordStepUp } from './PasswordStepUp.js';
import { fmtSince } from '../lib/since.js';
import { parseISO, dateOfDayKey, fmtRange, fmtDayMedium, fmtTime } from '../lib/dates.js';
import { askConfirm } from './ConfirmDialog.js';
import { accessCheckWords } from './CalendarSettings.js';

const KIND_LABEL = { invite_new: 'New emailed invitation', invite_change: 'Invitation change', mail_error: 'Unreadable email', mail_limit: 'Email automation paused', model_limit: 'AI processing paused', rsvp: 'Invitation', proposal: 'Proposal', duplicate: 'Possible duplicate', subscription: 'Calendar updates paused', plugin: 'Plugin turned off', google_half: 'Half done in Google Calendar', google_differs: 'Google Calendar kept something else', google_empty: 'Google Calendar listed nothing', google_read_only: 'Read-only in Google Calendar', google_not_shown: 'No longer shown by Google Calendar' };
const KIND_ICON = { invite_new: 'mail', invite_change: 'mail', mail_error: 'warning', mail_limit: 'warning', model_limit: 'warning', rsvp: 'mail', proposal: 'proposals', duplicate: 'stack', subscription: 'calendar', plugin: 'warning', google_half: 'warning', google_differs: 'calendar', google_empty: 'warning', google_read_only: 'warning', google_not_shown: 'warning' };

// Which reader made a held emailed event, so an AI reading can be checked
// before it is added: [phrase, tooltip]. A tier the item lacks (one held
// before it was stored) shows nothing.
const READ_BY = {
  imip: ["Read from the email's calendar file", 'The email carried a calendar file, the kind calendar apps send with invitations and bookings.'],
  markup: ["Read from the email's event data", 'The email carried structured event details, as many booking and ticket emails do.'],
  'gcal-link': ["Read from the email's Google Calendar link", 'The email had an "Add to Google Calendar" link, and the event was read from that link.'],
  llm: ['Read by the AI model', "An AI model read the email's text. Check the time and place before adding it."],
};

// One side of a changed date. All-day values are bare dates; timed ones are
// instants, shown on this device's clock like everything else on screen.
function fmtWhen(value) {
  if (!value) return 'none';
  if (String(value).length === 10) return fmtDayMedium(dateOfDayKey(value));
  const d = parseISO(value);
  return fmtDayMedium(d) + ', ' + fmtTime(d);
}

function DiffRows({ diff }) {
  return html`<dl class="bc-review-diff">${diff.map((d) => {
    const isDate = d.field === 'start' || d.field === 'end';
    const show = (v) => (isDate ? fmtWhen(v) : (v == null || v === '' ? 'none' : v));
    return html`<div class="bc-review-diffrow" key=${d.field}>
      <dt>${d.label}</dt>
      <dd><span class="bc-review-from">${show(d.from)}</span><${Icon} name="arrowRight" size=${11} /><span class="bc-review-to">${show(d.to)}</span></dd>
    </div>`;
  })}</dl>`;
}

function whenLine(detail) {
  if (!detail || !detail.start) return '';
  const allDay = !!detail.allDay;
  const s = allDay ? dateOfDayKey(detail.start.slice(0, 10)) : parseISO(detail.start);
  const e = allDay ? dateOfDayKey(detail.end.slice(0, 10)) : parseISO(detail.end);
  return fmtRange(s, e, allDay) + (detail.recurring ? ' (repeats)' : '');
}

function ReviewCard({ item, onChanged }) {
  const stepUp = usePasswordStepUp();
  const [busy, setBusy] = useState(false);
  const d = item.detail || {};
  // A day held before its series is on the calendar is named as that day,
  // not as a new event: nothing is added when it is decided.
  const waitsForSeries = item.kind === 'invite_new' && !!d.occurrence;
  const kindLabel = waitsForSeries ? (d.method === 'CANCEL' ? 'Cancelled day of an emailed repeating event' : 'Changed day of an emailed repeating event')
    : item.kind === 'invite_new' && !d.isInvitation ? 'New emailed event' : KIND_LABEL[item.kind];

  const run = async (action) => {
    setBusy(true);
    try {
      if (item.kind === 'subscription' && action.name === 'remove' && !(await askConfirm({
        title: 'Remove this subscription?',
        body: 'The calendar and the events it saved are deleted.',
        confirmLabel: 'Remove and delete events',
        danger: true,
      }))) return;
      const send = () => api(action.path, { method: action.method || 'POST', body: action.body || {} });
      const res = item.kind === 'subscription' && action.name === 'keep_updating'
        ? await stepUp.run('keep this subscription updating', send) : await send();
      if (!res) return;
      if (res.settings) adoptSettings(res.settings);
      const accepted = action.name !== 'dismiss';
      if (action.name === 'reopen') {
        // Show again: a dismissed notice back among the open ones; nothing else changes.
        toast('Shown again in Review.');
        loadReviewCount();
        invalidateRecords();
        return;
      }
      if (item.kind === 'rsvp' && action.name === 'dismiss') {
        toast('Dismissed without answering. You can still answer from the event.');
        loadReviewCount();
      } else if (item.kind === 'rsvp') {
        const out = rsvpOutcome(res || {}, d.via);
        toast(out.text, { error: !!out.error });
      } else if (item.kind === 'duplicate') {
        // Undo puts the pair back as it was (its own entry, never the latest).
        // "Same event" on copies now apart keeps them linked, and both still show while their times differ.
        toast(action.name !== 'linked' ? 'Kept as separate events'
          : d.moved ? 'Kept as the same event. Both show while their times differ.' : 'Shown as one event from now on',
        { undo: entriesOf(res) });
      } else if (item.kind === 'subscription' && action.name === 'dismiss') {
        // Acknowledged, not decided: the feed stays paused, and its notice comes back if that changes.
        toast('Notice dismissed. The feed stays paused; its saved events stay visible.');
      } else if (item.kind === 'subscription') {
        // Removing deletes a calendar, which undo puts back; the others are log-only.
        toast(action.name === 'keep_updating' ? 'Calendar updates resumed' : action.name === 'remove' ? 'Subscription removed' : 'Saved events kept as a local calendar', { undo: action.name === 'remove' ? entriesOf(res) : [] });
        await loadCalendars().catch(() => {});
      } else if (item.kind === 'plugin') {
        toast(action.name === 'enable' ? 'Plugin turned back on' : 'Plugin left off');
      } else if (item.kind === 'mail_error') {
        toast('Notice dismissed. The original email remains in your mailbox.');
      } else if (item.kind === 'mail_limit') {
        toast('Email automation notice dismissed');
      } else if (item.kind === 'model_limit') {
        toast('AI notice dismissed');
      } else if (item.kind === 'google_differs') {
        toast('Notice dismissed. The calendar here shows what Google Calendar stores.');
      } else if (item.kind === 'google_empty') {
        toast('Notice dismissed. Nothing was removed.');
      } else if ((item.kind === 'google_read_only' || item.kind === 'google_not_shown') && action.name === 'check') {
        // Check again: the level Google gave just now, said plainly; the calendars and Review follow it.
        toast(accessCheckWords(res && res.googleAccessRole, d && d.access));
        await loadCalendars().catch(() => {});
        loadReviewCount();
      } else if (item.kind === 'google_read_only' || item.kind === 'google_not_shown') {
        // Dismissed, not resolved: the calendar stays read-only until Google says otherwise.
        toast('Notice dismissed. The calendar stays read-only here until Google Calendar allows changes again.');
      } else if (item.kind === 'google_half' && action.name === 'dismiss') {
        // Acknowledged, not decided: the change stays half done, and the event's own details say so.
        toast('Notice dismissed. The change stays half done; the event says so and leads back here.');
      } else if (item.kind === 'google_half') {
        // Put back is all or nothing: a series changed at Google since
        // refuses it whole (409), and its words arrive through the catch.
        toast(action.name === 'finish' ? 'Finished in Google Calendar' : 'Put back in Google Calendar', { error: false });
        await loadCalendars().catch(() => {});
      } else if (item.kind === 'invite_new') {
        if (!accepted) {
          toast('Dismissed. Nothing was added.');
        } else if (res && res.reply) {
          const out = rsvpOutcome(res.reply, 'mail');
          // A reply that went (or may have) can't be taken back from here;
          // one that didn't is undone with the add.
          const went = res.reply.sent || ['sending', 'uncertain'].includes(res.reply.reason);
          toast('Added. ' + out.text, { error: !!out.error, undo: went ? [] : entriesOf(res), note: went ? (res.reply.sent ? 'Reply sent' : 'Reply may have gone') : null });
          loadReviewCount();
        } else {
          toast((d.isInvitation ? 'Added as a Maybe. You have not replied.' : 'Added to your calendar.')
            + (res.settings ? ' Sender approval saved.' : ''), { undo: entriesOf(res) });
        }
      } else {
        toast(
          accepted ? (d.occurrence ? (d.method === 'CANCEL' ? 'That occurrence is skipped; the rest of the repeating event is unchanged' : 'Applied to that occurrence; the rest of the repeating event is unchanged') : d.method === 'CANCEL' ? (res && res.removed ? 'Cancellation accepted; the event was removed' : 'Cancellation accepted') : 'Change applied') : 'Dismissed. Your calendar is unchanged',
          { undo: accepted && item.kind === 'invite_change' ? entriesOf(res) : [] },
        );
      }
      invalidateRecords();
      refreshWindow();
    } catch (e) {
      // A 409 can close a gone/stale item, or refresh its differences after an
      // owner edit. The server message says which and the list reloads either way.
      // A Put back refused (google_changed_since) names each series and Finish:
      // its words are shown whole, and long enough to read.
      toast(e.message || 'Failed', { error: true, duration: e.code === 'google_changed_since' ? 15000 : undefined });
    } finally {
      setBusy(false);
      await onChanged();
    }
  };

  const openOptions = item.kind === 'subscription' && d.calendarId
    ? () => set({ route: 'calendar', manageCal: d.calendarId })
    : null;
  // The provider refused on billing or quota: the fix is outside the app,
  // and Settings, System shows the job's last answer from it.
  const openSystem = item.kind === 'model_limit' && /provider_refused$/.test(d.reason || '')
    ? () => set({ route: 'settings', settingsTab: 'system' })
    : null;
  const open = item.link ? () => { set({ route: 'calendar' }); openOccurrence(item.link.instanceId, item.link.at); } : openOptions;
  return html`<div class=${'bc-review-card' + (item.status !== 'open' ? ' is-decided' : '')}>
    ${stepUp.prompt}
    <div class="bc-review-head">
      <span class="bc-review-kind" title=${kindLabel}><${Icon} name=${KIND_ICON[item.kind] || 'proposals'} size=${13} /></span>
      ${open
        ? html`<button type="button" class="bc-link-btn bc-review-title" title=${item.title} data-opens-event=${item.link ? '' : undefined} onClick=${open}>${item.title}</button>`
        : html`<span class="bc-review-title" title=${item.title}>${item.title}</span>`}
      <span class="bc-review-age" title=${item.createdAt ? new Date(item.createdAt).toLocaleString() : ''}>${item.createdAt ? fmtSince(item.createdAt) : ''}</span>
      ${item.status !== 'open' && html`<span class="bc-badge">${item.status}</span>`}
    </div>
    ${/* The title has the top line to itself. When and where share the line
         under it: the time is always whole, the location gives way. */ ''}
    ${(item.kind === 'rsvp' || item.kind === 'invite_new') && html`<div class="bc-review-where">
      <span class="bc-review-when">${whenLine(d)}</span>
      ${d.location && html`<span class="bc-review-place" title=${d.location}>${d.location}</span>`}
    </div>`}
    ${item.kind === 'duplicate' && !d.moved && html`<div class="bc-review-where">
      <span class="bc-review-when">${d.a.start === d.b.start ? fmtWhen(d.a.start) : fmtWhen(d.a.start) + ' and ' + fmtWhen(d.b.start)}</span>
    </div>`}
    ${/* Copies that moved apart: each copy's calendar and when it is now. */ ''}
    ${item.kind === 'duplicate' && d.moved && html`<div class="bc-review-where">
      <span class="bc-review-when">${'On ' + d.a.calendar + ', ' + fmtWhen(d.a.start) + '; on ' + d.b.calendar + ', ' + fmtWhen(d.b.start)}</span>
    </div>`}
    <div class="bc-review-body">
      <span class="bc-review-summary">${item.summary}${(item.kind === 'invite_change' || item.kind === 'invite_new') && d.from ? html` <span class="bc-review-sender" title="The address this email came from. Email senders are not verified.">Sent from ${d.from}</span>` : ''}${item.kind === 'invite_new' && READ_BY[d.tier] ? html` <span class="bc-review-reader" title=${READ_BY[d.tier][1]}>${READ_BY[d.tier][0]}</span>` : ''}${item.kind === 'invite_change' ? html` <span class="bc-review-sender" title="The organizer's calendar numbers each version of an invitation, raising it when the time, place or details change. A version older than the one on your calendar is not applied.">${d.method === 'CANCEL' ? 'Cancellation' : 'Updated invitation'} (v${(d.sequence || 0) + 1})</span>` : ''}</span>
      ${(item.actions.length > 0 || openOptions || openSystem) && html`<span class="bc-review-actions">${item.actions.map((a, i) => html`<button
        key=${a.name} type="button" disabled=${busy}
        class=${a.quiet ? 'bc-link-btn bc-review-quiet' : 'bc-btn' + (i === 0 ? ' bc-btn-primary' : '')}
        onClick=${() => run(a)}
      >${a.label}</button>`)}${openOptions && html`<button type="button" class="bc-btn" disabled=${busy} onClick=${openOptions}>Calendar options</button>`}${openSystem && html`<button type="button" class="bc-btn" onClick=${openSystem}>System settings</button>`}</span>`}
    </div>
    ${item.kind === 'invite_new' && item.actions.some((a) => a.name.startsWith('approve_')) && html`<p class="bc-muted">Always add also adds this event, without sending a reply.</p>`}
    ${waitsForSeries && item.status === 'open' && html`<p class="bc-muted">Nothing to accept until the repeating event is added.</p>`}
    ${item.kind === 'mail_error' && html`<p>${d.reason || 'The email could not be decoded.'} This notice stays until you dismiss it.</p>`}
    ${item.kind === 'google_differs' && (d.lines || []).length > 0 && html`<ul class="bc-review-lines">${d.lines.map((l) => html`<li key=${l}>${l}</li>`)}</ul>`}
    ${item.kind === 'invite_change' && d.diff && d.diff.length > 0 && html`<${DiffRows} diff=${d.diff} />`}
  </div>`;
}

export function ReviewPage() {
  const [undoSeq, latest] = useOwnList();
  const [items, setItems] = useState(null);
  const [showDecided, setShowDecided] = useState(false);
  // Where older items continue, and which load's list it belongs to: a
  // further page adds to that list only (lists.js).
  const [cursor, setCursor] = useState(null); // {before, of}

  const load = async (more = false) => {
    const page = more ? cursor : null;
    if (more && !page) return;
    try {
      const data = await latest(api('/review?status=' + (showDecided ? 'all' : 'open') + (page ? '&before=' + page.before : '')), page ? page.of : undefined);
      setItems((previous) => pageItems(previous, page, data.items || []));
      setCursor(data.nextBefore ? { before: data.nextBefore, of: latest.current() } : null);
      loadReviewCount();
    } catch (e) {
      if (superseded(e)) return;
      toast('Load failed: ' + e.message, { error: true });
      if (!page) setItems([]);
      setCursor(pageFailed(page, cursor));
      loadReviewCount();
    }
  };
  useEffect(() => { load(); }, [showDecided, undoSeq]);

  return html`<${PageShell}
    title="Review"
    note="What is waiting on you: paused calendar updates, changes organizers emailed, invitations you have not answered, automation safety notices, and plans your plugins suggest. Paused feeds keep their saved events until you decide what to do."
  >
    <div class="bc-proposal-filters">
      <button type="button" class="bc-srcchip${showDecided ? '' : ' is-on'}" onClick=${() => setShowDecided(false)}>Waiting</button>
      <button type="button" class="bc-srcchip${showDecided ? ' is-on' : ''}" onClick=${() => setShowDecided(true)}>All</button>
    </div>
    ${items === null && html`<${Skeleton} rows=${4} />`}
    ${items !== null && items.length === 0 && html`<${EmptyState}
      text=${showDecided ? 'Nothing has needed a decision yet.' : 'Nothing is waiting on you.'}
      actions=${[['Subscribe to a calendar', () => set({ createDrawer: { kind: 'subscribe' } })]]}
    />`}
    ${(items || []).map((item) => (item.kind === 'proposal'
      ? html`<${ProposalCard} key=${item.key} p=${item.detail} onChanged=${load} />`
      : html`<${ReviewCard} key=${item.key} item=${item} onChanged=${load} />`))}
    ${cursor && html`<button type="button" class="bc-btn" onClick=${() => load(true)}>Show older notices and decisions</button>`}
  </${PageShell}>`;
}
