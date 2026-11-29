# Geocoding and Place Search

Better-Cal turns locations into coordinates for two jobs with different needs. This page covers which services do each, why those, and what to set up after installing.

## The Two Jobs

**Place search (the location dropdown).** As you type a location (in an event, the quick add strip or the Home location setting), Better-Cal offers matching places (`GET /geocode/search`). Picking one stores its coordinates on the event. This job has to be *fast*, since it runs on every pause in typing.

**Single-pin lookup (behind the scenes).** Events from feeds, Google calendars, imports, email, plugins, or a location typed without picking from the list arrive with text and no coordinates. Better-Cal resolves the text to one best point (`GET /geocode`):

- A background sweep runs every minute and places events that have a location but no coordinates, upcoming first, at most one network lookup per second.
- Past events are skipped unless Settings, Location & maps, "Look up addresses for past events too" is on (`placePastEvents`), since an imported history would cost a lookup per address for maps nobody opens. A repeating event that hasn't ended counts as upcoming, and a past event you open is placed then.
- The event panel looks it up on open if the sweep hasn't reached it. Plugins can ask for it too.

Answers are cached, so the same text is looked up once per region. Speed matters less here than getting the *right* single answer, since nobody is there to pick from a list.

Each event's coordinates record where they came from (`locationSource`: picked, lookup or supplied) and which service answered (`locationProvider`), so you can tell a place you chose from one Better-Cal guessed. See the [API contract](api-contract.md).

## What I Optimized For

- **Free, or close to it.** One person's calendar makes a few hundred place searches a month, so a generous free tier beats a better service that bills per request.
- **No geocoder to run yourself.** Self-hosting Nominatim, Photon or Pelias means tens of gigabytes of data and regular imports, which is too much upkeep for a calendar. Every option here is a hosted service.
- **No key required to start.** A new install searches places out of the box; keys are an optional upgrade.
- **Keeping coordinates must be allowed.** Better-Cal saves the coordinates of places you pick, indefinitely. A service whose terms forbid that is out, whatever its quality.
- **Speed and reliability first, then result quality.** A dropdown that answers in a tenth of a second and is right most of the time beats a slightly smarter one that takes two seconds.

## What Ships, and What to Set Up

**Set your Home location** (Settings, Location & maps) whatever else you do. Every service ranks nearby places first, and without a Home or device location Better-Cal can only guess your region from your time zone.

