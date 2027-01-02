<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Geocode;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * What a save does to a member's map pin. An address that changed loses its
 * old pin and is looked up again; coordinates typed in the form are kept and
 * marked as set by hand; a member with no pin yet is looked up; anything else
 * keeps its pin without asking the geocoder.
 *
 * @since  __DEPLOY_VERSION__
 */
final class PinChange
{
    /**
     * A pin typed in by an administrator, which the geocoder leaves alone.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string MANUAL = 'manual';

    /**
     * The columns that make up an address.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const array ADDRESS = ['address', 'suburb', 'state', 'postcode', 'country'];

    /**
     * Decide a save.
     *
     * @param   array|null  $before  The stored row's address columns, lat, lng
     *                               and geo_source; null for a new member.
     * @param   array       $data    The data being saved. A column it lacks
     *                               (such as a locked one) is unchanged.
     *
     * @return  array{geocode: bool, set: array<string, string>}  Whether to look
     *          the address up after the save, and the values to save with it.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function decide(?array $before, array $data): array
    {
        $before ??= [];
        $value  = static fn(string $key): string => trim((string) (\array_key_exists($key, $data) ? $data[$key] : ($before[$key] ?? '')));
        $number = static fn(mixed $v): float => is_numeric(trim((string) $v)) ? (float) trim((string) $v) : 0.0;

        $changed = false;

        foreach (self::ADDRESS as $key) {
            $new = $value($key);
            $old = trim((string) ($before[$key] ?? ''));

            // "37015" and "37015-0872" are the same place.
            if ($key === 'postcode') {
                [$new, $old] = [AddressNormalizer::zip($new), AddressNormalizer::zip($old)];
            }

            if (strcasecmp($new, $old) !== 0) {
                $changed = true;
            }
        }

        $oldLat = $number($before['lat'] ?? 0);
        $oldLng = $number($before['lng'] ?? 0);
        $newLat = \array_key_exists('lat', $data) ? $number($data['lat']) : $oldLat;
        $newLng = \array_key_exists('lng', $data) ? $number($data['lng']) : $oldLng;
        $typed  = ($newLat !== $oldLat || $newLng !== $oldLng) && $newLat !== 0.0 && $newLng !== 0.0;

        if ($typed) {
            return ['geocode' => false, 'set' => ['geo_source' => self::MANUAL]];
        }

        $hasAddress = $value('address') !== '';

        if ($changed) {
            return ['geocode' => $hasAddress, 'set' => ['lat' => '0', 'lng' => '0', 'geo_source' => '']];
        }

        if ($newLat === 0.0 || $newLng === 0.0) {
            return ['geocode' => $hasAddress, 'set' => ['geo_source' => '']];
        }

        return ['geocode' => false, 'set' => []];
    }
}
