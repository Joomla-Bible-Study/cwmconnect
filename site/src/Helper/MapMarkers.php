<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Turns directory rows into the pins of the member map.
 *
 * The rows come from the members list, which has already blanked what the
 * viewer may not see: a member whose household keeps its address private has
 * lat/lng 0 and gets no pin. Members at the same point (a household, as a rule)
 * share one pin that lists them all, or their pins would sit exactly on top of
 * each other.
 *
 * @since  __DEPLOY_VERSION__
 */
final class MapMarkers
{
    /**
     * Decimal places two positions must share to count as one address
     * (about 10 cm).
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private const PRECISION = 6;

    /**
     * Build the pins.
     *
     * @param   iterable<object>          $items       Rows from the members list.
     * @param   callable(string): string  $profileUrl  A member's profile URL, from their `id:alias` slug
     *                                                (the alias spares the router a lookup per pin).
     * @param   callable(int): string     $photoUrl    A member id's photo URL.
     *
     * @return  list<array{lat: float, lng: float, address: string, members: list<array{name: string, household: string, position: string, url: string, photo: string}>}>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function build(iterable $items, callable $profileUrl, callable $photoUrl): array
    {
        $pins = [];

        foreach ($items as $item) {
            $lat = (float) ($item->lat ?? 0);
            $lng = (float) ($item->lng ?? 0);

            if (!self::isPlaceable($lat, $lng)) {
                continue;
            }

            $key = number_format($lat, self::PRECISION, '.', '') . ',' . number_format($lng, self::PRECISION, '.', '');

            $pins[$key] ??= [
                'lat'     => round($lat, self::PRECISION),
                'lng'     => round($lng, self::PRECISION),
                'address' => self::address($item),
                'members' => [],
            ];

            $id       = (int) ($item->id ?? 0);
            $position = trim((string) ($item->con_position ?? ''));

            $pins[$key]['members'][] = [
                'name'      => trim((string) (($item->name ?? '') ?: ($item->lname ?? ''))),
                'household' => trim((string) ($item->household_name ?? '')),
                'position'  => $position === '-1' ? '' : $position,
                'url'       => $profileUrl(self::slug($id, (string) ($item->alias ?? ''))),
                'photo'     => trim((string) ($item->image ?? '')) !== '' ? $photoUrl($id) : '',
            ];
        }

        return array_values($pins);
    }

    /**
     * How many members the pins hold.
     *
     * @param   list<array{members: list<mixed>}>  $pins  From {@see build()}.
     *
     * @return  int
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function memberCount(array $pins): int
    {
        return array_sum(array_map(static fn(array $pin): int => \count($pin['members']), $pins));
    }

    /**
     * Whether a position can go on the map: not the 0,0 that stands for "no
     * position" or a hidden address, and on the globe.
     *
     * @param   float  $lat  Latitude.
     * @param   float  $lng  Longitude.
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function isPlaceable(float $lat, float $lng): bool
    {
        if ($lat === 0.0 && $lng === 0.0) {
            return false;
        }

        return abs($lat) <= 90 && abs($lng) <= 180;
    }

    /**
     * A member's `id:alias` slug, or the bare id when they have no alias.
     *
     * @param   int     $id     Member id.
     * @param   string  $alias  Member alias.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function slug(int $id, string $alias): string
    {
        $alias = trim($alias);

        return $alias === '' ? (string) $id : $id . ':' . $alias;
    }

    /**
     * The first address found at a pin, on one line.
     *
     * @param   object  $item  Member row.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function address(object $item): string
    {
        return implode(', ', array_filter(array_map(
            static fn(string $column): string => trim((string) ($item->{$column} ?? '')),
            ['address', 'suburb', 'state', 'postcode'],
        )));
    }
}
