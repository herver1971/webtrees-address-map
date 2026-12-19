# Address map for webtrees

A custom module for [webtrees](https://webtrees.net) 2.2 that shows the **addresses of events** (the `ADDR` of a
baptism, a marriage, a burial, a residence…) on a map, located with **historical data**.

## Features
- A tab **Address map** on the individual page: a map with the addresses of the person's events and of their
  marriages, and a list beside it. Events without an address but with their own coordinates (`PLAC:MAP:LATI/LONG`)
  are included too; the first line of the event's note is shown (it often names the church).
- Events without an address whose **note names a church, cemetery or hospital** (for example a shared note
  "Parroquia Nuestra Señora de la Salud") use that name as their address: they are located, listed and grouped like
  the others.
- The colour of each marker tells how sure the location is: exact, historical (OpenHistoricalMap), street only,
  approximate (the point of the place), corrected by hand.
- Editors can **drag a marker** to correct it. The correction applies to every event with the same address, place and
  period in that tree.
- Each popup links to OpenStreetMap today and to **OpenHistoricalMap in the year of the event**.
- **Addresses to review** in the control panel: the locations that are only approximate (street, area or the point of
  the place) or not located, with a map. Drag a marker to correct it, or mark it as checked when that is as precise
  as it gets.
- **Works by itself:** after installing, the addresses are located and the pictures looked up automatically, a few
  seconds at a time in the background while people visit the website (one run at a time, at Nominatim's pace of one
  request per second, at most 600 requests an hour). Nobody has to press a button. It can be turned off in the
  control panel, which also shows how much is left.
- Control panel page: status of all addresses, a button to locate the pending ones, **street aliases**
  (old name → new name, by place and years), an optional contact e-mail for Nominatim, and a button to empty the cache.
- A list **Event sites** (in the *Lists* menu): churches, cemeteries, hospitals and houses where several events
  happened, on a map and ordered by number of events; choosing one shows all its events in date order (baptisms,
  marriages, burials…) with the people involved. Events are grouped when the address is the same after the street
  aliases (spelling, accents and case do not matter), or when they were located exactly at the same site: within
  500 m for cemeteries, 150 m for hospitals, 80 m for churches and 10 m for houses. Streets, areas and towns are never
  used to group. Different names of the same site that are not located can be joined with a street alias. Each popup
  of the tab links to its site.
- **Filters in the list:** buttons by type of site (church, cemetery, hospital, house) and by event (baptism,
  burial, marriage…), each with the number of sites it would show; several can be combined. Administrators also get
  *Only sites with an approximate position*, to find those still to correct by hand. The browser remembers the
  choice.
- **Pictures and Wikipedia** for churches, cemeteries and hospitals located exactly: the Wikidata item that
  OpenStreetMap names for the object found, or else an item near the point, of the same kind (by its name or
  description) and with a similar name, or very close; if there is none, a geotagged picture of Wikimedia Commons
  taken nearby (300 m for a church) whose file name names the building; an item without a picture also gets one
  that way. The picture (with author and licence),
  description, year of foundation and Wikipedia article (in the visitor's language when there is one) are shown in
  the list of sites and in the tab. They are looked up once, when an editor opens the tab of a new site or from the
  control panel, and saved; refreshed after 180 days. Administrators can choose another item, a picture of Commons
  (by its link), or none, in the list.
- English and Spanish included; other languages can be added (see *Translations*).

## How an address is located
1. The event's own coordinates, if any (nothing is looked up).
2. A correction by hand.
3. Street aliases of the tree.
4. For events before 1970: OpenHistoricalMap, discarding objects that did not exist at that date.
5. OpenStreetMap / Nominatim (which also matches old names, `old_name`). Street + number uses a structured query;
   otherwise free text, choosing the result whose name shares most distinctive words with the address, preferring
   churches or cemeteries when the address says so.
6. Otherwise, the point of the place (`PLAC`), flagged as approximate.

Results more than 60 km away from the place of the event are discarded. Everything is cached per tree, so each address
is looked up only once. Text written as "(now …)" / "(hoy …)" and coordinates written in the address are understood.

## Privacy and security
- **What leaves the server:** the first line of the address (or, for events without one, of a note that names a church,
  cemetery or hospital) and the place name, sent to `nominatim.openstreetmap.org`
  (and, for events before 1970, `nominatim.openhistoricalmap.org`). The module never adds names, dates or
  identifiers, but whatever is written in the first line of an address is sent as it is. The services also see the
  server's IP address, a User-Agent with the site's host name, the visitor's language and, if configured, the
  contact e-mail. Map tiles are requested by the visitor's browser with the site's origin as referrer (OpenStreetMap
  requires one), never the page URL.
- **Who triggers lookups:** the automatic runs (see *Works by itself*; they only look up what is missing, with the
  same pace, pauses and an hourly limit, and return nothing to whoever asks for them), and editors of the tree when
  they open the tab, only when the tab is not restricted to a higher access level. The automatic runs see every
  approved event, private ones included, because they show nothing: only the address and place are sent. Pending changes of editors whose changes are moderated are shown to them, but never looked up nor saved. Visitors see what is already cached. Only events of individuals and families are located (never the address
  of a submitter or a repository).
- **Corrections by hand** change what everybody sees at once, without webtrees' moderation, so only moderators (or
  editors whose changes are accepted automatically) can save them or override them with "search again". Corrections,
  searches again, alias changes, settings and cache clearing are written to the webtrees log.
