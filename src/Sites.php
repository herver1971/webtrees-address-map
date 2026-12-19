<?php

/**
 * Address map for webtrees.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace LopezRocchi\Webtrees\AddressMap;

/**
 * Groups events that happened at the same site (a church, a cemetery, a house), although the address may be
 * written in different ways: same address after the aliases, or points found close enough to each other.
 */
final class Sites
{
    /** Distance (metres) at which two exact points are taken as the same site; the smaller one of the pair wins. */
    private const array RADIUS = ['cemetery' => 500.0, 'hospital' => 150.0, 'church' => 80.0, 'house' => 10.0];

    private const float CELL_LAT = 0.005;   // ≈ 555 m, larger than the largest radius
    private const float CELL_LON = 0.02;    // ≥ 500 m up to latitude 77°

    /** @var array<int,int> */
    private array $parent = [];

    /**
     * @param list<array{text:string,kind:string,point:array{0:float,1:float}|null}> $items
     *        text: normalized address and place; point: only for exact locations
     *
     * @return list<list<int>> groups of indexes of $items
     */
    public static function group(array $items): array
    {
        $self         = new self();
        $self->parent = array_keys($items);

        // 1. The same text (after the aliases) is the same site.
        $by_text = [];
        foreach ($items as $i => $item) {
            if (isset($by_text[$item['text']])) {
                $self->union($by_text[$item['text']], $i);
            } else {
                $by_text[$item['text']] = $i;
            }
        }

        // 2. Exact points close to each other, compared only within neighbouring cells of a grid.
        $grid = [];
        foreach ($items as $i => $item) {
            if ($item['point'] !== null) {
                $grid[(int) floor($item['point'][0] / self::CELL_LAT)][(int) floor($item['point'][1] / self::CELL_LON)][] = $i;
            }
        }
        foreach ($grid as $y => $row) {
            foreach ($row as $x => $cell) {
                foreach ($cell as $i) {
                    for ($dy = 0; $dy <= 1; $dy++) {
                        for ($dx = -1; $dx <= 1; $dx++) {
                            if ($dy === 0 && $dx < 0) {
                                continue;   // each pair of cells once
                            }
                            foreach ($grid[$y + $dy][$x + $dx] ?? [] as $j) {
                                if (($dy === 0 && $dx === 0 && $j <= $i) || $self->find($i) === $self->find($j)) {
                                    continue;
                                }
                                $radius = min(self::RADIUS[$items[$i]['kind']] ?? 10.0, self::RADIUS[$items[$j]['kind']] ?? 10.0);
                                if (self::metres($items[$i]['point'], $items[$j]['point']) <= $radius) {
                                    $self->union($i, $j);
                                }
                            }
                        }
                    }
                }
            }
        }

        $groups = [];
        foreach (array_keys($items) as $i) {
            $groups[$self->find($i)][] = $i;
        }

        return array_values($groups);
    }

    private function find(int $i): int
    {
        while ($this->parent[$i] !== $i) {
            $this->parent[$i] = $this->parent[$this->parent[$i]];
            $i                = $this->parent[$i];
        }

        return $i;
    }

    private function union(int $a, int $b): void
    {
        $a = $this->find($a);
        $b = $this->find($b);
        if ($a !== $b) {
            $this->parent[max($a, $b)] = min($a, $b);
        }
    }

    /**
     * @param array{0:float,1:float} $a
     * @param array{0:float,1:float} $b
     */
    public static function metres(array $a, array $b): float
    {
        $r    = 6_371_000.0;
        $dlat = deg2rad($b[0] - $a[0]);
        $dlon = deg2rad($b[1] - $a[1]);
        $h    = sin($dlat / 2) ** 2 + cos(deg2rad($a[0])) * cos(deg2rad($b[0])) * sin($dlon / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($h)));
    }
}
