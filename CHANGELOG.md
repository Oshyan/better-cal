# Changelog

Better-Cal uses [semantic versioning](https://semver.org). Minor versions bring features, and patch versions generally bring bug fixes and refinements, security fixes included. Every release is a git tag (`v1.0.0`) and a GitHub release; the running version is the `VERSION` file at the repository root, which the Settings page shows. Database migrations always run forward, so you can skip versions. A major version is one you may need to act on, such as a changed install layout or a dropped PHP version; within 1.x any version updates from any earlier one. [Updating](docs/install.md#updating) has the steps, with a backup first and what to do if something goes wrong.

Security fixes are tracked privately as GitHub security advisories until they ship, then published; [SECURITY.md](SECURITY.md#past-advisories) lists past advisories with the affected and patched versions.

## 1.5.10 (2026-11-30)

Structure and speed: less code, fewer statements per request, and a list of rough edges smoothed. Beyond what is listed here, nothing you see changes.

**Speed**
- **CalDAV reports read events in batches.** On a large test calendar a week's report went from 165 to 125 ms and a year's from 278 to 185 ms.
- **Repeating events that ended on a date before the days shown are skipped** when reading them. A month went from 178 to 162 ms on the same test calendar.
- **The agenda scrolls more smoothly on a phone:** about a third as many slow frames in the same recorded scroll. Only the days near the screen are drawn.
- **A start or reload asks for its events sooner,** beside the other start-up requests.
- Finished background jobs are kept a day (failed ones a week), a feed that fails is retried soon only after a timeout or a server error, and the CalDAV sync log drops rows a newer one replaces.
- Settings, System says whether PHP's code cache (OPcache) is on.

**Repeating events**
- **A drag or a resize asks once, in one panel:** This event, This and following or All events as a switch, with what the change does written out and a button named for the choice. Long lists of days changed earlier are folded.

**Phone**
- **Back after leaving the editor closes the event, not the app** ([#331](https://github.com/Oshyan/better-cal/issues/331)), for an event opened from the calendar, from search or from its trip.
- A page's back link and title stay in place as it scrolls.

**Offline and slow connections**
- **A slow load no longer puts an older copy back** over a change you just made. Saved data fills only days that have nothing yet, and is asked for again.

**Keyboard**
- **Shortcuts work wherever the focus is** (after clicking a calendar's checkbox, with Caps Lock on), except while typing.
- The shortcuts list shows "/" between keys that each work and "+" between keys held together. Tooltips name each control's key.
- Delete or Backspace on an open trip asks what its menu's Delete asks.

**Smaller things**
- A trip with no events moves when dropped and deletes without a question.
- A panel that opens for typing has the cursor in its first field, every time it opens.
- A Review item's title has its own line, and hovering shows all of it.
- With no MapTiler key, maps use OpenStreetMap's tiles, so a new install shows a map at once.
- Undoing a plugin's run says what it undid and what it left.

**Month view**
- **Weeks are easier to tell apart.** The line above each week is heavier than the lines between days. A month's start and a holiday color that same line.
- Today is the filled date and the tint, with no outline.

**The same event on two calendars**
- **Your default calendar's copy is the one shown.** After it, a new setting decides: Settings, "When the same event is on two calendars, show the one on", My calendars here (the default) or Google Calendar.
- **A copy moved to another day shows on that day,** and reminds. Review asks: "Shown as one event until one copy moved. Still the same event?"
- **Undo after "Not the same" and after either answer in Review.**
- **Search lists the copy on a calendar you show,** never one on a hidden calendar, and says "also on" with the other calendars; click a name to open that copy.
- **An event's "Also on" line says "Open that copy" and "Not the same"** in words, in place of a clickable calendar name and a bare X.

**What an upgrade changes or loses**
- Nothing is lost. Two migrations: two columns on the pairs of duplicates, and two indexes on background jobs. Nothing is rewritten.
- **An install older than 1.0 is refused.** Update it to a release from 1.0 through 1.5.9 first.
- Pairs linked before the update carry no record of the times they were linked at, so one whose copies are now apart is asked about once in Review.
- With the update, the copy on your default calendar, then on your own calendars, shows in place of Google's; Settings switches it back.
- A plain Undo of a change more than seven days old is refused, as its button already said.
- A sidebar width last set before 1.4.3 goes back to the default until you drag it again.

For API users ([docs/api-contract.md](docs/api-contract.md)): a date or time that does not exist (30 February, hour 24), or one not in plain ISO form, is answered 400 on events and on a person's times; `DELETE /events/:id` on a repeating event must name its `scope`; `GET /config` no longer has `seriesPlans`; `GET /system/health` has `opcache`; a Review notice is dismissed at `POST /review/notices/:id/dismiss` only; `dupOrder` on linked occurrences; `dupes` lists only copies that still meet in time; `duplicateShows` in settings; a Review `duplicate` item's `detail.moved`; `POST /duplicates/:pairId` is undoable.

## 1.5.9 (2026-11-16)

Google calendars, finishing what 1.5.7 started: one day of a repeating event, and Undo. Also a location's text read before any lookup, and more kept about where an event came from.

**Google calendars**
- **One day of a repeating event gets the choice a single event got in 1.5.7.** A change in Google Calendar to another day, or to something you are not changing, no longer stops yours: it goes through, and the toast says what was kept. A change to the same thing asks, Cancel or Overwrite, and says whether that day or the whole repeating event changed. A delete asks over any change to that day.
- **Undo of an edit to one event or one day goes back the same way.** It no longer refuses because something else changed in Google Calendar. It asks only when what it would put back was changed again, showing both values, with Cancel or Undo anyway.
- **Marking one day Maybe and then Planned again works.** It answered "not found" and showed Maybe until the next check; the same for a day's title or time put back to the repeating event's.
- **An event you make on a Google calendar no longer shows as new** for its first day.
- Not yet covered, as before: undo of a change to all events ([#235](https://github.com/Oshyan/better-cal/issues/235)).

**Places**
- **Text that names no place is never looked up:** a link, a meeting service, a phone number, "location comes later", a room by itself. The event shows the text with no pin and no Directions, unless you placed it on the map yourself.
- **An address is found after a dash, @, / or | as well as a comma,** and typed coordinates are used as they are.
- A note after a venue ("with Alex") is left out of the lookup.

**Import**
- **An import leaves out a day you deleted from a repeating event,** and a day you moved to another calendar or kept as an event of its own, and says which: "1 left out because it is now in 'Work'".

**Undo, Activity and people**
- **A refused undo names the day and the later change in its way.**
- **Activity names the API key behind a change,** also after the key is revoked.
- **Merging two people by renaming one keeps both sets of notes** and everything else either had.
- "Repeating event" wherever the app said "series".

**The app**
- **After an update the app reloads by itself** when nothing would be lost. With an editor, a draft or a question open it offers instead, and reloads once that is closed.

**Kept from now on**
- An event made out of another keeps where it came from: a day moved to another calendar or kept as an event of its own, the later part of "this and following", a copy. The import above reads it; nothing else shows it yet.

**What an upgrade changes or loses**
- Nothing is lost.
- Days moved, splits and copies made before the update carry no link to where they came from, so an import counts a day moved earlier as removed. Changes made before the update name no API key, and events made on a Google calendar before it stay recorded as arriving from Google.
- In the editor, a day's own values are labelled "location" and "notes".

For API and plugin users ([docs/api-contract.md](docs/api-contract.md)): a change to one day of a repeating event takes `over` and answers with `kept` or 409 `google_changed` (with `day` and each field's `from`); `POST /activity/:id/undo` takes `over`; `POST /undo` takes `past`, and its refusals carry `entry`; `cameFrom` and `noPlace` on an event; `movedAway` and `keptAsOwn` on an import's answer; `key` on an Activity entry.

Operators: two migrations (new columns only, nothing rewritten); `update.php` or the update page as usual.

## 1.5.8 (2026-11-16)

Everyday use: quick add, search, tags, filters, phones and calendar apps, and plainer words throughout.

**Quick add and pasted links**
- **A street address after "at" is the place,** city and all, and leaves the title: "Lunch tomorrow 3pm at 123 Example St, Springfield" is "Lunch". Type it with capitals; a venue's name stays in the title as before.
- **A comma before "with" keeps the place:** "at Sample Theater, with Alex".
- **"A week from Friday", typed on a Friday, is two weeks out,** with or without the "a", and short day names work everywhere: "3 weeks from Mon", "fri after next".
- **A pasted event link works with tracking or an invitation code on the end,** and the saved link drops the tracking.
- **Place search asks your next service when the first only knows places far away,** nearby ones first. A venue the map lacks is placed by the address after its name, never at the middle of town.
- Repeats of more than 99: "Replace water filter every 120 days".

**Search and the event panel**
- **Search opens on All, every calendar, every time.** A choice applies to that search only, and upcoming matches always come before past ones.
- **With an event open in the side panel, one click opens another** from search or anywhere else, and search's own controls, menus and dialogs work on the first click.

**Views and editing**
- **Day view's all-day bars drag to another day and resize,** as week view's do. A drag picked up at the edge of a view no longer scrolls before it has moved, and the original fades while you drag, in every view.
- **Show as Busy or Free** in the editor. Free events from feeds, files, phones and Google Calendar stay free and are passed on as free. A new all-day event on a Google calendar is Free, as Google Calendar makes it.
- **The repeat choice reads as a sentence, "Every 45 days",** up to 1,000.
- **A change to a repeating event that also picks a new place goes through.** It was refused with "The series changed since this plan was made" (since 1.5.0).
- Empty Agenda, search and Review say what they are for, with a start on the same line.
- A keyboard shortcut no longer acts while a drawer, dialog or menu is open, so `n` cannot replace a draft you are writing. Escape still closes what is on top.
- The sidebar's Plugins group lists only plugins nothing else shows or hides; Tides follows its tide calendars.

**Tags and filters**
- **Tags can be renamed and deleted,** under Calendars, folders & tags, with Undo. Renaming onto a name that exists merges the two. Tags no event carries are no longer offered. A new name must be one you can type after #.
- **A dim or highlight filter shows on weather, holidays and other context,** and on a "+N" that hides a match.
- **Each filter's card says what it matches.** An AI prompt filter says exactly what it sends.
- **Every filter says which events its action takes: "that match" or "that don't match",** beside the action, so it reads as a sentence: "Dim events that don't match". For keyword, pattern and AI prompt filters. A new AI prompt filter starts on "Hide events that don't match", which keeps only what fits its description.

**Phones and calendar apps**
- **A reminder shows the start of the event's description, and tapping it opens straight onto the event,** without the calendar first.
- **An alarm set in a phone's calendar app is kept** as the event's own reminder.
- **An import into an existing calendar reaches phones right away.**
- The month on a phone's month view names what fills the screen, and a toast with several buttons fits.

**Duplicates**
- **Connecting a calendar whose events you already hold shows every pair once.** The duplicate check no longer stops at 5,000 pairs or repeats one notice; when it does leave something out, Settings says which calendars and what to do. On a busy day it compares each event with the nearest first.

**Words**
- **"In Google Calendar" wherever the calendar is meant;** "Google" alone is your account. Activity says what changed when a repeating event moves, and Review's previews keep their paragraphs.
- A half-done change that Finish cannot complete says so in Review, with Put back as the way out.
- A Google calendar shown only as busy times no longer reports as a failing feed.

**What an upgrade changes or loses**
- No filter changes: existing AI prompt filters are set to "that don't match", which is what they always did.
- The remembered search choice is gone. A Tides row you had unchecked no longer hides its shading; the tide calendar's setting does.
- The first reminder tapped after the update, with the app left open from before, only brings the app forward. Reopen it once.
- Finish or put back any half-done change to a Google calendar before updating.
- Existing events read as Busy until their calendar is next checked.

For API and plugin users ([docs/api-contract.md](docs/api-contract.md)): `showAs` on an event and `newShowAs` on a calendar; `appliesTo` on a filter; `GET /tags`, `PATCH /tags/:id`, `DELETE /tags/:id`; `BETTERCAL_LIMIT_DUPLICATE_LINKED_EDGES` is gone.

Operators: two migrations (a column each; existing AI prompt filters get their side filled in, nothing else is rewritten); `update.php` or the update page as usual.

## 1.5.7 (2026-11-15)

A change to one event on a Google calendar that someone changed in Google Calendar since you last saw it no longer stops with "Refresh and try again". It is on from the update.

- **A change in Google Calendar to something you are not changing just stays.** Your change goes through, and the toast says what else changed there and was kept, with its value.
- **A change to the same thing asks you.** It names what changed, shows what Google Calendar holds now and what your change would make it, and offers Cancel or Overwrite. Cancel saves nothing; a change made in the editor stays there, and Save then sends it, since you have seen what Google Calendar holds.
- **Two questions at once are asked one after the other,** each naming its event; one that waited reads Google Calendar again before it shows.
- **A delete asks over any change in Google Calendar,** showing what changed, with Cancel or Delete. The event stays on screen until the answer comes, so Cancel leaves you where you were.
- **The question's buttons are full-size touch targets on phones.**
- **A saved edit shows at once.** The editor closes, the calendar shows the change and the toast says it together, without waiting for the calendar to load again.
- **Toasts for a change sent to Google say "here and in Google Calendar".**
- **An event in another time zone shows that zone on its hover card,** and moving it by days keeps its clock time across a daylight saving change.
- Where a change to a repeating event names what its days keep or take, it says Planned or Maybe instead of "status".
- Not yet covered, refused as before: one day of a repeating event ([#268](https://github.com/Oshyan/better-cal/issues/268)).
- For API and plugin users ([docs/api-contract.md](docs/api-contract.md)): list answers carry `tzid`; a PATCH answer for an event in no series carries `occurrence`; a change to one Google event takes `over` and answers with `kept`, 409 `google_changed` or 400 `client_outdated`.
- For maintainers: the Google probe's reports hold nothing of an event the probe did not make ([#279](https://github.com/Oshyan/better-cal/issues/279)), the benchmark works in a folder inside the checkout ([#280](https://github.com/Oshyan/better-cal/issues/280)), and CI runs the edit harness as shipped.
- A release no longer includes the tools that check the code (the edit harness, the stand-in for Google, the version comparison, the gate script): about 340 fewer files on an install ([#294](https://github.com/Oshyan/better-cal/issues/294)).
- For maintainers: the database suite and the edit harness run with undo of a change to all events on Google off, as it ships; the tests of that undo turn it on themselves ([#290](https://github.com/Oshyan/better-cal/issues/290)).
- An upgrade from 1.5.6 loses nothing. A tab left open from 1.5.6 shows no question until it is reloaded: its changes are read against the event as stored, as 1.5.6 read them. A delete now waits for the server's answer before the event leaves the screen, usually well under a second.

Operators: no migrations; `update.php` or the update page as usual.

## 1.5.6 (2026-11-14)

Google calendars, after replaying Better-Cal's own requests against Google and probing what it does: fixes, one rule for a change to all events (read back, then send every day that is not as you asked), and access that is read from Google and said plainly.

- **A repeating event is no longer switched between timed and all-day where Google Calendar would stop showing some of its days.** Google does this, undocumented, when a day of the event has its own changes or was deleted and the event's time is midnight in UTC (09:00 in Tokyo, 16:00 or 17:00 in Los Angeles). Better-Cal now says so before sending anything, names the days, and gives the way that works: move the event's time first, then switch.
- **A day with its own time or length keeps it** when you change something for all events of a repeating event (its time, its zone, its first day). Google moved the day's start and left its end, and Better-Cal kept that: the day ended up the wrong length, at Google and here, with nothing said. After its change to the event Better-Cal now reads back what Google holds and sends every day that is not as you asked, whatever Google did to it.
- **A day keeps its own notes** when you change something for all events of a repeating event that has no notes itself (a link, its title, its time, how often it repeats), and when you answer a repeating invitation. Google cleared them, and Better-Cal kept what Google had. Known limit: the notes sent back are Better-Cal's cleaned copy of them, so markup Google held (a non-breaking space, a link's attributes, text in angle brackets) can come back changed.
- **A change that would leave a repeating event only deleted days is refused,** on every calendar, as one that leaves no days is ("Delete it instead?"); for "this and following" it says so of the days from then on. Google deleted the whole event. "This and following" from the first day still showing is the whole event's change, even when earlier days were deleted.
- **A change to all events that writes more than one day no longer stops half done** on Google's own bookkeeping, or because a day was changed in Google Calendar in the seconds it is being sent: the last write wins, as documented. Where Google ends up holding something other than you asked, Activity and Review say what it holds and what you asked for, with both values.
- **Finish sends the rest of a half-done change as it was planned.** Where Google no longer holds the event as the change left it and had already taken the change to the event itself, Finish sets every day as the change has it and lists each day it changed, with what Google held and what Finish set. A day changed in Google Calendar between the stop and Finish is replaced there and named in that list; before, Finish tried to keep it, and could keep Google's own leftovers with it.
- **A Finish or Put back that fails no longer spoils the change.** After a Put back that failed part way, a later Finish could lose a day's own changes without saying so. After a Finish that was refused before it wrote anything, a change someone had made in Google Calendar could be taken for the change's own, and the next Put back went over it without saying so. Both now work from the change as it was first recorded, and a run that wrote nothing no longer changes what the change is compared with.
- **Known limits of Finish and Put back,** each rare, to go when they are rebuilt ([#274](https://github.com/Oshyan/better-cal/issues/274)): Finish brings back an event that was deleted in Google Calendar after the change stopped. Finish sends the event's own fields again, so a title set in Google Calendar in the seconds after the change's own write is replaced. A Finish that fails after Google took one of its writes can still leave a change made in Google Calendar taken for the change's own, so a later Put back goes over it without saying so. Where the connection dropped, or access fell to busy times only, right after a write, Finish or Put back can say the event changed in Google Calendar when it did not. A switch between timed and all-day whose first write did not arrive, on an event someone then changed in Google Calendar, can end with neither Finish nor Put back able to complete; the notice can then only be dismissed.
- **One day of an all-day repeating event can take a time** on a Google calendar.
- **A repeating event that starts in the hour a spring clock change skips no longer gains an extra first day** when something changes for all events ([#252](https://github.com/Oshyan/better-cal/issues/252)), and a switch between timed and all-day and back completes in one go ([#256](https://github.com/Oshyan/better-cal/issues/256)). Both were known limits of 1.5.5.
- **Undo's refusals read as one sentence,** without "Undo failed:" in front of one that already says what happened.
- **Better-Cal notices when your access to a Google calendar changes, and says so.** When Google lowers this account to view only or busy times only, or stops showing the calendar, Activity and a Review notice say it once and the calendar works read-only here until editing is given back; then changes and undo work again. A change you try is checked with Google first, so it is never refused on an old reading, and **Check again** in Review and in the calendar's settings asks Google now.
- **Tags and reminders for all events, or from a day on, can be set on a Google calendar you can only view,** as they already could for one day. They are held here alone, and the check before the change refused them.
- **At busy times only, events here stay as they were.** Google then shows this account times without titles; that listing is no longer applied over what Better-Cal holds.
- **Every Review notice can be dismissed,** a change left half done at Google and a paused subscription included. Dismiss means you have seen it and changes nothing else; Review's history lists it with **Show again** while what it reports still holds.
- Maintainers: `tools/google-probe` ran three times on 2026-11-13 ([findings](docs/design/research/google-series/probe-2026-11-13.md)), and the stand-in for Google now hides days, clears notes and cancels a series as Google does. The stand-in reads whether a date is a day of a rule from the rule itself, not from its 730-item listing, and the harness no longer moves a start past the editing horizon ([#278](https://github.com/Oshyan/better-cal/issues/278)). The harness's shrinker no longer stops on a case with no edit, and its interleaving mode refuses `--product` instead of ignoring it.

**What the upgrade loses:** a change left half done by 1.5.5 that had already brought a deleted day back keeps it back after Finish; Put back restores it. A half-done switch between timed and all-day at such a time may be refused by Finish with the new sentence, which then says to Put back first; if the event was also changed in Google Calendar meanwhile, neither completes and the notice can only be dismissed. A day whose notes or end time 1.5.5 had already lost in a half-done change stays as it is after Finish. Nothing else: no event, tag, person or setting changes.

Operators: no migrations; `update.php` or the update page as usual.

## 1.5.5 (2026-11-10)

Google calendars, CalDAV and undo after an outside review and a round of independent bug hunts: every request to Google is conditional, a change that stops half way can be finished or put back, a day keeps what only Better-Cal holds for it, and an undo refuses with its reason where it can't be sure which day it is about ([roadmap](ROADMAP.md#15-one-engine-under-the-calendar)).

- **An event on a Google calendar can be switched between timed and all-day.** Google refused the request Better-Cal sent ("Invalid start time"), for single events, single days and whole repeating events. The request now also clears the time, or the date, the event no longer has, which is what Google accepts.
- **A CalDAV app's change to a repeating event keeps its edited days.** A time change sent by a CalDAV client deleted the days it sent nothing for, with their tags and reminders. Those days are now kept, moved or merged, as a feed poll does, and named in Activity when something does go.
- **A day's tags and people follow its repeating event from every direction:** a CalDAV write, an import, a poll, Finish, Put back, and the undo of a deleted or merged person.
- **Answering a repeating invitation on a Google calendar no longer shows its deleted days again** until the next poll.
- **A day moved by its date alone off a spring-forward day shows at the event's clock,** not an hour off, and follows later time changes.
- **A day named in a file, feed or emailed update is read under its repeating event:** one sent as a whole day under a timed event lands on its own date, also west of UTC.
- **A day you were invited to on its own joins its repeating event** when that arrives, instead of being deleted with its tag.
- **An import leaves out events you deleted here before, and says how many.** It used to count them as already there and say nothing. This covers a deleted event and a deleted repeating event; one deleted day of a repeating event is not covered yet (see the known limits).
- **Undo refuses where it can't place the day.** A change to one day of a repeating event that was since moved, re-zoned or switched between timed and all-day is refused with a sentence naming the change, where it could act on the neighbouring day. "Undo anyway" is no longer offered for these.
- **Undo of a change to all events on a Google calendar waits for 1.5.6.** Activity says so where its Undo would be, and the plain Undo steps past such a change to the one before it.
- **Half done at Google:** Finish keeps what was changed in Google Calendar meanwhile when your change leaves every day where it was, and otherwise names each thing that was lost and why. Keeping a calendar as a copy, or deleting it, closes a half-done change that can no longer run.
- **Refusals and Finish's notes are in plainer words,** and Activity shows in full why an entry can't be undone.
- **Marking a person as here works** (the database column never learned that kind).
- **An unchanged feed is not read again,** and Google's access token is shared between the worker and the browser, so outside connections do less.
- Maintainers: `tools/google-probe` ran again on 2026-11-10 ([findings](docs/design/research/google-series/probe-2026-11-10.md)); the stand-in for Google now refuses what Google refuses. The edit harness can run with whole-series undo off, as shipped (`--series-undo off`), checks the link rule and provider identity over all data after every step, and has an interleaving mode with its own probes. Standing rules for contributors and agents are in [AGENTS.md](AGENTS.md).

**What the upgrade loses:** undo for changes made before the upgrade. Entries recorded by earlier versions stay in Activity and say why they can't be undone (at most a week of undo). Nothing else: no event, tag, person or setting changes.

**Known limits:**

- Right after a change to all events on a Google calendar, the plain Undo may reach an older change to one day that it can no longer place, refuse it, and keep stopping there. Undo other entries from the Activity page.
- A half-done change that can be neither finished nor put back is cleared by deleting its calendar here or keeping it as a copy. A "Leave as Google has it" action comes in 1.5.6.
- When your access to a Google calendar is taken away at Google, Better-Cal does not notice; deleting the calendar here is the way out.
- The timed and all-day switch on Google works for a single event and for a repeating event switched for the first time (checked on a live install after release). Switching a repeating event that has a deleted day back to a form it had before stops half done; Finish in Review completes it correctly ([#256](https://github.com/Oshyan/better-cal/issues/256)).
- An import can still bring back a single day of a repeating event that you deleted here, when the file carries that day as an edited one ([#255](https://github.com/Oshyan/better-cal/issues/255)). Older than this release.
- "Undo anyway" on a change to one day's time, after its repeating event was since made all-day or moved, can leave that day with times that don't fit the event ([#254](https://github.com/Oshyan/better-cal/issues/254)). The plain Undo refuses, as it should; only the forced one goes wrong. Older than this release.
- A repeating event on a Google calendar that starts in the hour a spring clock change skips gains one extra first day when a field is changed for all events ([#252](https://github.com/Oshyan/better-cal/issues/252)). Rare, older than this release, and the extra day can be deleted.

Operators: migrations 070 to 078 (the Google token on its account, half-done changes' plans, edited days placed by their own fields, feed validators, the person kinds, the journal's format, and each edited day's own-fields list filled where 1.5.0 to 1.5.4 left it empty); `update.php` or the update page as usual.

## 1.5.4 (2026-11-07)

Google calendars go onto the same series model as local ones, after a probe of what Google actually does with recurring events, and every change made to a Google calendar undoes. An event can keep its clock time in any zone ([roadmap](ROADMAP.md#15-one-engine-under-the-calendar)).

- **Repeating events on Google calendars take every change a local one does** ([#172](https://github.com/Oshyan/better-cal/issues/172)): drags that rewrite the rule, "this and following", delete following and answers from a day on. Each change is sent to Google and read back, edited and skipped days are carried where Google drops them, and the calendar shows what Google stores; a change that stops half way is listed in Review with Finish and Put back. A day Google holds at the series' own values is an ordinary occurrence here, an event with no link of its own no longer shows Google's page as its link, and deleting a series removes its edited days at Google with it.
- **Changes to Google calendars undo** ([#172](https://github.com/Oshyan/better-cal/issues/172)): a change for all events, this and following, an answer from a day on, a new repeating event or a series deleted has Undo in its notice and in Activity, sending the series back to Google as it was and keeping its tags, people and edited days' own fields here. A change to one Google event undoes too: a field or time change, a delete, a new event, Planned or Maybe on an event you organize, and an invitation answer. Every undo and every edit is sent only if the event hasn't changed at Google since it was last read; if it has, you're told to refresh instead of overwriting it. Activity shows what a Google poll changed under its own Google source.
- **An event can keep its clock time in any zone** ([#167](https://github.com/Oshyan/better-cal/issues/167), what iCalendar and Apple's Calendar call a floating time): "Meditation 7am local time" is at 7 at home and at 7 on a trip, reminders included. Turn it on in the editor ("Same clock time in any zone"), with "local time" or "floating" after the time in quick add, or for a whole calendar's new timed events in its settings; ICS times with no zone now come in that way.
- **A choice the series dialog can't make is disabled with its reason** instead of failing after you pick it: on a Google calendar, keeping a timed day inside an all-day series; a same-moment zone reading that leaves a position no place in some months.
- **Place suggestions have to contain every word you typed:** "venue town" finds the venue instead of other things in the town, an address no longer turns up the same number on another street, a trailing town or county narrows the search, and when nothing matches the dropdown says so.
- Maintainers: `tools/google-probe` runs the Google recurring-event probe against a throwaway calendar and writes a report; its 2026-11-07 run is [the contract](docs/design/series-model.md) the Google work follows, with [the survey](docs/design/google-series-survey.md) of how other handlers do it ([#225](https://github.com/Oshyan/better-cal/issues/225)). The series harness has a Google mode that runs every case against a stand-in built from that contract.

Operators: migrations 067 to 069 add the Google etag, the Google pending rows and the clock-time flag (`floating`); `update.php` or the update page as usual.

## 1.5.3 (2026-11-07)

The layered fixes since 1.4.0 are replaced by one rule per area, an unbounded series is read one whole cycle past a change, and a batch of small follow-ups from the audit of closed issues ([roadmap](ROADMAP.md#15-one-engine-under-the-calendar)).

- **One rule per area** ([#190](https://github.com/Oshyan/better-cal/issues/190)): month view's Next and Prev step from one reading of where you are, a glide ends only when it arrives or you scroll, and the agenda's Prev then Next returns to the month shown. Dragging on the time grid reads times the way a typed time is read: a moved event keeps its clock length, a resize into the repeated hour lands beside the end you held, a range drawn into the skipped hour is pushed whole, and in day view an end dragged into the next day crosses midnight. Which day an event belongs to is read in one place on the server, and the agenda has one window for its loads and its bands.
- **Editing a repeating event with no end reads one whole cycle of its rule past the change** ([#205](https://github.com/Oshyan/better-cal/issues/205)), and the dialog says what is lost or gained by class ("No 31st in some months, so Feb 15, Apr 15 and Jun 15 have no event, and 5 in every 12 months after them") instead of listing every day. Large-series edits are faster.
- **A series dragged onto a position counted from the other end takes that count:** "the second weekday" dragged to the last weekday of the month becomes "the last weekday" instead of being refused, as a fifth Tuesday already became the last Tuesday. The toast after a series change names the rule it now follows when the change rewrote it.
- **A two-hour event dragged with typed clocks to end in the hour the fall change repeats keeps its two hours;** 1.5.2 read the end as the first of the two instants and halved it.
- **Showing or hiding calendars writes no Activity entry:** it is a display preference, like the settings; Show all is the way back. Only on a calendar and a folder's All or None save in one request, and agents get `set_calendars_visible`.
- **Plugin bands come whole in one read per plugin** instead of in pages, up to 5,000 bands per plugin per request.
- **A CalDAV journal row is written in the same transaction as the change it tells about,** and a journal that cannot be written fails the save instead of leaving clients untold. The database suite reads the journal after every kind of event change ([#218](https://github.com/Oshyan/better-cal/issues/218)).
- **Security:** a write under a request is covered only by a check of the request's own credential; another account's key, or your own key under a browser session, no longer passes the write watcher ([#204](https://github.com/Oshyan/better-cal/issues/204)).
- **Review shows how each held emailed event was read** (the email's calendar file, its event data, its Google Calendar link, or the AI model), so you can check an AI reading before adding it ([#215](https://github.com/Oshyan/better-cal/issues/215)).
- **Dark mode covers the last light-only colours,** including the phone agenda's swipe actions, which keep their colours but read clearly on the dark background ([#212](https://github.com/Oshyan/better-cal/issues/212)).
- **Press `o` while an event's sheet is open on a phone** to see all of its details; it is in the command palette too ([#207](https://github.com/Oshyan/better-cal/issues/207)).
- **Response compression:** the install guide's new [Compression](docs/install.md#compression) section turns it on for Nginx, Apache and LiteSpeed, and the shipped `.htaccess` enables it where `mod_deflate` is loaded ([#210](https://github.com/Oshyan/better-cal/issues/210)).
- Quick add has tests for "every afternoon" and a series started with "from <date>" ([#220](https://github.com/Oshyan/better-cal/issues/220)).
- A feed made from a saved search says on its card in Settings when it has more than 500 matches, as the other feeds do ([#217](https://github.com/Oshyan/better-cal/issues/217)).
- The bundled front-end libraries ship their full license texts in `web/vendor/`, and the third-party notices always name the versions actually bundled ([#209](https://github.com/Oshyan/better-cal/issues/209)).
- **The calendar asks whether a window it holds has changed** and gets a one-line "no" instead of the whole window again, and a page reload or a return to a month reuses what the browser kept ([#16](https://github.com/Oshyan/better-cal/issues/16)). The ETag is the account's change cursor, and every write that changes the window moves it; the audit found two worker paths that didn't (ranking scores and geocoded coordinates), fixed. On Apache hosts that compress, the app's static files now get their 304s too.

Operators: migration 066 adds one index on events (instant); `update.php` or the update page as usual.

## 1.5.2 (2026-11-06)

Search ranks the way you'd expect, the measured comparison with 1.3 and 1.4.0 is in, and a batch of fixes that comparison and daily use turned up.

- **Search ranks in tiers:** every word you type has to be in one field, the title or the description, and results come best first: the title holding your words as a phrase, then every word whole, then every word as the start of a word ("lab da" finds "Labor Day"), then the same three for the description. A tag or a person whose name holds every word ranks with the title. Within a tier, upcoming events come soonest first and past ones newest first. The address is no longer searched, operators like quotes and plus signs are just word breaks, and a published search feed matches the same way ([how it ranks](docs/design/search-ranking.md)).
- **Search results keep the title:** the address takes only the room left after it instead of cutting it short.
- **A one-hour event typed inside the skipped hour** on the spring-change day is accepted and is an hour long, on that day and on every other day of a series ([#222](https://github.com/Oshyan/better-cal/issues/222)).
- **Activity says what a series change did:** a "this and following" edit names the day it starts from and what changed, a zone change names both zones and whether the clock or the moment was kept, and an edit of one date names that date rather than the series' first day ([#223](https://github.com/Oshyan/better-cal/issues/223)).
- **Failure emails go where your reminders go** (Settings, Send email to; the account address when blank), and the app never reads its own reminders and alerts as event email.
- **A failed model call says why:** Settings, System shows the provider's answer (a depleted credit, a quota limit), with "more" for the full message, and Review holds an "Event ranking paused" notice with a way to Settings. Filters, email reading and plugins report their reasons the same way.
- **Settings, System:** recent starts are one list in time order.
- **The measured comparison with 1.3 and 1.4.0** ([#203](https://github.com/Oshyan/better-cal/issues/203)): [the report](docs/design/comparison-1.5.md). Maintainers: `tools/compare/` (the scenarios, the replayed issues and the resource benchmark) and the series harness's `--product` adapter run it again.

Operators: migration 065 adds two full-text indexes on events and drops the old combined one (about a quarter of a second for 20,000 events; writes wait while they build); `update.php` or the update page as usual.

## 1.5.1 (2026-11-05)

"This and following" and deletes join the series model, with their plan shown first; a series can start in an hour the clocks skip; and the six Low findings of the 2026-11-04 security review are closed ([roadmap](ROADMAP.md#15-one-engine-under-the-calendar)).

- **"This and following", delete from a day on and an answer from a day on say what they will do first:** the series panel opens with the split's plan, which names what the events before that day become (their own series, ending the day before) and what the day and the rest become, with the readings as choices where there is more than one, and Change scope on every one of them. One Undo puts the whole split back. From a day you edited on its own it works too, for a delete, an answer or a relationship as well as an edit, a calendar change included: the new part moves to the calendar you picked, with its edited days. On Google calendars these wait for 1.5.2, when Google series move onto the same model; the choosers leave the option out and say so.
- **A new time, a calendar drop or a person drop for this and following or for all events shows the series' plan to confirm**, with Change scope back to the row that asked, instead of failing.
- **From an edited day, its own date, time or length can become the series' own** ([#189](https://github.com/Oshyan/better-cal/issues/189)): "All events" from a day you moved offers moving the series the same way or making that day's date the series' own, and the same for its time and its length, each choice with its dates.
- **A time typed into the editor or quick add reaches the server as typed**, so a series typed to start at 02:30 on the spring-change day starts at that clock on every other day. A series like that shows its real first day everywhere it is read (the create answer, opening the event, search, the invitations list), not the hidden day a period earlier it is stored from. API callers send `typed: {start, end, tz}` as wall clocks ([contract](docs/api-contract.md)).
- **A zone change kept at the same moment keeps every event at its own instant:** an edited day keeps the instant you set it to, a day you moved to its own date or time stays at its own moment and never a day off, with a new rule too and from a day in a zone of its own, and nothing is measured as a drag ([decisions](docs/design/decisions.md)).
- "This and following" with the end left as it was keeps the series' number of events; a new count asks whether it counts the whole series or from that day on, an end before that day is refused instead of applied, and a day made all-day and dragged along with a new count moves with the rest.
- From an edited day, a weekday list written as daily preselects moving the series the same way when adopting the day would move every event by more than a day; the threshold reads the rule's own frequency.
- **Every count shown is the events the series shows:** "Ends after 6 events" means six on the calendar, whatever the stored rule says.
- A new end typed from an edited day that cuts that day off offers the usual choice for days outside the series (keep it as its own event, or delete it), "Delete" deletes it instead of also keeping a copy, and a day kept on its own shows in the plan's coming-up list whether or not its date was sent along.
- Undoing a delete of an edited day brings back its duplicate decisions and plugin data, and an edited day a duplicate decision or a plugin's data refers to keeps its row when the series takes it back, like a day in a trip.
- Quick add offers the other reading of a day range ("Each day instead" for a range read as one event, "One event instead" for one read as a repeat) and says what it assumed beside the date or time (an am/pm it chose, a date moved to next year, a time past today moved to tomorrow, no time read); change that field to correct it. "One event instead" ends with the last day the series shows, never a day past an end typed before its start time.
- A yearly day some months lack is worded one way everywhere: "31 March, skipping February". A length-only change reads as one in the dialog, and the editor's save and the dialog's lines come from one field table.
- **CalDAV clients get time ranges from the calendar's own window** ([#202](https://github.com/Oshyan/better-cal/issues/202)): a calendar-query with a time range, and an expand request, are answered from the occurrences the calendar shows, by RFC 4791's rules, instead of every event of the calendar, every occurrence in the range included, past a thousand too.
- **Security:** the six Low findings of the [2026-11-04 review](SECURITY.md#what-has-been-reviewed) are closed by three rules. Every write a request makes is either checked against its credential in the transaction that saves it or is server bookkeeping on a fixed list; signing out, revoking a key and changing a password check and revoke in one transaction, and an undo and its CalDAV journal commit together; a plugin's edit rechecks the credential before each request it sends; and the mailbox unread search is bounded by the mailbox's size. A plugin job run after the response fails once, and is not rerun, if its credential is revoked mid-run.
- **For API callers:** a series' `rrule` COUNT and its `start` and `end` as read are what the series shows; a split (`scope:"following"` on PATCH, DELETE, `/attendance` and `/relationship`) takes `preview` and a `plan` like every other series change, and a plan-less one is 409 `series_plan_required`; on a Google calendar it is 422 `series_refused` until 1.5.2 ([contract](docs/api-contract.md)).
- A Google calendar shows its G once, in its disc (the extra colored G after its name in the sidebar is gone), and the G is redrawn and centered at every size, the event editor's calendar picker included.
- Delete, an answer or a relationship for all events from an edited day now changes the whole series, as an edit does.
- CalDAV counts every occurrence a time range has to work through, skipped ones included, against the request's budget, never misses an occurrence with no length at the edge of a window it reads, and refuses a range past the budget or with more than a thousand occurrences of one series at one moment (403, with the reason) instead of answering it short.
- **Memory on small hosts:** a CalDAV query over hundreds of ended series no longer counts each series once per window it reads against the series budget (300 ended series plus one upcoming event answered 403 with a start-only range), a finished series walk is freed at once rather than left for the cycle collector (about 67 MB of garbage on such a query), and the series walk cache is bounded by what it holds (6 MiB in all, 2 MiB per walk) as well as by how many it keeps.
- A plugin's sync, a move on its calendar and that move's undo read a time without an offset on the same clock: the Home zone, else the zone your own events use, else UTC.
- Tests pin the daily weekday list over a month boundary ([#201](https://github.com/Oshyan/better-cal/issues/201)) and mail admission's estimate of a rule with BY parts.

Maintainers: the series harness runs a seed's cases on several processes at once (`--shards N`, each on a database of its own, merged into the report and findings one process gives), and the database suite's files run at once (`BC_TEST_JOBS`, the machine's CPUs by default): a 3,000-case seed in about two minutes on 4 shards and the database suite in under a minute, with the same cases, checks and totals as before. The harness drives "this and following", delete following and an answer from a day on through the plan API like every other change, with the part's own oracle and the split's whole or part count readings (the 1.4.6 following path is no longer an accepted cause), commits every option a plan offers from the same baseline in isolated state (`--every-option`), checks each group's preselection against the design's table, runs ten hand-written action sequences checked after every step (the five the 1.5.1 issue names among them: the same moment through a first-day split, a trip series' refusals and Undo by entry, a count undone by its entry, a stale plan's 409, a new weekday with moved days kept and moved), commits the interacting pairs of options first and counts unreachable combinations, sends the typed clock for a share of timed edits (`--typed`), checks a Google split's refusal and a deleted trip's flagged stop, and has a mutation for each.

Operators: no database changes; `update.php` or the update page as usual.

## 1.5.0 (2026-11-04)

One engine under repeating events: every whole-series change goes through one model that says what it will do before it does it, and a harness that generates thousands of series and edits measures it on every push ([roadmap](ROADMAP.md#15-one-engine-under-the-calendar)).

- **Every change to all events of a series says what it will do first** ([series edits](docs/series-edits.md)): the rule before and after in words, the next dates, the end, and what happens to each edited and skipped day. Where a change can mean more than one thing, the readings are choices with their own dates: "Move every Wednesday to Thursday" or "Shift the whole weekly pattern", "On the 30th, or the last day in shorter months" or "skipping months without one", "Keep 6 events" or "Keep the end". Nothing is lost or added without the plan naming it, and a series that changed since you looked asks again. "This and following" and deletes keep their old behavior until 1.5.1 moves them onto the same model.
- **Edited days keep what you set and take the series' other fields:** rename a series and a day you renamed keeps its name (with "Give it the new title too" when you want it); move the series to 20:00 and a day you only moved to Thursday goes to 20:00 too. An edited day's own fields show in the editor, each with "Use series value". Changing all events from an edited day moves the series the same way and keeps that day's own fields ([#189](https://github.com/Oshyan/better-cal/issues/189)); the choice to make that day's date or time the series' own comes in 1.5.1.
- **Month ends, lists and counts follow a drag:** a drop on the 29th to 31st offers the month-end readings, the last day dragged to the second-last stays counted from the end, a list moves one day or its whole pattern, and a day the new rule gains in a first or last week is left out unless you add it. A series with a count keeps its count or its end, as you choose, and the day you dragged stays where you put it.
- **Repeating events use Better-Cal's own reading of the standard** ([decisions](docs/design/decisions.md)): a clock the spring change skips moves that day only, whatever the rule's spelling, and every rule naming its hours, minutes, set positions or week numbers repeats as written. Edited and skipped days the old reading keyed differently are moved onto the new one once by the update.
- **New series start on a day of their rule**, for every kind of repeat, and the editor and quick add say when the start moved. A rule that repeats by the minute or second follows the standard's table, and a part the standard doesn't allow there is refused instead of read as something else.
- **For API callers, the series plan's dates changed form** ([contract](docs/api-contract.md)): option lists (`next`, `dates`, `then`) are entries `{start, allDay, tz?}` instead of strings, an all-day series' `start` and rule starts are bare dates, edited days carry `day`, `ownDate`, `before` and `after` (`shows` and `to` stay), `next` entries carry `allDay` and `tz`, `zone` is new, and `nextMore` says more events come after the list.

- **Very large calendars can be deleted and undone** ([#191](https://github.com/Oshyan/better-cal/issues/191)): one with tens of thousands of events failed with "Delete failed" (before 1.4.5 it was deleted with nothing in Activity to undo). Its events are now kept for undo in pieces, so the delete goes through and Undo brings back the calendar, its events with their tags, people and trip links, and its place as the default calendar.
- Quick add reads a date range followed by a time range ([#198](https://github.com/Oshyan/better-cal/issues/198)): "Conference Aug 3-7 9am-5pm" is one event from the first morning to the last evening, and "Shift Aug 3-7 10pm-6am" repeats each night of the range. The model's answer no longer overrides a range you typed, and noon or midnight can end a time range ("9am-noon").
- **A very frequent repeating event stays whole after a save** ([#190](https://github.com/Oshyan/better-cal/issues/190)): an hourly series, say, was cut short by any change, leaving its later days empty. Changes that arrive while events are loading now cost one more fetch rather than several, and a load that fails is tried again with the next check for changes (within 30 seconds, or at once with Retry now). An event dragged again before its first move saved no longer jumps back for a moment, and one whose saves fail goes back to where it was.
- An emailed cancellation that is older than an invitation waiting in Review no longer closes it (since 1.4.6, a delayed cancellation could close a newer invitation); only one at least as new as the invitation closes it.
- A repeating event no longer shows an extra event on its end date when that date isn't one of its days (the 1st of a month for "every 2nd Tuesday", say), and a day like that never cuts the rest of the series short.
- **A trip never contains a trip, however you get there:** making a stop a trip, or a series with a stop among its days, is refused and names the trip it is in; clearing a trip's flag while it has stops is refused; and Undo refuses to bring back a state that would break either, says what it would break and leaves the entry for later. A refused change touches nothing, a Google calendar included.
- A rule that names its hour at a clock the spring change skips keeps its last day, and renaming or moving such a series no longer makes that day an event of its own ([#200](https://github.com/Oshyan/better-cal/issues/200)).
- Dependencies: symfony/http-foundation 8.1.11 closes the four advisories published for it on 2026-11-04, with deprecation-contracts 3.8.1 and polyfill-mbstring 1.43.3.
- **Update checks:** a malformed signature entry stops the check and names the release even when it names a key your copy doesn't list, instead of being stepped around as a key change. A slow check no longer brings back the notice for a release withdrawn while it ran.

Operators: three database changes, applied automatically by `update.php` or the database update page: the journal's side table for large entries; migration 063, each edited day's own fields, filled once from what differs from its series; migration 064, which moves edited and skipped days that the old expander keyed differently (weekday lists after a spring change, hour rules in half-hour zones, monthly or yearly times in a repeated hour) onto the new reading. `php server/bin/migrate.php --dry-run` says how many rows 064 would move before it runs.

Maintainers: the series harness (`tools/edit-harness`) checks a plan's shape, placements, coming-up list and untouched rows against the stored rows, the zone data and its own evaluator of RFC 5545, a separate writing of the standard's table that shares nothing with the app's expander, and each check has a mutation that must add exactly the failures it names; both run with the database tests on every push. Its first-run causes are all closed; "this and following" stays an accepted path, counted apart, until 1.5.1.

## 1.4.6 (2026-11-01)

- **Quick add reads more of what people type** ([#193](https://github.com/Oshyan/better-cal/issues/193)):
  - "every 1st and 3rd Monday", "first and third Monday of the month" and "every 1st and 15th" make one monthly repeat on all those days, and the repeat chip says so.
  - "Workshop Mon-Fri 9am-5pm" is one event from Monday morning to Friday evening, when the end time is later in the day than the start; "Mon-Fri 10pm-6am" still repeats, each night to the next morning, and "Mon-Fri 9am" each weekday.
  - "Call 3pm ET with Sam" reads the Eastern time; "3pm CT scan" is still just words.
  - A monthly repeat whose date you change on the card starts on the first day its rule names.
  - An ordinal that is part of the name ("Last call with Alex every Tuesday") no longer lets the model's reading override the parser's rule, and "every 1st and 15th of Jan" is no longer read as a monthly repeat.
- **Repeating events:** "this and following" or ending a series from its first day edits the whole series, so that day no longer shows twice. Dragging an "every 15th" series, as a whole or from a day on, moves its day with it ("every 16th"). A rename no longer moves a series whose first day was off its pattern.
- **Nth-weekday and yearly series follow a drag too:** "the second Tuesday" dragged to the Wednesday becomes "the second Wednesday", "every 15 March" dragged to the 16th becomes "every 16 March", and "the second Tuesday of March" dragged to the Wednesday becomes "the second Wednesday of March". A drop on the 29th to 31st counts from the end of the month ("the last Friday"), since most months have no fifth one. The rule used to stay put.
- **"This and following" keeps the edited and skipped days from that day on:** they move to the new series with the drag, a day you had moved to its own time keeps it, and a series that ends on a date keeps its last occurrence. They used to be deleted with the split. The day you act on takes the edit even when it was edited on its own before; the later edited days keep their own changes.
- **A series dragged as a whole keeps its edited and skipped days with their occurrences.** When the rule follows the drag they land on the matching days of the new rule ("every 30th" dragged to the 1st takes an edited 30 Apr to 1 May); when it cannot ("the last day of the month") they stay on their days at the new time; a day you had moved to its own time keeps that time; a series that ends on a date keeps its last occurrence. Before, a skipped day could come back, an edited day could show twice or vanish, and the last occurrence could be lost.
- **Dragging a series by the gap between two edited days works:** moving a weekly series a week when two days in a row were edited used to fail with an error and leave the series where it was, and undoing such a move could fail the same way.
- **Emailed changes to one day of a repeating invitation** ([#192](https://github.com/Oshyan/better-cal/issues/192)): one that arrives before the series is on your calendar waits in Review and becomes a change to that day once you add the series, keeping the zone the organizer gave it. It used to be closed silently or, when accepted, turn the whole series into one event. If you moved the series since, accepting the change closes it and says the day is no longer an occurrence. Review's Accept button is back for emailed moves of one day. An invitation that already carries a moved day keeps that day: it waits in Review as a change to that occurrence instead of being dropped.
- **A cancelled day of a repeating invitation that waits in Review** (sent with it, or arriving before or while it waits) waits with it and becomes a cancellation of that day once you add the series. It used to be dropped, and that day showed with the rest. Until the series is added, Review names it a cancelled or changed day of an emailed series and offers only Dismiss; once the series is added, by you or automatically from an approved sender, it becomes that change, and undoing the add puts it back. An organizer cancelling a whole series that still waits in Review closes the invitation there and says so.
- **An organizer whose domain has non-ASCII characters** is recognized whether a message spells it in Unicode or in punycode, so their own updates reach Review instead of being refused as someone else's.
- **Approved senders** ([#196](https://github.com/Oshyan/better-cal/issues/196)): addresses and domains with non-ASCII characters can be approved and matched; Review's "Always add from" shows such a domain in Unicode with its stored form beside it. `*.example.com` covers only the domains one level under it, as documented, and a wildcard over a public suffix like `*.co.uk` or `*.com` is refused. An entry saved by an earlier version that is no longer accepted no longer blocks "Always add from" in Review, and saving the list names that entry so you can remove it.
- **Plugin calendars** ([#195](https://github.com/Oshyan/better-cal/issues/195)): deleting one clears its bands and the status its plugin kept for it once the delete can no longer be undone, and they no longer count toward the plugin's "N bands" meanwhile. Adding a plugin calendar can be undone from Activity, like adding any calendar.
- **Updating from a version before 1.3.0 works again** ([#194](https://github.com/Oshyan/better-cal/issues/194)): releases since 1.4.0 are signed with a key those versions don't list, so the updater stopped. It now installs the newest release your copy can verify, says why that is a step, and the next run brings you to the newest. The app's update notice and Settings, About say the same instead of failing the check, and an update that stops on a broken release names it.
- **A release whose signature is broken stops the update and is named**, instead of being passed over for the release before it: only a signature from a key your copy doesn't list is stepped around; an empty or malformed signature file, or a listed key whose signature fails, shows as the last check's error with the release it concerns.
- **A copy on the newest release it can verify is no longer called up to date** when newer releases are out that it can't verify: Settings, About, Check now and the notice say the update is by hand, with a link to the steps, and `update.php` says the same.
- **The newest-release notice no longer slips back** when a slower check finishes after one that saw a newer release, and clears on the next check when that release is withdrawn. Dismissing a "can't verify" notice doesn't hide that release once it is published again with a key your copy lists.

Operators: one database change (the update notice's newest-release column), applied automatically by `update.php` or the database update page. An install on a version before 1.3.0 updates in two runs of `update.php`; the first says so.

Maintainers: `tools/edit-harness` generates thousands of repeating series with edited and skipped days, edits them every way the app can, and checks what every occurrence should do; a seeded slice runs with the database tests. Its first run names thirteen remaining causes in series editing (README there), all present in 1.4.5, to be taken on as one rewrite rather than one at a time.

## 1.4.5 (2026-11-01)

- **Moving a repeating event to another calendar from the editor moves the series** ([#186](https://github.com/Oshyan/better-cal/issues/186)): Apply to switches to all events and lights up, so you can still pick just this one. It used to split that one date off the series.
- **A calendar changed to Context moves its events into the day headers at once**, not at the next refresh.
- **Folders in the sidebar** ([#187](https://github.com/Oshyan/better-cal/issues/187)):
  - **Only** on a folder's header shows just that folder's calendars; click it again to bring back what was on.
  - **Drag a calendar** onto another folder to move it there, or hold Option (Alt) to add it there as well. Drag it to the main list to take it out of its folder.
  - **A–Z** on a folder or the main list sorts it by name; otherwise drag calendars into the order you like. Each folder keeps its own order.
- **The default calendar is always set:** Settings, General, Default calendar. Deleting it moves it to another and says which. It used to fall back to the first calendar in the list. When only the Invitations calendar is left, the next calendar you make takes over as the default.
- **Undo is more careful, and covers more:**
  - A toast's Undo undoes that toast's change, not whatever you did last.
  - Undoing something accepted from Review puts it back in Review, undecided, with the event and its invitation as they were.
  - Merging two people keeps both people's away and busy times; undoing the merge puts them back with each person.
  - Emailed invitations and changes held for Review show in Activity. Once a newer version arrives, an earlier accept of that invitation no longer undoes, so the newer one isn't lost.
  - Undoing something that newer changes stand on asks first instead of losing them: a calendar's creation after events were added to it (imports too), a series' time after one of its dates was deleted, edited or split off.
  - Imports, people (added, renamed, merged, deleted) and calendars renamed from a phone's calendar app can be undone. A deleted calendar or edited date comes back with its tags, people and trip links, and a calendar deleted after its folder comes back unfiled.
  - A Google calendar's place in the list and whether it shows can be undone.
- **An emailed change to one day of a repeating invitation stays in Review when you accept a change to the whole series.** It used to be closed as out of date.
- **A plugin's scheduled refresh runs on time** after you save one of its calendars' settings or press Run on it; that run no longer counts as the whole plugin's.
- **Reminders and polls due while a plugin run started from the page is still going** wait for it instead of skipping to the next minute.
- **A question asked from the event panel** ("Send another reply?") no longer closes the panel under itself and swallows the first click.
- **Removing a person no longer asks first:** the toast's Undo brings them back. Removing a subscription from Review can be undone from its toast too.

Operators: six database changes (each folder's order of calendars, what each change touched for undo, calendars' places spaced out, a default calendar for every account, which calendar a plugin run was for, and the undo one once more for installs updated from a development build), applied automatically by `update.php` or the database update page. `migrate.php` now waits out a running worker job before it starts.

## 1.4.4 (2026-10-31)

- **A release review of 1.4.1 to 1.4.3 ([#185](https://github.com/Oshyan/better-cal/issues/185)):** fixes for what an independent review found 😅
  - An all-day event let go over the toolbar or below the calendar stays put, and resizing an event during or across a clock change keeps the end you didn't touch.
  - A required plugin credential can be cleared in Settings again; the plugin pauses until a new one is entered.
  - A very frequent repeating event (hourly, say) shows on every day you're looking at again.
  - Refreshes that fail are retried even when a newer one replaced them, as are people, saved views, settings and calendars; event details from before a change no longer come back.
  - A second finger no longer moves another finger's drag or starts one of its own, reschedule mode's arrow keys work after a jump to a far month, and "Loading" stays until every day on screen has arrived.
  - Next and Previous month pressed in quick succession land on the right month; the grid no longer slides back part way.
  - Smaller: plugin bands sharing a start time all show, once each, even when the plugin refreshes while they load, with a note if a plugin ever has more than can be shown, and the MCP server gives invitation times in Review on your Home clock.

Operators: no database changes; update as usual.

## 1.4.3 (2026-10-30)

- **Calendar marks are discs:** every calendar shows a disc in its color, with its plugin's icon, a web feed's link or Google's G inside, so the color always shows. The sunrise and sunset icons are simpler and easier to read small.
- **The sidebar's width is remembered per screen:** set it once on each monitor or resolution; a screen it hasn't seen starts from your last width, scaled to fit. It can now go up to 500px.

- **A second review of every view ([#184](https://github.com/Oshyan/better-cal/issues/184)):** more of the same cleanup.
  - A long all-day event deleted or shortened on another device no longer stays on screen.
  - A double-click opens the event once; right-click, Ctrl-click and a pen's barrel button no longer start drags; Escape cancels a drag without closing the panel; drops and drag-to-create over the panel or off the calendar do nothing.
  - Refreshes that fail are retried, a retry no longer takes over what gets refreshed, and an event hidden by a filter, opened from a notification, leaves the calendar when its panel closes.
  - Saved views, the phone's View sheet and turning the phone sideways keep your place.
  - The agenda lists overnight events on their evening, the phone agenda gives spans a time, faded blocks no longer show through each other, and mixed groups of similar items stay on their day.
  - Scrolling asks the server for whole months, not a request per day, and your own edits no longer trigger a second full refresh.
  - The 2- and 3-week arrows and the arrow keys glide; the phone's 3-day view steps month by month; the month grid keeps its place when its height changes.
  - Drags follow the page when it scrolls under them, reach weeks beyond split view's strip, use the current row heights, and no longer pull out the phone's sidebar.
  - Search results and trip rows show how long an event runs and whether it's cancelled; timed events over several days show their start and end in week and day views; month puts trips before away times and shows a trip's highlight and Maybe.
  - Reschedule mode works from the keyboard (arrow keys, then Enter); with the event panel open on a computer, the toolbar and sidebar work on the first click.
  - Hover cards name an event's own time zone and give away times' dates, and stay out of the way during drags; thin lines in dark calendar colors stay visible in the dark theme.
  - Smaller: day view holds its place on Safari as data loads, a reload with fitted rows lands on the right row, Option-dragging onto a person or trip no longer shows a copy badge, and the agenda's Next moves on from a month whose first days are empty.

- **The last of [#183](https://github.com/Oshyan/better-cal/issues/183)'s findings 😅**
  - Events show their calendar's mark everywhere, month chips included, and phone month pills keep marked calendars' discs and the "new" glow.
  - The keyboard can reach an event's panel: opening one moves focus into it and closing it returns focus. Escape closes an event opened from a day's list before the list.
  - Faded events in month and the agenda come to full strength when you point at them, as in week and day; past and cancelled trips look like other past and cancelled events, and trip bands and grouped events get hover cards.
  - Moving an overnight event previews both days; the drag-to-create draft, drop preview and now line stay visible over tides and side-by-side events.
  - Smaller: tapping a holiday with an event open opens the holiday, the agenda shows one time for a moment, the phone's day title skips cancelled events a calendar hides, and plugins with many ranges (several tide stations) no longer lose the later weeks.

Operators: no database changes; update as usual.

## 1.4.2 (2026-10-30)

- **More little fixes from [#183](https://github.com/Oshyan/better-cal/issues/183)'s findings 😅**
  - Overnight events (10 PM to 1 AM) keep their time: a chip in month view, a block on each day in week and day views, which you can move and resize. Any event can now be dragged to run past midnight.
  - Week view's all-day and multi-day bars can be moved and resized; in day view, dragging across midnight makes a timed event.
  - The agenda keeps loading as you scroll, shows people's away times and plugin bands, and no longer shows months it hasn't loaded as empty.
  - Next, a view switch and a reload start from where you've scrolled in the agenda and split view too.
  - Today and the arrows no longer stop part way in month view; on Safari, day view's arrows no longer land a day off; and the phone's 3-day view goes to the 1st of a month, not the 15th.
  - A move no longer briefly snaps back when a refresh lands, and an event deleted elsewhere disappears even if it began before the dates on screen.
  - Smaller: away times and plugin bands load for the right months after quick moves, the phone's day title skips hidden calendars, month tokens give other zones' times on your clock, and the month label and mini-month follow view switches and "Show past events".

Operators: no database changes; update as usual.

## 1.4.1 (2026-10-29)

- **Fixes from a review of every view ([#183](https://github.com/Oshyan/better-cal/issues/183)):** it turns out building a calendar view *is* easy, just deceptively so. The gotchas aren't hard to fix once you know where to look. Sorry for missing them until now! 😅 More follow in the next releases; let me know if you see anything else that looks off.
  - Weeks you'd seen earlier no longer show an old version after a change.
  - Next, the arrow keys, switching views and a reload start from where you've scrolled to.
  - Away and busy times and plugin bands show in week and day views and in "+N more" lists, and no longer end a day early.
  - Day view's month follows Today, the arrows and jumps, so tide shading and away times do too.
  - A drag let go outside the calendar no longer moves the event; read-only events no longer drag only to fail.
  - Grouped holidays stay a day label, and day view's date header stays above the timeline.
- **The event you point at comes forward** in week and day views, at full strength and on top. A tide's label can still be clicked through an event.
- **Feed problems in plain words:** a notice in the feed's settings says what went wrong, with Try again; the sidebar shows a compact version with Details.
- **Tides are easier to see:** a solid line in the calendar's color, labelled with height and time, and "Shade around each tide" now shades the timeline around it.
- **Calendar names get the sidebar's full width:** Only and the gear appear on hover, and web-address calendars and their events show a link icon.
- **Undo says what it would undo,** like "Moved · Nov 6 → Nov 17".
- **The sidebar stays on Settings, Review and the other pages** on a computer.
- **A plugin's first run starts when you turn it on,** so Tides' station list is there right away.
- **Times stored in UTC read on your own clock everywhere,** including tide labels, Travel's "leave by", Lint, Activity, Review and the MCP server.
- **Fixes:** Today works in day view from far away, and day view shows tide shading and away times after a reload. A plugin run started by Run now waits for the worker's lock, so it can't write during an update.

Operators: one database change (feeds remember when they last updated), applied automatically by `update.php` or the database update page.

## 1.4.0 (2026-10-27)

Month rows that fit their days, event links and paste anywhere into quick add, suggestions as you type, a number on the app icon, and a phone 3-day view that's easier to tap.

- **Month rows that fit their days:** on a computer, the switch in the corner above the week numbers (or Shift+H) makes each week in month view as tall as its busiest day needs, so 25 tasks on one day all show instead of "+20 more". Switch back the same way.
- **Event links become events:** paste or share a Luma, Partiful, Eventbrite, Meetup or Pie link into quick add and it fills in the title, time, place and link from the page, for you to check before saving. [Event links](docs/quick-add.md#event-links) lists the sites.
- **Paste anywhere:** on a computer, Cmd/Ctrl+V on the calendar opens quick add with the link or text you copied, already read. Enter adds it.
- **Quick add suggests as you type:** `/` lists your calendars, `#` your tags and `@` your people, in quick add and the editor's text box. Enter or Tab fills one in. `@"Full Name"` links someone whose first name another person shares.
- **Jump to a view as well as a date:** the jump box (`g`) and the command palette take a view at either end, like "day view of June 9th", "september month view" or "agenda from next tuesday".
- **Save from the editor with Cmd/Ctrl+Enter:** from any field, including the plain-language box, which is read first.
- **A number on the app icon:** Settings, Notifications, Show on app icon: Review items waiting, events today, or events still to come today, on the installed app's icon on a computer, iPhone or iPad. Off by default. [The app and reminders](docs/app-and-reminders.md#changing-notification-settings) says where it shows.
- **Holidays stand out:** a holiday's day has a stripe across the top of its header in the holiday calendar's color, in every view. In the phone's 3-day view the holiday is a flag you tap to see it, instead of a name too squeezed to read.
- **Phone taps in a day's header:** weather and other context tokens open when tapped, a tap that misses them in the header no longer starts a new event, and pressing and holding a date offers New event or Day view.
- **Reorder the sidebar:** drag a folder's header, or All calendars, People or Plugins, to a new place in the sidebar, or use Sidebar order, Edit, under Calendars & folders.
- **Hide cancelled events from a feed:** a subscribed calendar's settings have "Hide cancelled events", which leaves events the feed marks cancelled off the calendar instead of striking them through. One the feed un-cancels comes back.
- **Edit approved senders as text:** Settings, Invitations, Approved senders, Edit as text: one per line, with `*.example.com` for a domain's subdomains. Paste a list or import a CSV; lines that can't be used are left out and listed with the reason.
- **Plugins wait for their settings:** one that needs a key or account (Fibery) opens its settings when you turn it on, says what to fill in, and doesn't run until you have.
- **Run now runs now:** Run now, saving a plugin's settings, and adding or changing a tide, sun or weather calendar start the plugin straight away, and the calendar shows the result as soon as it's done. (Where the server can't, they run within a minute as before.)
- **An open page picks up an update sooner:** it notices a new version within 30 seconds (it could take half an hour) and moves to it when you next change page, as well as when you switch away.
- **Fixes:** typing in a plugin's settings is no longer lost when Better-Cal updates itself in the background; the update now waits until nothing is unsaved. A session or API key revoked while a Fibery move or its undo was under way can no longer finish it (the 2026-10-27 security review's Low finding): the credential is checked again just before Fibery is changed and when the change is saved. The same now holds for adding, copying, editing or deleting an event on a Google calendar.
- **Library updates:** Preact 11.0.2, the Squire editor 2.4.10 and Guzzle 8.3.1, all bug fixes.

Operators: no database changes; update as usual. Reading an event page from quick add is a new outbound request, made through the same address checks as feeds ([SECURITY.md](SECURITY.md#scope-notes)).

## 1.3.0 (2026-10-26)

A Fibery plugin, tide calendars per station with full filtering, and Sun and Weather for any place.

- **Fibery plugin:** your Fibery tasks and projects on the calendar. Drag one (or use Move) and its date changes in Fibery, with Undo; changes made there arrive within a minute. [Fibery](docs/plugins/fibery.md) has the setup.
- **Tide calendars, as many as you like:** each is one NOAA station (search by name) with its own choice of tides: lows or highs, how low or high, in daylight, at times of day, on days of the week, up to a year ahead. Add one from the Tides card in Plugins. Your current station becomes the first one. [Tides](docs/plugins/tides.md) has the details.
- **Sun and Weather for any place, or for a tide station:** add a calendar per place, or add one from a tide calendar's "Linked calendars" to get its sunrise, sunset or forecast there; they follow if the station changes. Your current place carries over.
- **Plugins can offer many calendars:** each with its own settings, a status line, long searchable lists and settings that follow another calendar's place ([writing a plugin](docs/plugins/authoring.md#calendars-the-person-adds)).
- **Drag events out of a day's full list:** in a busy month day, open the full list ("+N more") and drag any event onto another day. The list steps aside while you drag and comes back afterwards, so you can move several in a row. The list is also wider (up to 520 pixels on a big screen), long titles wrap instead of being cut off, and each event shows its time inside it, as in the grid; clicking an event opens it, so the separate open buttons are gone.
- **The "Better-Cal was updated" banner is at the top,** under the toolbar and in a stronger color, with Reload right beside the message; at the bottom of a large screen it was easy to miss.
- **Questions you can't take back ask in the app:** adopting a calendar, removing a subscription or a person, sending an invitation reply again, undoing over newer changes and stopping reminders on a device now ask in a dialog with Cancel first and a button that says what it does. Deleting a folder, or an event with the Delete key, no longer asks; Undo is in the notice instead.
- **Plugins can write times back:** a plugin can let you drag, resize or Move its events and send the new time to its source, and its settings can offer choices it finds there ([writing a plugin](docs/plugins/authoring.md#rescheduling-from-the-calendar)). A plugin calendar's settings name its plugin and link to that plugin's settings.
- **Fixes:** plugin calendars no longer rewrite every event on each run (CalDAV apps were told they had all changed); a Google calendar's "Check for updates" menu offers every 5 minutes, its starting setting (it showed 15 minutes, and choosing anything slowed it down for good); a plugin's key field now has Show and a character count, so you can tell a paste landed; a plugin's Uninstall is now Delete data, since the plugin stays (untick it to pause): it asks once, in its card, with Cancel first and the choice to keep or delete its events spelled out (Cancel used to lead on to a second question), and kept calendars stay visible.

Operators: two database changes, applied automatically by `update.php` or the database update page. Existing Tides, Sun and Weather calendars keep their station or place. Tides now shows highs and lows with no shading until you set its filters.

Maintainers: a second hardware security key signs releases, and the first release listing it must be signed by a key already listed ([Signing](docs/releasing.md#signing)).

## 1.2.0 (2026-10-26)

Quick add understands a lot more, plus a few smaller features.

- **Quick add reads more on its own:** day ranges ("Workshop Mon-Fri", and "Standup Mon-Fri 9am" repeats), lengths ("Trip 2 weeks starting Aug 12"), relative dates ("in 2 weeks", "Friday after next"), alerts ("with a 1 hour reminder") and time zones ("9:40am EST"). [Quick add](docs/quick-add.md) has examples and the full list ([#33](https://github.com/Oshyan/better-cal/issues/33)).
- **Quick add markers:** `/calendar`, `#tag`, `@person`, and "quotes" for a title that's never read as a date. For example: `Dinner with @Sam Tuesday #food /friends` ([#86](https://github.com/Oshyan/better-cal/issues/86)).
- **Month views can start with this week at the top:** Settings → General → Today in month views ([#91](https://github.com/Oshyan/better-cal/issues/91)).
- **Edit away and busy times:** click one on the People page ([#159](https://github.com/Oshyan/better-cal/issues/159)).
- **Resizable sidebar:** drag its right edge on desktop; double-click it to reset ([#129](https://github.com/Oshyan/better-cal/issues/129)).
- **Update banner:** a new version shows a Reload banner, and one reload is enough on iPhone. You'll first see it on the next update.
- **Email invitations:** a change to one occurrence of a repeating invite applies to just that occurrence ([#155](https://github.com/Oshyan/better-cal/issues/155)), and import stays light when unread mail piles up ([#157](https://github.com/Oshyan/better-cal/issues/157)).
- **Chrome extension 2.1.2:** its new-event key opens only quick add, in a small window.
- **Fixes:** "Hide the sidebar while an event is open" saves again, the mini month no longer jumps to the next month a week early, and quick add handles en and em dashes and keeps a timed end on a later day.

Operators: no database change. Update Better-Cal before the extension.

## 1.1.1 (2026-10-24)

Fixes from a review of 1.1.0.

- **Quick add repeats read ordinary words as ordinary words:** after "to", only a calendar date ("to May 23") ends a series.
- **A weekday right after "to" or "at" is part of a name:** "Ferry to Friday Harbor Saturday" is on Saturday.
- **A repeat set by hand stays put,** in the editor and in quick add.
- **MCP:** `update_event`, `set_attendance` and `resolve_duplicate` are marked as not idempotent.
- **Fixes:** a monthly repeat restored from a draft saved before 1.1 keeps its day, logging out removes every unsaved draft (the installed app's too), the keyboard comes up on the first tap from more places on iPhone and iPad, and screen readers get a label on the keyboard fix's stand-in.

Operators: no database change.

## 1.1.0 (2026-10-24)

Quick add learns repeating events, plus a round of fixes from an iPhone tester.

- **Quick add makes repeating events:** "every Tuesday", "every other week", "first Monday of the month" and more, with a start ("starting Nov 3") or an end ("until Dec 15") if you like. Tap the repeat chip to change it.
- **The editor keeps repeats it can't show:** Monthly offers "on day 15" or "on the third Thursday", and any other rule is shown in words and saved as it was.
- **Closing a new event brought over from quick add offers Undo,** like anything typed in the editor.
- **The date picker opens on iPhone** in the event editor.
- **iPhone and iPad reminders:** push works once Better-Cal is on the Home Screen (iOS 16.4 or later), and Settings and the welcome now say so.
- **An unsaved event survives the installed app being closed:** it's kept for a day.
- **The keyboard comes up on the first tap on iPhone and iPad** for Search, New, the date jump, the filter and the editor's time zone.
- **Months are marked by a line, not a gray background.**
- **MCP: every tool says whether repeating it is safe,** with all four MCP hints.
- **Fixes:** the phone welcome no longer bounces after a detour to Plugins ([#164](https://github.com/Oshyan/better-cal/issues/164)), holding a multi-day event to drag it no longer selects text on iPhone, and the welcome fits on screen under Safari's toolbar.

Operators: no database change. The release zip carries Guzzle 8.3, with no change in behavior.

## 1.0.0 (2026-10-20)

1.0: Better-Cal installs on ordinary hosting and moves you over from Google Calendar at your own pace ([SECURITY.md](SECURITY.md#what-has-been-reviewed)).

- **Updates keep your own lines in `.htaccess`:** updates replace only what's between `# BEGIN Better-Cal` and `# END Better-Cal`, so a control panel's PHP version and your rules stay. If you changed Better-Cal's own lines, the update saves your file beside the new one.
- **On too old a PHP, the site says so** and says what to pick in the control panel.
- **A reminder device can't be registered twice under a different spelling,** which could get past the device limit and send reminders twice.

Operators: no database change. Updating through the file manager means picking the PHP version again after swapping folders ([Updating](docs/install.md#without-a-command-line)).

## 0.9.88 (2026-10-20)

Fixes from a re-review of 0.9.87's security work, plus two bugs found along the way.

- **Change your password in Settings, Account,** and optionally sign out every other browser, API key and CalDAV client.
- **Sign out everywhere else always finishes.**
- **One cancelled occurrence of an invitation skips just that occurrence;** the rest of the series stays.
- **CalDAV clients that search by date work again.**
- **Revoking an API key turns off the plugins it turned on or configured:** Review lists each one with **Turn back on**. A key that expires does the same.
- **Restoring an unencrypted backup asks first;** `update.php` takes `--allow-plain` for the same thing.
- **Very long comma lists in calendars are refused** ([limits](docs/limits.md#zip-imports-and-malformed-dates)).
- **Changes to existing invitations have their own Review limits:** 100 a day and 25 per sender.
- **CalDAV bounds every request body** before parsing.
- **ZIP imports count the bytes each calendar actually unpacks to.**
- **Security update notices go only to destinations the owner set,** and turning place lookup off also stops opening-hours queries.

Operators: one database change, applied automatically by `update.php` or the database update page. [Known hosting limits](docs/limits.md#known-hosting-limits) covers unusual hosting.

Maintainers: release ZIPs are opened with a consistency check, and CI's install job fails if a library its guarded tests need is missing (`BC_REQUIRE_LIBS=1`).

## 0.9.87 (2026-10-19)

Fixes from the final security scan before 1.0 (SECURITY.md lists it); the ones that change what you see come first.

- **Choose which emailed events are added automatically:** Settings offers any sender, approved senders (the default) or holding everything for Review. Adding an invitation sends a reply only with **Add and accept**.
- **Setup codes really work once.**
- **Signing out other browsers offers a subscription choice:** keep the feeds those browsers added running, or pause them for Review.
- **Agents can configure and run plugins** and decide duplicates; plugin secret fields are write-only.
- **Copy to calendar uses the destination just selected.**
- **Malformed dates skip one event, not a whole feed.**
- **A place search service that came back stops showing as failing.**
- **Reminder devices have an enrollment limit** of 100 by default; remove old devices in Settings, Notifications before adding more.
- **Private deep links use fragments:** new webcal handlers and Chrome extension 2.1.1 keep feed secrets and event details out of the first request.
- **Unreadable email stays visible in Review** until dismissed.
- **Google grants that are no longer accepted say Reconnect needed** in Settings.
- **Exports stay complete** without holding the whole calendar in memory, one at a time.
- **Backups refuse unsafe storage and missing encryption settings;** Settings, System supplies a settings line to paste.
- **A stopped restore keeps the site closed** and offers **Run the restore again**.
- **Calendar uploads are checked before expensive parsing.**
- **Outside calls respect persistent limits.**
- **Revocation is checked again when changes are saved or messages sent.**
- **A restore cannot race the worker.**
- **Release verification checks intent and library source.**
- **Unsigned release notes cannot control updater terminal output.**
- **Fixes:** large trips use less memory and history storage, and private storage works under account-group-writable home and app folders.

Operators: two database changes, applied automatically by `update.php` or the database update page. Emailed events now come in only from approved senders by default; recent senders are approved for you. If you use the Chrome extension, update it to 2.1.1 after this update, not before.

Maintainers: prepare the signing environment once with `bash scripts/release-signer.sh prepare`. Deployment configuration now comes only from `scripts/deploy.env`; run `chmod 600 scripts/deploy.env`. `SKIP_BACKUP=1` now requires typing `skip backup` at an interactive terminal.

## 0.9.86 (2026-10-16)

From a review of everything since installing and updating moved into the app.

- **A release is signed only after it's checked** against a rebuild from its tag, with a hardware security key.
- **The update notice only believes signed releases.**
- **Passwords with letters like Å, ą or х work in the settings file.**
- **A stranger can't keep you out of setup:** wrong tries now just wait a second.
- **Updates that stop partway can always be undone** with `update.php --rollback`.
- **The database update page recovers too** if the host cuts it off.
- **Old copies and backups are pruned:** the newest two previous versions and database backups stay. Copies you made yourself are never touched.
- **No old code for a moment after an update.**
- **Fixes:** `update.php` says when a release changes the signing keys and warns when a rollback goes below the security floor, a settings file reached through a symbolic link is never replaced by a copy, backups are private from the moment they're created, a hand-made `.env` converted by the web server becomes owner-only, and the private-files check names the file that leaked.

Operators: no migration. Maintainers: `scripts/release.sh prepare` now needs the hardware security key, or `--recovery` with the key file.

## 0.9.85 (2026-10-16)

- **A stopped worker is hard to miss:** its banner sits at the top of the page, and a red dot on Settings and the System tab stays until it runs again.
- **"What to do" says what to do:** it opens Settings, System at the cron job, with how to fix it.
- **The worker is optional for plain calendar use, and says so.** "I turned it off on purpose" stops the warnings.
- **Place search can be turned off:** `BETTERCAL_PLACE_SEARCH=off` in the settings file.
- **Export everything:** Settings, Account downloads a zip with one `.ics` file per calendar. Each calendar's settings also have **Download .ics**.
- **Import into a calendar you already have** with Import's new "Into" choice.
- **Settings, System says what's off** ("off", "not set up") instead of "ok", and has room to read.
- **Fixes:** stepping through an event's day finds all of it.
- [Installing](docs/install.md#removing-better-cal) has a new section on removing Better-Cal completely.

Operators: no migration.

## 0.9.84 (2026-10-15)

- **The release zip has its files at the top,** with no `better-cal` folder inside, so you extract straight into your `better-cal` folder. [Installing](docs/install.md#install) has the steps.
- **Time zones are searchable** by city, country, region or offset.
- **Fixes:** the welcome comes back on the step you left, its link to the Google setup guide looks like the buttons beside it, and Plugins no longer flashes a loading placeholder.

Operators: no migration. `php server/bin/update.php` from 0.9.83 handles the new zip layout. From 0.9.82 or older, it stops before changing anything ("unexpected path"); update by hand once ([Updating](docs/install.md#updating)), or to 0.9.83 first.

## 0.9.83 (2026-10-15)

Your private files now stay private on any host ([#142](https://github.com/Oshyan/better-cal/issues/142)); recommended for every install.

- **The settings file is now `.env.php`:** same `KEY=VALUE` lines, behind a first line that keeps it private. Keep that line when you edit the file. Better-Cal converts `.env` on its own, or `php server/bin/settings.php --convert` does it by hand.
- **Backups are encrypted** with a key made from your session secret. `php server/bin/backup.php --decrypt FILE OUT.sql.gz` gives a plain copy. Keep a copy of `.env.php` with any backup you store elsewhere.
- **The setup code, the update record and PHP's error log are guarded the same way;** the code file is now `better-cal-code.php`.
- **Settings, System has a Private files row** that says whether your settings could be downloaded.
- **The worker's cron line no longer writes a log into the app folder:** it's now `... worker.php >/dev/null 2>&1`.
- **Better-Cal notices when its cron job stops** for 15 minutes, with a banner and one email where email is set up.
- **The cron command follows your server's PHP where it can.**
- **Rolling back to a version before 0.9.83** writes `.env` back for it.
- **The database update page can restore the database** from the backup it just made, if the update fails.
- **`update.php` also reads release zips with their files at the top,** the layout releases use from 0.9.84 on.
- **Fixes:** turning on notifications right after setup works, and the setup check for a missing `sodium` extension says what Better-Cal uses it for.

Operators: no migration. Update with `php server/bin/update.php`. Where `.env` belongs to another account (root, as the deploy script sets it up), run `sudo php server/bin/settings.php --convert` once; the deploy scripts refuse to run with both files present. Change the worker's cron line to end in `>/dev/null 2>&1` if it writes `worker.log` inside the app folder.

## 0.9.82 (2026-10-15)

Security fix, recommended for every install whose `better-cal` folder sits inside a web root.

- **Only Better-Cal's two front doors run from the web:** every PHP file except `server/public/index.php` and `dav.php` answers 404 over the web, whatever the server's settings ([#142](https://github.com/Oshyan/better-cal/issues/142)).

Operators: no migration. Update with `php server/bin/update.php`. Installs whose `better-cal` folder is outside any web root, as the install guide recommends, were not exposed.

## 0.9.81 (2026-10-15)

- **The app folder refuses to be served, except for `server/public`,** for hosts that put it inside the main site's web root. [Choosing where to put it](docs/install.md#choosing-where-to-put-it) covers this layout.

Operators: no migration. Apache and LiteSpeed read the new `.htaccess`; Nginx ignores it, so with Nginx keep the folder out of any web root, as before.

## 0.9.80 (2026-10-15)

- **The address check compares host names only, not ports,** so an install on a non-standard port isn't redirected to itself. A trailing dot counts as the same name.

Operators: no migration. Everything listed under 0.9.79 ships here.

## 0.9.79 (2026-10-15)

*Not published; shipped in 0.9.80.*

- **Better-Cal answers only at its own address:** requests for any host but the one in `BETTERCAL_BASE_URL` are redirected there, or refused. `BETTERCAL_ALLOWED_HOSTS` lists extra names.
- **The install guide says where to put it, and why.** [Choosing where to put it](docs/install.md#choosing-where-to-put-it).
- **The setup and database update code is replaced after 5 wrong tries,** not 10.

Operators: no migration. If a proxy in front of Better-Cal rewrites the `Host` header, or you reach one install by two names, add the others to `BETTERCAL_ALLOWED_HOSTS` before updating.

## 0.9.78 (2026-10-15)

- **The "Database update needed" and "Updating" screens actually show in the app.**

Operators: no migration.

## 0.9.77 (2026-10-15)

- **Set up Better-Cal in the browser, no command line needed:** upload the release zip, point your domain at it and open the address, then enter the code from `better-cal-code.txt`. [Install without a command line](docs/install.md#install-without-a-command-line).
- **Update without a command line:** unzip the new release beside the old one, copy `.env` across and swap the folder names; the update page applies any database changes. [Updating without a command line](docs/install.md#without-a-command-line).
- **While database changes are waiting,** the app shows that, the API and CalDAV refuse, and the worker pauses.

Operators: no migration. `php server/bin/update.php` still updates in one step.

## 0.9.76 (2026-10-14)

- **Import your whole Google Calendar export in one step:** **+ Import calendars** in the sidebar takes the zip from Google Calendar's export or Takeout, each calendar as its own. `server/bin/import-takeout.php` takes the zip too, for exports too large to upload.
- **Vi-style navigation:** h and l move back and forward a day, k and j a week.
- **Fixes:** importing from Google no longer names a calendar "Book club_c" when its Google id starts with `c_`.

Operators: no migration. Update with `php server/bin/update.php`.

## 0.9.75 (2026-10-14)

- **Releases are signed, and the updater checks:** `php server/bin/update.php` installs nothing unless the signature verifies against the signing keys Better-Cal ships with. [Releasing](docs/releasing.md#signing) explains it.
- **The updater waits for a running worker job** before backing up.
- **Backups and the previous version are kept out of the web's reach,** and the updater warns when the app looks like it sits inside a web root.

Operators: no migration. Update with `php server/bin/update.php`; from this release on, it checks each release's signature.

## 0.9.74 (2026-10-14)

- **One-command install:** unpack the release zip (no Composer needed), create a database and run `php server/bin/install.php`. See [Installing](docs/install.md#install).
- **One-command update:** `php server/bin/update.php` backs up the database and installs the newest release; `--rollback` puts both back. See [Updating](docs/install.md#updating).
- **Maintenance mode:** an empty `.maintenance` file in the app directory makes the site answer "updating" and pauses the worker.
- **Fixes:** the welcome's Import row points at Google Calendar's own export instead of Takeout.

Maintainers: `web/vendor/README.md` documents the vendored browser libraries, and `node scripts/vendor.mjs --check-upstream` checks them.

Operators: no migration. `update.php` needs to create folders beside the app directory, or a git checkout with Composer.

## 0.9.73 (2026-10-13)

- **The event panel's header shows the year** when it isn't this one.

Operators: no migration.

## 0.9.72 (2026-10-13)

- **Past events aren't looked up for the map any more,** only upcoming ones. Settings → Location & maps → "Look up addresses for past events too" brings them back.
- **An event from another year shows the year** in the event panel, hover card and Review.
- **Fixes:** Activity's duplicates line counts copies and names the events, and opening an event on a hidden calendar from Activity no longer leaves a blank panel.

Operators: no migration.

## 0.9.71 (2026-10-13)

- **An open repeating event stays open after a "this and following" change.**

Operators: no migration.

## 0.9.70 (2026-10-12)

- **Fixes:** Option/Alt-drag copying works, and dropping an event onto a calendar or person in the sidebar works again.

Operators: no migration. 0.9.69 was never published; its changes ship here.

## 0.9.69 (2026-10-12)

*Not published; shipped in 0.9.70.*

- **Duplicate an event:** More → Duplicate copies it to the same calendar and opens the editor so you type the new day.
- **Option/Alt-drag copies an event** instead of moving it, in week, day and month views or onto a sidebar calendar.
- **Remove an event when you accept its cancellation:** Settings → General → Invitations (with Undo).
- **Fixes:** DOMPurify 3.4.17, which cleans up event descriptions.

Operators: no migration.

## 0.9.68 (2026-10-12)

- **A Google-synced invitation shows as Planned or Maybe by your answer:** Accept is Planned; anything else is a Maybe. Choosing by hand still wins until your next answer.
- **Fixes:** a calendar whose Google account was disconnected says so, and the password prompt reads properly.

Operators: no migration.

## 0.9.67 (2026-10-12)

- **Declining an invitation makes it a Maybe** instead of Planned. Changing it by hand sends nothing to the organizer.
- **Dismiss an unanswered invitation from Review:** nothing is sent, and an updated invitation asks again.

Operators: no migration.

## 0.9.66 (2026-10-12)

- **An open app keeps up with background changes** without reloading or changing anything under a drag: plugin calendars, AI filter verdicts, warnings, duplicates, settings from another device, the Review badge and Activity.
- **Plugin calendar changes reach CalDAV:** phones and desktop apps now see them.

Operators: no migration.

## 0.9.65 (2026-10-12)

- **Fixes:** accepting an emailed change or cancellation works again.

Operators: no migration.

## 0.9.64 (2026-10-12)

- **Invitation replies are laid out the way Google's own are,** so Gmail no longer shows the organizer "Unable to load event".
- **The same answer can't be sent twice:** pressing Accept again does nothing; a different answer still sends.

Operators: no migration.

## 0.9.63 (2026-10-12)

- **Accepting reaches the organizer when you invited yourself:** replies go from the server address that was actually invited, never the organizer's.
- **Add and accept:** a new emailed invitation in Review can be added and accepted in one step.
- **An invitation you haven't answered is a Maybe** until you accept it.
- **The Review badge keeps up while the app is open,** within 30 seconds.
- **A reminder whose time passed before the event was added now fires, late:** up to six days late, while the event is still ahead.
- **Fixes:** invitation changes say which version they are ("Updated invitation (v2)"), and Connections calls a calendar made in the account "Account".

Operators: no migration.

## 0.9.62 (2026-10-12)

- **Google calendars carry Google's own G, in color,** in the sidebar and a calendar's settings.
- **Connections names each calendar's type:** Owned, Shared, Feed copy or From Google.

Operators: no migration.

## 0.9.61 (2026-10-12)

- **Fixes:** a calendar's Source reads as one sentence again.

Operators: no migration.

## 0.9.60 (2026-10-12)

- **See which calendars come from somewhere else:** the sidebar marks Google calendars and web subscriptions, and a calendar's settings say where it comes from.
- **Settings → Connections is clearer:** each Google account lists every calendar it can see, with an "In Better-Cal" column.
- **The finished Move to Google message says where the calendar now lives** and how to share it.

Operators: no migration.

## 0.9.59 (2026-10-12)

- **Fixes:** an edit to a Google calendar no longer flips back for a few minutes during a sync, the move dialog shows progress right away, and on a phone it fills the screen.

Operators: no migration.

## 0.9.58 (2026-10-12)

- **Moving a calendar to Google has its own dialog:** "Move to Google…" (a full-screen sheet on a phone).
- **Granting Google's create-calendars permission comes back to the move.**
- **Fixes:** disabled buttons look disabled everywhere, and Settings → System forgets deleted feeds and push devices.

Operators: no migration.

## 0.9.57 (2026-10-10)

- **Fixes:** the day arrows on a phone's event sheet no longer keep a grey box after a tap, and a swipe flashes the matching arrow.

Maintainers: Guzzle 8.2 (from 7.15), no change in behavior. sabre/vobject 5 waits for sabre/dav ([#128](https://github.com/Oshyan/better-cal/issues/128)).

Operators: no migration. `composer install` brings the new Guzzle in, as deploys already do.

## 0.9.56 (2026-10-09)

- **Back on a phone closes what's open** (sheets, quick add, jump to date, the day list) instead of leaving the app, and steps the event sheet down reliably.
- **A turned phone keeps the event in view** beside a narrowed calendar. ([#125](https://github.com/Oshyan/better-cal/issues/125))

Maintainers: the weekly dependency check works.

Operators: no migration.

## 0.9.55 (2026-10-09)

- **Stepping through a day skips duplicates.** ([#27](https://github.com/Oshyan/better-cal/issues/27))
- **The hover card names the plain-language filter** that dimmed or highlighted an event.
- **The Filters page notes a broad AI filter** that judges every event on every subscribed calendar.
- **Fixes:** hover card dates for all-day events west of UTC, context hover cards leave off the reasons list, and the overview says "5 day" on a turned phone.

Operators: no migration.

## 0.9.54 (2026-10-09)

- **A phone turned sideways keeps the phone layout,** with a slimmer bottom bar, sheets from the right, and five days a row in the overview and week view. ([#125](https://github.com/Oshyan/better-cal/issues/125))
- **Context items show the hover card,** like weather, sunrise and sunset, a holiday or a "+N".

Operators: no migration.

## 0.9.53 (2026-10-09)

- **Preact 11:** the UI framework moves from 10.29.7 to 11.0.1. Nothing should look or work differently; if something does, that's a bug worth reporting.

Operators: no migration, and no web server MIME change is needed.

## 0.9.52 (2026-10-09)

- **Fixes:** Settings → Location & maps shows the "Place search service" row again.

Operators: no migration.

## 0.9.51 (2026-10-09)

- **Place search outages only interrupt when they matter:** with more than one service, you hear only when all are down. When Photon alone is down, you're pointed to free LocationIQ or MapTiler keys.
- **Security record:** `SECURITY.md` and the README include the 2026-10-06 scan (77 findings, fixed through 0.9.42).

Operators: no migration.

## 0.9.50 (2026-10-09)

- **Fixes:** with MapTiler in the list, a bare house number finds the houses near you again.

Operators: no migration.

## 0.9.49 (2026-10-09)

- **MapTiler place search:** fast addresses from a bare house number, and its terms allow keeping the places you pick.
- **More than one service, in order:** the place search setting takes a list, Photon always last. [Geocoding and place search](docs/geocoding.md) has the setup.
- **Events you didn't place by hand land faster and in the right country,** using your search services before Photon.
- **Fixes:** a town comes first when you type its name, and venues whose names start with a number are found by every service.

Operators: no migration. `BETTERCAL_PLACE_SEARCH` takes a comma list from `locationiq`, `maptiler` and `stadia`. New: `BETTERCAL_PLACE_LOOKUP` (for placing events; empty means the search list) and `BETTERCAL_MAPTILER_GEOCODING_KEY` (a key locked to the site's address is refused).

## 0.9.48 (2026-10-09)

- **Fixes:** a picked house address no longer repeats its street.

Operators: no migration.

## 0.9.47 (2026-10-09)

- **A picked place keeps its address,** which the event panel, hover card, agenda and your other calendar apps show.
- **The location box shows whether it's placed:** a solid pin once picked, an outline for typed text, and an x to clear.
- **Typing in the editor keeps the day you chose** unless the text names a date.
- **Fixes:** place search gives up after three seconds at most when Photon is slow.

Operators: no migration.

## 0.9.46 (2026-10-09)

- **Faster place search:** a free LocationIQ key answers in about a tenth of a second and finds venues, world cities and airports more reliably. Stadia Maps works too; Photon stays the default, no key. [Geocoding and place search](docs/geocoding.md) compares them.
- **The dropdown credits whoever answered.**
- **Each event knows where its coordinates came from.**
- **Fixes:** the filter box no longer leaves gaps (#126), and the test email's button says Open Better-Cal.

Maintainers: `scripts/push-settings.sh` changes a server's `.env` from a local, gitignored `scripts/server.env`.

Operators: migration 048. New optional settings: `BETTERCAL_PLACE_SEARCH` (`photon`, `locationiq` or `stadia`), `BETTERCAL_LOCATIONIQ_KEY` and `BETTERCAL_STADIA_KEY` (see `.env.example`). A LocationIQ key restricted by address needs the server's IPv4 address.

## 0.9.45 (2026-10-09)

- **A filtered day shows its matches first,** and "+N" counts matches that didn't fit.
- **Typing a city's name offers the city** first.
- **Reconnecting a Google account brings its calendars back:** Re-attach restores each with its events instead of making a duplicate.
- **Reminder times follow your clock setting.**
- **Fixes:** PHPMailer 7 and web-push 11, with no change in behavior.

Operators: no migration. `composer install` brings in the new versions.

## 0.9.44 (2026-10-09)

- **Addresses find the one near you:** a bare house number or a half-typed street lists nearby matches first.
- **Famous places beat their replicas:** "Eiffel Tower" finds the one in Paris.
- **Each calendar chooses its reminders** in its settings: your defaults, none, or its own. Google calendars of your own now use your defaults too.
- **Calendar tags are gone;** nothing used them. Event tags are unchanged.
- **Fixes:** update check failures clear when checks work again.

Operators: migration 047 drops the unused `calendar_tags` table when empty. The calendar API no longer accepts or returns `tagNames`.

## 0.9.43 (2026-10-09)

- **Update checks work.**
- **The app starts from its offline cache,** and a failed start shows Try again instead of a blank page.
- **Place search looks near you first** (about 300 km) before going worldwide.
- **Hover any event for a card** with its full title, when, calendar, place and why it looks the way it does.
- **A maybe has a dashed outline** and no longer takes the calendar's color for its title.
- **A new keyword filter matches titles** unless you tick more fields.
- **Fixes:** an open event keeps its description and time zone when something changes.

Maintainers: CI fails a piped test step, and `scripts/deploy.sh` tests the exact commit being shipped.

Operators: no migration.

## 0.9.42 (2026-10-08)

- **Offline calendar data is bounded and read-only:** it expires within 24 hours, excludes credentials and private feed addresses, and is invalidated on logout.
- **Update notices:** all, security-only or none, plus a manual check in Settings. Release metadata is verified.
- **Reviewable dependencies and releases:** DOMPurify 3.4.16 closes its published advisories, with Squire 2.4.9.
- **Narrower trust boundaries:** remote MCP requires HTTPS, authenticated pages can't be framed, logout clears private context, and login passwords start masked.

Operators: migration 046, no configuration required. The worker checks GitHub for releases daily. Offline calendars stay viewable up to 24 hours but can't be edited until the server is reachable.

## 0.9.41 (2026-10-08)

Maintainers: a Linux CI validation fix for 0.9.40, no change in application behavior.

Operators: no migration and no configuration change.

## 0.9.40 (2026-10-08)

- **Feed addresses and tokens are encrypted at rest,** and Undo history no longer keeps usable copies.
- **Development clones are sanitized:** production authentication, Google connections, push devices, outbound feeds, jobs and plugin state never enter the dev database.
- **Development isolation is secure by default:** `DEV_ISOLATION_MODE=strict` requires separate identities; `shared` mode permits reuse with a warning.
- **Narrower deploy and helper boundaries:** removed plugins are quarantined, private destinations stay blocked, and account seeding no longer accepts passwords in process arguments.

Operators: migration 045 needs one quiesced rollout: run the first deployment with `FEED_CREDENTIALS_QUIESCED=1`. Dev flags are in `docs/install.md` and `scripts/deploy.env.example`; reconnect integrations in a dev clone by hand.

## 0.9.39 (2026-10-08)

- **Outside actions share limits:** reminder, notification and test email have persistent budgets, plugin jobs are rate-limited, and core calendar work comes first.
- **Owner decisions need a browser session:** API tokens and MCP can inspect Review but can't accept, dismiss, RSVP, decide duplicates or proposals, or manage plugins.
- **Calendar edits respect their source:** a trip can't bulk-move externally managed members, and different-UID external matches wait for your confirmation.

Operators: migration 044 cancels pending plugin jobs and reopens unconfirmed external links for Review. Review the enabled-plugin list once after upgrading. Excess scheduled email is dropped with a System notice. Limits are in `.env.example` and `docs/limits.md`.

## 0.9.38 (2026-10-08)

- **Dense calendar data can't multiply into unbounded work** on the server or in the browser.
- **Bulk and public data paths have total limits:** published feeds, Takeout migrations and plugin snapshots.
- **Share handoff is bounded:** cross-site requests are rejected and sizes are capped.

Operators: no migration. Exceptionally dense views ask for narrower dates or calendars, oversized published feeds return `413`, and limits can be tuned (see `.env.example` and `docs/limits.md`).

## 0.9.37 (2026-10-08)

- **Untrusted calendar data is cleaned first:** links open only for web URLs, meeting links only on the provider's real HTTPS host, and descriptions stay inert.
- **Malformed calendars can't cause runaway work:** repeat rules have work budgets, and incomplete feed downloads keep the last good copy.

Operators: migration 043 cleans unsafe legacy fields without deleting events. Exceptionally complex repeat rules may become non-recurring.

## 0.9.36 (2026-10-07)

- **Duplicate detection stays bounded on dense calendars:** a sustained backlog shows in System Health.
- **Fixes:** a duplicate group still shows as one event when its connecting copy is off screen.

Operators: no migration.

## 0.9.35 (2026-10-07)

- **Fixes:** migration 042 no longer rebuilds the Google-move table, which MySQL 8.4 could reject.

Operators: this fixes the migration failure possible in 0.9.33–0.9.34. Rerunning 0.9.35 completes an interrupted deployment.

## 0.9.34 (2026-10-07)

- **Fixes:** the one-time migration-042 deploy can pause and restore worker scheduling again.

Operators: to finish an interrupted 0.9.33 upgrade, rerun the 0.9.34 deploy with `MOVE_INTEGRITY_QUIESCED=1`.

## 0.9.33 (2026-10-07)

- **Moving a local calendar to Google is one coherent operation:** the calendar is briefly read-only; if an upload stops partway, choose **Try again** or **Stop move and keep local**.
- **Interrupted Google responses can't create duplicate calendars or events.**

Operators: migration 042. The first upgrade of an existing install needs `MOVE_INTEGRITY_QUIESCED=1` and `PHP_FPM_SERVICE` in the ignored deployment configuration; `scripts/deploy.sh` then pauses traffic, migrates and resumes it. Unfinished moves are stopped for review.

## 0.9.32 (2026-10-07)

- **API keys no longer inherit browser-only access** to the Google calendar list, other credentials' subscription addresses, or feeds they didn't create.
- **Creating an API key needs a password confirmed in the last ten minutes.**

Operators: no migration. API clients that relied on that access must use a browser session or the credential that created the resource.

## 0.9.31 (2026-10-07)

- **Plugin proposals show which local calendar each item uses,** and a changed plan needs a fresh review.
- **Accepting a proposal and its Undo are all-or-nothing.**
- **Proposals write only to local calendars.**

Operators: no migration. API and MCP clients must echo the proposal's `reviewToken` when accepting or dismissing it.

## 0.9.30 (2026-10-07)

- **A first-time emailed invitation waits in Review:** choose **Add to calendar** to create it. Bookings and tickets still land automatically.
- **No real personal data in the code, tests or docs:** **visit-intents** starts with an empty wishlist, and **tides** has no default station.

Operators: no migration. If you use tides, set a station in its settings.

## 0.9.29 (2026-10-07)

- **A broken or huge Google calendar can't monopolize the worker:** polls have size, time and memory limits, and a paused calendar says why.

Operators: no database migration. `BETTERCAL_LIMIT_GOOGLE_*` settings tune the limits within documented hard ceilings.

## 0.9.28 (2026-10-07)

- **Quick add can't make unbounded paid model calls:** when capacity is full, the regular parser still works and the draft says AI parsing is paused.
- **Busy subscribed feeds can't monopolize model processing:** delayed work retries, and Review shows one notice.

Operators: migration 041. `BETTERCAL_LIMIT_MODEL_*` settings tune the limits within documented hard ceilings.

## 0.9.27 (2026-10-07)

- **Email can't create unbounded calendar data or paid model calls:** iCalendar, schema.org and Google-template extraction keep working when model capacity is full.
- **Oversized mail is rejected early.**
- **Refusals show as one Email automation notice in Review,** and the email stays in the mailbox.

Operators: migration 040. `BETTERCAL_LIMIT_MAIL_*` settings tune the limits within documented hard ceilings.

## 0.9.26 (2026-10-07)

- **Oversized JSON requests are refused early:** 1 MiB by default; calendar-file imports keep their 25 MiB.
- **Requests to outside services identify Better-Cal** with the project URL.

Operators: no database migration. `BETTERCAL_LIMIT_JSON_BODY_BYTES` raises the JSON limit, up to 4 MiB.

## 0.9.25 (2026-10-07)

- **Production backups no longer trust application-controlled paths,** and deploys no longer use root inside the application tree.

Operators: no database migration. `BACKUP_DIR` defaults to `/home/bettercal-backups` and must be a root-owned mode-`0700` direct child of `/home` or `/var/backups`. Existing backups aren't moved: confirm one new backup and its off-host coverage before archiving the legacy directory. The backup helper refuses SQLite.

## 0.9.24 (2026-10-06)

- **The month view's day-expand button says what it does:** "Show all of this day's events in full".

## 0.9.23 (2026-10-06)

- **Signing out stops reminders on that device;** signing back in restores them.
- **API keys can't inspect or disable browser reminder devices.**
- **System health no longer returns raw push-service endpoints.**

No database migration is required.

## 0.9.22 (2026-10-06)

- **Hosts without `proc_open` work again,** broken since 0.9.17.

## 0.9.21 (2026-10-06)

- **Every open device refreshes after a change made anywhere,** within 30 seconds.
- **Plugin calendars don't get your default reminders.**
- **A Google calendar you add starts with the right role:** yours as Mine, holidays and birthdays as Context, shared ones as Opportunities.
- **A feed you publish keeps the events nearest today** when over its 5,000-event cap; `BETTERCAL_LIMIT_OUTFEED_EVENTS` raises it.
- **Paused calendar subscriptions wait in Review** with **Keep updating**.
- **Fixes:** clicking a context item while an event is open opens it on the first click, disconnecting Google warns when it would stop a move, and the `o` shortcut is gone.

Operators: migration 039. `scripts/deploy.sh` now ships the last commit, not the working tree: commit before deploying.

## 0.9.20 (2026-10-06)

- **Undo right after creating something undoes that creation.**

## 0.9.19 (2026-10-06)

- **A calendar moved to Google is checked every five minutes.**
- **CalDAV refuses edits to plugin calendars.**
- **Fixes:** the "Google account disconnected" error says what actually works.

Operators: migration 038 runs on deploy.

## 0.9.18 (2026-10-06)

- **A repeating event with too many occurrences to show says so,** and the events API lists it in a new `capped` field.
- **[Scale and limits](docs/limits.md)** says who Better-Cal is sized for and which limits you might run into.

## 0.9.17 (2026-10-06)

- **Exception-heavy repeating calendars fail safely:** a broken series is rejected with an actionable error, and the last good subscribed copy stays visible.
- **Sign out everywhere else** also gives signed-in public calendar feeds new URLs.
- **Calendar subscriptions created by an API key stop with that key:** keep, adopt or delete them in calendar settings.
- **A compromise reset stops Google too:** `server/bin/seed.php --revoke-tokens` pauses connected accounts and revokes refresh tokens. Reconnect under Settings, Connections.
- **Sensitive Google setup requires a recent password.**
- **Google consent belongs to one browser session.**
- **Location search follows the same outbound-network safety rules as calendar subscriptions.**
- **Fixes:** far-dated event links load without paging through every date in between.

Operators: migrations 036 and 037; existing ICS subscriptions pause once for review.

## 0.9.16 (2026-10-06)

- **All-day events are stored one way,** so editing a series over CalDAV no longer drops its edited days' tags, people and reminders.
- **Search's "upcoming" uses your Home clock for all-day events.**

Operators: migration 035 runs on deploy.

## 0.9.15 (2026-10-06)

A second look at time zones, checked against independent calendar engines.

- **Editing "All events" from a later occurrence no longer restarts the series there.**
- **Skipped and edited days move with their series.**
- **A weekly series starts on a day it repeats on.**
- **Fixes:** the repeated hour when clocks go back, older events in Thunderbird and Outlook, dragging an event that keeps its own zone, and meeting link detection in push notifications.

Maintainers: `tools/tz-harness` runs the full cross-check against the independent engines.

## 0.9.14 (2026-10-06)

Time zone fixes from a clean install and an audit.

- **Repeating all-day events stay on their days** west of UTC.
- **Feeds and CalDAV send timed events in their own zone.**
- **Imported times keep their zone,** including Outlook's zone names.
- **Thumbs up and down show your choice** (#107).
- **Month view fits the day's context to the width** (#108).
- **Sample data for a first look:** `php server/bin/demo-seed.php` (docs/install.md).
- **Fixes:** repeat end dates, evening reminders for imported all-day events, trips moved across a DST change, "this and following" on counted series, several smaller zone fixes, and signing in loads everything a page load does.

## 0.9.13 (2026-10-05)

- **Fixes from a clean install (#79):** the welcome fills in your first calendar's name, and the sidebar month follows a new week start right away.

## 0.9.12 (2026-10-04)

- **The app's "New event" shortcut uses the window you have open.** Chrome may take a relaunch or up to a day to pick this up.

## 0.9.11 (2026-10-04)

- **New event from the app icon:** long-press it on Android, or right-click it in the Windows taskbar or Mac dock. `/new` opens quick add too.
- **Chrome extension 2.1.0: an optional new event key,** set in Chrome's shortcut settings. No new permissions.

## 0.9.10 (2026-10-04)

- **"Also on" takes one line.**

## 0.9.9 (2026-10-04)

- **Fixes:** repeating events with skipped dates no longer "change" on every poll.

## 0.9.8 (2026-10-04)

- **Only clean HTML is stored (#58 follow-up):** every way in cleans descriptions, and a one-time migration cleans what's stored.

Maintainers: migrations can now be PHP as well as SQL.

## 0.9.7 (2026-10-04)

- **Descriptions leave Better-Cal inert (#58, security review D-02)** in every export, and descriptions from CalDAV clients are cleaned when they arrive.

## 0.9.6 (2026-10-04)

- **The same event, shown once (#9):** an event that reaches Better-Cal by two routes shows once, with "Also on <calendar>"; near-matches go to Review as "Possible duplicate". Nothing is merged or deleted.
- **Activity filters** now filter, plus a new Duplicates filter.

## 0.9.5 (2026-10-04)

- **Answering invitations, finished (#70):** bookings read "Booking via <site>", invitations that can't be answered say why, and a failed reply offers Retry.
- **Invitations from Google** can be answered here, and Google tells the organizer.

## 0.9.4 (2026-10-04)

- **Move a calendar to Google (#55):** its settings, **Move to Google…**. Events keep their tags, people and reminders; "Adopt as local calendar" brings it back. A two-way bridge is recorded separately (#83).
- **Better-Cal asks Google for one more, narrow permission** (`calendar.app.created`); earlier accounts reconnect once.
- **Event links survive Google.**

## 0.9.3 (2026-10-04)

- **The Google connector's setup guide links straight to each page it needs** in Google Cloud (docs/google-calendar.md).
- **Settings, Connections and the welcome link to that guide** where Google isn't set up.

## 0.9.2 (2026-10-04)

- **A first-run welcome (#79):** two skippable steps for a new account, the basics and where to start. Settings, General has "Show the welcome again".
- **Fixes:** 3 weeks, 2 weeks and Split can be the default view.

## 0.9.1 (2026-10-04)

- **Reminders say the time on your clock:** they use the zone your device last reported (then Home) and follow the 12- or 24-hour setting.
- **The app keeps track of where your device is while it stays open,** so reminders follow you on a trip.
- **A reload puts you back exactly where you were,** open event, search or Settings section included.
- **Settings → System lists why the app last started on this device.**

## 0.9.0 (2026-10-03)

- **Better-Cal now needs PHP 8.4 (8.4.1 or later).** The install guide shows how to add it on Ubuntu 24.04 or Debian 12.

Maintainers: the GitHub check installs and tests on PHP 8.4.

## 0.8.3 (2026-10-03)

Installing on someone else's server (#22).

- **MariaDB is supported** (10.6 and later).
- **PHP 8.3 installs work again.**
- **The install guide lists every PHP extension needed,** and its Apache setup is tested.
- **Apache and shared hosting need no web-server setup:** `server/public/.htaccess` ships with the routing and the Authorization-header pass-through. A host only has to allow `FileInfo` overrides.
- **Fixes:** `.env.example` includes the Google connector's two keys.

## 0.8.2 (2026-10-03)

- **The phone drawer's pages moved to the bottom,** under a Manage heading, so the calendars come first.

## 0.8.1 (2026-10-03)

- **A person's away and busy times are called that,** or their availability, everywhere they were "spans", and "Open person" replaces "Open in People".

## 0.8.0 (2026-10-03)

The sidebar and Settings on phones.

- **The sidebar's pages are a short grid at the top** of the phone drawer, now titled Better-Cal.
- **Each calendar is listed once on a phone,** in its folder or under Other calendars.
- **Only and a calendar's settings are a press and hold away on a phone:** hold a calendar to show only it or open its settings, or a person to show only their availability or open them. Desktop is unchanged.
- **Settings on a phone opens on a list of its sections.** A desktop keeps its tabs.

## 0.7.4 (2026-10-03)

- **Fixes:** stepping from a multi-day event walks the day you opened it on, in every view, and Past search results show a running series at its latest date that has gone by.

## 0.7.3 (2026-10-03)

Search, and the leftovers from the phone work.

- **Search finds upcoming events first, and finds all of them** ([#60](https://github.com/Oshyan/better-cal/issues/60)): pick Upcoming (the default), All or Past under the search box.
- **Back from an event opened in search returns to the results.**
- **Quick add uses the editor's date and time boxes:** type "fri" or "7p", or pick a quarter hour from the list.
- **Leaving the editor without saving returns to the event** it was opened from.
- **Fixes:** a repeating series shows its next date in search results, and no result looks chosen until you choose it.

## 0.7.2 (2026-10-03)

- **The old full-page event view is gone:** every event and trip opens in the side panel or the sheet.

## 0.7.1 (2026-10-03)

- **Fixes:** a trip's events show their map numbers only when the map is in view.

## 0.7.0 (2026-10-03)

Trips, in step with events.

- **A trip opens where an event does:** the side panel on a desktop, the sheet on a phone, with the same toolbar, Back and stepping.
- **It leads with the trip:** its dates, place, events and a map.
- **Opening one of its events keeps the way back:** "‹ Trip name" above the event, and Back on a phone.
- **Removing an event from a trip asks first,** from that event's ⋯.
- **Adding events offers yours:** your planned and maybe events during the trip.

## 0.6.10 (2026-10-03)

- **Past search results recede** the way past events do on the calendar.
- **Fixes:** More on the desktop event panel draws over the map, and stepping through a day keeps the event you opened.

## 0.6.9 (2026-10-03)

Search, the sidebar and Settings on phones.

- **Search is a full screen on a phone,** each result two lines: the title, then when and where.
- **An event opens in the event sheet everywhere on a phone,** and in the side panel on a desktop.
- **Back works everywhere on a phone,** returning to the calendar instead of leaving the app.
- **The sidebar drawer is wider on a phone,** so calendar names fit.
- **Settings on a phone:** every tab in view and thumb-sized controls.

## 0.6.8 (2026-10-03)

- **Settings labels read as headings on a phone,** and are bolder on a desktop too.

## 0.6.7 (2026-10-03)

- **Reminder devices are named,** like "Android phone · Chrome app" or "iPhone · Safari app".

## 0.6.6 (2026-10-03)

- **A reminder's Map button opens the place on Google Maps again.** The Android intent link from 0.6.4 is gone.

## 0.6.5 (2026-10-03)

- **A reinstalled phone signs back up for reminders,** or offers to. A device you switched off with Disable is left alone.
- **Fixes:** Settings tells this device's reminder state from this device, the toast's countdown is easier to see, Undo on a toast works on the first tap with the event sheet open, and Settings labels sit level with what they name.

## 0.6.4 (2026-10-03)

- **Folded sidebar groups stay folded across reloads,** kept per device.
- **A reminder's Map button asks for the Google Maps app on Android,** falling back to the web.
- **The web app manifest names the app's identity and has a full-bleed PNG icon,** so a full install has its own notification icon.

## 0.6.3 (2026-10-03)

- **Reminders have buttons:** Map for an event with a place, and Join for a video call (Zoom, Meet, Teams, Webex).
- **Fixes:** Better-Cal's notification icon is a calendar, not a square.

## 0.6.2 (2026-10-03)

- **A place quick fill finds opens the Location choices,** biased to where you'll be.
- **A new event starts in the quick-fill box;** editing an event starts in the title.
- **Toasts last ten seconds when there's an Undo** (six otherwise), with a countdown.
- **Fixes:** For me on a repeating event asks right where you tapped, quick fill keeps the place in the title, and day list rows line up.

## 0.6.1 (2026-09-28)

- **The phone event sheet puts the event first:** Edit and More are small icons beside the title, and everything rarer is in More.
- **The editor takes focus when it opens.** On a phone, editing an event doesn't raise the keyboard by itself.
- **Unticking All day makes an hour, not a day.**

## 0.6.0 (2026-09-27)

Creating events on phones.

- **The event editor is a full screen on a phone,** with Close, the title and Create in a top bar the keyboard never hides.
- **Back closes it.** Rows and text are thumb-sized and readable.
- **Pickers on touch:** times open the quarter-hour list, dates the phone's own calendar.
- **New on a day:** the day sheet has a New button.
- **Fixes:** dates this year leave the year off so they fit, and the form shrinks above the Android keyboard.

## 0.5.10 (2026-09-27)

- **Directions (and every map link) open the place itself in Google Maps,** not a pin on bare coordinates.

## 0.5.9 (2026-09-26)

- **Location search looks near where your calendar puts you on that date,** then your device's position, then your Home location.
- **Fixes:** the location dropdown no longer waits for your device's position, and "and" and "&" find the same place.

## 0.5.8 (2026-09-26)

- **Copy to another calendar moved into More.**
- **More says what each group acts on:** the event, the calendar it's on, and the site it came from.

## 0.5.7 (2026-09-26)

- **Forwarded emails are read on the clock of the place they're about:** a booking in Tokyo is 3 PM Tokyo time, and the event keeps that zone.
- **The app tells the server your device's time zone** whenever it changes.
- **The event panel's actions sit in a fixed toolbar at the top,** the same height for every event.
- **The event editor has labels on the left and one line per field.**
- **The time zone is a visible control in the editor:** a globe chip naming the zone.

Maintainers: deploys keep the newest 5 backups, not 20.

## 0.5.6 (2026-09-26)

- **Dates and times in the event editor are plain text boxes:** click in and type over the value ("7p", "noon", "fri", "oct 5").
- **Times have a quarter-hour list.** The end list shows each length, so an overnight end is one pick.
- **The end follows the start,** keeping the event's length unless you turn off the lock.
- **Maybe when you create an event:** "For me: Planned / Maybe" on your own calendars. Maybe saves it as tentative, which other calendar apps and Google see too.
- **A tighter editor,** and a blank new event starts at the next quarter hour.

Maintainers: every production deploy backs up the app directory and the database first, keeping the newest 20 of each. A failed backup stops the deploy.

## 0.5.5 (2026-09-26)

- **On desktop, an event opens in a panel on the right,** the same place and size every time, with everything in it.
- **The calendar makes room for it,** so every day stays visible.
- **The sidebar tucks away while the panel is open.** Settings → General → Event panel turns that off.

## 0.5.4 (2026-09-26)

- **Addresses with extra words now find their place on the map,** including ones already marked "couldn't place".

## 0.5.3 (2026-09-26)

- **Pulled up, the phone's event sheet is the full view:** map, description, plugin information and source included.
- **Invitations can be answered from the sheet:** Accept, Maybe or Decline.
- **Fixes:** on an event with a lot in it, the sheet scrolls instead of squeezing its rows.

## 0.5.2 (2026-09-26)

- **The phone's event sheet, redone inside:** bigger type and rows with an icon each.
- **One bar at the bottom at a time:** while an event is open, the sheet's actions take the place of the app's bottom bar.
- **Four labeled actions for every event:** Edit, Move, Copy to, More for yours; More like, Less like, Copy to, More for feed and suggested events. Delete is in More.
- **"For me" as buttons:** Planned or Maybe for your own events; Planned, Maybe or Hide for suggestions.
- **Meeting links are a Join button** (Zoom, Google Meet, Teams, Webex) and a real address gets Directions.

## 0.5.1 (2026-09-25)

- **The phone's event sheet points at the day you're on** when you step onto a multi-day event.
- **With the sheet open, tapping another event opens it** straight away.

## 0.5.0 (2026-09-25)

- **On phones, an event opens in a sheet that holds still,** at one height for every event.
- **Swipe the sheet sideways** or tap the arrows to step through the day's events.
- **Pull it up for everything:** drag the handle up to grow it, down to shrink or close it.
- **Stepping through a day follows what the view shows,** skipping what's hidden.

## 0.4.18 (2026-09-25)

- **The calendar picker's list looks scrollable at rest.**

## 0.4.17 (2026-09-25)

- **The calendar picker shows each calendar's color** in the editor and quick add (Chrome and Edge 135 and later; other browsers keep the plain list).
- **Fixes:** Escape while a dropdown list is open just closes the list, not the editor.

## 0.4.16 (2026-09-25)

- **A dropped ssh connection can no longer take the site down mid-deploy:** one connection carries every step, and copied files have the right owner the moment they land.
- **A failed deploy says so,** and a failing health check now fails it.
- **Deploys no longer re-own the whole app directory,** and never the `.env`.

Self-hosters: the deploy login still needs passwordless sudo (or is root); rsync is now received through `sudo -n -u APP_USER`.

## 0.4.15 (2026-09-25)

- **Holidays are written with the date, not as context,** so their names aren't cut short. In the phone's full month, tap the small flag for the name.

## 0.4.14 (2026-09-25)

- **The date title's hint is a small "jump to a date" icon** instead of a dropdown caret.

## 0.4.13 (2026-09-25)

- **The top bar's date is never cut short:** the weather after it clips instead, and in a tight header named days get cut before numbers.
- **Fixes:** phone day view dividers read the same as the top bar.

## 0.4.12 (2026-09-25)

- **Phone day view: the day's weather sits beside the date** in the top bar, on one line.

## 0.4.11 (2026-09-25)

- **Phone day view: one date, not two.** Each day's date is a thin divider that scrolls up under the top bar.
- **The today button reads as a date** ("25th"), and the date title has a caret showing it opens the date picker.

## 0.4.10 (2026-09-25)

- **Week view: all-day bars keep their order as you scroll.**
- **Fixes:** finished multi-day bars no longer trail along the left edge, and the "which occurrences?" choice fits a phone.

## 0.4.9 (2026-09-25)

- **Create and move events by touch in week and day views:** tap an empty time for a one-hour event, or press and hold, then drag.
- **Fixes:** "+N" in week view opens that day's full list, and phone week puts the weather back above the date.

## 0.4.8 (2026-09-25)

- **Phone week: pinch sideways to set how wide days are.** The phone remembers it.
- **Phone week: blocks show their title only,** and the all-day area is three slim lanes plus "+N".
- **Phone day view: all-day items get full-width rows** with their full names.
- **Week view: a long all-day bar keeps its title in view.**

## 0.4.7 (2026-09-25)

- **"Location available once RSVP'd" shows as a lock with "After RSVP",** not as a map.
- **Split: steadier scrubbing, no flick.**
- **Fixes:** Split is last on phones too, and the sidebar's buttons no longer shift when its scroll bar appears.

## 0.4.6 (2026-09-25)

- **Split: scrolling over the weeks scrubs through the days,** with the list following.
- **Split: with three or more weeks showing, the current week sits in the middle row.**
- **Phone lists: rows with actions carry a grip** (⋮); tap it for the actions.
- **Fixes:** folded "nothing on" days read more clearly, and the phone sidebar no longer scrolls sideways and keeps its scroll bar visible.

## 0.4.5 (2026-09-25)

- **Phone swipe actions:** Hide is soft rose, and the two thumbs sit a little apart from Maybe, Planned and Hide.

## 0.4.4 (2026-09-25)

- **Phone swipe actions sit in a slightly taller tray** with soft tints of their colors.
- **Fixes:** no sliver of the closed tray at the end of rows, and the last event's tray isn't cut off.

## 0.4.3 (2026-09-25)

A compact list on phones, for Split and the Agenda view.

- **One line per event:** the start time, the title, then the place. Full details stay on the event card.
- **Triage on a swipe:** drag a suggested event left for Maybe, Planned, Hide, More like this and Less like this.
- **Fixes:** slimmer day headings, and a stronger hatch on folded empty days.

## 0.4.2 (2026-09-25)

- **The phone's month uses each day's full height,** with "+N" only when a day truly overflows.
- **Fixes:** week numbers no longer collide with the month name in the left column.

## 0.4.1 (2026-09-25)

- **Split never claims "nothing on" for days it hasn't loaded:** they read "not loaded yet".
- **Fixes:** jumping in Split lands as soon as that day's events arrive, the server refuses more than two years of events with a clear error, and Split's day outline no longer drops out after a long jump.

## 0.4.0 (2026-09-25)

A new view: Split.

- **Split** puts a strip of weeks over a list that runs on without a break. Scroll either and the other follows.
- **Drag the handle between them** to show more weeks or more list.
- **Empty days fold** into one "nothing on" line.
- **Find Split** in the view menu, the phone's View sheet, the command palette and on key 7.
- **Fixes:** the phone's 3-day view drops start times so titles get the room, and long spans of events are fetched in pieces so the later part no longer stays empty.

## 0.3.10 (2026-09-24)

- **Fixes:** the month and 3-day views' left column alternates by month along with the days.

## 0.3.9 (2026-09-24)

- **Coming back after an update opens where you were.** A fresh launch, or a return after half an hour, still opens on today.
- **Swipe the sidebar in from the left edge** on phones and narrow windows.
- **Phone top bar:** previous and next sit before the month name, and Today is back at the right as a badge.
- **Phone bottom bar: Review** (invitations, held changes and proposals) takes Today's slot.
- **Fixes:** the New button stands out more, month names are larger and bolder, and the "some shown" mark can be tapped on touch screens.

## 0.3.8 (2026-09-24)

Phones: the top bar and the bottom bar's edge.

- **Previous and next are back on phones,** either side of the month name.
- **Previous, next and Today glide the month grid** when where they land is near.
- **Chips under the phone's top bar say what narrows the calendar;** tap one to open its control, or its × to clear it.
- **Fixes:** a firmer bottom bar edge, and no keyboard shortcuts in touch menus.

## 0.3.7 (2026-09-24)

- **Less context on phones:** none beside the full month's day numbers, and one item in the 3-day view.

## 0.3.6 (2026-09-24)

- **The installed app picks up new versions when you come back to it.**

## 0.3.5 (2026-09-24)

- **Fixes:** press and hold on the phone's New and Today buttons no longer ends with an extra tap, and the next tap after dragging an event works.

## 0.3.4 (2026-09-24)

- **Fixes:** Next and Previous in the Month view work in tall windows.

## 0.3.3 (2026-09-24)

- **A click or tap outside an open menu, popover, card or sheet only closes it.**

## 0.3.2 (2026-09-24)

- **Fixes:** checked Show choices in the phone Filter sheet no longer turn blue.

## 0.3.1 (2026-09-24)

Phones, phase 2 of the mobile pass: the phone frame.

- **A thin top bar on phones:** the menu, the month (tap it to jump to a date) and a saved view's name.
- **A bottom bar with View, Search, New, Filter and Today.** Press and hold New or Today for more.
- **Sheets open from the bottom** with a handle you can pull down to close.
- **Fixes:** the keyboard-shortcuts button hides on touch screens, and there's one set of breakpoints (phone below 640 pixels, compact below 800).

## 0.3.0 (2026-09-24)

Phones and touch, phase 1 of the mobile pass: fixes only.

- **Fixes:** tap areas of at least 44 by 44 points on touch screens, no zoom on iPhone Safari when you tap into a text field, phone layouts that fit the screen, and quick add's time fields fit their text.

## 0.2.6 (2026-09-24)

Two visible fixes.

- **All-day events edit as dates (#34).**
- **A calendar that cannot load its events says so (#48),** retries, and has a Retry now button.
- **Fixes:** search results show an all-day event on its own date.

## 0.2.5 (2026-09-24)

Nothing generated is committed any more.

Maintainers: the server fills in the modulepreload block and service worker list; `scripts/gen-preload.mjs` and the pre-commit hook are gone.

Operators: `/sw.js` must reach `index.php`. Remove any web server rule that serves it from disk (`docs/install.md` no longer has one), or the app loses offline start. The `/assets/sw.js` fallback is gone.

## 0.2.4 (2026-09-24)

Sign out everywhere else, for a lost or stolen device.

- **Settings → Account → Sign out everywhere else** signs out every other browser and stops their push reminders. It's written to Activity; API keys are left alone.
- **SECURITY.md's lost-device steps** now start here.

## 0.2.3 (2026-09-24)

Your own browsers get past the sign-in brake (issue #59, layer 1).

- **Remembered browsers:** a browser you've signed in with can still sign in while the overall brake is on. The password is still required.
- **A password reset forgets every remembered browser.**
- **Fixes:** when the brake refuses a sign-in, the message says new devices are paused.

Operators: migration 030 adds the `trusted_devices` table.

## 0.2.2 (2026-09-24)

Bundled plugins for context calendars.

- **Weather (0.2.0):** condition icons, and air quality as a daily event (a new setting, on by default).
- **Tides (0.2.0):** high and low tides carry their own icons.
- **New Sun plugin:** sunrise and sunset for a place, with no network access or key.

## 0.2.1 (2026-09-23)

API tokens get their capabilities back, safely.

- **Anything an API token creates belongs to it:** its outbound feeds and push devices go when it's revoked, and a reminder address it sets lasts only while it's valid.
- **Google:** linking an account still needs you signed in with your password.

Operators: the deploy scripts only change `.env` ownership when running as root, and the install guide says how to protect `.env` on shared hosting.

## 0.2.0 (2026-09-23)

The security pass is complete: every fix from 0.1.1 to 0.1.8, with `SECURITY.md` for what was reviewed. What works differently:

- **API tokens can't link Google accounts;** sign in with your password for that.
- **A password reset removes all push devices;** each browser registers again when you next open the app.
- **`seed.php`** asks for the password, and `--revoke-tokens` also gives outbound feeds new addresses and resets a custom reminder email address.
- **Limits:** oversized feeds, imports and CalDAV objects are refused, and huge repeat rules are treated as single events.
- **The editor auto-links `https://` and `www.` addresses,** not bare `example.com/page`.
- **CalDAV clients using API tokens** aren't subject to the password rate limit.

## 0.1.8 (2026-09-23)

Follow-up fixes from a third adversarial review.

- **Calendar-file budgets** can't be dodged with extra carriage returns.
- **The overall sign-in brake** needs failures from 10 different addresses.
- **Fixes:** exported descriptions keep text after a stray unclosed tag, older CalDAV object names still resolve, and Settings shows "Enabled" only when this device is registered.

## 0.1.7 (2026-09-23)

Closing the gaps a second adversarial review found in the security releases.

- **The overall sign-in brake** needs failures from at least 20 different addresses.
- **Calendar-file budgets** count events the way the parser reads them and bound the number of lines.
- **The last slow patterns on untrusted text are gone.**
- **The MCP server marks third-party text** in every tool result.
- **Google:** connecting, disconnecting and adding Google calendars needs you signed in with your password.

## 0.1.6 (2026-09-23)

Fixes for regressions an adversarial review found in the security releases above.

- **CalDAV:** devices syncing with API tokens keep working when the password limit is hit, and simultaneous correct-password connections aren't refused.
- **Reminders:** a device removed in Settings stays removed.
- **Fixes:** mail with some non-English text, IPv6-only servers reaching IPv4 hosts through NAT64, and prompt filters with non-Gemini models.

Operators: the dev clone keeps Google calendars as local copies, `DB_USER` is only needed when cloning, and database and user names may contain hyphens.

## 0.1.5 (2026-09-23)

Security fixes from the 2026-09-23 scan (remaining low-severity findings).

- **The Google sign-in landing page shows fixed messages,** never text from the link.
- **Accepting an organizer's emailed change** keeps the invitation bound to its original organizer.
- **Outbound fetches can't reach private IPv4 through IPv6 wrappers.**
- **The push service no longer sees which event or when.**
- **Prompt filters, ranking and the MCP server** mark third-party text as data, not instructions.
- **Crafted descriptions** no longer freeze the event view or the editor, and bare addresses like "example.com/page" aren't auto-linked.

## 0.1.4 (2026-09-23)

Security fixes from the 2026-09-23 scan (sign-in hardening).

- **Sign-in limits** hold against simultaneous guesses, and response times no longer reveal which email addresses have accounts.
- **The overall sign-in brake** needs failures from at least six different addresses.
- **`seed.php` asks for the password with echo off** or reads `BETTERCAL_SEED_PASSWORD`; `--password=` still works but warns.

## 0.1.3 (2026-09-23)

Security fixes from the 2026-09-23 scan.

- **Unusual event UIDs no longer break CalDAV sync.** A CalDAV client may re-download such a calendar once.
- **Oversized subscribed feeds are refused** with a clear poll error (`BETTERCAL_LIMIT_FEED_EVENTS`, 20,000 by default).
- **Crafted email** can no longer hold up mail processing.

## 0.1.2 (2026-09-23)

Security fixes from the 2026-09-23 scan. Updating is recommended for every install.

- **Revoking access revokes everything:** a password reset removes every push device, and `seed.php --revoke-tokens` also resets outbound feed addresses and the reminder email address.
- **API tokens can't manage outbound feeds, push devices or where reminders go.**
- **Settings → Notifications lists every device reminders go to,** with Remove. Changes are written to Activity.

Operators: the deploy leaves `.env` readable but not writable by the web app. The dev-instance clone takes its database user from `scripts/deploy.env` (new `DB_USER` setting) and strips sessions, tokens, push devices, feeds and Google links.

## 0.1.1 (2026-09-23)

Security fixes from the 2026-09-23 scan.

- **A successful sign-in no longer resets the failed-password count.**
- **Out-of-range repeat rules are dropped,** and one event that can't be expanded no longer fails its calendar.

## 0.1.0 (2026-09-23)

Baseline: the first tagged version, covering everything built from July to September 2026 (see `FEATURES.md`). Earlier commits are unversioned.
