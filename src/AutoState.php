<?php

/**
 * State of the automatic lookups (address-map.auto in the data folder of webtrees): when the next run is due,
 * the list of what is still to do, the hourly counter of external requests and a few numbers for the control panel.
 *
 * Only one run at a time: the caller holds address-map.work.lock (see lock()) while it reads and writes the state.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace LopezRocchi\Webtrees\AddressMap;

final class AutoState
{
    private const string FILE      = 'address-map.auto';
    private const string LOCK_FILE = 'address-map.work.lock';
    private const int    MAX_BYTES = 2_000_000;

    /** Is a run due? Cheap: one small file, no database. */
    public static function due(): bool
    {
        return self::read()['next'] <= time();
    }

    /**
     * @return array{next:int,built:int,todo:list<array{t:int,a:string,p:string,y:int}>,hour:int,n:int,last:int,located:int,pictures:int,stopped:string}
     */
    public static function read(): array
    {
        $file = Geocoder::dataFolder() . self::FILE;
        $raw  = is_file($file) && !is_link($file) ? (string) @file_get_contents($file, false, null, 0, self::MAX_BYTES) : '';
        $data = json_decode($raw, true);
        $data = is_array($data) ? $data : [];

        $todo = [];
        foreach (is_array($data['todo'] ?? null) ? $data['todo'] : [] as $item) {
            if (is_array($item) && is_int($item['t'] ?? null) && is_string($item['a'] ?? null) && is_string($item['p'] ?? null) && is_int($item['y'] ?? null)) {
                $todo[] = ['t' => $item['t'], 'a' => $item['a'], 'p' => $item['p'], 'y' => $item['y']];
            }
        }

        $int = static fn (string $k): int => is_int($data[$k] ?? null) ? $data[$k] : 0;

        return [
            'next'     => $int('next'),
            'built'    => $int('built'),
            'todo'     => $todo,
            'hour'     => $int('hour'),
            'n'        => $int('n'),
            'last'     => $int('last'),
            'located'  => $int('located'),
            'pictures' => $int('pictures'),
            'stopped'  => is_string($data['stopped'] ?? null) ? mb_substr($data['stopped'], 0, 200) : '',
        ];
    }

    /** @param array<string,mixed> $state */
    public static function write(array $state): void
    {
        $file = Geocoder::dataFolder() . self::FILE;
        if (is_link($file)) {
            return;
        }
        // Written aside and renamed, so that a reader never sees it half written.
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            error_log('address-map: could not write ' . $file);
        }
    }

    /**
     * The turn of the automatic run, without waiting: null when another run holds it (or the file cannot be used).
     *
     * @return resource|null
     */
    public static function lock()
    {
        $file = Geocoder::dataFolder() . self::LOCK_FILE;
        if (is_link($file)) {
            return null;
        }
        $fp = @fopen($file, 'c');
        if ($fp === false) {
            return null;
        }
        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);

            return null;
        }

        return $fp;
    }

    /** @param resource $fp */
    public static function unlock($fp): void
    {
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    /** Forget the list, so that the next run builds it again (after clearing the cache, changing aliases…). */
    public static function reset(): void
    {
        $state          = self::read();
        $state['todo']  = [];
        $state['built'] = 0;
        $state['next']  = 0;
        self::write($state);
    }
}
