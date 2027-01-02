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
 * Pure address tidying shared by the geocoders. Street geocoders (Nominatim
 * especially) miss when an address carries a secondary unit designator
 * ("Apt 3", "Unit 202", "# 369") or is a PO box (no point to resolve). This
 * normaliser strips unit designators and drops PO-box street lines so the
 * lookup falls back to a town pin, which is stored as a rough one.
 *
 * @since  2.0.0
 */
final class AddressNormalizer
{
    /**
     * Secondary-unit keywords kept deliberately unambiguous — common English
     * words (floor, room, lot) are excluded so real street names survive.
     *
     * @since  2.0.0
     */
    private const string UNIT_KEYWORDS = 'apt|apartment|unit|ste|suite|bldg|building|dept|department|spc|space|trlr|trailer';

    /**
     * US state and territory names, keyed by their lower-case name, for
     * comparing a member's state with the one a geocoder answered with.
     *
     * @since  __DEPLOY_VERSION__
     */
    private const array US_STATES = [
        'alabama' => 'AL', 'alaska' => 'AK', 'arizona' => 'AZ', 'arkansas' => 'AR', 'california' => 'CA',
        'colorado' => 'CO', 'connecticut' => 'CT', 'delaware' => 'DE', 'district of columbia' => 'DC',
        'florida' => 'FL', 'georgia' => 'GA', 'hawaii' => 'HI', 'idaho' => 'ID', 'illinois' => 'IL',
        'indiana' => 'IN', 'iowa' => 'IA', 'kansas' => 'KS', 'kentucky' => 'KY', 'louisiana' => 'LA',
        'maine' => 'ME', 'maryland' => 'MD', 'massachusetts' => 'MA', 'michigan' => 'MI', 'minnesota' => 'MN',
        'mississippi' => 'MS', 'missouri' => 'MO', 'montana' => 'MT', 'nebraska' => 'NE', 'nevada' => 'NV',
        'new hampshire' => 'NH', 'new jersey' => 'NJ', 'new mexico' => 'NM', 'new york' => 'NY',
        'north carolina' => 'NC', 'north dakota' => 'ND', 'ohio' => 'OH', 'oklahoma' => 'OK', 'oregon' => 'OR',
        'pennsylvania' => 'PA', 'rhode island' => 'RI', 'south carolina' => 'SC', 'south dakota' => 'SD',
        'tennessee' => 'TN', 'texas' => 'TX', 'utah' => 'UT', 'vermont' => 'VT', 'virginia' => 'VA',
        'washington' => 'WA', 'west virginia' => 'WV', 'wisconsin' => 'WI', 'wyoming' => 'WY',
        'puerto rico' => 'PR', 'guam' => 'GU', 'united states virgin islands' => 'VI', 'virgin islands' => 'VI',
        'american samoa' => 'AS', 'northern mariana islands' => 'MP',
    ];

    /**
     * Compose a single query string from the parts, after tidying the street.
     * The ZIP code goes in too, which keeps a street that exists in several
     * towns in the right one.
     *
     * @param   string  $street    Street address line.
     * @param   string  $city      City / suburb.
     * @param   string  $state     State / region.
     * @param   string  $country   Country.
     * @param   string  $postcode  ZIP or postal code.
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public static function compose(string $street, string $city, string $state, string $country, string $postcode = ''): string
    {
        return implode(
            ', ',
            array_filter(array_map('trim', [self::cleanStreet($street), $city, $state, self::zip($postcode), $country])),
        );
    }

    /**
     * Whether a street line is a PO box, which has no place on a map.
     *
     * @param   string  $street  Raw street line.
     *
     * @return  boolean
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function isPoBox(string $street): bool
    {
        return (bool) preg_match('/\bp\.?\s*o\.?\s*box\b/i', $street)
            || (bool) preg_match('/\bpost\s+office\s+box\b/i', $street);
    }

    /**
     * The five-digit form of a US ZIP code ("37015-1234" gives "37015"); any
     * other postal code comes back trimmed.
     *
     * @param   string  $postcode  ZIP or postal code.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function zip(string $postcode): string
    {
        $postcode = trim($postcode);

        return preg_match('/^(\d{5})(?:[\s-]?\d{4})?$/', $postcode, $m) ? $m[1] : $postcode;
    }

    /**
     * The lower-case two-letter country code for a country as members type
     * it: "US", "USA" and "United States" all give "us". Anything else that
     * isn't two letters gives '' (no country limit).
     *
     * @param   string  $country  Country.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function countryCode(string $country): string
    {
        $country = strtolower(trim(str_replace('.', '', $country)));

        if (\in_array($country, ['us', 'usa', 'united states', 'united states of america'], true)) {
            return 'us';
        }

        return preg_match('/^[a-z]{2}$/', $country) ? $country : '';
    }

    /**
     * A US state's two-letter code, from the code or the full name in any
     * case; '' when it isn't a US state or territory.
     *
     * @param   string  $state  State as typed.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function stateCode(string $state): string
    {
        $state = strtolower(trim(str_replace('.', '', $state)));

        if ($state === '') {
            return '';
        }

        if (preg_match('/^[a-z]{2}$/', $state)) {
            $code = strtoupper($state);

            return \in_array($code, self::US_STATES, true) ? $code : '';
        }

        return self::US_STATES[$state] ?? '';
    }

    /**
     * Why a geocoder's answer can't be the member's address: '' when it can,
     * 'state' when it is in another US state, 'ZIP' when its ZIP code is in
     * another ZIP area (the first three digits differ, which is further than
     * a neighbouring ZIP code). A part either side doesn't know isn't checked.
     *
     * @param   string  $wantState  The member's state as typed.
     * @param   string  $wantZip    The member's ZIP code.
     * @param   string  $gotState   The answer's state (code or name).
     * @param   string  $gotZip     The answer's ZIP code.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function mismatch(string $wantState, string $wantZip, string $gotState, string $gotZip): string
    {
        $want = self::stateCode($wantState);
        $got  = self::stateCode($gotState);

        if ($want !== '' && $got !== '' && $want !== $got) {
            return 'state';
        }

        $want = self::zip($wantZip);
        $got  = self::zip($gotZip);

        if (preg_match('/^\d{5}$/', $want) && preg_match('/^\d{5}$/', $got) && substr($want, 0, 3) !== substr($got, 0, 3)) {
            return 'ZIP';
        }

        return '';
    }

    /**
     * Tidy a street line: PO boxes collapse to empty (so the caller falls back
     * to a city/state lookup); unit/apartment/suite designators are removed.
     *
     * @param   string  $street  Raw street line.
     *
     * @return  string  Cleaned street, or '' for a PO box.
     *
     * @since   2.0.0
     */
    public static function cleanStreet(string $street): string
    {
        $street = trim($street);

        if ($street === '') {
            return '';
        }

        if (self::isPoBox($street)) {
            return '';
        }

        // Drop "Apt 3" / "Unit 202" / "Ste 100" / "Bldg A" …
        $street = preg_replace('/\b(?:' . self::UNIT_KEYWORDS . ')\b\.?\s*#?\s*[\w\-]+/i', '', (string) $street);

        // Drop a bare "# 369" style designator.
        $street = preg_replace('/#\s*[\w\-]+/', '', (string) $street);

        // Tidy doubled spaces and trailing separators.
        $street = preg_replace('/\s{2,}/', ' ', (string) $street);

        return trim((string) $street, " ,.-\t");
    }
}
