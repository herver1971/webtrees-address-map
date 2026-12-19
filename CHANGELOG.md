# Changelog

All notable changes to this module. Versions follow [semantic versioning](https://semver.org).

## [1.8.0] — 2026-12-19
### Added
- **Filters in the list of event sites:** by type of site and by event, as buttons that show how many sites each
  would leave; they combine with the search and with each other, and the browser remembers them. Administrators can
  also show only the sites with an approximate position, the ones still to correct by hand. The legend of colours
  became the buttons of the types.
### Fixed
- On a slow database, the automatic run that rebuilt its list of work did no lookups: half of the time is now kept
  for them.

## [1.7.0] — 2026-12-19
### Added
- **Automatic lookups:** after installing (or updating), the module locates the addresses and looks up the pictures
  by itself, a few seconds at a time in the background while people visit the website. Before, a new installation
  stayed with every site at the point of its town and without pictures until an editor opened each tab or an
  administrator pressed the button page by page. One run at a time, at the same pace as before, at most 600 external
  requests an hour, paused when a service refuses. A setting in the control panel turns it off and shows how much
  is left.

## [1.6.0] — 2026-12-19
### Added
- Events without an address whose note names a church, cemetery or hospital ("Parroquia Nuestra Señora de la Salud")
  use that name as their address: they are located, grouped in the list of event sites and get pictures.
- The list of event sites is cached for each visitor while the data do not change (an hour at most): it opens in a
  fraction of the time.
- Searching the list also finds sites with a single event.
### Changed
- The link of each popup in the tab is now called "Page of the site (its events, picture and Wikipedia)".
- Support URL and update check (`latest-version.txt`) for the control panel.

## [1.5.1] — 2026-12-19
### Security
- A pending change of an editor whose changes are moderated (for example an event with coordinates of their own)
  no longer triggers lookups nor chooses the picture of a site for everybody.

## [1.5.0] — 2026-12-19
### Added
- Control panel: **Addresses to review** (located only on the street, in the area or at the point of the place, or not
  located), one row per saved location, with a map. Drag a marker to save an exact correction by hand, or mark the
  point as checked: it stays approximate (it is not used to group sites or to look up pictures) and leaves the list.

## [1.4.1] — 2026-12-19
### Security
- Administrator actions check the administrator role themselves too (webtrees already blocks them).
- Licence links of pictures only to known licence sites.
- A lookup of pictures gives the turn back after 20 seconds.
- "Search again" no longer queries the services when a correction by hand would win anyway.
- The state file is written aside and renamed (no half-written reads).
### Fixed
- The field to paste a Commons link accepts long URLs; event counts per type are safe for any label.

## [1.4.0] — 2026-12-19
### Added
- Wikidata items without a picture get a geotagged picture of Wikimedia Commons taken nearby.

## [1.3.0] — 2026-12-19
### Added
- When Wikidata has nothing, a geotagged picture of Wikimedia Commons taken nearby whose title names the building.
  Administrators can paste a link to a picture of Commons.
### Fixed
- Name similarity no longer counts the words of the town.

## [1.2.0] — 2026-12-18
### Added
- Pictures, description and Wikipedia article of churches, cemeteries and hospitals, from Wikidata and Commons.
### Fixed
- The per-user limit of external requests could overflow its preference.

## [1.1.0] — 2026-12-18
### Added
- The list **Event sites**: churches, cemeteries, hospitals and houses with all their events.

## [1.0.0] — 2026-12-18
- First version: tab with the addresses of events on a map, OpenStreetMap and OpenHistoricalMap, corrections by hand,
  street aliases, control panel; English and Spanish.