**Out of the box: Photon** ([photon.komoot.io](https://photon.komoot.io)), run by komoot on OpenStreetMap data. Free, no key, no sign-up, and it does both jobs. Better-Cal tunes it heavily for a local search box (nearby first, house numbers, exact city names), and its results are good. Its weakness is speed: 1 to 2 seconds per request, and a search sometimes needs two.

**Recommended: free LocationIQ and MapTiler keys, LocationIQ first.** [LocationIQ](https://locationiq.com) answered in about 0.06 seconds (median) in testing, roughly twenty times faster than Photon, and was as good or better on places, venues, cities and landmarks, but it can't find an address from a house number plus a few letters of the street, so it hands those on. [MapTiler](https://www.maptiler.com) finds addresses from a number plus a letter or two of the street in about a third of a second, and from a bare number when that exact number exists nearby. Together, with Photon behind them, every kind of search in the tables below came out right, at a median of 0.1 seconds.

1. Create a free account and an access token at locationiq.com, and a free account and an API key at maptiler.com. The MapTiler key must be one the server may use: a key locked to your site's address (as a map-tile key often is) is refused without a browser origin.
2. In the server's `.env.php`, set `BETTERCAL_PLACE_SEARCH=locationiq,maptiler`, `BETTERCAL_LOCATIONIQ_KEY` and `BETTERCAL_MAPTILER_GEOCODING_KEY`.
3. Optionally restrict the LocationIQ token to your server's address. LocationIQ only accepts IPv4 addresses there (Better-Cal reaches it over IPv4), so use the server's IPv4 address.

Either one alone works too (`locationiq` or `maptiler`). Settings, Location & maps shows what's in use. **MapTiler's free plan** shares one monthly allowance (100,000 requests) between place searches and its map tiles, and maps are suspended for the rest of the month if it runs out; a personal calendar uses a small fraction of it. **MapTiler and requests from your server:** Better-Cal's server asks MapTiler on your behalf. MapTiler's support confirmed in November 2026 that this is fine for an install one person uses. Its concern is many people's requests arriving from one server address, which it may rate limit: that could apply to an install serving several people, or to several installs behind one outgoing address (as on some shared hosts). If MapTiler rate limits your server, Photon answers instead.

**Also supported: Stadia Maps.** [Stadia Maps](https://stadiamaps.com) had the best address results of anything tested (it carries far more US house numbers than OpenStreetMap alone) and was fast. Set `BETTERCAL_PLACE_SEARCH=stadia` and `BETTERCAL_STADIA_KEY`. **But:** Better-Cal saves the coordinates of places you pick, and Stadia Maps' terms allow keeping them only on a paid plan that includes storing results, so check [Stadia's current plans](https://stadiamaps.com/pricing/). Making sure your plan fits is your responsibility; Better-Cal does not check. Settings says the same wherever Stadia is mentioned.

**Or none: `BETTERCAL_PLACE_SEARCH=off`.** Places are typed as plain text with no suggestions, and events nobody picked a place for get no map pin. No service is ever asked, by Better-Cal or its plugins.

**LocationIQ and the lookup cache.** LocationIQ confirmed in November 2026 that keeping the coordinates of your events is fine, and that its free plan limits cached lookup answers to 48 hours. Better-Cal keeps cached lookup answers longer than that for now; a later release gives the cache a lifetime.

**Order and fallback.** Both settings take a comma-separated list, tried in order, with Photon always last: `locationiq,maptiler` asks LocationIQ, then MapTiler when LocationIQ can't answer, then Photon. Photon also answers whenever a keyed service fails, is rate limited or finds nothing. Empty or `photon` means Photon alone.

**The background lookup** (`BETTERCAL_PLACE_LOOKUP`) follows `BETTERCAL_PLACE_SEARCH` unless you give it a list (or `off`) of its own. With LocationIQ it uses LocationIQ's full-text search, falling back to Photon when that finds nothing or takes over 1.2 seconds. In testing that was five to fifteen times faster than Photon and fixed wrong pins Photon makes when it leans toward your home area (a world city's name returned as a local street of that name). LocationIQ's 5,000 requests a day are shared with the dropdown, so a large import can use a good share; Photon answers the rest. MapTiler is right on cities and full street addresses, but for a venue with its address it often finds only the town, so Better-Cal passes those to the next service.

## The Services, Compared

Tested in October 2026 from a small US-hosted server, after reading each service's full API reference and trying its documented options. Speeds are per request, measured from the server.

| Service | Free allowance | Speed | Keeping results | In Better-Cal | Why |
|---|---|---|---|---|---|
| **Photon** (komoot) | Free, no key; fair use | 1-2 s, up to 3 s | OpenStreetMap data, with credit | **Default**, and behind every other service | Works with no setup and handles bare house numbers; slow |
| **LocationIQ** | 5,000 requests/day, 2 per second, 60 per minute | 0.06 s median | Coordinates kept with your events are allowed (credit link required on the free plan); the lookup cache is limited to 48 hours on the free plan | **Recommended**, first | Fastest by far; strong on places, cities and landmarks; weak on short partial addresses, which it hands on |
| **MapTiler** | 100,000 requests/month, shared with its map tiles; personal and non-commercial on free | 0.3 s for addresses, up to 1.4 s when venues are included | Explicitly allowed, permanently | **Recommended**, second | Finds addresses from a number and a letter or two of the street, and some bare numbers; good on venues and cities |
| **Stadia Maps** | 200,000 credits/month; autocomplete costs 20 a request, so about 10,000 | 0.15-0.2 s | Free plan is non-commercial; keeping results needs a paid plan that includes it | **Supported** | Best on addresses and venues (OpenAddresses house numbers); its terms are the catch |
| **Geoapify** | 3,000 requests/day, 5 per second | 1.1 s median, spikes to 7 s | Allowed, with credit | Not supported | Very good on partial addresses once configured, but as slow as Photon and less predictable |
| **CSV2GEO** | 3,000 requests/day, 300 per minute; place search 20/day | 0.2 s | Allowed for your own use | Not supported | Its autocomplete has no location bias: results come from anywhere in the country |
| **Open-Meteo** geocoder | Free, no key, non-commercial | Fast | Allowed, with credit | Single-pin lookup only | Knows English names and population for cities; used to settle "which Paris" |
| **OurAirports** table | Public domain, bundled | Instant | Yes | Both jobs | A three-letter airport code (SFO) always means the airport |

By kind of search (✓ right result first or near it, ~ plausible but not the one, ✗ wrong or nothing):

| Kind of search | Photon (tuned) | LocationIQ | MapTiler | Stadia | Geoapify | CSV2GEO |
|---|---|---|---|---|---|---|
| A bare house number | ✓ | ✗ | ~ | ✗ | ✗ | ✗ |
| Number plus 1-3 letters of the street | ✓ (mostly) | ✗ | ✓ | ✓ | ✓ | ✗ |
| Number plus most of the street | ✓ | ✓ | ✓ | ✓ | ✓ | ~ |
| Part of a local venue's name | ✓ | ✓ | ✓ | ✓ | ✓ | ✗ |
| A park or venue by its full name | ~ | ✓ | ~ | ✓ | ~ | ✗ |
| A world city by name | ✓ | ✓ | ✓ | ✓ | ✓ | ✗ |
| A famous landmark with replicas elsewhere | ✓ | ✓ | ✓ | ~ | ✓ | - |
| A local airport by name | ✗ | ✓ | ✓ | ~ | ✓ | - |

No single service won every row, which is why Better-Cal takes a list. LocationIQ then MapTiler, with Photon behind them, covers every row.

**Tested, not supported:**

- **Open Places API** (Overture place data, free 10,000 a month, results may be kept) finds local venues by partial name in about 0.3 s, but ranks relevance before distance (a chain's locations 10 to 15 miles away came before one 1.5 miles away), has no address search, and says itself it isn't meant for autocomplete. It could become a companion for venues OpenStreetMap lacks.
- **Overture Maps API** (overturemapsapi.com) was retested on 2026-11-16 after its `name_prefix` filter, ignored by the live API in the first test, was fixed. It now returns matching places nearest first, in about 1.2 s a request (1.1 to 2.3 s), still too slow for suggestions while typing. On a sample from one install it knew 11 of 20 venues the current services had already placed (10 of them within 300 m of the stored pin), and found 4 of 75 venue names that nothing had placed, searching the widest radius it allows (25 km, around a point it must be given). Its free plan is 100 requests a month, non-commercial, and 1,000 a month costs $25. Not worth adding: it closes little of the gap and its allowance would not cover one busy week.

**Ruled out without testing:** Radar (no free tier, and its terms limit storing results to 30 days) and Geocode Earth (from $100 a month). Google's terms rule its geocoding out on any plan as Better-Cal uses it: results must not be shown on a non-Google map. The 30-day limit on caching coordinates is in the terms for Places; what the current terms allow for Geocoding results was not confirmed for this page, since the terms page couldn't be read when it was checked (2026-11-28). Mapbox, HERE and TomTom generally limit how long you may keep results or charge per request beyond a small allowance; their current terms haven't been checked in detail.

## Why the Same Map Data Gives Different Results

Most of these services build on OpenStreetMap and still behave very differently:

- **Ranking and query handling.** How a service matches half-typed words, and whether it ranks by distance from you, matters as much as the data. LocationIQ and Geoapify both have options (not on their getting-started pages) that change results dramatically.
- **Address data.** OpenStreetMap's US house numbers are patchy. Services that add government address data (OpenAddresses, the US National Address Database, Overture's addresses) find far more addresses from a few typed characters; most of Stadia's house-number hits came from OpenAddresses. The USPS address database is licensed rather than open, which is why checkout forms often do better on addresses than any free service.

That variety is why Better-Cal holds every service to one rule: a result has to contain every word you typed. The last word can be half typed, "St" counts as "Street" (and the same for Ave, Blvd, Rd, Dr, Ln, Ct, Pl, Hwy, Pkwy and N, S, E, W), and a state code or postal code at the end can be missing from the result. A service whose results all miss a word hasn't really answered, so the next service in the list is asked, Photon last; a venue and its town no longer come back as a list of other things in that town, and an address no longer comes back as the same house number on a different street. When a venue plus a trailing town or county still matches nothing, the town or county narrows the search: Better-Cal finds that place, then looks for the venue around it, rather than letting the place's name take over the results. If nothing anywhere has all your words, the dropdown says so instead of guessing.

## Reading the Text First

Before either job asks any service, Better-Cal reads the location's text once (the model is in [location-reading.md](design/location-reading.md)):

- **Not a place:** a web address (with or without `https://`), a phone or conference line, a meeting service's name or meeting id ("Google Meet", "Zoom link to follow"), a phrase saying the place comes later ("Location available once RSVP'd", "Address TBD"), or a note in the wrong field ("sometime after lunch", "with Alex, time to be decided"). Nothing is asked. The dropdown says what it read; the event shows no "Couldn't place" note, and the sweep doesn't list it among addresses it couldn't place.
- **A room alone** ("Room 12B", "Suite 5", "2nd floor"): nothing is asked, and the event says a room has no place on the map by itself. A room after a venue's name is fine; it's left out of the easier forms below.
- **Typed coordinates** ("12.3456, -65.4321") are placed there, with no service asked.
- **Words after the place** ("Sample Cafe with Alex", "Sample Theater - tickets at the door?") are not sent. Quick add ends a place the same way.

Anything else is a place, read as an optional name, an optional address and the rest. The address is found whatever separates it from the name: a comma, a dash of any kind, `@`, `/`, `|`, or nothing at all when a house number is followed by a street name ending in a street word ("Sample Hall 75 Example Way Springfield"). An intersection ("4th Avenue and Example Blvd.", "Example St & Sample Ave") is an address too.

To see what this makes of your own locations, run `php tools/place-count/count.php` from the install's folder. It asks no service, changes nothing, and prints counts by kind of text (how many events are placed, missed or not yet tried, and how many requests the lookup could make before and after this reading), never a location's text.

## Asking Again Before Giving Up

Both jobs follow one rule: an answer that doesn't settle the search passes it to the next way of asking, and the search gives up only when no way is left. What settles it differs by job, because one shows a list and the other picks a single pin.

- **The dropdown** asks each service in your list, Photon last. An answer settles it when a result has every word you typed and is near you (within 500 km), or is named exactly what you typed (a town or a city is what you asked for wherever it is). A service whose matches are all far away is asked past: the next service is asked too, and the results are merged, near ones first, with the far ones still listed after them. A venue name typed alone, known far away to one service and nearby to another, finds the nearby one.
- **The background lookup** asks its services with the full text first (without any words after the place). When that finds nothing, it tries easier forms of the text: without bracketed parts; then, after a name, from where the address starts ("The Lounge - 450 Elm St - Example Town" is tried as "450 Elm St, Example Town"); then from the part after the name ("Example Pavilion, Pier 3, Example Town" is tried as "Pier 3, Example Town"). A form without the name is kept only when its answer is a spot that holds the address up to its street word, or the part the form starts with (the pier, the building, the house number), never a town or an area: a venue the map data doesn't have is placed by the address after its name, and "Venue, Town" is never pinned at the middle of town, since a wrong pin is worse than none.

## Time Limits

LocationIQ gets 1.2 seconds (its slowest normal answer in testing was 0.9), MapTiler and Stadia 2 seconds; past that, asking Photon is faster than waiting. Photon gets 3 seconds per request, since nothing stands behind it.

## Adding a Service

A place search service implements `PlaceProvider` (`server/src/Domain/PlaceProvider.php`), with everything specific to it in its own class (`PhotonPlaces`, `LocationIqPlaces`, `MapTilerPlaces`, `StadiaPlaces`). `PlaceSearch` holds the rules shared by all of them. A keyed service implements `SelectivePlaceProvider` (saying which queries it takes) and runs inside `FallbackPlaces` with Photon behind it. Its API host and time limit go in `PoliciedGeocoderTransport`, and `PlaceProviders` wires it to `BETTERCAL_PLACE_SEARCH`. Rows carry the service's name, which becomes the event's `locationProvider`, and `credits()` says how the service asks to be credited.

Before writing one:

1. **Read its whole API reference**: the full reference and any OpenAPI spec, the source of its official client libraries, its pricing and its terms. Every service tested here had options that only appeared in the reference, and some changed results completely.
2. **Check the terms** for keeping results and for commercial use on the free plan.
3. **Test every relevant option from the server**, on the kinds of search in the table above, and measure speed there.
4. **Write it down here**, with the reasons.

Reports from other regions are especially welcome: all of this testing was done from one place in the US, and services may rank very differently elsewhere.
