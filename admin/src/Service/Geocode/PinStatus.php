<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Geocode;

use Joomla\Database\DatabaseInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Where a member stands on the map. Map Locations, its filter and totals,
 * and the dashboard all read the status from here, so they always agree.
 *
 * @since  __DEPLOY_VERSION__
 */
final class PinStatus
{
    /**
     * Pinned on the street address.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string STREET = 'street';

    /**
     * Pinned on the town only, as a PO box is.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string ROUGH = 'rough';

    /**
     * Pinned by hand.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string MANUAL = 'manual';

    /**
     * Pinned before the geocoder checked its answers: worth looking up again.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string RECHECK = 'recheck';

    /**
     * Has the household's pin and no address of their own.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string HOUSEHOLD = 'household';

    /**
     * The last lookup failed.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string NOT_FOUND = 'notfound';

    /**
     * Has an address that hasn't been looked up yet.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string WAITING = 'waiting';

    /**
     * No address and no pin.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string NO_ADDRESS = 'noaddress';

    /**
     * Every status, in the order the page shows them.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const array ALL = [
        self::NOT_FOUND, self::WAITING, self::RECHECK, self::ROUGH, self::STREET, self::MANUAL, self::HOUSEHOLD, self::NO_ADDRESS,
    ];

    /**
     * The statuses that need someone to act, which the page shows first.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const array ATTENTION = [self::NOT_FOUND, self::WAITING, self::RECHECK];

    /**
     * The status of one member.
     *
     * @param   string   $address    The street line.
     * @param   float    $lat        Latitude, 0 for none.
     * @param   float    $lng        Longitude, 0 for none.
     * @param   string   $source     The geo_source column.
     * @param   boolean  $failed     Whether the last lookup failed.
     *
     * @return  string  One of the constants.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function of(string $address, float $lat, float $lng, string $source, bool $failed): string
    {
        $pinned  = $lat != 0.0 && $lng != 0.0;
        $address = trim($address) !== '';

        return match (true) {
            $source === self::MANUAL && $pinned     => self::MANUAL,
            $failed && $address                     => self::NOT_FOUND,
            !$address                               => $pinned ? self::HOUSEHOLD : self::NO_ADDRESS,
            !$pinned                                => self::WAITING,
            $source === self::ROUGH                 => self::ROUGH,
            $source === self::STREET                => self::STREET,
            default                                 => self::RECHECK,
        };
    }

    /**
     * The same rule as SQL, for a query over the members table as `a` joined
     * to the failed lookups as `u`.
     *
     * @param   DatabaseInterface  $db  The database.
     *
     * @return  string  A CASE expression giving the status.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function sql(DatabaseInterface $db): string
    {
        $pinned  = '(CAST(' . $db->quoteName('a.lat') . ' AS DECIMAL(12,8)) <> 0 AND CAST(' . $db->quoteName('a.lng') . ' AS DECIMAL(12,8)) <> 0)';
        $address = 'TRIM(COALESCE(' . $db->quoteName('a.address') . ", '')) <> ''";
        $source  = $db->quoteName('a.geo_source');
        $failed  = $db->quoteName('u.member_id') . ' IS NOT NULL';

        return 'CASE'
            . " WHEN $source = " . $db->quote(self::MANUAL) . " AND $pinned THEN " . $db->quote(self::MANUAL)
            . " WHEN $failed AND $address THEN " . $db->quote(self::NOT_FOUND)
            . " WHEN NOT ($address) AND $pinned THEN " . $db->quote(self::HOUSEHOLD)
            . " WHEN NOT ($address) THEN " . $db->quote(self::NO_ADDRESS)
            . " WHEN NOT $pinned THEN " . $db->quote(self::WAITING)
            . " WHEN $source = " . $db->quote(self::ROUGH) . ' THEN ' . $db->quote(self::ROUGH)
            . " WHEN $source = " . $db->quote(self::STREET) . ' THEN ' . $db->quote(self::STREET)
            . ' ELSE ' . $db->quote(self::RECHECK) . ' END';
    }

    /**
     * How many published members have each status.
     *
     * @param   DatabaseInterface  $db  The database.
     *
     * @return  array<string, int>  Every status, zero where none.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function counts(DatabaseInterface $db): array
    {
        $query = $db->createQuery()
            ->select(self::sql($db) . ' AS ' . $db->quoteName('pin_status'))
            ->select('COUNT(*) AS ' . $db->quoteName('n'))
            ->from($db->quoteName('#__cwmconnect_details', 'a'))
            ->join('LEFT', $db->quoteName('#__cwmconnect_geoupdate', 'u'), $db->quoteName('u.member_id') . ' = ' . $db->quoteName('a.id'))
            ->where($db->quoteName('a.published') . ' = 1')
            // Not "status": the failed-lookups table has a column of that name,
            // which GROUP BY would pick over the alias.
            ->group($db->quoteName('pin_status'));

        $counts = array_fill_keys(self::ALL, 0);

        foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row) {
            $counts[(string) $row->pin_status] = (int) $row->n;
        }

        return $counts;
    }
}
