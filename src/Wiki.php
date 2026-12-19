<?php

/**
 * Address map for webtrees.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace LopezRocchi\Webtrees\AddressMap;

use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\I18N;

/**
 * Picture, description and Wikipedia article of a site (church, cemetery, hospital), from Wikidata and Wikimedia
 * Commons. Everything is looked up once and saved: pages only read the database; the picture itself is shown by the
 * visitor's browser from Wikimedia's servers.
 *
 * How the item is found: the "wikidata" tag of the object OpenStreetMap returned; otherwise items of Wikidata near the
 * site's exact point, of the same kind (church, cemetery, hospital) and with a similar name, or very close; otherwise
 * a geotagged picture of Wikimedia Commons near the point whose file name names the building; or set by an
 * administrator. Commons files are kept by their media id ("M" and the page id), next to the Q-ids. An item of
 * Wikidata without a picture gets one of Commons the same way (near the site, naming it).
 */
final class Wiki
{
    public const string TABLE_LINK = 'address_map_wiki_link';
    public const string TABLE_ITEM = 'address_map_wiki';

    private const string URL_WIKIDATA = 'https://www.wikidata.org/w/api.php';
    private const string URL_COMMONS  = 'https://commons.wikimedia.org/w/api.php';

    /** Links to a licence: only to these hosts (the URL comes from the file page, which anybody can edit). */
    private const array LICENSE_HOSTS = ['creativecommons.org', 'www.creativecommons.org', 'www.gnu.org', 'opensource.org', 'commons.wikimedia.org', 'en.wikipedia.org', 'es.wikipedia.org'];

    private const float MAX_SECONDS = 20.0;   // wall-clock limit of one enrichment, while it holds the turn

    private const string QID_PATTERN  = '/^Q[1-9][0-9]{0,11}$/D';
    private const string MID_PATTERN  = '/^M[1-9][0-9]{0,11}$/D';
    private const string FILE_PATTERN = '/^File:[^\x00-\x1f#<>\[\]{}|]{1,240}\.(?:jpe?g|png|webp|tiff?)$/iuD';
    private const string LANG_PATTERN = '/^[a-z]{2,3}(-[a-z]{2,8})?$/D';

    /** Search radius (metres) around the site, and distance at which a nameless match of the same kind is accepted. */
    private const array RADIUS = ['church' => 150, 'cemetery' => 600, 'hospital' => 300];
    private const array NEAR   = ['church' => 40, 'cemetery' => 200, 'hospital' => 80];

    /** Search radius for pictures of Commons: a photo is often taken from across the street or the square. */
    private const array COMMONS_RADIUS = ['church' => 300, 'cemetery' => 800, 'hospital' => 400];
    private const int   COMMONS_LIMIT  = 50;

    /** Hosts the visitor's browser may load pictures from. */
    private const array IMAGE_HOSTS = ['upload.wikimedia.org', 'thumb.wikimedia.org'];

    private const int REFRESH_DAYS   = 180;
    private const int MAX_CANDIDATES = 10;

    /** Languages kept for labels, descriptions and Wikipedia articles (plus the one of the request). */
    private const array LANGUAGES = ['es', 'en', 'it', 'pt', 'fr', 'de', 'ca', 'gl', 'eu', 'pl', 'nl', 'he', 'yi', 'ru', 'uk', 'hu', 'ro', 'cs'];

    /** @var array<int,array<string,object>> links of a tree, by site key */
    private static array $links = [];

    /** @var array<string,array<string,mixed>|null> items, by Q-id */
    private static array $items = [];

    public static function isQid(string $qid): bool
    {
        return preg_match(self::QID_PATTERN, $qid) === 1;
    }

    /** A Wikimedia Commons file, by its media id. */
    public static function isMid(string $id): bool
    {
        return preg_match(self::MID_PATTERN, $id) === 1;
    }

    /** What can be linked to a site: a Wikidata item or a Commons file. */
    public static function isEntity(string $id): bool
    {
        return self::isQid($id) || self::isMid($id);
    }

    /** A picture's title on Commons, as "File:Name.jpg". */
    public static function isFileTitle(string $title): bool
    {
        return preg_match(self::FILE_PATTERN, $title) === 1;
    }

