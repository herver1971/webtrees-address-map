<?php

/**
 * Address map for webtrees: geocoding of event addresses (ADDR), with historical data.
 *
 * Lookup order for the address of an event of year Y at place P:
 *   1. A manual correction saved by an editor (always wins).
 *   2. Street aliases (table address_map_alias): "old street name" → "current name", by place and years.
 *   3. If Y < 1970: OpenHistoricalMap, discarding objects that did not exist in Y (start_date / end_date).
 *   4. OpenStreetMap / Nominatim (which also matches old_name).
 *   5. Otherwise: the coordinates of the place (PLAC), flagged as approximate.
 * Every result (also 5) is cached per tree, so each address is looked up only once.
 *
 * Only the first line of the address and the place name are sent to the external services: never names or dates.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace LopezRocchi\Webtrees\AddressMap;

use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Log;
use Fisharebest\Webtrees\PlaceLocation;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Validator;
use Fisharebest\Webtrees\Webtrees;
use Psr\Http\Message\ServerRequestInterface;
use GuzzleHttp\Client;
use Illuminate\Database\Schema\Blueprint;
use Throwable;

final class Geocoder
{
    public const string TABLE_CACHE = 'address_map_cache';
    public const string TABLE_ALIAS = 'address_map_alias';
    public const int    SCHEMA      = 4;

    private const string URL_OSM = 'https://nominatim.openstreetmap.org/search';
    private const string URL_OHM = 'https://nominatim.openhistoricalmap.org/search';

    private const int   HISTORICAL_BEFORE = 1970;  // before this year, OpenHistoricalMap is tried first
    private const float MAX_KM            = 60.0;  // results further than this from the place are discarded
    private const int   MAX_CALLS         = 6;     // external requests per lookup (keeps PHP workers free)
    private const float MAX_SECONDS       = 20.0;  // wall-clock limit of one lookup
    private const int   BLOCK_SECONDS     = 900;   // pause all lookups after the service refuses or fails
    private const float MIN_INTERVAL      = 1.1;   // seconds between requests (Nominatim usage policy: 1 per second)
    private const float LOCK_WAIT         = 6.0;   // seconds to wait for our turn before giving up ("busy")
    private const int   MAX_BODY          = 1_048_576;

    // Categories that count as a point of interest even without a house number.
    private const array POI_CATEGORIES = ['amenity', 'building', 'historic', 'landuse', 'tourism', 'leisure', 'religion', 'office'];

    private const array CHURCH_TYPES   = ['place_of_worship', 'church', 'cathedral', 'chapel', 'monastery', 'basilica'];
    private const array CEMETERY_TYPES = ['cemetery', 'grave_yard'];
    private const array UNLIKELY_TYPES = ['school', 'kindergarten', 'college', 'university', 'bus_stop', 'pharmacy', 'car_repair'];

    // Words that do not tell one church or cemetery from another (several languages, without accents).
    private const array GENERIC_WORDS = [
        // articles and prepositions
        'de', 'del', 'la', 'las', 'el', 'los', 'y', 'e', 'the', 'of', 'and', 'di', 'della', 'dei', 'do', 'da', 'dos', 'das',
        'du', 'des', 'le', 'les', 'et', 'der', 'die', 'und', 'von', 'zu', 'a', 'o',
        // churches
        'parroquia', 'iglesia', 'basilica', 'catedral', 'capilla', 'templo', 'convento', 'igrexa', 'parish', 'church',
        'cathedral', 'chapel', 'chiesa', 'parrocchia', 'duomo', 'igreja', 'paroquia', 'capela', 'eglise', 'paroisse',
        'kirche', 'dom', 'kapelle', 'pfarrkirche', 'esglesia', 'parroquia', 'sinagoga', 'synagogue', 'mezquita', 'mosque',
        // saints and devotions
        'nuestra', 'senora', 'san', 'santa', 'santo', 'santisima', 'virgen', 'our', 'lady', 'saint', 'st', 'nostra',
        'signora', 'nossa', 'senhora', 'sao', 'notre', 'dame', 'sainte', 'heilige', 'sankt', 'unsere', 'frau',
        // cemeteries
        'cementerio', 'cementerios', 'cemetery', 'cimitero', 'cemiterio', 'cimetiere', 'friedhof', 'necropolis',
        'comunitario', 'municipal', 'parque',
    ];

    private const string CHURCH_PATTERN   = '/\b(parroquia|iglesia|basilica|catedral|capilla|templo|convento|igrexa|parish|church|cathedral|chapel|chiesa|parrocchia|duomo|igreja|paroquia|capela|eglise|paroisse|kirche|kapelle|pfarrkirche|sinagoga|synagogue|mezquita|mosque|nuestra senora|our lady|notre dame|nossa senhora)\b/';
    /** A church building (not a devotion: "Plaza de Nuestra Señora…" is a square). */
    private const string BUILDING_PATTERN = '/\b(parroquia|iglesia|basilica|catedral|capilla|templo|convento|santuario|monasterio|igrexa|parish|church|cathedral|chapel|basilica|shrine|sanctuary|monastery|chiesa|parrocchia|duomo|santuario|igreja|paroquia|capela|eglise|paroisse|kirche|kapelle|pfarrkirche|dom|basilika|kosciol|kerk|sinagoga|synagogue|mezquita|mosque)\b/';
    private const string SAINT_PATTERN    = '/\b(san|santa|santo|santisima|saint|st|sao|sankt|sainte)\b/';
    private const string CEMETERY_PATTERN = '/\b(cementerio|cementerios|cemetery|cimitero|cemiterio|cimetiere|friedhof|necropolis|panteon)\b/';
    private const string HOSPITAL_PATTERN = '/\b(hospital|hospitales|sanatorio|clinica|maternidad|policlinico|clinic|ospedale|hopital|krankenhaus|hospicio|asilo)\b/';
    private const string PLOT_PATTERN     = '/^(lot|block|row|plot|section|grave|manzana|tablon|sepultura|ubicacion|nicho|sector|fila|fossa|reihe|grab)\b/';

    /**
     * Create or update the tables. Never throws: on failure the error is logged and the old version is returned,
     * so that the module stays inactive instead of breaking the site.
     *
     * MySQL commits the open transaction on DDL: a new one is started afterwards, so that webtrees can still
     * commit the request.
     */
    public static function updateSchema(int $installed): int
    {
        if ($installed >= self::SCHEMA) {
            return $installed;
        }

        $connection = DB::connection();
        $level      = $connection->transactionLevel();

        try {
            self::createTable(self::TABLE_CACHE, static function (Blueprint $t): void {
                $t->increments('id');
                $t->integer('tree_id')->index();
                $t->char('cache_key', 40)->index();
                $t->string('address', 255);
                $t->string('place', 255);
                $t->char('era', 1);                       // h = before 1970, m = modern, ? = no date
                $t->integer('valid_from')->nullable();   // lifetime of the object found (OpenHistoricalMap)
                $t->integer('valid_to')->nullable();
                $t->double('latitude')->nullable();
                $t->double('longitude')->nullable();
                $t->string('source', 10);                // manual, coord, ohm, osm, place, none
                $t->string('accuracy', 10);              // exact, street, area, place, none
                $t->string('query', 512)->default('');   // for administrators only
                $t->string('details', 512)->default('');
                $t->dateTime('updated_at');
            });
            self::createTable(self::TABLE_ALIAS, static function (Blueprint $t): void {
                $t->increments('id');
                $t->integer('tree_id')->index();
                $t->string('place', 120)->default('');   // part of the PLAC where it applies; empty = everywhere
                $t->string('old_name', 120);
                $t->string('new_name', 120);
                $t->integer('from_year')->nullable();
                $t->integer('to_year')->nullable();
                $t->string('note', 255)->default('');
            });
            self::createTable(Wiki::TABLE_LINK, static function (Blueprint $t): void {
                $t->increments('id');
                $t->integer('tree_id');
                $t->char('site_key', 40);                 // normalized address and place (see Wiki::siteKey)
                $t->string('qid', 16)->default('');       // Wikidata item (Q…) or Commons file (M…); empty = nothing found, or removed by hand
                $t->string('source', 10);                 // osm, near, commons, manual, none
                $t->dateTime('checked_at');
                $t->unique(['tree_id', 'site_key']);
            });
            self::createTable(Wiki::TABLE_ITEM, static function (Blueprint $t): void {
                $t->string('qid', 16)->primary();
                $t->text('data');                         // JSON: labels, descriptions, articles, image, year
                $t->dateTime('fetched_at');
            });
            if ($installed === 2) {
                // Version 1.3 also looks for pictures on Commons: look again where nothing was found.
                DB::table(Wiki::TABLE_LINK)->where('source', '=', 'none')->delete();
            }
            if ($installed >= 2 && $installed <= 3) {
                // Version 1.4 gives a picture of Commons to items without one: fetch those again.
                DB::table(Wiki::TABLE_ITEM)->where('data', 'not like', '%"thumb"%')->update(['fetched_at' => '2000-01-01 00:00:00']);
            }
            $installed = self::SCHEMA;
        } catch (Throwable $ex) {
            Log::addErrorLog('Address map: the tables could not be created: ' . $ex->getMessage());
        } finally {
            $pdo = $connection->getPdo();
            if ($level > 0 && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }
        }

        return $installed;
    }

    /** Create a table unless it exists (also when another request created it a moment ago). */
    private static function createTable(string $table, callable $definition): void
    {
        if (DB::schema()->hasTable($table)) {
            return;
        }
        try {
            DB::schema()->create($table, $definition);
        } catch (Throwable $ex) {
            if (!DB::schema()->hasTable($table)) {
                throw $ex;
            }
        }
    }

    /** Are the tables there? (The module does nothing without them.) */
    public static function ready(int $installed): bool
    {
        return $installed >= self::SCHEMA;
    }

    /** Lower case, no accents or punctuation, for comparisons. */
    public static function normalize(string $text): string
    {
        static $transliterator = false;
        static $memo           = [];

        if (isset($memo[$text])) {
            return $memo[$text];
        }
        if (count($memo) > 20_000) {
            $memo = [];
        }
        $key = $text;

        if ($transliterator === false) {
            $transliterator = class_exists(\Transliterator::class) ? \Transliterator::create('Any-Latin; Latin-ASCII') : null;
        }
        $text = mb_strtolower(trim($text));
        if ($transliterator !== null) {
            $text = (string) $transliterator->transliterate($text);
        }
        $text = strtr($text, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'à' => 'a', 'è' => 'e',
            'ì' => 'i', 'ò' => 'o', 'ù' => 'u', 'ç' => 'c', 'â' => 'a', 'ê' => 'e', 'ô' => 'o', 'ã' => 'a', 'õ' => 'o',
            'ä' => 'a', 'ö' => 'o', 'ß' => 'ss', 'ï' => 'i', 'ë' => 'e',
        ]);

        return $memo[$key] = trim(preg_replace('/[^a-z0-9]+/', ' ', $text) ?? '');
    }

    /**
     * What kind of site the address names: a cemetery, another institution (church, hospital…) or a house.
     *
     * @return 'cemetery'|'church'|'hospital'|'house'
     */
    public static function kind(string $address): string
    {
        $n = self::normalize($address);

        return match (true) {
            preg_match(self::CEMETERY_PATTERN, $n) === 1 => 'cemetery',
            preg_match(self::CHURCH_PATTERN, $n) === 1   => 'church',
            preg_match(self::HOSPITAL_PATTERN, $n) === 1 => 'hospital',
            default                                      => 'house',
        };
    }

    /** Does the text (a name or a description from Wikidata) name a building of that kind? */
    public static function namesKind(string $text, string $kind): bool
    {
        $pattern = ['church' => self::BUILDING_PATTERN, 'cemetery' => self::CEMETERY_PATTERN, 'hospital' => self::HOSPITAL_PATTERN][$kind] ?? null;

        return $pattern !== null && preg_match($pattern, self::normalize($text)) === 1;
    }

    /**
     * How well a name matches an address: share of the address's distinctive words found in the name (0 to 1),
     * minus a little for extra words. Words of the town do not count when the address has others: "Cementerio
     * Israelita de La Plata" is not "Cementerio de La Plata". "Parish of <town>" only matches a name with exactly
     * the town.
     */
    public static function nameScore(string $address, string $place, string $name): float
    {
        $distinct = array_values(array_diff(explode(' ', self::normalize($address)), self::GENERIC_WORDS, ['']));
        $words    = array_values(array_diff(explode(' ', self::normalize($name)), self::GENERIC_WORDS, ['']));
        if ($distinct === [] || $words === []) {
            return 0.0;
        }
        $own = array_values(array_diff($distinct, explode(' ', self::normalize($place))));
        if ($own === []) {
            $common = count(array_intersect($distinct, $words)) / count($distinct);
            if ($common < 1.0) {
                return 0.0;
            }
        } else {
            $common = count(array_intersect($own, $words)) / count($own);
        }

        return max(0.0, $common - min(0.4, 0.08 * count(array_diff($words, $distinct))));
    }

    /** Is the text worth looking up? Loose burial plot details ("Lot: 266 Row: 864…") are not. */
    public static function isSearchable(string $address): bool
    {
        $n = self::normalize($address);

        return $n !== '' && preg_match(self::PLOT_PATTERN, $n) !== 1;
    }

    private static function era(int $year): string
    {
        if ($year <= 0) {
            return '?';
        }

        return $year < self::HISTORICAL_BEFORE ? 'h' : 'm';
    }

    /** @var array<int,list<object>> aliases per tree, read once per request */
    private static array $aliases = [];

    /** @var array<string,array{0:float,1:float}|null> point of each place, computed once per request */
    private static array $points = [];

    /** @var array<int,array<string,list<object>>> saved locations of a whole tree, by key (see preload) */
    private static array $preloaded = [];

    /**
     * Read all the saved locations of a tree at once, for pages that locate many events from the cache only.
     * Lookups with external requests still read the table, which may have changed.
     */
    public static function preload(int $tree_id): void
    {
        $rows = [];
        foreach (DB::table(self::TABLE_CACHE)->where('tree_id', '=', $tree_id)->orderByDesc('id')->get() as $row) {
            $rows[(string) $row->cache_key][] = $row;
        }
        self::$preloaded[$tree_id] = $rows;
    }

    /** The saved row valid for that year: a correction by hand first, then the newest. */
    private static function preloadedRow(int $tree_id, string $key, int $year): object|null
    {
        $best = null;
        foreach (self::$preloaded[$tree_id][$key] ?? [] as $r) {
            if ($year > 0 && (($r->valid_from !== null && (int) $r->valid_from > $year) || ($r->valid_to !== null && (int) $r->valid_to < $year))) {
                continue;
            }
            if ($r->source === 'manual') {
                return $r;
            }
            $best ??= $r;
        }

        return $best;
    }

    /**
     * Apply the aliases that are valid for that tree, place and year.
     *
     * @return array{0:string,1:list<string>} [rewritten text, descriptions of the aliases applied]
     */
    public static function applyAliases(int $tree_id, string $address, string $place, int $year): array
    {
        $applied = [];
        $place_n = self::normalize($place);

        self::$aliases[$tree_id] ??= DB::table(self::TABLE_ALIAS)->where('tree_id', '=', $tree_id)->get()->all();

        foreach (self::$aliases[$tree_id] as $a) {
            if ($a->place !== '' && !str_contains($place_n, self::normalize((string) $a->place))) {
                continue;
            }
            if ($year > 0 && (($a->from_year !== null && $year < (int) $a->from_year) || ($a->to_year !== null && $year > (int) $a->to_year))) {
                continue;
            }
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote((string) $a->old_name, '/') . '(?![\p{L}\p{N}])/iu';
            $name    = (string) $a->new_name;
            // A callback, so that "$1" or "\\0" in the new name are taken literally; the result keeps a fixed size.
            $new = preg_replace_callback($pattern, static fn (): string => $name, $address);
            if (is_string($new) && $new !== $address) {
                $applied[] = $a->old_name . ' → ' . $a->new_name . ($a->note !== '' ? ' (' . $a->note . ')' : '');
                $address   = mb_substr($new, 0, 255);
            }
        }

        return [$address, $applied];
    }

    private static function cacheKey(string $address, string $place, string $era): string
    {
        return sha1(self::normalize($address) . '|' . self::normalize($place) . '|' . $era);
    }

    /**
     * Find the location. With $external = false, only the cache is used (no external requests).
     *
     * @param bool          $override_manual may a refresh delete corrections by hand?
     * @param callable|null $before_request  called before each external request; return false to refuse it
     *
     * @return array<string,mixed>|null null = not looked up yet
     *
     * @throws BusyException        another lookup holds the turn: try again in a few seconds
     * @throws UnavailableException the service, the lock file or the quota does not allow lookups now
     */
    public static function locate(
        int $tree_id,
        string $address,
        string $place,
        int $year,
        bool $external,
        bool $refresh = false,
        string $contact = '',
        bool $override_manual = false,
        callable|null $before_request = null,
    ): array|null {
        [$rewritten, $aliases] = self::applyAliases($tree_id, $address, $place, $year);
        $era = self::era($year);
        $key = self::cacheKey($rewritten, $place, $era);

        // With $refresh, the cache is skipped now and replaced only after a successful lookup (a "busy" answer
        // must not lose what was saved, least of all a correction by hand).
        // A refresh that may not replace a correction by hand would only spend requests: keep the correction.
        if ($refresh && !$override_manual && (self::cachedRow($tree_id, $key, $year)->source ?? '') === 'manual') {
            $refresh = false;
        }

        $row = match (true) {
            $refresh && $external                           => null,
            !$external && isset(self::$preloaded[$tree_id]) => self::preloadedRow($tree_id, $key, $year),
            default                                         => self::cachedRow($tree_id, $key, $year),
        };

        if ($row !== null) {
            return self::rowToResult($row, $aliases);
        }

        if (!$external) {
            // Without external requests: at most the point of the place, not cached.
            $point = self::placePoint($place);

            return $point === null ? null : [
                'latitude' => $point[0], 'longitude' => $point[1], 'source' => 'place', 'accuracy' => 'place',
                'details' => $place, 'validity' => '', 'aliases' => $aliases, 'provisional' => true,
            ];
        }

        $result = self::lookUp($rewritten, $place, $year, $contact, $before_request);
        unset(self::$preloaded[$tree_id]);
        if (($result['wikidata'] ?? '') !== '' && $result['accuracy'] === 'exact') {
            Wiki::linkFromMap($tree_id, Wiki::siteKey($rewritten, $place), $result['wikidata']);
        }

        if ($refresh) {
            $old = DB::table(self::TABLE_CACHE)->where('tree_id', '=', $tree_id)->where('cache_key', '=', $key);
            if (!$override_manual) {
                $old->where('source', '<>', 'manual');
            }
            $old->delete();
        }
        DB::table(self::TABLE_CACHE)->insert([
            'tree_id'    => $tree_id,
            'cache_key'  => $key,
            'address'    => mb_substr($rewritten, 0, 255),
            'place'      => mb_substr($place, 0, 255),
            'era'        => $era,
            'valid_from' => $result['valid_from'],
            'valid_to'   => $result['valid_to'],
            'latitude'   => $result['latitude'],
            'longitude'  => $result['longitude'],
            'source'     => $result['source'],
            'accuracy'   => $result['accuracy'],
            'query'      => mb_substr($result['query'], 0, 512),
            'details'    => mb_substr($result['details'], 0, 512),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // A correction by hand that a refresh was not allowed to delete still wins.
        return $refresh && !$override_manual ? self::locate($tree_id, $address, $place, $year, false) : self::rowToResult((object) $result, $aliases);
    }

    private static function cachedRow(int $tree_id, string $key, int $year): object|null
    {
        return DB::table(self::TABLE_CACHE)
            ->where('tree_id', '=', $tree_id)
            ->where('cache_key', '=', $key)
            ->where(static function ($q) use ($year): void {
                if ($year > 0) {
                    $q->where(static fn ($q2) => $q2->whereNull('valid_from')->orWhere('valid_from', '<=', $year))
                      ->where(static fn ($q2) => $q2->whereNull('valid_to')->orWhere('valid_to', '>=', $year));
                }
            })
            ->orderByRaw("CASE WHEN source = 'manual' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->first();
    }

    /** Save a manual correction (a marker dragged on the map). */
    public static function correct(int $tree_id, string $address, string $place, int $year, float $lat, float $lon, string $accuracy = 'exact'): void
    {
        self::$preloaded = [];
        [$rewritten] = self::applyAliases($tree_id, $address, $place, $year);
        if ($accuracy === 'exact') {
            Wiki::forgetAutomatic($tree_id, Wiki::siteKey($rewritten, $place));   // the new point may find another item
        }
        $era = self::era($year);
        $key = self::cacheKey($rewritten, $place, $era);

        DB::table(self::TABLE_CACHE)->where('tree_id', '=', $tree_id)->where('cache_key', '=', $key)->where('source', '=', 'manual')->delete();
        DB::table(self::TABLE_CACHE)->insert([
            'tree_id'    => $tree_id,
            'cache_key'  => $key,
            'address'    => mb_substr($rewritten, 0, 255),
            'place'      => mb_substr($place, 0, 255),
            'era'        => $era,
            'valid_from' => null,
            'valid_to'   => null,
            'latitude'   => $lat,
            'longitude'  => $lon,
            'source'     => 'manual',
            'accuracy'   => $accuracy,   // 'exact', or the accuracy of an approximate point checked by hand
            'query'      => '',
            'details'    => '',
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param list<string> $aliases
     *
     * @return array<string,mixed>
     */
    private static function rowToResult(object $r, array $aliases): array
    {
        $validity = '';
        if ($r->valid_from !== null || $r->valid_to !== null) {
            $validity = ($r->valid_from ?? '…') . '–' . ($r->valid_to ?? '');
        }

        return [
            'latitude'    => $r->latitude === null ? null : (float) $r->latitude,
            'longitude'   => $r->longitude === null ? null : (float) $r->longitude,
            'source'      => (string) $r->source,
            'accuracy'    => (string) $r->accuracy,
            'details'     => (string) $r->details,
            'validity'    => $validity,
            'aliases'     => $aliases,
            'provisional' => false,
        ];
    }

    /**
     * Coordinates of the place (PLAC) or, if it has none, of the first parent place that has them.
     * Never creates rows in place_location (hence exists() first). Memoized per request.
     *
     * @return array{0:float,1:float}|null
     */
    public static function placePoint(string $place): array|null
    {
        if (array_key_exists($place, self::$points)) {
            return self::$points[$place];
        }

        $parts = array_values(array_filter(array_map('trim', explode(',', $place)), static fn (string $p): bool => $p !== ''));
        $point = null;

        while ($parts !== []) {
            $location = new PlaceLocation(implode(', ', $parts));
            if ($location->exists() && $location->latitude() !== null && $location->longitude() !== null) {
                $point = [$location->latitude(), $location->longitude()];
                break;
            }
            array_shift($parts);
        }

        return self::$points[$place] = $point;
    }

    /**
     * Coordinates written as the address: "-34.6, -58.4" or "43°14'57.0"N 8°16'45.2"W".
     *
     * @return array{0:float,1:float}|null
     */
    public static function parseCoordinates(string $text): array|null
    {
        if (preg_match('/^\s*(-?\d{1,2}\.\d+)\s*[,; ]\s*(-?\d{1,3}\.\d+)\s*$/', $text, $m) === 1) {
            $lat = (float) $m[1];
            $lon = (float) $m[2];
        } else {
            $dms = '(\d{1,3})\s*°\s*(\d{1,2})\s*[\'′]\s*([\d.]+)\s*(?:"|″|\'\')?\s*([NSEWO])';
            if (preg_match('/' . $dms . '[\s,;]+' . $dms . '/u', $text, $m) !== 1) {
                return null;
            }
            $a = ((int) $m[1] + (int) $m[2] / 60 + (float) $m[3] / 3600) * (in_array($m[4], ['S', 'W', 'O'], true) ? -1 : 1);
            $b = ((int) $m[5] + (int) $m[6] / 60 + (float) $m[7] / 3600) * (in_array($m[8], ['S', 'W', 'O'], true) ? -1 : 1);
            [$lat, $lon] = in_array($m[4], ['N', 'S'], true) ? [$a, $b] : [$b, $a];
        }

        return abs($lat) <= 90 && abs($lon) <= 180 ? [$lat, $lon] : null;
    }

    /**
     * Variants of the text to search, in order: what "(hoy …)" / "(now …)" says, the text without brackets,
     * and without a leading "Parroquia de" / "Church of" (Nominatim names often lack it).
     *
     * @return list<string>
     */
    public static function variants(string $first, string $place = ''): array
    {
        $v = [];

        // "Avenida Gaona 2197, Buenos Aires, Argentina": drop what follows the comma if it is already in the place.
        $pieces = array_map('trim', explode(',', $first));
        if (count($pieces) > 1) {
            $place_words = explode(' ', self::normalize($place));
            $rest        = array_filter(explode(' ', self::normalize(implode(' ', array_slice($pieces, 1)))));
            if ($rest === [] || array_diff($rest, $place_words, ['capital', 'federal', 'caba']) === []) {
                $first = $pieces[0];
            }
        }

        if (preg_match('/\((?:hoy|actual|actualmente|hoy en d[ií]a|now|today|currently|oggi|hoje|aujourd\'hui|heute)\s*:?\s*([^)]+)\)/iu', $first, $m) === 1) {
            $v[] = trim($m[1]);
        }
        $base = trim(preg_replace('/\s*\([^)]*\)\s*/u', ' ', $first) ?? $first);
        $base = trim(preg_replace('/^(cementerio|cemetery|direcci[oó]n|domicilio|address)\s*:\s*/iu', '', $base) ?? $base);
        $v[]  = $base;
        $bare = trim(preg_replace('/^(parroquia|iglesia|bas[ií]lica|capilla|parish|church|chiesa|parrocchia|igreja|[ée]glise)(\s+(de|del|de la|of|di|della|da|do|de la))?\s+/iu', '', $base) ?? $base);
        if ($bare !== $base && $bare !== '') {
            $v[] = $bare;
        }

        return array_values(array_unique(array_filter($v, static fn (string $x): bool => $x !== '')));
    }

    /**
     * @return array<string,mixed>
     *
     * @throws BusyException|UnavailableException
     */
    private static function lookUp(string $address, string $place, int $year, string $contact, callable|null $before_request): array
    {
        $parts   = array_values(array_filter(array_map('trim', explode(',', $place)), static fn (string $p): bool => $p !== ''));
        $city    = $parts[0] ?? '';
        $country = $parts === [] ? '' : $parts[count($parts) - 1];
        $centre  = self::placePoint($place);
        $first   = mb_substr(trim(explode("\n", $address)[0]), 0, 200);
        $none    = ['valid_from' => null, 'valid_to' => null, 'query' => ''];

        $coordinates = self::parseCoordinates($first);
        if ($coordinates !== null) {
            return ['latitude' => $coordinates[0], 'longitude' => $coordinates[1], 'source' => 'coord', 'accuracy' => 'exact', 'details' => ''] + $none;
        }

        if ($centre === null) {
            // Without a place with coordinates there is no way to tell whether a result is the right one.
            return ['latitude' => null, 'longitude' => null, 'source' => 'none', 'accuracy' => 'none', 'details' => ''] + $none;
        }

        if (self::blockedUntil() > time()) {
            throw new UnavailableException(UnavailableException::REASON_SERVICE);
        }

        $historical = $year > 0 && $year < self::HISTORICAL_BEFORE;
        $reserve    = null;   // a street-level result, in case nothing better turns up
        $calls      = 0;
        $failures   = 0;
        $deadline   = microtime(true) + self::MAX_SECONDS;
        $lock       = self::acquireTurn();

        try {
            foreach (self::variants($first, $place) as $text) {
                $attempts = [];
                if ($historical) {
                    $attempts[] = ['ohm', ['q' => $text . ($city !== '' ? ', ' . $city : '')]];
                }
                if (preg_match('/^(.*\D)\s+(\d+)\s*[a-zA-Z]?(?:\s*\/\s*\d+)?$/u', $text, $m) === 1 && $city !== '') {
                    $attempts[] = ['osm', ['street' => $m[2] . ' ' . trim($m[1]), 'city' => $city, 'country' => $country]];
                }
                $attempts[] = ['osm', ['q' => $text . ', ' . $place]];
                if ($city !== '' && count($parts) > 1) {
                    $attempts[] = ['osm', ['q' => $text . ', ' . $city]];
                }

                foreach ($attempts as [$service, $params]) {
                    if (++$calls > self::MAX_CALLS || microtime(true) > $deadline) {
                        break 2;
                    }
                    if ($before_request !== null && $before_request() === false) {
                        throw new UnavailableException(UnavailableException::REASON_QUOTA);
                    }
                    $failed = false;
                    $found  = self::query($service, $params, $place, $centre, $year, $contact, $failed);
                    if ($failed) {
                        // The service failed or refused: stop now, pause all lookups, and cache nothing.
                        $failures++;
                        break 2;
                    }
                    if ($found === null) {
                        continue;
                    }
                    if ($found['accuracy'] === 'exact') {
                        return $found;
                    }
                    if ($reserve === null || ($found['source'] === 'ohm' && $reserve['source'] !== 'ohm')) {
                        $reserve = $found;
                    }
                }
            }
        } finally {
            self::releaseTurn($lock);
        }

        if ($reserve !== null) {
            return $reserve;
        }
        if ($failures > 0) {
            throw new UnavailableException(UnavailableException::REASON_SERVICE);
        }

        return ['latitude' => $centre[0], 'longitude' => $centre[1], 'source' => 'place', 'accuracy' => 'place', 'details' => $place] + $none;
    }

    /**
     * @param array<string,string>      $params
     * @param array{0:float,1:float}    $centre
     *
     * @return array<string,mixed>|null
     */
    private static function query(string $service, array $params, string $place, array $centre, int $year, string $contact, bool &$failed): array|null
    {
        $params += [
            'format'          => 'jsonv2',
            'limit'           => '10',
            'extratags'       => '1',
            'addressdetails'  => '1',
            'accept-language' => \Fisharebest\Webtrees\I18N::languageTag(),
            // Prefer results near the place (results outside are not excluded here: see MAX_KM).
            'viewbox'         => ($centre[1] - 0.5) . ',' . ($centre[0] + 0.5) . ',' . ($centre[1] + 0.5) . ',' . ($centre[0] - 0.5),
        ];
        if ($contact !== '') {
            $params['email'] = $contact;   // Nominatim usage policy: a way to contact heavy users
        }
        $url  = ($service === 'ohm' ? self::URL_OHM : self::URL_OSM) . '?' . http_build_query($params);
        $data = self::fetch($url);
        if ($data === null) {
            $failed = true;

            return null;
        }
        $logged_url = ($service === 'ohm' ? self::URL_OHM : self::URL_OSM) . '?' . http_build_query(array_diff_key($params, ['email' => '']));

        $structured = isset($params['street']);
        $wanted     = self::normalize($structured ? $params['street'] : explode(',', $params['q'] ?? '')[0]);
        $number     = '';
        if (preg_match('/\b(\d+)\b/', $wanted, $mm) === 1) {
            $number = $mm[1];
        }
        $place_words = explode(' ', self::normalize($place));
        $distinct    = array_values(array_diff(explode(' ', $wanted), self::GENERIC_WORDS, ['']));
        $only_place  = $distinct !== [] && array_diff($distinct, $place_words) === [];
        $church      = preg_match(self::CHURCH_PATTERN, $wanted) === 1;
        $saint       = preg_match(self::SAINT_PATTERN, $wanted) === 1;
        $cemetery    = preg_match(self::CEMETERY_PATTERN, $wanted) === 1;

        $best  = null;
        $score = -INF;

        foreach ($data as $i => $r) {
            if (!is_array($r) || !is_numeric($r['lat'] ?? null) || !is_numeric($r['lon'] ?? null)) {
                continue;
            }
            $rank = (int) ($r['place_rank'] ?? 0);
            $cat  = is_string($r['category'] ?? null) ? $r['category'] : '';
            $type = is_string($r['type'] ?? null) ? $r['type'] : '';
            $lat  = (float) $r['lat'];
            $lon  = (float) $r['lon'];
            $tags = is_array($r['extratags'] ?? null) ? $r['extratags'] : [];
            $addr = is_array($r['address'] ?? null) ? $r['address'] : [];

            if (abs($lat) > 90 || abs($lon) > 180) {
                continue;
            }
            if ($rank < 26 && !in_array($cat, self::POI_CATEGORIES, true)) {
                continue;   // only a city or a district: useless as an address
            }
            if (self::km($centre[0], $centre[1], $lat, $lon) > self::MAX_KM) {
                continue;
            }

            $from = self::yearOf($tags['start_date'] ?? null);
            $to   = self::yearOf($tags['end_date'] ?? null);
            if ($service === 'ohm' && $year > 0 && (($from !== null && $year < $from) || ($to !== null && $year > $to))) {
                continue;   // it existed, but not at the date of the event
            }

            $p        = -0.02 * (int) $i;   // Nominatim's own order breaks ties
            $house_no = preg_replace('/\D.*$/', '', is_scalar($addr['house_number'] ?? null) ? (string) $addr['house_number'] : '') ?? '';

            if ($structured || $number !== '') {
                // Street and number: the house with that number (exact) or the street itself (street). A shop that
                // happens to have the street as its name does not count.
                if ($number !== '' && $house_no === $number) {
                    $accuracy = 'exact';
                    $p       += 1.0;
                } elseif ($cat === 'highway' || ($structured && ($rank === 26 || $rank === 27))) {
                    $accuracy = 'street';
                    $p       += 0.5;
                } else {
                    continue;
                }
            } else {
                // Free text: distinctive words in common with the name, minus extra words, plus type affinity.
                if ($distinct === []) {
                    continue;
                }
                $name_raw  = is_string($r['name'] ?? null) && $r['name'] !== '' ? $r['name'] : explode(',', is_string($r['display_name'] ?? null) ? $r['display_name'] : '')[0];
                $name      = array_values(array_diff(explode(' ', self::normalize($name_raw)), self::GENERIC_WORDS, ['']));
                $common    = count(array_intersect($distinct, $name)) / count($distinct);
                $extra     = count(array_diff($name, $distinct));
                $is_church = in_array($type, self::CHURCH_TYPES, true) || $cat === 'religion';
                $is_cemet  = in_array($type, self::CEMETERY_TYPES, true);

                if ($common < 0.5) {
                    continue;
                }
                if (($church && !$is_church) || ($cemetery && !$is_cemet)) {
                    continue;   // it says church or cemetery: only that will do
                }
                if ($only_place && ($common < 1.0 || !($is_church || $is_cemet))) {
                    continue;   // "Parish of <town>": it has to be a church named after the town
                }
                $p += $common - min(0.4, 0.08 * $extra);
                if ($church || $saint) {
                    $p += $is_church ? 0.5 : -0.4;
                }
                if ($cemetery) {
                    $p += 0.5;
                }
                if (in_array($type, self::UNLIKELY_TYPES, true) || $cat === 'shop') {
                    $p -= 0.6;
                }
                if ($p < 0.5) {
                    continue;
                }
                $accuracy = ($rank >= 30 || in_array($cat, self::POI_CATEGORIES, true) || $type === 'house') ? 'exact' : ($rank >= 26 ? 'street' : 'area');
            }

            if ($p <= $score) {
                continue;
            }
            $score = $p;
            $best  = [
                'latitude'   => $lat,
                'longitude'  => $lon,
                'source'     => $service,
                'accuracy'   => $accuracy,
                'valid_from' => $service === 'ohm' ? $from : null,
                'valid_to'   => $service === 'ohm' ? $to : null,
                'query'      => $logged_url,
                'details'    => mb_substr(is_string($r['display_name'] ?? null) ? $r['display_name'] : '', 0, 512),
                'wikidata'   => is_string($tags['wikidata'] ?? null) && Wiki::isQid($tags['wikidata']) ? $tags['wikidata'] : '',
            ];
        }

        return $best;
    }

    private static function yearOf(mixed $date): int|null
    {
        if (!is_string($date) || preg_match('/^(-?\d{1,4})/', $date, $m) !== 1) {
            return null;
        }

        return (int) $m[1];
    }

    private static function km(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $dl = deg2rad($lat2 - $lat1);
        $dn = deg2rad($lon2 - $lon1);
        $a  = sin($dl / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dn / 2) ** 2;

        return 2 * 6371.0 * asin(min(1.0, sqrt($a)));
    }

    // ------------------------------------------------------------------ external requests, one at a time

    /**
     * Folder for the lock and state files: the webtrees data folder (Control panel → Website preferences), never
     * a shared /tmp.
     */
    private static function dataFolder(): string
    {
        $folder = Registry::filesystem()->dataName();

        return $folder !== DIRECTORY_SEPARATOR && is_dir($folder) ? $folder : Webtrees::DATA_DIR;
    }

    /**
     * Take the turn for external requests (an flock on address-map.lock). Waits at most LOCK_WAIT seconds.
     *
     * @return resource
     *
     * @throws BusyException|UnavailableException
     */
    public static function acquireTurn()
    {
        $file = self::dataFolder() . 'address-map.lock';
        if (is_link($file)) {
            throw new UnavailableException(UnavailableException::REASON_LOCK);
        }
        $fp = @fopen($file, 'c');
        if ($fp === false) {
            Log::addErrorLog('Address map: cannot create ' . $file);
            throw new UnavailableException(UnavailableException::REASON_LOCK);
        }

        $deadline = microtime(true) + self::LOCK_WAIT;
        while (!flock($fp, LOCK_EX | LOCK_NB)) {
            if (microtime(true) > $deadline) {
                fclose($fp);
                throw new BusyException();
            }
            usleep(200_000);
        }

        return $fp;
    }

    /** @param resource $fp */
    public static function releaseTurn($fp): void
    {
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    /**
     * Shared state of all PHP processes: time of the last request and "blocked until" (after the service refused).
     *
     * Nominatim (last, blocked) and Wikimedia (wlast, wblocked) are paced and paused separately.
     *
     * @return array{last:float,blocked:int,wlast:float,wblocked:int}
     */
    private static function readState(): array
    {
        $file = self::dataFolder() . 'address-map.state';
        $raw  = is_file($file) && !is_link($file) ? (string) @file_get_contents($file, false, null, 0, 256) : '';
        $data = json_decode($raw, true);

        $data = is_array($data) ? $data : [];

        return [
            'last'     => is_numeric($data['last'] ?? null) ? (float) $data['last'] : 0.0,
            'blocked'  => is_int($data['blocked'] ?? null) ? $data['blocked'] : 0,
            'wlast'    => is_numeric($data['wlast'] ?? null) ? (float) $data['wlast'] : 0.0,
            'wblocked' => is_int($data['wblocked'] ?? null) ? $data['wblocked'] : 0,
        ];
    }

    /** @param array{last:float,blocked:int,wlast:float,wblocked:int} $state */
    private static function writeState(array $state): void
    {
        $file = self::dataFolder() . 'address-map.state';
        if (is_link($file)) {
            return;
        }
        // Written aside and renamed, so that a reader never sees it half written (or empty).
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($state)) === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            error_log('address-map: could not write ' . $file);
        }
    }

    /** Lookups of that service ('geo' = Nominatim, 'wiki' = Wikimedia) are paused until this time (Unix seconds). */
    public static function blockedUntil(string $service = 'geo'): int
    {
        return self::readState()[$service === 'wiki' ? 'wblocked' : 'blocked'];
    }

    /**
     * GET JSON from one of the fixed services (the caller holds the turn: see acquireTurn). Never follows
     * redirects; limits time and size. Nominatim answers a list, Wikimedia an object.
     * Returns null when the service failed or refused (and pauses that service for BLOCK_SECONDS).
     *
     * @param 'geo'|'wiki' $service
     *
     * @return array<mixed>|null
     */
    public static function fetch(string $url, string $service = 'geo'): array|null
    {
        $last    = $service === 'wiki' ? 'wlast' : 'last';
        $blocked = $service === 'wiki' ? 'wblocked' : 'blocked';
        $state   = self::readState();
        $wait    = $state[$last] + self::MIN_INTERVAL - microtime(true);
        if ($wait > 0) {
            usleep((int) (min($wait, self::MIN_INTERVAL) * 1_000_000));
        }

        $status = 0;
        $data   = null;
        try {
            $client   = new Client([
                'timeout'         => 8,
                'connect_timeout' => 4,
                'allow_redirects' => false,
                'http_errors'     => false,
                'stream'          => true,
                'on_headers'      => static function ($response): void {
                    if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BODY) {
                        throw new \RuntimeException('Response too large');
                    }
                },
                'headers'         => ['User-Agent' => self::userAgent()],
            ]);
            $response = $client->get($url);
            $status   = $response->getStatusCode();
            if ($status === 200) {
                $stream = $response->getBody();
                $body   = '';
                while (!$stream->eof() && strlen($body) <= self::MAX_BODY) {
                    $body .= $stream->read(65536);
                }
                $stream->close();
                if (strlen($body) <= self::MAX_BODY) {
                    $decoded = json_decode($body, true, 64);
                    $data    = is_array($decoded) && array_is_list($decoded) === ($service === 'geo') ? $decoded : null;
                }
            }
        } catch (Throwable) {
            $data = null;
        }

        $state = self::readState();   // another process may have written it meanwhile
        $state[$last] = microtime(true);
        if ($data === null) {
            // 429 / 403 / 5xx / network or TLS error / invalid answer: pause that service for a while.
            $state[$blocked] = time() + self::BLOCK_SECONDS;
            Log::addErrorLog('Address map: ' . ($service === 'wiki' ? 'Wikimedia' : 'the geocoding service') . ' did not answer (HTTP ' . $status . '); lookups paused for ' . (self::BLOCK_SECONDS / 60) . ' minutes.');
        }
        self::writeState($state);

        return $data;
    }

    /** Contact e-mail set by an administrator (optional), for the User-Agent of external requests. */
    private static string $contact = '';

    public static function setContact(string $email): void
    {
        self::$contact = filter_var($email, FILTER_VALIDATE_EMAIL) !== false && strlen($email) <= 120 ? $email : '';
    }

    /**
     * Nominatim and Wikimedia ask each application to identify itself with a way to contact it: the site's URL (and
     * the contact e-mail, if an administrator set one). Wikimedia limits clients without one to 10 requests a minute.
     */
    private static function userAgent(): string
    {
        $url = '';
        try {
            $request = Registry::container()->get(ServerRequestInterface::class);
            $base    = Validator::attributes($request)->string('base_url', '');
            $parts   = parse_url($base);
            if (is_array($parts) && in_array($parts['scheme'] ?? '', ['http', 'https'], true) && isset($parts['host'])) {
                $url = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . rtrim($parts['path'] ?? '', '/') . '/';
            }
        } catch (Throwable) {
        }
        $contact = implode('; ', array_filter([preg_replace('/[^\x21-\x7e]/', '', $url), self::$contact]));

        return 'webtrees-address-map/' . AddressMapModule::VERSION . ($contact !== '' ? ' (' . $contact . ')' : '') . ' webtrees/' . Webtrees::VERSION;
    }

}