- **Privacy rules:** every record and fact goes through webtrees' `canShow()`; linked notes and spouse names too.
  The list of sites is built for each visitor from the facts that visitor may see, so neither the sites nor their
  counts reveal private events; a link to a fact the visitor may not see opens the list with nothing selected. The
  list follows the access level set for it in *Control panel → Lists* (webtrees' `checkComponentAccess`), and the tab
  links to it only when it is available to the visitor.
  Notes of street aliases are public: they are shown next to the addresses where they apply.
- **Permissions and CSRF:** settings, aliases and cache are for administrators (webtrees blocks module actions with
  "Admin" in the name for everybody else). All POST requests need webtrees' CSRF token.
- **Input:** XREFs and fact ids are validated; coordinates must be finite and in range; alias fields are limited in
  length and the new name is inserted literally (no regular-expression references). All database access uses the
  query builder (bound parameters).
- **Output:** HTML is escaped with `e()`; data embedded in `<script>` is JSON with `JSON_HEX_TAG | JSON_HEX_AMP |
  JSON_HEX_APOS | JSON_HEX_QUOT`; the JavaScript escapes every value before inserting it into the page, including text
  that comes from OpenStreetMap. Translations are printed as HTML, as in webtrees itself: review contributed `.po` files.
- **Wikimedia:** for pictures, the module sends to `www.wikidata.org` and `commons.wikimedia.org` the coordinates
  of the site (exact points of churches, cemeteries and hospitals only), Wikidata ids and file names; never names,
  dates or addresses of people. The visitor's browser loads the pictures from `upload.wikimedia.org` or `thumb.wikimedia.org`, without
  referrer. Saved texts are plain text; URLs are rebuilt or checked against those fixed hosts before being shown.
  Wikimedia has its own pause (15 minutes after a failure), separate from Nominatim's.
- **External requests:** fixed hosts (Nominatim, OpenHistoricalMap, Wikidata, Commons), HTTPS with certificate checks, no redirects; 8 s per request and at most
  6 requests or 20 s per lookup; responses are streamed and refused beyond 1 MB; results are validated.
  One request at a time and at most one per second per server (Nominatim usage policy), with a lock that waits
  6 seconds at most: when busy, the server answers "busy" (HTTP 429) instead of holding PHP workers, and the page
  retries. At most 300 external requests per hour per user (a counter per clock hour). The User-Agent carries the
  site's URL and, if set, the contact e-mail, as both services require (Wikimedia limits unidentified clients to
  10 requests a minute).
- **When a service fails or refuses** (HTTP 403/429/5xx, network or TLS error, invalid answer), the lookup stops,
  nothing is cached, and all lookups pause for 15 minutes; the control panel shows it and the error is logged.
- **Files:** a lock and a small state file in the webtrees data folder (`address-map.lock`, `address-map.state`),
  never in a shared `/tmp`. If the folder is not writable, the module says so instead of looking up.
- **Database:** four tables of its own (`address_map_cache`, `address_map_alias`, `address_map_wiki_link`,
  `address_map_wiki`), created on the first request; if
  that fails the error is logged and the module stays inactive, without breaking the site. The GEDCOM is never modified.
- **Files of the module** are not meant to be downloaded: an `.htaccess` denies them on Apache; on other servers,
  deny `modules_v4/` as webtrees recommends.
- **Large trees:** the control panel shows 100 events per page; it still reads every record with an address to sort
  them, which is fine for tens of thousands of events. The list of sites reads every record with an address (no external
  requests; saved locations are read in one query), about 1 s for 250 events, and keeps the result in the webtrees
  cache for each visitor while nothing changes (tree changes, saved locations, aliases or pictures), an hour at most.

## Requirements
- webtrees 2.2 and PHP 8.3 or newer (tested with webtrees 2.2.6 on PHP 8.4).
- Outgoing HTTPS from the server to `nominatim.openstreetmap.org`, `nominatim.openhistoricalmap.org`,
  `www.wikidata.org` and `commons.wikimedia.org`.

## Installation
1. Download `address-map-<version>.zip` from the [releases](https://github.com/herver1971/webtrees-address-map/releases).
2. Unzip it into `modules_v4/`, so that the files end up in `modules_v4/address-map/`.
3. Enable it in Control panel → Modules (tab *Address map*, list *Event sites*). The tables are created on the first
   request.
4. That is all: the addresses are located and the pictures looked up by themselves over the next visits. Optional:
   in the module's page of the control panel, add street aliases and a contact e-mail.

To update, replace the folder with the new version. The control panel tells administrators when there is a new one.

To uninstall: delete the folder and, if you wish, the tables `<prefix>address_map_cache`, `<prefix>address_map_alias`, `<prefix>address_map_wiki_link` and `<prefix>address_map_wiki`,
the module's rows in `<prefix>module_setting`, the rows `address-map-requests` in `<prefix>user_setting`, and the files `address-map.lock`, `address-map.state`, `address-map.auto` and `address-map.work.lock` in the data folder.

## Translations
Messages are in `resources/lang/<language>.po` (for example `fr.po`, `pt-BR.po`); the template is
`resources/lang/messages.pot`. To add a language, copy the template, translate it (Poedit or any editor) and set
`Language` and `Plural-Forms` in the header. After changing messages in the code, run
`python3 tools/update-translations.py` to refresh the template and add the new messages to every `.po`.

## Changes
See [CHANGELOG.md](CHANGELOG.md).

## Licence
GPL-3.0-or-later, like webtrees. See [LICENSE](LICENSE).