    /** Key of a site: the address (after the aliases) and the place, without accents or punctuation. */
    public static function siteKey(string $rewritten_address, string $place): string
    {
        return sha1(Geocoder::normalize($rewritten_address) . '|' . Geocoder::normalize($place));
    }

    // ---------------------------------------------------------------- reading (no external requests)

    /** Read all the links of a tree, and the items they point to, in two queries. */
    public static function preload(int $tree_id): void
    {
        self::$links[$tree_id] = [];
        foreach (DB::table(self::TABLE_LINK)->where('tree_id', '=', $tree_id)->get() as $row) {
            self::$links[$tree_id][(string) $row->site_key] = $row;
        }
        $qids = array_values(array_unique(array_filter(array_map(static fn (object $r): string => (string) $r->qid, self::$links[$tree_id]))));
        foreach (array_chunk($qids, 500) as $chunk) {
            foreach (DB::table(self::TABLE_ITEM)->whereIn('qid', $chunk)->get() as $row) {
                self::$items[(string) $row->qid] = self::decode($row);
            }
        }
    }

    private static function link(int $tree_id, string $key): object|null
    {
        if (!isset(self::$links[$tree_id])) {
            $row = DB::table(self::TABLE_LINK)->where('tree_id', '=', $tree_id)->where('site_key', '=', $key)->first();

            return $row ?? null;
        }

        return self::$links[$tree_id][$key] ?? null;
    }

    /** @return array<string,mixed>|null */
    private static function item(string $qid): array|null
    {
        if (!array_key_exists($qid, self::$items)) {
            $row               = DB::table(self::TABLE_ITEM)->where('qid', '=', $qid)->first();
            self::$items[$qid] = $row === null ? null : self::decode($row);
        }

        return self::$items[$qid];
    }

    /** @return array<string,mixed>|null */
    private static function decode(object $row): array|null
    {
        $data = json_decode((string) $row->data, true, 16);
        if (!is_array($data)) {
            return null;
        }
        $data['fetched_at'] = (string) $row->fetched_at;

        return $data;
    }

    /**
     * What to show for a site made of these keys: a choice by hand wins (also "none"); then the item OpenStreetMap
     * gave; then one found nearby.
     *
     * @param list<string> $keys
     *
     * @return array<string,mixed>|null
     */
    public static function siteInfo(int $tree_id, array $keys): array|null
    {
        $best = null;
        $rank = PHP_INT_MAX;
        foreach ($keys as $key) {
            $link = self::link($tree_id, $key);
            if ($link === null) {
                continue;
            }
            $r = ['manual' => 0, 'osm' => 1, 'near' => 2, 'commons' => 3][$link->source] ?? 9;
            if ($r < $rank && ($link->qid !== '' || $link->source === 'manual')) {
                $best = $link;
                $rank = $r;
            }
        }
        if ($best === null || $best->qid === '') {
            return null;
        }
        $item = self::item((string) $best->qid);
        if ($item === null || (self::isMid((string) $best->qid) && !is_array($item['image'] ?? null))) {
            return null;
        }

        return self::display((string) $best->qid, $item, (string) $best->source);
    }

    /** Does this site key need a lookup (nothing saved yet, or old)? */
    public static function pending(int $tree_id, string $key, string $kind, bool $has_point): bool
    {
        $link = self::link($tree_id, $key);
        if ($link === null) {
            return $kind !== 'house' && $has_point;
        }
        if ($link->qid !== '') {
            $item = self::item((string) $link->qid);

            return $item === null || self::stale((string) $item['fetched_at']);
        }

        return $link->source === 'none' && $kind !== 'house' && $has_point && self::stale((string) $link->checked_at);
    }

    private static function stale(string $datetime): bool
    {
        return strtotime($datetime . ' UTC') < time() - self::REFRESH_DAYS * 86400;
    }

