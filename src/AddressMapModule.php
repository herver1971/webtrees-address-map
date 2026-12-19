<?php

/**
 * Address map for webtrees: a tab on the individual page that shows the addresses (ADDR) of the events on a map,
 * located with historical data (see Geocoder).
 *
 * Security notes:
 *  - Everything shown goes through webtrees privacy: the record and each fact must pass canShow().
 *  - Only editors of the tree trigger external lookups; only moderators (or editors whose changes are accepted
 *    automatically) save or delete corrections by hand, because those bypass webtrees' moderation. Everything is logged.
 *  - Locate/Correct also respect the access level of the tab and accept only individuals and families.
 *  - POST actions are protected by webtrees' CSRF middleware; actions with "Admin" in the name are for
 *    administrators only (enforced by webtrees' ModuleAction).
 *  - Cache, corrections and aliases are kept per tree.
 *  - Data embedded in <script> is JSON-encoded with HTML-safe flags; the JavaScript escapes before inserting HTML.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace LopezRocchi\Webtrees\AddressMap;

use Fisharebest\Localization\Translation;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Http\Exceptions\HttpAccessDeniedException;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Log;
use Fisharebest\Webtrees\Module\AbstractModule;
use Fisharebest\Webtrees\Module\ModuleConfigInterface;
use Fisharebest\Webtrees\Module\ModuleConfigTrait;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Module\ModuleCustomTrait;
use Fisharebest\Webtrees\Module\ModuleGlobalInterface;
use Fisharebest\Webtrees\Module\ModuleGlobalTrait;
use Fisharebest\Webtrees\Module\ModuleListInterface;
use Fisharebest\Webtrees\Module\ModuleListTrait;
use Fisharebest\Webtrees\Module\ModuleTabInterface;
use Fisharebest\Webtrees\Module\ModuleTabTrait;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\LeafletJsService;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Fisharebest\Webtrees\View;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final class AddressMapModule extends AbstractModule implements ModuleCustomInterface, ModuleTabInterface, ModuleListInterface, ModuleConfigInterface, ModuleGlobalInterface
{
    use ModuleCustomTrait;
    use ModuleGlobalTrait;
    use ModuleTabTrait;
    use ModuleConfigTrait;
    use ModuleListTrait;

    public const string VERSION = '1.8.0';

    /** HTML-safe JSON for data embedded in <script>. */
    public const int JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    private const int    LOOKUPS_PER_HOUR = 300;          // external requests per user, to limit abuse of the services
    private const int    ADMIN_PAGE_SIZE  = 100;
    private const int    REVIEW_MAX       = 300;   // rows of the list to review, at most
    private const int    LIST_CACHE_SECONDS = 3600;  // the list of event sites, per visitor, while the data do not change
    private const string FACT_ID_PATTERN  = '/^[A-Za-z0-9_-]{1,64}$/D';
    private const float  SAME_AS_PLACE_M  = 300.0;        // coordinates of an event this close to its place are the place's
    private const int    AUTO_BUDGET      = 20;     // seconds of work of one automatic run (a lookup already started may finish)
    private const int    AUTO_AGAIN       = 30;     // seconds until the next automatic run while there is work left
    private const int    AUTO_IDLE        = 21600;  // with nothing to do, look for new addresses again after 6 hours
    private const int    AUTO_PAUSE       = 900;    // after a service refused, or the run could not get its turn
    private const int    AUTO_PER_HOUR    = 600;    // external requests per hour of the automatic runs
    private const int    AUTO_MAX_TODO    = 3000;

    public function __construct(
        private readonly LeafletJsService $leaflet_js_service,
        private readonly TreeService $tree_service,
        private readonly ModuleService $module_service,
    ) {
    }

    private bool $ready = false;

    public function boot(): void
    {
        View::registerNamespace($this->name(), $this->resourcesFolder() . 'views/');

        // Never let an exception escape: webtrees would show it (with a stack trace) to every visitor.
        try {
            $installed = (int) $this->getPreference('schema', '0');
            if ($installed < Geocoder::SCHEMA) {
                $installed = Geocoder::updateSchema($installed);
                if ($installed >= Geocoder::SCHEMA) {
                    $this->setPreference('schema', (string) $installed);
                }
            }
            $this->ready = Geocoder::ready($installed);
            Geocoder::setContact($this->getPreference('contact_email', ''));
        } catch (Throwable $ex) {
            Log::addErrorLog('Address map: ' . $ex->getMessage());
        }
    }

    /** Plain text from webtrees HTML (names, dates, labels): no tags and no entities, the page escapes it again. */
    private static function plain(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public function resourcesFolder(): string
    {
        return dirname(__DIR__) . '/resources/';
    }

    public function title(): string
    {
        /* I18N: Name of a module */
        return I18N::translate('Address map');
    }

    public function description(): string
    {
        /* I18N: Description of the “Address map” module */
        return I18N::translate('Show the addresses of events (churches, cemeteries, houses) on a map, using historical data.');
    }

    public function customModuleAuthorName(): string
    {
        return 'López Rocchi';
    }

    public function customModuleSupportUrl(): string
    {
        return 'https://github.com/herver1971/webtrees-address-map';
    }

    /** webtrees reads it once a day to tell administrators that there is a newer version. */
    public function customModuleLatestVersionUrl(): string
    {
        return 'https://raw.githubusercontent.com/herver1971/webtrees-address-map/main/latest-version.txt';
    }

    public function customModuleVersion(): string
    {
        return self::VERSION;
    }

    /**
     * Translations: resources/lang/<language>.po, falling back to the base language ("es" for "es-AR").
     *
     * @return array<string,string>
     */
    public function customTranslations(string $language): array
    {
        foreach (array_unique([$language, explode('-', $language)[0]]) as $tag) {
            if (preg_match('/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})?$/D', $tag) !== 1) {
                continue;
            }
            $file = $this->resourcesFolder() . 'lang/' . $tag . '.po';
            if (is_file($file)) {
                return (new Translation($file))->asArray();
            }
        }

        return [];
    }

    // ---------------------------------------------------------------- tab

    public function defaultTabOrder(): int
    {
        return 9;
    }

    public function canLoadAjax(): bool
    {
        return true;
    }

    public function isGrayedOut(Individual $individual): bool
    {
        return false;
    }

    public function hasTabContent(Individual $individual): bool
    {
        return $this->ready && $this->factsWithAddress($individual)->isNotEmpty();
    }

    public function getTabContent(Individual $individual): string
    {
        $tree   = $individual->tree();
        $editor = Auth::isEditor($tree);

        if (!$this->ready) {
            return '';
        }

        $sites = $this->listAvailable($tree);
        $items = $this->factsWithAddress($individual)
            ->map(fn (Fact $f): array => $this->factData($f, $individual) + [
                'site_url' => $sites && Geocoder::isSearchable($this->address($f))
                    ? $this->listUrl($tree, ['xref' => $f->record()->xref(), 'fact' => $f->id()]) : '',
            ])
            ->values()
            ->all();

        return view($this->name() . '::tab', [
            'items'          => $items,
            'editor'         => $editor,
            'can_correct'    => $this->canCorrect($tree),
            'leaflet_config' => $this->leaflet_js_service->config(),
            'url_locate'     => route('module', ['module' => $this->name(), 'action' => 'Locate', 'tree' => $tree->name()]),
            'url_correct'    => route('module', ['module' => $this->name(), 'action' => 'Correct', 'tree' => $tree->name()]),
            'url_wiki'       => route('module', ['module' => $this->name(), 'action' => 'Wiki', 'tree' => $tree->name()]),
        ]);
    }

    // ---------------------------------------------------------------- list of sites

    public function listTitle(): string
    {
        /* I18N: Name of a list: churches, cemeteries, houses… where several events happened */
        return I18N::translate('Event sites');
    }

    public function listMenuClass(): string
    {
        return 'menu-list-plac';
    }

    public function listIsEmpty(Tree $tree): bool
    {
        return !$this->ready;
    }

    /** Is the list enabled for this tree and allowed to the current user? */
    private function listAvailable(Tree $tree): bool
    {
        return $this->ready && $this->module_service->findByComponent(ModuleListInterface::class, $tree, Auth::user())->contains($this);
    }

    /** All the sites of the tree, with the events the current user may see. */
    public function getListAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree = Validator::attributes($request)->tree();
        $user = Validator::attributes($request)->user();

        Auth::checkComponentAccess($this, ModuleListInterface::class, $tree, $user);

        $xref  = Validator::queryParams($request)->isXref()->string('xref', '');
        $fact  = Validator::queryParams($request)->string('fact', '');
        $sites = $this->ready ? $this->cachedSites($tree, $user) : [];

        $selected = null;
        if ($xref !== '' && preg_match(self::FACT_ID_PATTERN, $fact) === 1) {
            foreach ($sites as $n => $site) {
                foreach ($site['events'] as $event) {
                    if ($event['xref'] === $xref && $event['fact'] === $fact) {
                        $selected = $n;
                        break 2;
                    }
                }
            }
        }

        return $this->viewResponse($this->name() . '::sites', [
            'title'          => $this->listTitle(),
            'tree'           => $tree,
            'ready'          => $this->ready,
            'sites'          => $sites,
            'selected'       => $selected,
            'leaflet_config' => $this->leaflet_js_service->config(),
            'is_admin'       => Auth::isAdmin($user),
            'url_wiki_set'   => route('module', ['module' => $this->name(), 'action' => 'AdminWikiSet', 'tree' => $tree->name()]),
        ]);
    }

    /**
     * Events with an address, grouped by site. Only facts the current user may see take part, so that neither the
     * sites nor their counts reveal private data.
     *
     * @return list<array<string,mixed>> sites, those with more events first
     */
    /**
     * The sites as this visitor sees them, from the cache while nothing changed: the key holds the user (privacy
     * depends on who looks), the access level, the language and a stamp of the data (changes of the tree, saved
     * locations, aliases and pictures). An hour at most, for what the stamp does not see (privacy settings).
     */
    private function cachedSites(Tree $tree, UserInterface $user): array
    {
        $stamp = [
            self::VERSION,
            DB::table('change')->where('gedcom_id', '=', $tree->id())->max('change_id'),
            DB::table(Geocoder::TABLE_CACHE)->where('tree_id', '=', $tree->id())->selectRaw('COUNT(*) AS n, MAX(id) AS i, MAX(updated_at) AS u')->first(),
            DB::table(Geocoder::TABLE_ALIAS)->where('tree_id', '=', $tree->id())->selectRaw('COUNT(*) AS n, MAX(id) AS i')->first(),
            DB::table(Wiki::TABLE_LINK)->where('tree_id', '=', $tree->id())->selectRaw('COUNT(*) AS n, MAX(checked_at) AS c')->first(),
            DB::table(Wiki::TABLE_ITEM)->selectRaw('COUNT(*) AS n, MAX(fetched_at) AS f')->first(),
        ];
        $key = 'address-map-sites-' . $tree->id() . '-' . $user->id() . '-' . Auth::accessLevel($tree, $user) . '-'
            . preg_replace('/[^A-Za-z0-9_]/', '_', I18N::languageTag()) . '-' . md5((string) json_encode($stamp));

        return Registry::cache()->file()->remember($key, fn (): array => $this->sites($tree), self::LIST_CACHE_SECONDS);
    }

    private function sites(Tree $tree): array
    {
        Geocoder::preload($tree->id());
        Wiki::preload($tree->id());

        $events = [];
        $keys   = [];
        foreach ($this->recordsWithAddress($tree) as $record) {
            if (!($record instanceof Individual || $record instanceof Family) || !$record->canShow()) {
                continue;
            }
            foreach ($record->facts() as $fact) {
                $address = $this->address($fact);
                if (!$fact->canShow() || !Geocoder::isSearchable($address)) {
                    continue;
                }
                $place  = $fact->place()->gedcomName();
                $year   = $this->year($fact);
                $result = $this->locateFact($fact, false);
                $point  = $this->exactPoint($result, $place);

                [$rewritten] = Geocoder::applyAliases($tree->id(), $address, $place, $year);
                $keys[]      = ['text' => Geocoder::normalize($rewritten) . '|' . Geocoder::normalize($place), 'kind' => Geocoder::kind($rewritten), 'point' => $point, 'key' => Wiki::siteKey($rewritten, $place)];
                $events[]    = [
                    'xref'    => $record->xref(),
                    'fact'    => $fact->id(),
                    'url'     => $record->url(),
                    'label'   => self::plain($fact->label()),
                    'people'  => $this->people($record),
                    'date'    => self::plain($fact->date()->display($tree, null, true)),
                    'jd'      => $fact->date()->isOK() ? $fact->date()->minimumJulianDay() : PHP_INT_MAX,
                    'year'    => $year,
                    'address' => $address,
                    'rest'    => $this->addressRest($fact),
                    'place'   => $place,
                    'result'  => $result,
                    'rank'    => $this->rank($result, $point),
                ];
            }
        }

        $sites = [];
        foreach (Sites::group($keys) as $members) {
            usort($members, static fn (int $a, int $b): int => [$events[$a]['jd'], $events[$a]['label']] <=> [$events[$b]['jd'], $events[$b]['label']]);

            $names = [];
            $best  = null;
            foreach ($members as $i) {
                $names[$events[$i]['address']] = ($names[$events[$i]['address']] ?? 0) + 1;
                if ($best === null || $events[$i]['rank'] < $events[$best]['rank']) {
                    $best = $i;
                }
            }
            arsort($names);   // the most frequent spelling names the site (stable sort: ties keep the oldest)
            $years = array_filter(array_map(static fn (int $i): int => $events[$i]['year'], $members));
            $r     = $events[$best]['result'];

            $sites[] = [
                'name'      => (string) array_key_first($names),
                'spellings' => array_keys($names),
                'place'     => $events[$best]['place'],
                'kind'      => $keys[$best]['kind'],
                'latitude'  => $r['latitude'] ?? null,
                'longitude' => $r['longitude'] ?? null,
                'exact'     => $keys[$best]['point'] !== null,
                'from'      => $years === [] ? 0 : min($years),
                'to'        => $years === [] ? 0 : max($years),
                'wiki'      => Wiki::siteInfo($tree->id(), array_values(array_unique(array_map(static fn (int $i): string => $keys[$i]['key'], $members)))),
                'events'    => array_map(static function (int $i) use ($events): array {
                    $e = $events[$i];
                    unset($e['jd'], $e['rank'], $e['result']);

                    return $e;
                }, $members),
            ];
        }

        usort($sites, static fn (array $a, array $b): int => [count($b['events']), $a['name']] <=> [count($a['events']), $b['name']]);

        return $sites;
    }

    /**
     * Individuals and families that have an address (or coordinates) in their GEDCOM.
     *
     * @return iterable<\Fisharebest\Webtrees\GedcomRecord>
     */
    private function recordsWithAddress(Tree $tree): iterable
    {
        foreach (DB::table('individuals')->where('i_file', '=', $tree->id())->where(static fn ($q) => $q->where('i_gedcom', 'LIKE', "%\n2 ADDR%")->orWhere('i_gedcom', 'LIKE', "%\n2 NOTE %"))->pluck('i_id') as $xref) {
            $record = Registry::individualFactory()->make((string) $xref, $tree);
            if ($record !== null) {
                yield $record;
            }
        }
        foreach (DB::table('families')->where('f_file', '=', $tree->id())->where(static fn ($q) => $q->where('f_gedcom', 'LIKE', "%\n2 ADDR%")->orWhere('f_gedcom', 'LIKE', "%\n2 NOTE %"))->pluck('f_id') as $xref) {
            $record = Registry::familyFactory()->make((string) $xref, $tree);
            if ($record !== null) {
                yield $record;
            }
        }
    }

    /**
     * The point of a location, only if it is the site itself (not a street, an area or the town).
     *
     * @param array<string,mixed>|null $result
     *
     * @return array{0:float,1:float}|null
     */
    private function exactPoint(array|null $result, string $place): array|null
    {
        if ($result === null || $result['latitude'] === null || $result['longitude'] === null) {
            return null;
        }
        $point = [(float) $result['latitude'], (float) $result['longitude']];

        return match ($result['source']) {
            'coord'                 => $point,
            'manual', 'osm', 'ohm'  => $result['accuracy'] === 'exact' ? $point : null,
            // Coordinates in the event are often those of the town: they say nothing about the site.
            'fact'            => ($town = Geocoder::placePoint($place)) !== null && Sites::metres($point, $town) <= self::SAME_AS_PLACE_M ? null : $point,
            default           => null,
        };
    }

    /**
     * Which event gives the site its point: a correction by hand first, the town last.
     *
     * @param array<string,mixed>|null    $result
     * @param array{0:float,1:float}|null $point
     */
    private function rank(array|null $result, array|null $point): int
    {
        if ($result === null || $result['latitude'] === null) {
            return 9;
        }
        if ($point !== null) {
            return ['manual' => 0, 'fact' => 1, 'coord' => 2][$result['source']] ?? 3;
        }

        return ['street' => 4, 'area' => 5][$result['accuracy']] ?? 6;
    }

    /**
     * People of an event whose names the current user may see.
     *
     * @return list<array{name:string,url:string}>
     */
    private function people(Individual|Family $record): array
    {
        $people = $record instanceof Family ? array_filter([$record->husband(), $record->wife()]) : [$record];
        $list   = [];
        foreach ($people as $person) {
            if ($person->canShowName()) {
                $list[] = ['name' => self::plain($person->fullName()), 'url' => $person->url()];
            }
        }

        return $list;
    }

    // ---------------------------------------------------------------- facts

    /**
     * Facts of the individual and of their families (marriage…) with a usable address or their own coordinates.
     *
     * @return Collection<int,Fact>
     */
    private function factsWithAddress(Individual $individual): Collection
    {
        $facts = $individual->facts();
        foreach ($individual->spouseFamilies() as $family) {
            $facts = $facts->merge($family->facts());
        }

        return Fact::sortFacts($facts)->filter(fn (Fact $f): bool => $f->canShow() && $this->hasData($f));
    }

    private function hasData(Fact $fact): bool
    {
        return Geocoder::isSearchable($this->address($fact)) || $this->ownCoordinates($fact) !== null;
    }

    /**
     * Coordinates stored in the fact itself (PLAC → MAP → LATI/LONG).
     *
     * @return array{0:float,1:float}|null
     */
    private function ownCoordinates(Fact $fact): array|null
    {
        $lat = $fact->latitude();
        $lon = $fact->longitude();

        return $lat === null || $lon === null || abs($lat) > 90 || abs($lon) > 180 ? null : [$lat, $lon];
    }

    /** First line of the fact's note (inline or linked), if visible: it often names the church. */
    private function note(Fact $fact): string
    {
        $text = '';
        if (preg_match('/\n2 NOTE @(' . Gedcom::REGEX_XREF . ')@/', $fact->gedcom(), $m) === 1) {
            $note = Registry::noteFactory()->make($m[1], $fact->record()->tree());
            $text = $note !== null && $note->canShow() ? $note->getNote() : '';
        } elseif (preg_match('/\n2 NOTE (.+)/', $fact->gedcom(), $m) === 1) {
            $text = $m[1];
        }

        return mb_substr(trim(strip_tags(explode("\n", $text)[0])), 0, 160);
    }

    /**
     * Location of a fact: its own coordinates if it has them; otherwise the geocoder.
     *
     * @return array<string,mixed>|null
     */
    private function locateFact(Fact $fact, bool $external, bool $refresh = false): array|null
    {
        $own = $this->ownCoordinates($fact);
        if ($own !== null) {
            return [
                'latitude' => $own[0], 'longitude' => $own[1], 'source' => 'fact', 'accuracy' => 'exact',
                'details' => '', 'validity' => '', 'aliases' => [], 'provisional' => false,
            ];
        }
        $address = $this->address($fact);
        if (!Geocoder::isSearchable($address)) {
            return null;
        }
        $tree = $fact->record()->tree();

        return Geocoder::locate(
            $tree->id(),
            $address,
            $fact->place()->gedcomName(),
            $this->year($fact),
            $external,
            $refresh,
            $this->contact(),
            $this->canCorrect($tree),
            $external ? $this->quota() : null,
        );
    }

    /** First line of ADDR (or ADR1 when ADDR is empty). */
    private function address(Fact $fact): string
    {
        $own = $this->ownAddress($fact);

        return $own !== '' ? $own : $this->siteFromNote($fact);
    }

    /** First line of the address of the fact (ADDR, or ADR1). */
    private function ownAddress(Fact $fact): string
    {
        $first = trim(explode("\n", $fact->attribute('ADDR'))[0]);
        if ($first === '' && preg_match('/\n3 ADR1 (.+)/', $fact->gedcom(), $m) === 1) {
            $first = trim($m[1]);
        }

        return mb_substr($first, 0, 255);
    }

    /**
     * Without an address, many events name their church, cemetery or hospital in a note
     * ("Parroquia Nuestra Señora de la Salud"): that first line is used as the address. Only if it names such a site.
     */
    private function siteFromNote(Fact $fact): string
    {
        $text = rtrim($this->note($fact), " .;,");

        return $text !== '' && Geocoder::kind($text) !== 'house' ? $text : '';
    }

    /** Rest of the address (CONT lines: plot, row, grave…), only for display. */
    private function addressRest(Fact $fact): string
    {
        $lines = explode("\n", $fact->attribute('ADDR'));
        array_shift($lines);

        return mb_substr(trim(implode(' · ', array_filter(array_map('trim', $lines)))), 0, 255);
    }

    private function year(Fact $fact): int
    {
        return $fact->date()->isOK() ? $fact->date()->minimumDate()->year() : 0;
    }

    /**
     * Corrections by hand change what everybody sees at once, without webtrees' moderation: only moderators, or
     * editors whose changes are accepted automatically, may save or delete them.
     */
    /** A pending change of an editor whose changes are moderated. */
    private function unapproved(Fact $fact, Tree $tree): bool
    {
        return $fact->isPendingAddition() && !$this->canCorrect($tree);
    }

    private function canCorrect(Tree $tree): bool
    {
        $user = Auth::user();

        return Auth::isModerator($tree, $user) || (Auth::isEditor($tree, $user) && $user->getPreference(UserInterface::PREF_AUTO_ACCEPT_EDITS) === '1');
    }

    /**
     * Only what the map needs; no URLs or names of the record itself.
     *
     * @return array<string,mixed>
     */
    private function factData(Fact $fact, Individual|null $individual): array
    {
        $record = $fact->record();
        $with   = '';
        if ($record instanceof Family && $individual !== null) {
            $spouse = $record->spouse($individual);
            if ($spouse instanceof Individual && $spouse->canShowName()) {
                $with = self::plain($spouse->fullName());
            }
        }

        return [
            'id'      => $fact->id(),
            'xref'    => $record->xref(),
            'label'   => self::plain($fact->label()),
            'with'    => $with,
            'date'    => self::plain($fact->date()->display($record->tree(), null, true)),
            'year'    => $this->year($fact),
            'address' => $this->address($fact),
            'rest'    => $this->addressRest($fact),
            'place'   => $fact->place()->gedcomName(),
            'note'    => $this->ownAddress($fact) === '' && $this->siteFromNote($fact) !== '' ? '' : $this->note($fact),
            'result'  => $result = $this->locateFact($fact, false),
        ] + $this->wikiData($fact, $result);
    }

    /**
     * Saved Wikipedia data of the fact's site, and whether it still has to be looked up.
     *
     * @param array<string,mixed>|null $result
     *
     * @return array{wiki:array<string,mixed>|null,wiki_pending:bool}
     */
    private function wikiData(Fact $fact, array|null $result): array
    {
        $address = $this->address($fact);
        if (!Geocoder::isSearchable($address)) {
            return ['wiki' => null, 'wiki_pending' => false];
        }
        [$tree_id, $key, $kind, $point] = $this->wikiSite($fact, $result);

        return [
            'wiki'         => Wiki::siteInfo($tree_id, [$key]),
            'wiki_pending' => Wiki::pending($tree_id, $key, $kind, $point !== null),
        ];
    }

    /**
     * @param array<string,mixed>|null $result
     *
     * @return array{0:int,1:string,2:string,3:array{0:float,1:float}|null} tree id, site key, kind, exact point
     */
    private function wikiSite(Fact $fact, array|null $result): array
    {
        $tree_id     = $fact->record()->tree()->id();
        $place       = $fact->place()->gedcomName();
        [$rewritten] = Geocoder::applyAliases($tree_id, $this->address($fact), $place, $this->year($fact));

        return [$tree_id, Wiki::siteKey($rewritten, $place), Geocoder::kind($rewritten), $this->exactPoint($result, $place)];
    }

    private function findFact(Tree $tree, string $xref, string $fact_id): Fact|null
    {
        // Only events of individuals and families (not the address of a submitter, a repository…).
        $record = Registry::gedcomRecordFactory()->make($xref, $tree);
        if (!($record instanceof Individual || $record instanceof Family) || !$record->canShow()) {
            return null;
        }

        return $record->facts()->first(static fn (Fact $f): bool => $f->id() === $fact_id && $f->canShow());
    }

    /**
     * Validated (tree, fact) of an editor's request, or an error response.
     *
     * @return array{0:Tree,1:Fact}|ResponseInterface
     */
    /** webtrees already refuses "Admin" actions to non-administrators (any case); checked here again on purpose. */
    private function requireAdmin(): void
    {
        if (!Auth::isAdmin()) {
            throw new HttpAccessDeniedException();
        }
    }

    private function editorRequest(ServerRequestInterface $request): array|ResponseInterface
    {
        if (!$this->ready) {
            return response(['error' => I18N::translate('The module is not ready: its tables could not be created. See the error log.')], 503);
        }
        $tree = Validator::attributes($request)->tree();
        $user = Validator::attributes($request)->user();
        if (!Auth::isEditor($tree, $user) || $this->accessLevel($tree, ModuleTabInterface::class) < Auth::accessLevel($tree, $user)) {
            return response(['error' => I18N::translate('Only editors can do this.')], 403);
        }
        try {
            $xref    = Validator::parsedBody($request)->isXref()->string('xref');
            $fact_id = Validator::parsedBody($request)->string('fact_id');
        } catch (Throwable) {
            return response(['error' => I18N::translate('Invalid data.')], 400);
        }
        if (preg_match(self::FACT_ID_PATTERN, $fact_id) !== 1) {
            return response(['error' => I18N::translate('Invalid data.')], 400);
        }
        $fact = $this->findFact($tree, $xref, $fact_id);
        if ($fact === null) {
            return response(['error' => I18N::translate('The event was not found.')], 404);
        }

        return [$tree, $fact];
    }

    /**
     * Per-user limit of external requests, counted when a request is really sent (not for cached answers).
     * A counter per clock hour, "hour:count": it always fits in a user preference (255 characters).
     * Returns a callable for Geocoder::locate() and Wiki::enrich().
     */
    private function quota(): callable
    {
        return static function (): bool {
            $user = Auth::user();
            $hour = intdiv(time(), 3600);
            $n    = 0;
            if (preg_match('/^(\d{1,10}):(\d{1,6})$/D', $user->getPreference('address-map-requests', ''), $m) === 1 && (int) $m[1] === $hour) {
                $n = (int) $m[2];
            }
            if ($n >= self::LOOKUPS_PER_HOUR) {
                return false;
            }
            $user->setPreference('address-map-requests', $hour . ':' . ($n + 1));

            return true;
        };
    }

    /** Error response for a lookup that could not be done now. */
    private function unavailable(UnavailableException $ex, bool $wiki = false): ResponseInterface
    {
        return match ($ex->reason) {
            UnavailableException::REASON_SERVICE => $wiki
                ? response(['error' => I18N::translate('Wikimedia is not answering. Lookups of pictures are paused for a while.')], 503)
                : response(['error' => I18N::translate('The geocoding service is not answering. Lookups are paused for a while.')], 503),
            UnavailableException::REASON_QUOTA => response(['error' => I18N::translate('Too many lookups. Try again later.')], 429),
            UnavailableException::REASON_LOCK  => response(['error' => I18N::translate('The module cannot write in the data folder of webtrees.')], 503),
            default                            => response(['error' => I18N::translate('The geocoding service is not answering. Lookups are paused for a while.')], 503),
        };
    }

    private function contact(): string
    {
        return $this->getPreference('contact_email', '');
    }

    // ---------------------------------------------------------------- actions (AJAX)

    /** Locate (or locate again) the address of a fact. Editors only. */
    public function postLocateAction(ServerRequestInterface $request): ResponseInterface
    {
        $checked = $this->editorRequest($request);
        if ($checked instanceof ResponseInterface) {
            return $checked;
        }
        [$tree, $fact] = $checked;
        $refresh       = Validator::parsedBody($request)->boolean('refresh', false);

        // A change nobody approved yet: shown with what is saved (or the place), without searching nor saving.
        if ($this->unapproved($fact, $tree)) {
            return response(['result' => $this->locateFact($fact, false)]);
        }

        try {
            $result = $this->locateFact($fact, true, $refresh);
        } catch (BusyException) {
            return response(['error' => I18N::translate('Busy. Trying again…'), 'retry' => true], 429);
        } catch (UnavailableException $ex) {
            return $this->unavailable($ex);
        }
        if ($refresh) {
            Log::addEditLog('Address map: searched again ' . $fact->record()->xref() . ' ' . $fact->tag() . ' “' . $this->address($fact) . '”', $tree);
        }

        return response(['result' => $result]);
    }

    /** Look up the picture and Wikipedia article of the fact's site, if not saved yet. Editors only. */
    public function postWikiAction(ServerRequestInterface $request): ResponseInterface
    {
        $checked = $this->editorRequest($request);
        if ($checked instanceof ResponseInterface) {
            return $checked;
        }
        [$tree, $fact] = $checked;
        if (!Geocoder::isSearchable($this->address($fact))) {
            return response(['wiki' => null]);
        }
        // A change nobody approved yet (its coordinates, its address) must not choose the picture of a site for everybody.
        if ($this->unapproved($fact, $tree)) {
            return response(['wiki' => null]);
        }
        $result = $this->locateFact($fact, false);
        [$tree_id, $key, $kind, $point] = $this->wikiSite($fact, $result);

        try {
            Wiki::enrich($tree_id, $key, Geocoder::applyAliases($tree_id, $this->address($fact), $fact->place()->gedcomName(), $this->year($fact))[0], $fact->place()->gedcomName(), $kind, $point, $this->quota());
        } catch (BusyException) {
            return response(['error' => I18N::translate('Busy. Trying again…'), 'retry' => true], 429);
        } catch (UnavailableException $ex) {
            return $this->unavailable($ex, true);
        }

        return response(['wiki' => Wiki::siteInfo($tree_id, [$key])]);
    }

    /**
     * An administrator chooses the Wikidata item of a site (by one of its events): a Q-id, a link to an item of
     * Wikidata or to a picture of Wikimedia Commons, "none" or "auto".
     * Administrators only (webtrees refuses actions with "Admin" in the name to everybody else).
     */
    public function postAdminWikiSetAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireAdmin();
        $checked = $this->editorRequest($request);
        if ($checked instanceof ResponseInterface) {
            return $checked;
        }
        [$tree, $fact] = $checked;
        $choice        = trim(Validator::parsedBody($request)->string('qid', ''));
        $file          = null;
        if (preg_match('~^https?://(?:www\.|m\.)?wikidata\.org/wiki/(Q[1-9][0-9]{0,11})$~D', $choice, $m) === 1) {
            $choice = $m[1];
        } elseif (preg_match('~^https?://commons\.(?:m\.)?wikimedia\.org/wiki/(?:File|Archivo):([^?#/]+)$~D', $choice, $m) === 1) {
            $file = 'File:' . str_replace('_', ' ', rawurldecode($m[1]));
        } elseif (preg_match('~^(?:File|Archivo):(.+)$~D', $choice, $m) === 1) {
            $file = 'File:' . str_replace('_', ' ', $m[1]);
        }
        if ($file === null) {
            $choice = strtoupper($choice);
        }
        if (!Geocoder::isSearchable($this->address($fact)) || !($file !== null ? Wiki::isFileTitle($file) : ($choice === 'NONE' || $choice === 'AUTO' || Wiki::isEntity($choice)))) {
            return response(['error' => I18N::translate('Invalid data.')], 400);
        }
        [$tree_id, $key] = $this->wikiSite($fact, $this->locateFact($fact, false));

        if ($file !== null) {
            try {
                $choice = Wiki::fetchFileByTitle($file, $this->quota());
            } catch (BusyException) {
                return response(['error' => I18N::translate('Busy. Trying again…'), 'retry' => true], 429);
            } catch (UnavailableException $ex) {
                return $this->unavailable($ex, true);
            }
            if ($choice === '') {
                return response(['error' => I18N::translate('There is no such picture on Wikimedia Commons.')], 400);
            }
        }

        Wiki::setManual($tree_id, $key, match ($choice) { 'NONE' => '', 'AUTO' => null, default => $choice });
        Log::addEditLog('Address map: Wikidata of “' . $this->address($fact) . '” set to ' . $choice, $tree);

        try {
            if (Wiki::isEntity($choice)) {
                Wiki::fetchChosen($choice, $this->quota());
            }
        } catch (BusyException) {
            return response(['error' => I18N::translate('Busy. Trying again…'), 'retry' => true], 429);
        } catch (UnavailableException $ex) {
            return $this->unavailable($ex, true);
        }

        return response(['wiki' => Wiki::siteInfo($tree_id, [$key])]);
    }

    /** Save the position chosen by hand (a dragged marker). Editors only. */
    public function postCorrectAction(ServerRequestInterface $request): ResponseInterface
    {
        $checked = $this->editorRequest($request);
        if ($checked instanceof ResponseInterface) {
            return $checked;
        }
        [$tree, $fact] = $checked;
        if (!$this->canCorrect($tree)) {
            return response(['error' => I18N::translate('Only moderators, or editors whose changes are accepted automatically, can correct a position.')], 403);
        }

        // "confirm": the saved approximate point is right as it is; it keeps its accuracy (not an exact point).
        $confirm  = Validator::parsedBody($request)->boolean('confirm', false);
        $accuracy = 'exact';
        if ($confirm) {
            $current = $this->locateFact($fact, false);
            if ($current === null || $current['provisional'] || $current['latitude'] === null || $current['longitude'] === null || !in_array($current['source'], ['osm', 'ohm', 'place'], true)) {
                return response(['error' => I18N::translate('Invalid data.')], 400);
            }
            $lat      = (float) $current['latitude'];
            $lon      = (float) $current['longitude'];
            $accuracy = $current['source'] === 'place' ? 'place' : (string) $current['accuracy'];
        } else {
            try {
                $lat = Validator::parsedBody($request)->float('lat');
                $lon = Validator::parsedBody($request)->float('lon');
            } catch (Throwable) {
                return response(['error' => I18N::translate('Invalid data.')], 400);
            }
        }
        $address = $this->address($fact);
        if (!is_finite($lat) || !is_finite($lon) || abs($lat) > 90 || abs($lon) > 180 || !Geocoder::isSearchable($address) || $this->ownCoordinates($fact) !== null) {
            return response(['error' => I18N::translate('Invalid data.')], 400);
        }

        Geocoder::correct($tree->id(), $address, $fact->place()->gedcomName(), $this->year($fact), $lat, $lon, $accuracy);
        Log::addEditLog('Address map: ' . ($confirm ? 'approximate position checked by hand ' : 'position corrected by hand ') . $fact->record()->xref() . ' ' . $fact->tag() . ' “' . $address . '” ' . round($lat, 6) . ',' . round($lon, 6), $tree);

        return response(['result' => $this->locateFact($fact, false)]);
    }

    // ---------------------------------------------------------------- administration

    private function selectedTree(ServerRequestInterface $request): Tree|null
    {
        $trees = $this->tree_service->all();
        $name  = Validator::queryParams($request)->string('tree_name', '');

        return $trees->get($name) ?? $trees->first();
    }

    /** Located, but only the street, the area or the point of the place (or not at all): worth a look by hand. */
    private static function needsReview(array|null $result): bool
    {
        if ($result === null || $result['provisional']) {
            return false;
        }

        return in_array($result['source'], ['place', 'none'], true)
            || (in_array($result['source'], ['osm', 'ohm'], true) && $result['accuracy'] !== 'exact');
    }

    private function adminUrl(Tree|null $tree): string
    {
        return route('module', ['module' => $this->name(), 'action' => 'Admin', 'tree_name' => $tree?->name()]);
    }

    public function getAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireAdmin();
        $this->layout = 'layouts/administration';
        $tree         = $this->selectedTree($request);
        $items        = [];
        $total        = 0;
        $page         = max(1, Validator::queryParams($request)->integer('page', 1));
        $counts       = [];
        $wiki_pending = [];
        $review_mode  = Validator::queryParams($request)->boolean('review', false);
        $review       = [];   // located, but not exactly: one row per saved location, with its number of events

        if ($tree instanceof Tree) {
            Geocoder::preload($tree->id());
            Wiki::preload($tree->id());
            // Light list of all events with an address (sorted); only one page is located and shown.
            $all   = [];
            $xrefs = DB::table('individuals')->where('i_file', '=', $tree->id())
                ->where(static fn ($q) => $q->where('i_gedcom', 'LIKE', "%\n2 ADDR%")->orWhere('i_gedcom', 'LIKE', "%\n4 LATI%")->orWhere('i_gedcom', 'LIKE', "%\n2 NOTE %"))
                ->pluck('i_id')
                ->merge(DB::table('families')->where('f_file', '=', $tree->id())
                    ->where(static fn ($q) => $q->where('f_gedcom', 'LIKE', "%\n2 ADDR%")->orWhere('f_gedcom', 'LIKE', "%\n4 LATI%")->orWhere('f_gedcom', 'LIKE', "%\n2 NOTE %"))
                    ->pluck('f_id'))
                ->unique();

            foreach ($xrefs as $xref) {
                $record = Registry::gedcomRecordFactory()->make((string) $xref, $tree);
                if ($record === null) {
                    continue;
                }
                foreach ($record->facts() as $fact) {
                    if ($this->hasData($fact)) {
                        $all[] = [$fact->place()->gedcomName(), $this->address($fact), $record, $fact];
                    }
                }
            }
            usort($all, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

            // Sites still without a picture lookup (one event per site), for the button of the page.
            // Sites still without a picture lookup (one event per site), and locations to review.
            $seen        = [];
            $review_keys = [];
            foreach ($all as [$place, $address, $record, $fact]) {
                if (!Geocoder::isSearchable($address) || !($record instanceof Individual || $record instanceof Family)) {
                    continue;
                }
                $result = $this->locateFact($fact, false);
                [$tree_id, $key, $kind, $point] = $this->wikiSite($fact, $result);
                if (!isset($seen[$key]) && Wiki::pending($tree_id, $key, $kind, $point !== null)) {
                    $wiki_pending[] = ['xref' => $record->xref(), 'fact_id' => $fact->id(), 'address' => $address];
                }
                $seen[$key] = true;
                if (self::needsReview($result)) {
                    $rk = implode("\n", [$address, $place, (string) $result['latitude'], (string) $result['longitude']]);
                    if (isset($review_keys[$rk])) {
                        $review[$review_keys[$rk]][2]++;
                    } else {
                        $review_keys[$rk] = count($review);
                        $review[]         = [$record, $fact, 1];
                    }
                }
            }
            $total = count($all);
            $page  = min($page, max(1, (int) ceil($total / self::ADMIN_PAGE_SIZE)));

            if ($review_mode) {
                foreach (array_slice($review, 0, self::REVIEW_MAX) as [$record, $fact, $events]) {
                    $items[] = ['name' => self::plain($record->fullName()), 'url' => $record->url(), 'events' => $events] + $this->factData($fact, null);
                }
            } else {
                foreach (array_slice($all, ($page - 1) * self::ADMIN_PAGE_SIZE, self::ADMIN_PAGE_SIZE) as [, , $record, $fact]) {
                    $items[] = ['name' => self::plain($record->fullName()), 'url' => $record->url()] + $this->factData($fact, null);
                }
            }

            // Saved locations of the tree, by accuracy (one query).
            $counts = DB::table(Geocoder::TABLE_CACHE)->where('tree_id', '=', $tree->id())
                ->groupBy('source', 'accuracy')
                ->select(['source', 'accuracy', new Expression('COUNT(*) AS n')])
                ->get()
                ->all();
        }

        return $this->viewResponse($this->name() . '::admin', [
            'title'          => $this->title(),
            'tree'           => $tree,
            'trees'          => $this->tree_service->all(),
            'items'          => $items,
            'total'          => $total,
            'page'           => $page,
            'pages'          => max(1, (int) ceil($total / self::ADMIN_PAGE_SIZE)),
            'counts'         => $counts,
            'blocked_until'  => Geocoder::blockedUntil(),
            'wiki_blocked'   => Geocoder::blockedUntil('wiki'),
            'wiki_pending'   => $wiki_pending,
            'url_wiki'       => $tree instanceof Tree ? route('module', ['module' => $this->name(), 'action' => 'Wiki', 'tree' => $tree->name()]) : '',
            'aliases'        => $tree instanceof Tree ? DB::table(Geocoder::TABLE_ALIAS)->where('tree_id', '=', $tree->id())->orderBy('place')->orderBy('old_name')->get() : new Collection(),
            'cache_count'    => $tree instanceof Tree ? DB::table(Geocoder::TABLE_CACHE)->where('tree_id', '=', $tree->id())->count() : 0,
            'contact'        => $this->contact(),
            'auto'           => $this->autoEnabled(),
            'auto_state'     => AutoState::read(),
            'module'         => $this->name(),
            'url_admin'      => $this->adminUrl($tree),
            'url_alias'      => route('module', ['module' => $this->name(), 'action' => 'AdminAlias', 'tree_name' => $tree?->name()]),
            'url_settings'   => route('module', ['module' => $this->name(), 'action' => 'AdminSettings', 'tree_name' => $tree?->name()]),
            'url_clear'      => route('module', ['module' => $this->name(), 'action' => 'AdminClearCache', 'tree_name' => $tree?->name()]),
            'url_locate'     => $tree instanceof Tree ? route('module', ['module' => $this->name(), 'action' => 'Locate', 'tree' => $tree->name()]) : '',
            'url_correct'    => $tree instanceof Tree ? route('module', ['module' => $this->name(), 'action' => 'Correct', 'tree' => $tree->name()]) : '',
            'review'         => $review_mode,
            'review_count'   => count($review),
            'review_max'     => self::REVIEW_MAX,
            'leaflet_config' => $this->leaflet_js_service->config(),
        ]);
    }

    /** Add or delete a street alias of the selected tree. Administrators only. */
    public function postAdminAliasAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireAdmin();
        if (!$this->ready) {
            return redirect($this->getConfigLink());
        }
        $tree = $this->selectedTree($request);
        if (!$tree instanceof Tree) {
            return redirect($this->getConfigLink());
        }
        $body   = Validator::parsedBody($request);
        $delete = $body->integer('delete', 0);

        if ($delete > 0) {
            DB::table(Geocoder::TABLE_ALIAS)->where('tree_id', '=', $tree->id())->where('id', '=', $delete)->delete();
            Log::addConfigurationLog('Address map: street alias ' . $delete . ' deleted', $tree);
        } else {
            $old  = trim($body->string('old_name', ''));
            $new  = trim($body->string('new_name', ''));
            $from = trim($body->string('from_year', ''));
            $to   = trim($body->string('to_year', ''));
            if (mb_strlen($old) >= 2 && $new !== '') {
                DB::table(Geocoder::TABLE_ALIAS)->insert([
                    'tree_id'   => $tree->id(),
                    'place'     => mb_substr(trim($body->string('place', '')), 0, 120),
                    'old_name'  => mb_substr($old, 0, 120),
                    'new_name'  => mb_substr($new, 0, 120),
                    'from_year' => preg_match('/^\d{1,4}$/', $from) === 1 ? (int) $from : null,
                    'to_year'   => preg_match('/^\d{1,4}$/', $to) === 1 ? (int) $to : null,
                    'note'      => mb_substr(trim($body->string('note', '')), 0, 255),
                ]);
                Log::addConfigurationLog('Address map: street alias added “' . mb_substr($old, 0, 120) . '” → “' . mb_substr($new, 0, 120) . '”', $tree);
            }
        }

        AutoState::reset();

        return redirect($this->adminUrl($tree));
    }

    /** Save the settings. Administrators only. */
    public function postAdminSettingsAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireAdmin();
        $email = trim(Validator::parsedBody($request)->string('contact_email', ''));
        $this->setPreference('contact_email', filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? mb_substr($email, 0, 120) : '');
        $this->setPreference('auto', Validator::parsedBody($request)->boolean('auto', false) ? '1' : '0');
        AutoState::reset();
        Log::addConfigurationLog('Address map: settings saved');

        return redirect($this->adminUrl($this->selectedTree($request)));
    }

    /** Empty the cache of the selected tree (automatic results; with "all", also manual corrections). Administrators only. */
    public function postAdminClearCacheAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireAdmin();
        if (!$this->ready) {
            return redirect($this->getConfigLink());
        }
        $tree = $this->selectedTree($request);
        if ($tree instanceof Tree) {
            $query = DB::table(Geocoder::TABLE_CACHE)->where('tree_id', '=', $tree->id());
            if (!Validator::parsedBody($request)->boolean('all', false)) {
                $query->where('source', '<>', 'manual');
            }
            $deleted = $query->delete();
            Log::addConfigurationLog('Address map: ' . $deleted . ' saved locations forgotten', $tree);
            AutoState::reset();
        }

        return redirect($this->adminUrl($tree));
    }

    // ---------------------------------------------------------------- automatic lookups

    /**
     * Everything is located and illustrated without anybody pressing a button: while a run is due, every page asks
     * the server (in the background, after the page has loaded) to do a few seconds of work. One run at a time, the
     * same pace and pauses as the lookups by hand, and a limit per hour. Nothing is shown to the visitor.
     */
    private function autoEnabled(): bool
    {
        return $this->getPreference('auto', '1') === '1';
    }

    public function bodyContent(): string
    {
        try {
            if (!$this->ready || !$this->autoEnabled() || !AutoState::due()) {
                return '';
            }
            $url = route('module', ['module' => $this->name(), 'action' => 'Work']);
        } catch (Throwable) {
            return '';
        }

        return '<script>setTimeout(function () { try { fetch(' . json_encode($url, self::JSON_FLAGS) . ', {credentials: "same-origin", keepalive: true}).catch(function () {}); } catch (e) {} }, 2000);</script>';
    }

    /** A few seconds of automatic work, if due. Anybody may ask: what it does does not depend on who asks. */
    public function getWorkAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->ready && $this->autoEnabled() && AutoState::due()) {
            try {
                $this->work();
            } catch (Throwable $ex) {
                Log::addErrorLog('Address map: automatic lookups: ' . $ex->getMessage());
            }
        }

        return response('', 204);
    }

    private function work(): void
    {
        $lock = AutoState::lock();
        if ($lock === null) {
            return;
        }
        try {
            $state = AutoState::read();
            if ($state['next'] > time()) {
                return;
            }
            ignore_user_abort(true);
            if (function_exists('set_time_limit')) {
                @set_time_limit(self::AUTO_BUDGET + 60);
            }
            // Nobody else starts while this run works, even if it dies half way.
            $state['next'] = time() + self::AUTO_PAUSE;
            AutoState::write($state);

            $deadline = microtime(true) + self::AUTO_BUDGET;
            if ($state['todo'] === []) {
                $state['todo']  = $this->autoTodo();
                $state['built'] = time();
                // On a slow database the list alone may take the whole budget: half of it is left for lookups.
                $deadline = max($deadline, microtime(true) + self::AUTO_BUDGET / 2);
                if (function_exists('set_time_limit')) {
                    @set_time_limit(self::AUTO_BUDGET + 60);
                }
            }
            $state['stopped'] = '';

            $quota = static function () use (&$state): bool {
                $hour = intdiv(time(), 3600);
                if ($state['hour'] !== $hour) {
                    $state['hour'] = $hour;
                    $state['n']    = 0;
                }
                if ($state['n'] >= self::AUTO_PER_HOUR) {
                    return false;
                }
                $state['n']++;

                return true;
            };

            $pause = false;
            while ($state['todo'] !== [] && microtime(true) < $deadline) {
                $item = $state['todo'][0];
                try {
                    $located = $this->autoItem($item, $quota);
                } catch (BusyException) {
                    break;   // somebody is locating by hand: next time
                } catch (UnavailableException $ex) {
                    $state['stopped'] = $ex->reason;
                    $pause            = true;
                    break;
                }
                array_shift($state['todo']);
                $state['located']  += $located[0];
                $state['pictures'] += $located[1];
            }

            $state['last'] = time();
            $state['next'] = time() + ($pause ? self::AUTO_PAUSE : ($state['todo'] === [] ? self::AUTO_IDLE : self::AUTO_AGAIN));
            AutoState::write($state);
        } finally {
            AutoState::unlock($lock);
        }
    }

    /**
     * Locate one address (if not saved yet) and look up the picture of its site (if needed).
     *
     * @param array{t:int,a:string,p:string,y:int} $item
     *
     * @return array{0:int,1:int} located (0/1), picture looked up (0/1)
     *
     * @throws BusyException|UnavailableException
     */
    private function autoItem(array $item, callable $quota): array
    {
        $before  = Geocoder::locate($item['t'], $item['a'], $item['p'], $item['y'], false);
        $located = 0;
        if ($before === null || ($before['provisional'] ?? false)) {
            $before  = Geocoder::locate($item['t'], $item['a'], $item['p'], $item['y'], true, false, $this->contact(), false, $quota);
            $located = 1;
        }

        [$rewritten] = Geocoder::applyAliases($item['t'], $item['a'], $item['p'], $item['y']);
        $key         = Wiki::siteKey($rewritten, $item['p']);
        $kind        = Geocoder::kind($rewritten);
        $point       = $this->exactPoint($before, $item['p']);
        if (!Wiki::pending($item['t'], $key, $kind, $point !== null)) {
            return [$located, 0];
        }
        try {
            Wiki::enrich($item['t'], $key, $rewritten, $item['p'], $kind, $point, $quota);
        } catch (UnavailableException $ex) {
            if ($ex->reason === UnavailableException::REASON_SERVICE) {
                return [$located, 0];   // Wikimedia paused: the picture is looked up again in the next round
            }
            throw $ex;
        }

        return [$located, 1];
    }

    /**
     * What is still to do in all trees: addresses without a saved location, and sites without a picture lookup.
     * Only approved data (pending changes wait for their moderator); every fact, whatever its privacy, because
     * nothing of it is shown here.
     *
     * @return list<array{t:int,a:string,p:string,y:int}>
     */
    private function autoTodo(): array
    {
        $todo = [];
        $seen = [];
        // All imported trees, also the private ones: TreeService only gives those that the visitor may see.
        $trees = DB::table('gedcom')->where('gedcom_id', '>', 0)->where('imported', '=', 1)->get()->map(Tree::fromDB(...));
        foreach ($trees as $tree) {
            Geocoder::preload($tree->id());
            Wiki::preload($tree->id());
            foreach ($this->recordsWithAddress($tree) as $record) {
                foreach ($record->facts([], false, Auth::PRIV_HIDE) as $fact) {
                    if ($fact->isPendingAddition() || $fact->isPendingDeletion()) {
                        continue;
                    }
                    $address = $this->address($fact);
                    if (!Geocoder::isSearchable($address)) {
                        continue;
                    }
                    $place  = $fact->place()->gedcomName();
                    $year   = $this->year($fact);
                    $result = $this->locateFact($fact, false);
                    $todo_location = $result === null || ($result['provisional'] ?? false);

                    [$rewritten] = Geocoder::applyAliases($tree->id(), $address, $place, $year);
                    $key         = Wiki::siteKey($rewritten, $place);
                    $todo_wiki   = !$todo_location && Wiki::pending($tree->id(), $key, Geocoder::kind($rewritten), $this->exactPoint($result, $place) !== null);
                    if (!$todo_location && !$todo_wiki) {
                        continue;
                    }
                    // One entry per location to find, and per site whose picture is missing.
                    $id = $tree->id() . '|' . ($todo_location ? Geocoder::normalize($rewritten) . '|' . Geocoder::normalize($place) . '|' . $year : $key);
                    if (isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    $todo[]    = ['t' => $tree->id(), 'a' => $address, 'p' => $place, 'y' => $year];
                    if (count($todo) >= self::AUTO_MAX_TODO) {
                        return $todo;
                    }
                }
            }
        }

        return $todo;
    }
}
