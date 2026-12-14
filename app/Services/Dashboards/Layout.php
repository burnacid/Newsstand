<?php

namespace App\Services\Dashboards;

/**
 * The dashboard grid: 12 columns, rows of a fixed height. Widgets never overlap and float up
 * as far as they can, the way the editor (gridstack, float off) lays them out, so the read-only
 * CSS grid shows exactly what was arranged.
 */
final class Layout
{
    public const COLUMNS = 12;

    public const MIN_H = 2;

    public const MAX_H = 16;

    /**
     * Clamp each widget to the grid, then settle them: in reading order, each moves down past
     * anything it overlaps, then up as far as it fits.
     *
     * @param  iterable<array{id: int, x: int, y: int, w: int, h: int}>  $items
     * @return list<array{id: int, x: int, y: int, w: int, h: int}> in reading order
     */
    public static function settle(iterable $items): array
    {
        $items = array_map(self::clamp(...), is_array($items) ? $items : iterator_to_array($items, false));

        usort($items, fn (array $a, array $b) => [$a['y'], $a['x'], $a['id']] <=> [$b['y'], $b['x'], $b['id']]);

        $placed = [];

        foreach ($items as $item) {
            while (self::collides($placed, $item)) {
                $item['y']++;
            }

            while ($item['y'] > 0 && ! self::collides($placed, [...$item, 'y' => $item['y'] - 1])) {
                $item['y']--;
            }

            $placed[] = $item;
        }

        usort($placed, fn (array $a, array $b) => [$a['y'], $a['x'], $a['id']] <=> [$b['y'], $b['x'], $b['id']]);

        return $placed;
    }

    /**
     * The first free place, in reading order, for a widget of this size.
     *
     * @param  iterable<array{id: int, x: int, y: int, w: int, h: int}>  $items
     * @return array{x: int, y: int}
     */
    public static function freeSpot(iterable $items, int $w, int $h): array
    {
        $items = is_array($items) ? $items : iterator_to_array($items, false);
        $w = max(1, min(self::COLUMNS, $w));

        for ($y = 0; ; $y++) {
            for ($x = 0; $x + $w <= self::COLUMNS; $x++) {
                if (! self::collides($items, ['id' => 0, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h])) {
                    return ['x' => $x, 'y' => $y];
                }
            }
        }
    }

    /**
     * @param  array{id: int, x: int, y: int, w: int, h: int}  $item
     * @return array{id: int, x: int, y: int, w: int, h: int}
     */
    public static function clamp(array $item): array
    {
        $w = max(1, min(self::COLUMNS, (int) $item['w']));

        return [
            'id' => (int) $item['id'],
            'x' => max(0, min(self::COLUMNS - $w, (int) $item['x'])),
            'y' => max(0, (int) $item['y']),
            'w' => $w,
            'h' => max(self::MIN_H, min(self::MAX_H, (int) $item['h'])),
        ];
    }

    /**
     * @param  array<array{id: int, x: int, y: int, w: int, h: int}>  $placed
     * @param  array{id: int, x: int, y: int, w: int, h: int}  $item
     */
    private static function collides(array $placed, array $item): bool
    {
        foreach ($placed as $other) {
            if ($other['id'] !== $item['id']
                && $item['x'] < $other['x'] + $other['w'] && $other['x'] < $item['x'] + $item['w']
                && $item['y'] < $other['y'] + $other['h'] && $other['y'] < $item['y'] + $item['h']) {
                return true;
            }
        }

        return false;
    }
}