    /**
     * Only safe values for the page: URLs are built here or checked against fixed hosts.
     *
     * @param array<string,mixed> $item
     *
     * @return array<string,mixed>
     */
    private static function display(string $qid, array $item, string $source): array
    {
        $order = array_values(array_unique([explode('-', strtolower(I18N::languageTag()))[0], 'es', 'en']));
        $pick  = static function (array $map) use ($order): array {
            foreach ($order as $lang) {
                if (is_string($map[$lang] ?? null) && $map[$lang] !== '') {
                    return [$lang, $map[$lang]];
                }
            }
            foreach ($map as $lang => $text) {
                if (is_string($text) && $text !== '') {
                    return [(string) $lang, $text];
                }
            }

            return ['', ''];
        };

        [, $label]          = $pick(is_array($item['labels'] ?? null) ? $item['labels'] : []);
        if ($label === '' && is_string($item['title'] ?? null)) {
            $label = $item['title'];   // a Commons file: its name
        }
        [, $description]    = $pick(is_array($item['descriptions'] ?? null) ? $item['descriptions'] : []);
        [$wp_lang, $wp_title] = $pick(is_array($item['articles'] ?? null) ? $item['articles'] : []);

        $wikipedia = '';
        if ($wp_title !== '' && preg_match(self::LANG_PATTERN, $wp_lang) === 1) {
            $wikipedia = 'https://' . $wp_lang . '.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', $wp_title));
        }

        $image = null;
        $img   = is_array($item['image'] ?? null) ? $item['image'] : [];
        if (self::isUrl($img['thumb'] ?? null, self::IMAGE_HOSTS) && self::isUrl($img['page'] ?? null, ['commons.wikimedia.org'])) {
            $image = [
                'thumb'       => $img['thumb'],
                'page'        => $img['page'],
                'author'      => is_string($img['author'] ?? null) ? $img['author'] : '',
                'license'     => is_string($img['license'] ?? null) ? $img['license'] : '',
                'license_url' => self::isUrl($img['license_url'] ?? null, self::LICENSE_HOSTS) ? $img['license_url'] : '',
            ];
        }

        return [
            'qid'         => $qid,
            'source'      => $source,
            'label'       => $label,
            'description' => $description,
            'year'        => is_int($item['year'] ?? null) ? $item['year'] : null,
            'wikipedia'   => $wikipedia,
            'wikidata'    => self::isQid($qid) ? 'https://www.wikidata.org/wiki/' . $qid : '',
            'image'       => $image,
        ];
    }

    /**
     * An https URL, optionally on one of those exact hosts.
     *
     * @param list<string> $hosts
     */
    private static function isUrl(mixed $url, array $hosts = []): bool
    {
        if (!is_string($url) || strlen($url) > 1000 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);

        return ($parts['scheme'] ?? '') === 'https' && ($hosts === [] || in_array($parts['host'] ?? '', $hosts, true)) && !isset($parts['user']);
    }

    // ---------------------------------------------------------------- writing

    /** OpenStreetMap gave the item of the exact object found: remember it (unless an administrator chose). */
    public static function linkFromMap(int $tree_id, string $key, string $qid): void
    {
        if (!self::isQid($qid)) {
            return;
        }
        $link = self::link($tree_id, $key);
        if ($link === null || $link->source !== 'manual') {
            self::saveLink($tree_id, $key, $qid, 'osm');
        }
    }

    /** The point of the site changed (correction by hand): look it up again, except a choice by hand. */
    public static function forgetAutomatic(int $tree_id, string $key): void
    {
        DB::table(self::TABLE_LINK)->where('tree_id', '=', $tree_id)->where('site_key', '=', $key)->whereIn('source', ['near', 'none'])->delete();
        unset(self::$links[$tree_id]);
    }

    /** An administrator's choice: a Q-id or M-id, '' for "no item", or null to go back to the automatic one. */
    public static function setManual(int $tree_id, string $key, string|null $qid): void
    {
        if ($qid === null) {
            DB::table(self::TABLE_LINK)->where('tree_id', '=', $tree_id)->where('site_key', '=', $key)->delete();
        } elseif ($qid === '' || self::isEntity($qid)) {
            self::saveLink($tree_id, $key, $qid, 'manual');
        }
        unset(self::$links[$tree_id]);
    }

    private static function saveLink(int $tree_id, string $key, string $qid, string $source): void
    {
        DB::table(self::TABLE_LINK)->updateOrInsert(
            ['tree_id' => $tree_id, 'site_key' => $key],
            ['qid' => $qid, 'source' => $source, 'checked_at' => gmdate('Y-m-d H:i:s')]
        );
        if (isset(self::$links[$tree_id])) {
            self::$links[$tree_id][$key] = (object) ['site_key' => $key, 'qid' => $qid, 'source' => $source, 'checked_at' => gmdate('Y-m-d H:i:s')];
        }
    }

    // ---------------------------------------------------------------- external requests

    /**
     * Find (if needed) the item of a site and fetch (if needed) its data.
     *
     * @param array{0:float,1:float}|null $point          exact point of the site, or null
     * @param callable|null               $before_request called before each external request; false refuses it
     *
     * @throws BusyException|UnavailableException
     */
    public static function enrich(int $tree_id, string $key, string $address, string $place, string $kind, array|null $point, callable|null $before_request): void
    {
        if (!self::pending($tree_id, $key, $kind, $point !== null)) {
            return;
        }
        if (Geocoder::blockedUntil('wiki') > time()) {
            throw new UnavailableException(UnavailableException::REASON_SERVICE);
        }

        // Past the time limit, give the turn back: what was saved stays, and the browser asks again later.
        $deadline       = microtime(true) + self::MAX_SECONDS;
        $before_request = static function () use ($deadline, $before_request): bool {
            if (microtime(true) > $deadline) {
                throw new BusyException();
            }

            return $before_request === null || $before_request() !== false;
        };

        $lock = Geocoder::acquireTurn();
        try {
            $link = self::link($tree_id, $key);
            if ($link === null || ($link->qid === '' && $link->source === 'none')) {
                $qid = '';
                if ($point !== null && isset(self::RADIUS[$kind])) {
                    $qid = self::searchNear($address, $place, $kind, $point, $before_request);
                    if ($qid === '') {
                        $qid = self::searchCommons($address, $place, $kind, $point, $before_request);
                    }
                }
                self::saveLink($tree_id, $key, $qid, $qid === '' ? 'none' : (self::isMid($qid) ? 'commons' : 'near'));
                $link = self::link($tree_id, $key);
            }
            if ($link !== null && $link->qid !== '') {
                $item = self::item((string) $link->qid);
                if ($item === null || self::stale((string) $item['fetched_at'])) {
                    self::fetchItem((string) $link->qid, $before_request);
                    self::pictureNear((string) $link->qid, $address, $place, $kind, $point, $before_request);
                }
            }
        } finally {
            Geocoder::releaseTurn($lock);
        }
    }

    /** Fetch now the data of an item or file chosen by an administrator. @throws BusyException|UnavailableException */
    public static function fetchChosen(string $qid, callable|null $before_request): void
    {
        if (!self::isEntity($qid) || (self::item($qid) !== null && !self::stale((string) self::item($qid)['fetched_at']))) {
            return;
        }
        if (Geocoder::blockedUntil('wiki') > time()) {
            throw new UnavailableException(UnavailableException::REASON_SERVICE);
        }
        $lock = Geocoder::acquireTurn();
        try {
            self::fetchItem($qid, $before_request);
        } finally {
            Geocoder::releaseTurn($lock);
        }
    }

    /**
     * A picture chosen by an administrator by its title ("File:Name.jpg"): fetch and save it.
     *
     * @return string its M-id, or '' if Commons has no such picture
     *
     * @throws BusyException|UnavailableException
     */
    public static function fetchFileByTitle(string $title, callable|null $before_request): string
    {
        if (!self::isFileTitle($title)) {
            return '';
        }
        if (Geocoder::blockedUntil('wiki') > time()) {
            throw new UnavailableException(UnavailableException::REASON_SERVICE);
        }
        $lock = Geocoder::acquireTurn();
        try {
            return self::fetchFile(['titles' => $title], $before_request);
        } finally {
            Geocoder::releaseTurn($lock);
        }
    }

    /**
     * @param array<string,string> $params
     *
     * @return array<mixed>
     *
     * @throws UnavailableException
     */
    private static function get(string $url, array $params, callable|null $before_request): array
    {
        if ($before_request !== null && $before_request() === false) {
            throw new UnavailableException(UnavailableException::REASON_QUOTA);
        }
        $data = Geocoder::fetch($url . '?' . http_build_query($params + ['format' => 'json', 'formatversion' => '2']), 'wiki');
        if ($data === null) {
            throw new UnavailableException(UnavailableException::REASON_SERVICE);
        }

        return $data;
    }

    /** @return list<string> */
    private static function languages(): array
    {
        $current = explode('-', strtolower(I18N::languageTag()))[0];

        return array_values(array_unique(array_merge(preg_match(self::LANG_PATTERN, $current) === 1 ? [$current] : [], self::LANGUAGES)));
    }

    /**
     * Items near the point, of the same kind, with a similar name (or very close).
     *
     * @param array{0:float,1:float} $point
     */
    private static function searchNear(string $address, string $place, string $kind, array $point, callable|null $before_request): string
    {
        $geo = self::get(self::URL_WIKIDATA, [
            'action'   => 'query',
            'list'     => 'geosearch',
            'gscoord'  => sprintf('%.6F|%.6F', $point[0], $point[1]),
            'gsradius' => (string) self::RADIUS[$kind],
            'gslimit'  => (string) self::MAX_CANDIDATES,
        ], $before_request);

        $distance = [];
        foreach (is_array($geo['query']['geosearch'] ?? null) ? $geo['query']['geosearch'] : [] as $g) {
            if (is_array($g) && is_string($g['title'] ?? null) && self::isQid($g['title']) && is_numeric($g['dist'] ?? null)) {
                $distance[$g['title']] = (float) $g['dist'];
            }
        }
        if ($distance === []) {
            return '';
        }

        $data = self::get(self::URL_WIKIDATA, [
            'action'    => 'wbgetentities',
            'ids'       => implode('|', array_keys($distance)),
            'props'     => 'labels|aliases|descriptions',
            'languages' => implode('|', self::languages()),
        ], $before_request);

        $best  = '';
        $score = -1.0;
        foreach (is_array($data['entities'] ?? null) ? $data['entities'] : [] as $qid => $entity) {
            $qid = (string) $qid;
            if (!isset($distance[$qid]) || !is_array($entity)) {
                continue;
            }
            $names = [];
            foreach (['labels', 'aliases'] as $prop) {
                foreach (is_array($entity[$prop] ?? null) ? $entity[$prop] : [] as $values) {
                    foreach (isset($values['value']) ? [$values] : (is_array($values) ? $values : []) as $v) {
                        if (is_string($v['value'] ?? null)) {
                            $names[] = $v['value'];
                        }
                    }
                }
            }
            $descriptions = [];
            foreach (is_array($entity['descriptions'] ?? null) ? $entity['descriptions'] : [] as $v) {
                if (is_string($v['value'] ?? null)) {
                    $descriptions[] = $v['value'];
                }
            }
            if (!Geocoder::namesKind(implode(' · ', array_merge($names, $descriptions)), $kind)) {
                continue;   // not a church / cemetery / hospital
            }
            $name_score = 0.0;
            foreach ($names as $name) {
                $name_score = max($name_score, Geocoder::nameScore($address, $place, $name));
            }
            if ($name_score < 0.5 && $distance[$qid] > self::NEAR[$kind]) {
                continue;
            }
            $s = $name_score - $distance[$qid] / 10000;
            if ($s > $score) {
                $best  = $qid;
                $score = $s;
            }
        }

        return $best;
    }

    /**
     * An item of Wikidata without a picture: take one of Commons near the site that names it (by the address or by
     * the item's labels), and keep it in the item.
     *
     * @param array{0:float,1:float}|null $point
     */
    private static function pictureNear(string $qid, string $address, string $place, string $kind, array|null $point, callable|null $before_request): void
    {
        $item = self::item($qid);
        if (!self::isQid($qid) || $point === null || !isset(self::COMMONS_RADIUS[$kind]) || $item === null || is_array($item['image'] ?? null)) {
            return;
        }
        $labels = array_values(array_filter(is_array($item['labels'] ?? null) ? $item['labels'] : [], 'is_string'));
        $mid    = self::searchCommons($address, $place, $kind, $point, $before_request, $labels);
        $file   = $mid === '' ? null : self::item($mid);
        if (is_array($file['image'] ?? null)) {
            unset($item['fetched_at']);
            $item['image']      = $file['image'];
            $item['image_near'] = true;   // not the item's own picture: found near the site
            self::saveItem($qid, $item);
        }
    }

    /**
     * Geotagged pictures of Commons near the point whose file name names the building (same kind, similar name).
     *
     * @param array{0:float,1:float} $point
     * @param list<string>           $names other names of the site (labels of its item), also compared
     *
     * @return string the M-id of the best one (saved), or ''
     */
    private static function searchCommons(string $address, string $place, string $kind, array $point, callable|null $before_request, array $names = []): string
    {
        $geo = self::get(self::URL_COMMONS, [
            'action'      => 'query',
            'list'        => 'geosearch',
            'gscoord'     => sprintf('%.6F|%.6F', $point[0], $point[1]),
            'gsradius'    => (string) self::COMMONS_RADIUS[$kind],
            'gsnamespace' => '6',
            'gsprimary'   => 'all',
            'gslimit'     => (string) self::COMMONS_LIMIT,
        ], $before_request);

        $best  = 0;
        $score = -1.0;
        foreach (is_array($geo['query']['geosearch'] ?? null) ? $geo['query']['geosearch'] : [] as $g) {
            if (!is_array($g) || !is_string($g['title'] ?? null) || !self::isFileTitle($g['title']) || !is_int($g['pageid'] ?? null) || !is_numeric($g['dist'] ?? null)) {
                continue;
            }
            $name = preg_replace('/\S*\d\S*/u', ' ', self::fileName($g['title'])) ?? '';   // without dates or numbers
            if (!Geocoder::namesKind($name, $kind)) {
                continue;
            }
            $name_score = Geocoder::nameScore($address, $place, $name);
            foreach ($names as $other) {
                $name_score = max($name_score, Geocoder::nameScore($other, $place, $name));
            }
            if ($name_score < 0.5) {
                continue;   // a picture is only taken if it names the site: being near is not enough
            }
            $s = $name_score - (float) $g['dist'] / 10000;
            if ($s > $score) {
                $best  = $g['pageid'];
                $score = $s;
            }
        }

        return $best === 0 ? '' : self::fetchFile(['pageids' => (string) $best], $before_request);
    }

    /** "File:Iglesia_de_X.jpg" → "Iglesia de X" */
    private static function fileName(string $title): string
    {
        return trim(str_replace('_', ' ', (string) preg_replace('/^File:|\.[a-z]{3,4}$/iD', '', $title)));
    }

    /**
     * Fetch and save one picture of Commons, by page id or title.
     *
     * @param array{pageids:string}|array{titles:string} $which
     *
     * @return string its M-id, or '' if there is no such picture
     */
    private static function fetchFile(array $which, callable|null $before_request): string
    {
        $info = self::get(self::URL_COMMONS, $which + [
            'action'              => 'query',
            'prop'                => 'imageinfo',
            'iiprop'              => 'url|extmetadata',
            'iiurlwidth'          => '480',
            'iiextmetadatafilter' => 'Artist|LicenseShortName|LicenseUrl',
        ], $before_request);
        $page = $info['query']['pages'][0] ?? null;
        if (!is_array($page) || !is_int($page['pageid'] ?? null) || ($page['ns'] ?? null) !== 6 || !is_string($page['title'] ?? null) || !self::isFileTitle($page['title'])) {
            if (isset($which['pageids'])) {
                self::saveItem('M' . $which['pageids'], ['labels' => [], 'title' => '', 'image' => null]);
            }

            return '';
        }
        $image = self::image(is_array($page['imageinfo'][0] ?? null) ? $page['imageinfo'][0] : []);
        $mid   = 'M' . $page['pageid'];
        self::saveItem($mid, ['labels' => [], 'title' => mb_substr(self::fileName($page['title']), 0, 250), 'image' => $image]);

        return $image === null ? '' : $mid;
    }

    /**
     * Picture, author and licence from Commons' imageinfo; only URLs of Wikimedia's hosts.
     *
     * @param array<mixed> $ii
     *
     * @return array<string,string>|null
     */
    private static function image(array $ii): array|null
    {
        $meta  = is_array($ii['extmetadata'] ?? null) ? $ii['extmetadata'] : [];
        $plain = static fn (mixed $v, int $max): string => is_string($v['value'] ?? null)
            ? mb_substr(trim(html_entity_decode(strip_tags($v['value']), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 0, $max) : '';
        if (!self::isUrl($ii['thumburl'] ?? null, self::IMAGE_HOSTS) || !self::isUrl($ii['descriptionurl'] ?? null, ['commons.wikimedia.org'])) {
            return null;
        }

        return [
            'thumb'       => $ii['thumburl'],
            'page'        => $ii['descriptionurl'],
            'author'      => $plain($meta['Artist'] ?? null, 200),
            'license'     => $plain($meta['LicenseShortName'] ?? null, 80),
            'license_url' => self::isUrl($meta['LicenseUrl']['value'] ?? null, self::LICENSE_HOSTS) ? $meta['LicenseUrl']['value'] : '',
        ];
    }

    /** Labels, descriptions, Wikipedia articles, year of foundation and picture (with author and licence). */
    private static function fetchItem(string $qid, callable|null $before_request): void
    {
        if (self::isMid($qid)) {
            self::fetchFile(['pageids' => substr($qid, 1)], $before_request);

            return;
        }
        $languages = self::languages();
        $data      = self::get(self::URL_WIKIDATA, [
            'action'     => 'wbgetentities',
            'ids'        => $qid,
            'props'      => 'labels|descriptions|sitelinks',
            'languages'  => implode('|', $languages),
            'sitefilter' => implode('|', array_map(static fn (string $l): string => str_replace('-', '_', $l) . 'wiki', $languages)),
        ], $before_request);

        $entity = $data['entities'][$qid] ?? null;
        if (!is_array($entity) || isset($entity['missing'])) {
            self::saveItem($qid, ['labels' => [], 'descriptions' => [], 'articles' => [], 'year' => null, 'image' => null]);

            return;
        }

        $text = static function (mixed $map, int $max): array {
            $out = [];
            foreach (is_array($map) ? $map : [] as $lang => $v) {
                if (preg_match(self::LANG_PATTERN, (string) $lang) === 1 && is_string($v['value'] ?? null)) {
                    $out[(string) $lang] = mb_substr(trim($v['value']), 0, $max);
                }
            }

            return $out;
        };

        $articles = [];
        foreach (is_array($entity['sitelinks'] ?? null) ? $entity['sitelinks'] : [] as $site => $v) {
            if (preg_match('/^([a-z]{2,3}(?:_[a-z]{2,8})?)wiki$/D', (string) $site, $m) === 1 && is_string($v['title'] ?? null)) {
                $articles[str_replace('_', '-', $m[1])] = mb_substr($v['title'], 0, 250);
            }
        }

        // Claims one by one: the whole item of a big cathedral can exceed the size limit.
        $claim = static function (string $property) use ($qid, $before_request): mixed {
            $data = self::get(self::URL_WIKIDATA, ['action' => 'wbgetclaims', 'entity' => $qid, 'property' => $property], $before_request);
            foreach (is_array($data['claims'][$property] ?? null) ? $data['claims'][$property] : [] as $c) {
                if (($c['rank'] ?? '') !== 'deprecated' && isset($c['mainsnak']['datavalue']['value'])) {
                    return $c['mainsnak']['datavalue']['value'];
                }
            }

            return null;
        };

        $year = null;
        $time = $claim('P571');   // inception
        if (is_array($time) && is_string($time['time'] ?? null) && preg_match('/^\+(\d{3,4})-/', $time['time'], $m) === 1) {
            $year = (int) $m[1];
        }

        $image = null;
        $file  = $claim('P18');
        if (is_string($file) && $file !== '' && strlen($file) <= 240 && !str_contains($file, '/')) {
            $info  = self::get(self::URL_COMMONS, [
                'action'              => 'query',
                'titles'              => 'File:' . $file,
                'prop'                => 'imageinfo',
                'iiprop'              => 'url|extmetadata',
                'iiurlwidth'          => '480',
                'iiextmetadatafilter' => 'Artist|LicenseShortName|LicenseUrl',
            ], $before_request);
            $ii    = $info['query']['pages'][0]['imageinfo'][0] ?? null;
            $image = is_array($ii) ? self::image($ii) : null;
        }

        self::saveItem($qid, [
            'labels'       => $text($entity['labels'] ?? null, 250),
            'descriptions' => $text($entity['descriptions'] ?? null, 250),
            'articles'     => $articles,
            'year'         => $year,
            'image'        => $image,
        ]);
    }

    /** @param array<string,mixed> $data */
    private static function saveItem(string $qid, array $data): void
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        DB::table(self::TABLE_ITEM)->updateOrInsert(['qid' => $qid], ['data' => $json, 'fetched_at' => gmdate('Y-m-d H:i:s')]);
        self::$items[$qid] = $data + ['fetched_at' => gmdate('Y-m-d H:i:s')];
    }
}
