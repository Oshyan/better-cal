# Decisions Index

Generated from [the register](decisions.md) by `php tools/decisions-index.php`; never edit it by hand. One row per entry, in the register's order: its section, its title (search the register for it), its status as the entry gives it (the first 160 characters of a longer one), and the latest date the entry names. The database suite's `decisions-index` test fails when this file is not what the register makes, and when a comment or doc cites an entry by a title the register no longer has.

| Section | Title | Status | Latest date |
|---|---|---|---|
| Repeating Events and the Standard | A clock time the spring change skips, for any spelling of the rule | deviation | 2026-11-05 |
| Repeating Events and the Standard | A clock time the fall change repeats | standard, with a choice on top | 2026-11-04 |
| Repeating Events and the Standard | A start that would fall in the skipped hour | workaround | 2026-11-05 |
| Repeating Events and the Standard | An end typed after a start in the skipped hour | choice | 2026-11-07 |
| Repeating Events and the Standard | A time dragged on the grid | choice | 2026-11-06 |
| Repeating Events and the Standard | HOURLY across a skipped hour | choice | 2026-11-04 |
| Repeating Events and the Standard | An instant the walk reaches twice | standard | 2026-11-04 |
| Repeating Events and the Standard | A set position on a day whose clocks merge | standard | 2026-11-04 |
| Repeating Events and the Standard | A rule naming its hour in a zone whose clocks move by half an hour | defect, fixed in 1.5.0 | 2026-11-04 |
| Repeating Events and the Standard | COUNT and the days that are not shown | standard | 2026-11-04 |
| Repeating Events and the Standard | Where a series starts | choice |   |
| Repeating Events and the Standard | Minute and second rules | choice (was: workaround, while the library's iterator, which has no step for them, expanded the other frequencies) | 2026-11-04 |
| Repeating Events and the Standard | A rule part invalid for its frequency | deviation | 2026-11-04 |
| Repeating Events and the Standard | A walk that can't complete | choice | 2026-11-04 |
| Repeating Events and the Standard | The expander is our own | choice, built for 1.5.0 | 2026-11-05 |
| Repeating Events and the Standard | The API refuses a date or a time that does not exist | owner's choice, built | 2026-11-29 |
| Edits to a Series | A drag is measured against the occurrence as it shows | choice | 2026-11-05 |
| Edits to a Series | A sent rule equal to the stored one is no rule | choice | 2026-11-02 |
| Edits to a Series | Written, not inferred | choice | 2026-11-02 |
| Edits to a Series | A drag on the 29th to 31st: which reading first | choice | 2026-11-02 |
| Edits to a Series | A list member dragged to another weekday | choice | 2026-11-02 |
| Edits to a Series | A day moved on its own, when the timetable changes | choice | 2026-11-02 |
| Edits to a Series | Changing every event from an edited day | choice, built for 1.5.1 | 2026-11-05 |
| Edits to a Series | A day the new rule gains at an edge | choice | 2026-11-02 |
| Edits to a Series | A count that would end before the day dragged | choice | 2026-11-02 |
| Edits to a Series | A bound the person sent that cuts off the day acted on | choice, built for 1.5.1 | 2026-11-05 |
| Edits to a Series | Scopes a calendar kind cannot take are not offered | choice, built for 1.5.1 | 2026-11-05 |
| Edits to a Series | An UNTIL after a drag | choice | 2026-11-02 |
| Edits to a Series | How far an unbounded series is read | choice | 2026-11-06 |
| Edits to a Series | No display cap | choice | 2026-11-02 |
| Edits to a Series | Rules several times a day | choice | 2026-11-02 |
| Edits to a Series | An edited day's all-day flag | choice | 2026-11-02 |
| Edits to a Series | What an outcome is | choice | 2026-11-04 |
| Edits to a Series | A skip belongs to the occurrence it removed | choice | 2026-11-02 |
| Edits to a Series | The plan's zone | choice | 2026-11-04 |
| Edits to a Series | The zone "same moment" choice with a member reading | choice, for 1.5.1 | 2026-11-05 |
| Edits to a Series | A monthly or yearly carry across a day boundary | choice | 2026-11-05 |
| Edits to a Series | A rule the expander can't read | choice | 2026-11-04 |
| Edits to a Series | "This and following" and deletes | choice, built for 1.5.1 | 2026-11-04 |
| Edits to a Series | A split's sent rule | choice, built for 1.5.1 | 2026-11-05 |
| Edits to a Series | Google calendars | built in 1.5.4 as "Exceptions are carried, not trusted" (Sync and Storage); since 1.5.6 the days after the series' write are set by "After the series' write ... | 2026-11-28 |
| Edits to a Series | Floating times | replaced in 1.5.4 by "Floating times are stored as their wall clock in the event's own zone" (Sync and Storage): a flag on the event, its instants the wall ... | 2026-11-28 |
| Edits to a Series | An inherited time on a day of its own is the series' clock on that date | choice, built for 1.5.5 | 2026-11-08 |
| Edits to a Series | A choice the Google side refuses moves the selection, never the whole change | choice, built for 1.5.5 | 2026-11-08 |
| Edits to a Series | The day acted on's outcome is any row's | choice (the 2026-11-04 rule applied to one more row) | 2026-11-08 |
| Edits to a Series | A delete of a repeating event sent with no scope is refused, as an edit is | owner's choice, built | 2026-11-29 |
| What the Panel Says | A date is said once | choice | 2026-11-04 |
| What the Panel Says | An all-day setting of its own | choice | 2026-11-04 |
| What the Panel Says | A zone the device can't read | choice, with a planned safeguard | 2026-11-04 |
| What the Panel Says | A repeated clock's note | choice | 2026-11-04 |
| What the Panel Says | Rows say what was done earlier, never what is kept |   | 2026-11-05 |
| What the Panel Says | One field table for the editor's save and the panel's lines | choice | 2026-11-05 |
| What the Panel Says | "Google Calendar" names the calendar service, "Google" the account | choice (#285, 1.5.8; the name 1.5.7 settled in the conflict choice) |   |
| What the Panel Says | Lines true but reading wrong, said from the before and the after | choice |   |
| What the Panel Says | A yearly day some listed months lack | choice | 2026-11-05 |
| What the Panel Says | A drag or a resize of a repeating event asks once, in the panel | choice, 2026-11-28, built for 1.5.10 | 2026-11-28 |
| Trips and Links | A trip never contains a trip | choice | 2026-11-05 |
| Trips and Links | A link whose flags are both clear stays | choice | 2026-11-04 |
| Trips and Links | A row exists for its own fields and for whatever refers to it | choice, built for 1.5.1 | 2026-11-05 |
| Trips and Links | Trips in ICS and CalDAV | standard |   |
| Trips and Links | Renaming a tag onto a name another tag has merges the two (#134) | choice, built for 1.5.8 | 2026-11-15 |
| Trips and Links | A tag is offered while an event carries it, read from the links each time (#134) | choice, built for 1.5.8 | 2026-11-15 |
| Trips and Links | A tag's name that a person types in the app is one the `#` marker can write; the API takes any name (#310) | the owner's choice, built for 1.5.8 | 2026-11-15 |
| Trips and Links | A question about a trip and its events is asked only when the trip holds events | choice (#337) |   |
| Trips and Links | Delete or Backspace on an open trip asks what its menu's Delete asks | defect fixed |   |
| Quick Add | A date already past this year means next year | choice |   |
| Quick Add | "At 7" | choice |   |
| Quick Add | A day range with a time range | choice, with its correction built for 1.5.1 | 2026-11-05 |
| Quick Add | The model never overrides a typed range | choice |   |
| Quick Add | Date words are never names, and a weekday beside a date | choice | 2026-11-08 |
| Quick Add | A cut takes its separator | choice | 2026-11-08 |
| Quick Add | Where a place ends, and a street address | choice, the address's title by the owner's answer on #258 | 2026-11-15 |
| Quick Add | The next such weekday, and a past date's year: one function each | choice, the reading by the owner's answer on #288 | 2026-11-15 |
| Quick Add | What a weekday's name is | choice, by the owner, 2026-11-15 | 2026-11-15 |
| Quick Add | Two-letter zones | choice |   |
| Quick Add | A date already in the editor | choice |   |
| Quick Add | A pasted event link is read as the page it names | choice, built for 1.5.8 (#221) | 2026-11-15 |
| Relationships and Review | Context is what a calendar is, never what an event is | choice |   |
| Relationships and Review | What your answer to a Google invitation means | choice |   |
| Relationships and Review | A cancellation older than the invitation | choice |   |
| Relationships and Review | A filter's dim and highlight are one rule for every shape | choice | 2026-11-15 |
| Relationships and Review | A "+N" wears the marks of what it folds | choice | 2026-11-15 |
| Relationships and Review | A filter's card says what it matches, from the matcher | choice | 2026-11-15 |
| Relationships and Review | Which events an AI prompt filter's action takes | superseded on 2026-11-16 by the next entry, "Every filter says which events its action takes"; kept as history | 2026-11-16 |
| Relationships and Review | Every filter says which events its action takes | choice, the owner's (2026-11-16) | 2026-11-16 |
| Relationships and Review | What a stored link between two copies is for, and so which are stored | choice |   |
| Relationships and Review | An event is compared with its nearest neighbours first | choice | 2026-11-15 |
| Relationships and Review | Which copy of a duplicate shows is one order, the server's | choice | 2026-11-17 |
| Relationships and Review | A link between two copies holds while they meet in time | choice | 2026-11-17 |
| Relationships and Review | The person's word on a pair of duplicates is undone like any change | choice | 2026-11-17 |
| Relationships and Review | Review previews a description as `Sanitize::toText` reads it | choice |   |
| Relationships and Review | A Review notice is dismissed by one route and one function | choice, built; it completes "Every Review notice of a state can be dismissed, by one rule" above |   |
| Sync and Storage | All-day series are stored in UTC | choice |   |
| Sync and Storage | Too many wrong CalDAV passwords | choice |   |
| Sync and Storage | Google access: detect and inform | choice | 2026-11-13 |
| Sync and Storage | A Google listing at busy times only is not applied | choice (the owner, 2026-11-13) | 2026-11-13 |
| Sync and Storage | Every Review notice of a state can be dismissed, by one rule | choice (the owner, 2026-11-13: "All review items must be dismissible. The dismiss is not, I've dealt with it necessarily. It's, I don't care about it or I ... | 2026-11-13 |
| Sync and Storage | After the independent read of the access build: four rules | choice (the coordinator's brief of 2026-11-13, from the read's findings; the model's section 8) | 2026-11-14 |
| Sync and Storage | The branch's last fix round, after the second independent read | choice (the model's section 9) | 2026-11-14 |
| Sync and Storage | Re-attaching a Google calendar stores its level through the one store | choice | 2026-11-13 |
| Sync and Storage | A refused change touches nothing, a Google calendar included | choice | 2026-11-04 |
| Sync and Storage | Exceptions are carried, not trusted | choice | 2026-11-07 |
| Sync and Storage | Activity records what the account holds, not how it is shown | choice | 2026-11-06 |
| Sync and Storage | The events window is validated by its change cursor | choice | 2026-11-07 |
| Sync and Storage | Floating times are stored as their wall clock in the event's own zone | choice | 2026-11-08 |
| Sync and Storage | A floating event on Google is pinned there, floating here | workaround | 2026-11-07 |
| Sync and Storage | Invitations and events with guests never float | choice | 2026-11-07 |
| Sync and Storage | A calendar's "New timed events keep their clock time in any zone" is a preset, not a property | choice | 2026-11-07 |
| Sync and Storage | A change made here alone to a Google event undoes like any local change | choice, built for 1.5.5 | 2026-11-08 |
| Sync and Storage | The undo of a Google edit sends back only the fields that edit changed | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | The bare Undo steps one change further back on a Google calendar as it does locally | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | The plain Undo passes over a refusal the caller has already been told | choice, built for 1.5.9 (the owner's pick, 2026-11-16) | 2026-11-16 |
| Sync and Storage | An undo's refusal names its day, its one cause and what was lost, from the record (#246) | choice, built for 1.5.9 | 2026-11-16 |
| Sync and Storage | What a person reads says "repeating event", never "series" | choice, built for 1.5.9 | 2026-11-16 |
| Sync and Storage | A local-only "this event" edit of an ordinary day sends Google nothing | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A Google request body is built from the allowed list | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | Put back is all or nothing | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | Finish applies the change's deltas over what holds now | choice, built for 1.5.5; narrowed 2026-11-14 by "Finish sets the plan's days where it can't tell its own change from another" (below): it holds for the series' ... | 2026-11-14 |
| Sync and Storage | A Google series' state is one digest of every field | choice, built for 1.5.5 | 2026-11-08 |
| Sync and Storage | A feed's change to a day keeps what is held here | choice, built for 1.5.5 | 2026-11-08 |
| Sync and Storage | What an edited day keeps is decided by one function, and a skip is Google's | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | Recovery removes only what it made | choice, built for 1.5.5 | 2026-11-08 |
| Sync and Storage | "Nothing changed since" includes the series' zone | choice, built for 1.5.5 | 2026-11-08 |
| Sync and Storage | A link on a Google event is Google's `source`, both ways | choice, built for 1.5.5 | 2026-11-08 |
| Sync and Storage | An unchanged feed is not parsed again | choice, built for 1.5.5 | 2026-11-08 |
| Sync and Storage | Outside connections do only what changes | choice, built for 1.5.5, from the 2026-11-08 connections audit | 2026-11-08 |
| Sync and Storage | An undo is stale when a poll has since brought a remote change of the same field | choice, built for 1.5.5 | 2026-11-10 |
| Sync and Storage | A removed day is named by its row and its date | choice, built for 1.5.5 (planned 2026-11-08) | 2027-04-13 |
| Sync and Storage | A series with changes not yet at Google takes no other change, and a poll leaves its rows | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | An empty listing never deletes | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | Google's refusals are read by Google's reason | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | Removing a series already gone at Google succeeds | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | Put back judges an answered step by its content | choice, built for 1.5.5; replaces the etag reading settled 2026-11-08 | 2026-11-09 |
| Sync and Storage | Put back restores every row the snapshot holds | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | Put back removes the rows the change made, events of their own included | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A recovery names as removed only the rows that are gone after it | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A write to a series whose change is half done is refused | built for 1.5.5 as "A series with changes not yet at Google takes no other change, and a poll leaves its rows" (above), which holds the rule for every write ... | 2026-11-28 |
| Sync and Storage | A failed part of a write rolls back its whole transaction | choice | 2026-11-09 |
| Sync and Storage | Every Google request the app sends is conditional | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A write is conditional on what is shown here; Put back on everything | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A series change and Finish apply their deltas over what Google holds now, by one rule | replaced for a change being sent, 2026-11-14, by "After the series' write, the days are set from what Google holds" (below): the days of a change being sent no ... | 2026-11-14 |
| Sync and Storage | An undo that Finish or Put back recovers is journaled as the undo would have been | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | An Activity line on a Google calendar is composed from its parts, never cut from another line | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A refusal records nothing here | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | Staleness has one definition: grounds are fields | choice, built for 1.5.5 | 2026-11-10 |
| Sync and Storage | A start moved earlier onto a day the pattern gives is a bound, like one moved later | choice, built for 1.5.5 (the series planner, a person's own edits included) | 2026-11-09 |
| Sync and Storage | An undo of a Google series change is planned as a forward change is | choice, built for 1.5.5; restated 2026-11-09 (the fifth adversarial read) | 2026-11-09 |
| Sync and Storage | The days a change brought into being are its ground | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A snapshot undo leaves every row following the series it restores | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A pending undo keeps its bare action | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A row brought back is composed onto the day as it stands | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A row brought back is composed onto the day as it stands on a Google calendar; on a calendar here it is its snapshot | choice, built for 1.5.5; restated 2026-11-09 | 2026-11-10 |
| Sync and Storage | Finish's ground is what the change it completes changed; Put back's is the change it closes | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A row Finish keeps follows its series by the one composition | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | Recovery finds a day's row where its series has it now | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A cancelled event an insert meets is made live by the one conditional write | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | One function decides whether a day's row stays, an undo's rows included | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A ground named against a day's own row is stored as that day's | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A day's row the sync makes starts with its series' tags and people | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A day kept by an undo shows the series' tags and people it does not own | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A request that changes nothing sends nothing and is no conflict | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | Undo of a whole-series change on a Google calendar is held back until the rebuild | choice for 1.5.5, held back since (amended 2026-11-14, below) until the rebuild of a change to all events (#274) | 2026-11-28 |
| Sync and Storage | Journal entries carry their format; an older format is log only | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | An undo entry's snapshots hold exactly the rows its write reaches, each with its links | choice, built for 1.5.5 | 2026-11-09 |
| Sync and Storage | A day's tags and people follow its series through one function every writer calls | choice, built for 1.5.5 | 2026-11-10 |
| Sync and Storage | An entry is taken back only through one loader, which refuses an older format; Finish asks it before anything | choice, built for 1.5.5; completes "Journal entries carry their format" | 2026-11-10 |
| Sync and Storage | An instance at Google is its series id, its form and its key, named by one function pair | choice, built for 1.5.5 (rule 1, step 1) | 2026-11-10 |
| Sync and Storage | The link rule is checked over all data after every step, not at the writers someone listed | choice, built for 1.5.5 | 2026-11-10 |
| Sync and Storage | A day row's stored Google id is derived whenever the row is placed, and an undo addresses a day by its id now | choice, built for 1.5.5 (rule 1, fix list items 6 and 7) | 2026-11-10 |
| Sync and Storage | Provider identity is checked over all data after every step, not at the writers someone listed | choice, built for 1.5.5 (rule 1, the check side) | 2026-11-10 |
| Sync and Storage | A list from Google is merged by identity, whatever its order | choice, built for 1.5.5 (rule 1, steps 3 and 4) | 2026-11-10 |
| Sync and Storage | What a master write leaves at Google is predicted kept only by identity and proof | choice, built for 1.5.5; since 2026-11-14 the prediction has one reader, the expectation a series step journals before its request, compared with only where ... | 2026-11-14 |
| Sync and Storage | The stand-in for Google reads whether a date is a day of a rule from the rule, not from its listing | choice, 2026-11-14 (#278) | 2026-11-14 |
| Sync and Storage | A change made at Google while a change's first write waits is named, not carried, where the change gives the days other keys | choice, built for 1.5.5; restated 2026-11-10 on the wider axis (was: a change of form only, "A change made at Google while a change of form waits is named, not ... | 2026-11-10 |
| Sync and Storage | A record from elsewhere is for the row of the same day | choice, built for 1.5.5 (rule 1; `workfolder/reviews/audit-155-identity.md`, point 2, row 24 and fix item 8) | 2026-11-10 |
| Sync and Storage | An undo acts on a day only where the journal says exactly where it is | choice, built for 1.5.5 (rule 1; `workfolder/reviews/worker-155-rule1d-match.md`, the fourth pass) | 2026-11-13 |
| Sync and Storage | An import leaves out what was deleted here before, and says so | the owner's choice, 2026-11-10, built for 1.5.5; it replaces "An import brings back a deleted event of the same UID, as a CalDAV PUT does", built earlier the ... | 2026-11-10 |
| Sync and Storage | An event made out of another keeps where it came from, and an import says where a skipped day lives now | choice, built for 1.5.9 (#255); the link is the owner's ruling, 2026-11-16 ("track more than less, as long as the overhead is not significant"), made general ... | 2026-11-16 |
| Sync and Storage | The harness compares a "came from" link as the row it points at, never as raw text | choice, built for 1.5.9 (the merge gate of 2026-11-16: `f-redo` failed on seed 7 in the "this and following" path) | 2026-11-16 |
| Sync and Storage | Why a day is skipped: the model, not built | planned, 2026-11-16, the owner's ask; stopped after the model and the inventory, because routing every writer through one function reaches the series engine | 2026-11-16 |
| Sync and Storage | What a store of a half-done change takes from a row is given back by recovery | choice, built for 1.5.5 | 2026-11-10 |
| Sync and Storage | Finish's entry records what the change did with the days by the function the commit uses | choice, built for 1.5.5; completes "Finish's ground is what the change it completes changed" and "The days a change brought into being are its ground" | 2026-11-10 |
| Sync and Storage | Every day's row has its own list: the rows a feed poll left without one are filled once, and the inferring readings go | the owner's choice, 2026-11-10 ("Yes, backfill"), built for 1.5.5 | 2026-11-10 |
| Sync and Storage | A refusal to undo names the change, and a change made in Google Calendar that a finished change lost says so in plain words | choice, words approved by the owner 2026-11-10, built for 1.5.5 | 2026-11-10 |
| Sync and Storage | An iCalendar name of an instance is read under its series | choice, built for 1.5.5 (the hunt of 20f77fe9, fault C1) | 2026-11-10 |
| Sync and Storage | A CalDAV PUT settles the rows it names no record for as a poll does | choice, built for 1.5.5 (the hunt of 20f77fe9, fault C2) | 2026-11-10 |
| Sync and Storage | A day held before its series is adopted by it | choice, built for 1.5.5 (the hunt of 20f77fe9, fault C3) | 2026-11-10 |
| Sync and Storage | A start or end sent over a resource Google holds names the held form's fields as null when the form changes | choice, built for 1.5.5 (`workfolder/reviews/worker-155-form-nulls.md`) | 2026-11-10 |
| Sync and Storage | A change to all events carries the skips Google holds as EXDATE lines | choice, built after 1.5.5 (issue 252; `workfolder/reviews/google-156/leftovers-phase1.md`) |   |
| Sync and Storage | Each day's write in a change to all events carries that day's own etag, read just before it | replaced after 1.5.5 by "Inside a change to all events a day is written with no condition" (below); was a choice, built after 1.5.5 (issue 256; the probe of ... | 2026-11-13 |
| Sync and Storage | The stand-in is checked against Google by replaying the app's own requests | choice, built after 1.5.5 (`tools/google-probe/README.md`, "Replaying the App's Requests") | 2026-11-13 |
| Sync and Storage | What a stopped change is compared with is what Google held when the change read it at its stop | choice, 2026-11-13, by the owner's rule ("Last write wins", the entry above); restated 2026-11-14 as "A step's expectation is what the run last read after it" ... | 2026-11-14 |
| Sync and Storage | A cancelled day survives a rule change as a live one does, by identity alone; and Put back with no answered step asks whether Google still holds the series as before, by content | choice, built after 1.5.5 (the probe of 2026-11-13, 3.42 to 3.47; found by the edit harness's Google and interleaving modes on the stand-in made as Google) | 2026-11-13 |
| Sync and Storage | The last write wins while one of our changes is being sent; between changes, Google is read first and a write is conditional on what was read | the owner's choice, 2026-11-13 ("Last write wins! We document that explicitly"; on guarding the seconds while our own change is sent: "don't make our app bend ... | 2026-11-13 |
| Sync and Storage | One day of a repeating event on Google may take the other form | the owner's choice, 2026-11-13 ("Remove refusal, fix this, of course") | 2026-11-13 |
| Sync and Storage | An undo under a repeating event deleted at Google says the event was deleted | choice, 2026-11-13, by the owner's north star (say what happened and what the person can do) | 2026-11-13 |
| Sync and Storage | A change to one event or one day on Google goes through over a change made there to another field, and asks over the same field | built for one event in 1.5.7 as "A change to one Google event reads Google first and asks only over the same field", for one day as "A change to one day of a ... | 2026-11-29 |
| Sync and Storage | A switch between timed and all-day that Google would hide days with is refused, naming the days | choice, built after 1.5.5 (replay round 4, cause 1; probe 2026-11-13, 3.48 to 3.51 and 3.63 to 3.65) | 2026-11-13 |
| Sync and Storage | A half-done switch that Finish would refuse for hidden days says so in Review first | choice |   |
| Sync and Storage | Inside a change to all events a day is written with no condition, and only to a day of the series | choice, built after 1.5.5, by the owner's rule ("The last write wins while one of our changes is being sent", above); its two sentences for a day not sent and ... | 2026-11-14 |
| Sync and Storage | A link set on a series and a zone change at the same moments are proven to keep the series' records | choice, built after 1.5.5, by the rule that a class leaves the unproven list once a live probe shows it (`GoogleSeries::unproven`) | 2026-11-13 |
| Sync and Storage | A plan that leaves no undeleted day is refused as leaving no events | choice, built after 1.5.5, on every calendar (replay round 4, cause 3; probe 2026-11-13, 3.62) | 2026-11-13 |
| Sync and Storage | From the first day still showing, this and following is the whole series | rule, built after 1.5.5 (the second independent read of the 1.5.6 branch, F2, a regression of that branch) |   |
| Sync and Storage | A day's own notes cleared by a master write are sent back | the outcome stands; its mechanism was replaced 2026-11-14 by "After the series' write, the days are set from what Google holds" (below): the notes go back ... | 2026-11-14 |
| Sync and Storage | After the series' write, the days are set from what Google holds, with no reading of who changed them | the owner's choice, 2026-11-14, built for 1.5.6 ([the model](google-series-read-back.md)) | 2026-11-14 |
| Sync and Storage | What is said of a change to all events is made from three states, and never from a step | the owner's choice, 2026-11-14 (the last write wins, "and the way to be clear about it is in the post-Google-send where we presumably read back from Google ... | 2026-11-14 |
| Sync and Storage | Finish sets the plan's days where it can't tell its own change from another | choice, 2026-11-14 (the read-back model, its first open choice), built for 1.5.6, by "promise less"; it narrows "Finish applies the change's deltas over what ... | 2026-11-14 |
| Sync and Storage | The journaled plan is written once | rule, built for 1.5.6; the fault it ends is in 1.5.5 too |   |
| Sync and Storage | A step's expectation is what the run last read after it | rule, 2026-11-14, built for 1.5.6; it restates "What a stopped change is compared with is what Google held when the change read it at its stop" | 2026-11-14 |
| Sync and Storage | A run gives its read only to a step it journaled itself | the owner's choice, 2026-11-14, built for 1.5.6; it corrects the build of "A step's expectation is what the run last read after it" (above) to what that rule ... | 2026-11-14 |
| Sync and Storage | An answer to a repeating invitation leaves its days as they were | choice, 2026-11-14 (the read-back model, its second open choice), built for 1.5.6 | 2026-11-14 |
| Sync and Storage | A read a change makes after its own write, answered below reader, is not compared with the plan | choice, 2026-11-14, made where the access work and the read-back rule met (their merge); recorded in the commit after it | 2026-11-14 |
| Sync and Storage | A change to one Google event reads Google first and asks only over the same field (1.5.7, slice 1) | choice, built 2026-11-14 behind the setting `google_conflict_choice`, on as shipped (the revision "on as shipped, by the owner's choice on 2026-11-14" below) | 2026-11-15 |
| Sync and Storage | A change to one day of a repeating event on a Google calendar is compared as that day, not as the whole repeating event (#268, slice 2) | choice, built 2026-11-16 behind the same setting, `google_conflict_choice`; it builds for a day what the entry "A change to one event or one day on Google goes ... | 2026-11-16 |
| Sync and Storage | One mapping of a parsed event to a row, for every source; a CalDAV client's alarms are the event's reminders and its zones are kept | the owner's choice, 2026-11-15 ("An alarm set or changed in a phone's calendar app is kept: it becomes the event's own reminder, as an import's does") | 2026-11-15 |
| Sync and Storage | A write that leaves a day with nothing of its own is a success, and the day is an ordinary day of its repeating event again | correction, 2026-11-16 (the independent harness, fresh seed 37440, interleaving case 103) | 2026-11-16 |
| Sync and Storage | Whether an event takes up time is one stored fact per event, read from and written to every source | the owner's choice, 2026-11-15 ("The editor shows the marking and lets a person change it"; an event made here on a Google calendar "follows Google's own ... | 2026-11-16 |
| Sync and Storage | How an event came to exist is the source of the write that made it, on any calendar | defect fixed, by the owner's rule of 2026-11-16 | 2026-11-16 |
| Sync and Storage | Merging two people keeps everything either had | defect fixed, by the owner's rule of 2026-11-16: a merge treats all data connected to either name as connected to the merged person, with nothing dropped | 2026-11-16 |
| Sync and Storage | A new version reloads the page when nothing would be lost | owner's choice of the rule, built 2026-11-16 | 2026-11-16 |
| Sync and Storage | Migrations 058, 060 and 064 correct live rows only; their journal halves are gone | removal of compatibility code, 2026-11-28 | 2026-11-28 |
| Sync and Storage | No guard for code running ahead of its migrations is left in the feed reads, trusted devices, the move guard, feed addresses or subscription provenance | removal of compatibility code, 2026-11-28 | 2026-11-28 |
| Sync and Storage | Signing out other browsers keeps a feed only when the choice names it | removal of compatibility code, 2026-11-28 | 2026-11-28 |
| Sync and Storage | The code that updated installs from before 1.0 goes, now that 1.0 is the floor | removal of compatibility code, 2026-11-28 | 2026-11-28 |
| Sync and Storage | Four server methods with no caller are gone | dead code removed, 2026-11-28 | 2026-11-28 |
| Sync and Storage | The data corrections from before 1.0 do nothing now | removal of compatibility code, 2026-11-28 | 2026-11-28 |
| Sync and Storage | The first events request goes out beside the start-up requests (#286, item 4) | choice (1.5.10) | 2026-11-28 |
| Sync and Storage | A CalDAV calendar-query builds its answer a read per 250 objects and holds it for the request | choice, built |   |
| Sync and Storage | The window names an edited day's series from the series rows it loaded | choice, built |   |
| Sync and Storage | The health answer says whether the web server's PHP has OPcache on | choice, built | 2026-11-29 |
| Sync and Storage | Finished jobs are kept a day when done and a week when failed | choice, built |   |
| Sync and Storage | A routine job is queued only when it can do something here | choice, built |   |
| Sync and Storage | The jobs table is read by type and creation, and by status and last change | choice, built; migration 084, indexes only |   |
| Sync and Storage | A failed feed poll is tried again within minutes only for a timeout or a server error | choice, built; changes how a failing feed was chosen to be fetched | 2026-11-17 |
| Sync and Storage | A Google poll checks the stored calendar's size where it loads the rows | choice, built; changes where a check chosen in 0.9.29 is made |   |
| Sync and Storage | The CalDAV change journal drops the rows a newer row of their object supersedes | owner's choice of 2026-11-28 (only the sync log; no event is touched), built | 2026-11-28 |
| Sync and Storage | The window leaves out a series its UNTIL ended before the window, read from the rule's own text | choice, built; no stored change |   |
| Sync and Storage | Fetched record fields out of date are kept and marked stale, for one event as for all | choice (1.5.10) |   |
| Sync and Storage | A window answered from the worker's cache only fills, and the session re-read after it is not a first load | owner's decision to fix both effects (1.5.10) | 2026-11-29 |
| Sync and Storage | The client's fallbacks for servers and tabs older than 1.0 are gone | choice under the rule that the oldest version an install may update from is 1.0 (1.5.10) |   |
| Sync and Storage | `GET /config` no longer carries `seriesPlans` | choice, the owner's |   |
| Sync and Storage | Five writes are outside the pending gate, on purpose | choice, no code change | 2026-11-28 |
| Sync and Storage | An answer set at Google has the line every write to Google has | defect fixed |   |
| Sync and Storage | A read by id reads a 410 as gone, as a 404 | defect fixed | 2026-11-28 |
| Sync and Storage | A delete of all events reaches the rows it snapshots, and no others | defect fixed |   |
| Sync and Storage | Three dead branches are removed: the whole-event patch's calendar move, the old all-day form, and a field list nothing reads | choice, removal only |   |
| Sync and Storage | Which series an id belongs to is read by the one inverse of the instance id | defect fixed; it adds to "An instance at Google is its series id, its form and its key, named by one function pair" above |   |
| Sync and Storage | One answer to "can this entry be undone", for every place that offers an undo | choice, built | 2026-11-28 |
| Sync and Storage | A day an undo does not bring back is named with what referred to it | defect fixed | 2027-01-06 |
| Sync and Storage | An install from before 1.0 is refused where every update path migrates | choice, built |   |
| Sync and Storage | The deploy's quiesced rollout for migration 045 goes | removal, built |   |
| Sync and Storage | Every read that serializes many edited days reads their series together | choice, built |   |
| Sync and Storage | A start that comes back where you were asks for its first window as early as one on today | choice, built |   |
| Sync and Storage | Settings, System shows whether the web server's PHP has OPcache on | choice, built |   |
| Sync and Storage | Which reads may be a cached answer, and what each does with one | inventory, no code change | 2026-11-29 |
| Request Credentials | What a request may write, and when its credential is checked | choice | 2026-11-06 |
| Request Credentials | An undo and its CalDAV journal are one transaction | choice | 2026-11-05 |
| Request Credentials | Every CalDAV journal row is written with its change, and a journal that fails fails the save | choice | 2026-11-06 |
| Request Credentials | An import tells CalDAV clients what it brought | defect fixed | 2026-11-15 |
| Request Credentials | A job queue's state is the server's own record | choice | 2026-11-05 |
| Request Credentials | Which API key made a change is kept on its Activity entry | the owner's choice, 2026-11-16 | 2026-11-16 |
| Request Credentials | The address cache stays bookkeeping | choice | 2026-11-05 |
| Moving Through the Calendar | When a move has arrived, and what a month step starts from | choice | 2026-11-06 |
| Moving Through the Calendar | A glide under a load | choice | 2026-11-06 |
| Moving Through the Calendar | Which month the month grid names | choice | 2026-11-15 |
| Moving Through the Calendar | Day view's all-day bars, and where a drag's glide starts (#206) | choice | 2026-11-15 |
| Moving Through the Calendar | What a press on the open panel's outside lets through | choice | 2026-11-15 |
| Moving Through the Calendar | A layer above the panel answers its own presses | owner's choice of the fix (1.5.8, the neighbour of #305) | 2026-11-15 |
| Moving Through the Calendar | While a layer is open, no global shortcut acts | owner's choice of the fix (1.5.8) | 2026-11-16 |
| Moving Through the Calendar | The original of an event being moved fades, one rule for every kind | choice (1.5.8) | 2026-11-15 |
| Moving Through the Calendar | Which plugins get a row in the sidebar's Plugins group | owner's choice (#257) | 2026-11-15 |
| Moving Through the Calendar | An empty view is one line with its starts inline | choice (#214) | 2026-11-15 |
| Moving Through the Calendar | The line between weeks in the month view is each day's top edge, one line in three colours | owner's choice (2026-11-17) | 2026-11-17 |
| Moving Through the Calendar | A panel that opens for typing takes the cursor as it opens | choice (#336) |   |
| Moving Through the Calendar | A page's back link and title stay in place as it scrolls | choice (#338) |   |
| Moving Through the Calendar | A shortcut is a list of alternatives, each a list of keys held together, drawn and matched from that one shape | choice (#340, #339, #341) |   |
| Moving Through the Calendar | Undoing a plugin run says what it left | choice (#250, item 13) |   |
| Moving Through the Calendar | An occurrence's instants and day span are worked out once per object and zone (#293) | choice (1.5.10) | 2026-11-28 |
| Moving Through the Calendar | Day view's all-day lane is sorted into days from the window pass, not by walking the cache per day (#293) | choice (1.5.10) | 2026-11-28 |
| Moving Through the Calendar | The agenda draws the days near the screen, keeps its list while nothing changes, and works once a frame (#293) | choice (1.5.10) | 2026-11-29 |
| Moving Through the Calendar | On a phone, a surface a person comes back to keeps its history entry under the one opened over it | choice (1.5.10) |   |
| Search | The limit keeps the first of the exact order | choice | 2026-11-08 |
| Search | All is Upcoming followed by Past | choice | 2026-11-15 |
| Search | Search opens on All, every time, with no calendar filter | owner's choice (#304) | 2026-11-15 |
| Places | Ask again before giving up | choice, built for 1.5.8 (#230, #150) |   |
| Places | A location's text is read once, before any service is asked | choice, built for 1.5.9 (#328); the model is [location-reading.md](location-reading.md) |   |
| Places | With no map key, the maps are OpenStreetMap's own tiles | correction, 2026-11-28, for 1.5.10 | 2026-11-28 |
| Reminders | What a reminder says of the description | choice, built 2026-11-15 (#26) | 2026-11-15 |
| Reminders | A tapped reminder opens onto its event, never the calendar first | choice, built 2026-11-15 (#26) | 2026-11-15 |
| Tests and Gates | The mutation list runs side by side | choice, built 2026-11-15 | 2026-11-15 |
| Tests and Gates | A failed cleanup is not a verdict | choice, built 2026-11-15 | 2026-11-15 |
| Tests and Gates | A test file that makes an account per scenario, and the longest table, run in parts | choice, built 2026-11-15 | 2026-11-15 |
| Tests and Gates | The interleaving seed runs sharded, its parent judging only its children's results | choice, built 2026-11-15 | 2026-11-15 |
| Tests and Gates | The concurrency tests are ordered by a lock held, not by a snapshot's timing | correction, 2026-11-15 | 2026-11-15 |
| Tests and Gates | The database suite runs the edit harness's fixed cases, not its random ones | choice, built 2026-11-15, by the owner's choice | 2026-11-15 |
| Tests and Gates | A plan's hash never moves by itself | correction, 2026-11-15 | 2026-11-15 |
| Tests and Gates | The stand-in takes events.import as Google was seen to | choice, 2026-11-16, updated 2026-11-17 after probe 12.11 | 2026-11-17 |
| Tests and Gates | The stand-in answers a deleted last day, a guest list and a second identity as Google did | choice, 2026-11-17 (probe group 12, `docs/design/research/google-series/probe-2026-11-17.md`) | 2026-11-17 |
| Tests and Gates | The undo of an edit to one Google event or one day is a forward change back, through the conflict choice | choice, 2026-11-16 (issue 268 step 3, the single-edit part; the page "Slice 3a" in [google-conflict-choice.md](google-conflict-choice.md)) | 2026-11-16 |
| Tests and Gates | One capture of a row and its links | correction, 2026-11-16 (#241, its second item) | 2026-11-16 |
| Tests and Gates | One list of suites, in `tools/gates.sh`, for every runner | choice, built 2026-11-28 for 1.5.10 (#294) | 2026-11-28 |
| Tests and Gates | A deploy's options never reach its pre-flight tests | correction, 2026-11-28 for 1.5.10 (#332) | 2026-11-28 |
| Tests and Gates | Releases ship no test and no maintainer-only tool | choice, 2026-11-28 for 1.5.10 (#294) | 2026-11-28 |
| Tests and Gates | CI's harness seeds run 300 cases | owner's choice, decided 2026-11-10 (comment on #237, after reading the CI logs), built 2026-11-28 for 1.5.10 | 2026-11-28 |
| Tests and Gates | The MySQL test scripts run by nothing: two join the database suite, four are named opt-in checks | owner's choice, 2026-11-28 for 1.5.10 (#294) | 2026-11-28 |
| Tests and Gates | A test holds #299's rule: no answer serves an event's or an entry's time without its zone | choice, agreed with the owner on 2026-11-17, built 2026-11-28 for 1.5.10 (#299) | 2026-11-28 |
| Tests and Gates | The register has a generated index, and a cited title must be an entry | choice, 2026-11-28 for 1.5.10 (#295, item 12) | 2026-11-28 |
| Tests and Gates | A Google probe finding is composed from the exchanges as recorded | choice, 2026-11-28 for 1.5.10 (#282) | 2026-11-28 |
| Tests and Gates | Every changed event has its CalDAV journal row, checked over all data after every block | choice, 2026-11-28 for 1.5.10 (#296, item 1) | 2026-11-28 |
| Tests and Gates | The mutation runner does not count the journal check's "take it off the known list" failure | rule, found by the first full gate of 1.5.10 |   |
| Tests and Gates | A release leaves out every tool a test loads, and the register's stale citations are corrected | choice, built |   |
