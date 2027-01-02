<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Geocode;

use Joomla\CMS\Http\Http;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * OpenStreetMap Nominatim backend. Free and keyless, but the public server's
 * usage policy requires (a) an identifying User-Agent with a contact, and
 * (b) at most one request per second — so each lookup throttles itself.
 *
 * @see https://operations.osmfoundation.org/policies/nominatim/
 *
 * @since  2.0.0
 */
final readonly class NominatimGeocoder implements GeocoderInterface
{
    /**
     * @param   Http    $http        HTTP client.
     * @param   string  $userAgent   Identifying User-Agent (with contact) per OSM policy.
     * @param   int     $throttleUs  Microseconds to sleep after each call (>= 1s
     *                                to honour the rate limit). Injectable for tests.
     *
     * @since   2.0.0
     */
    public function __construct(
        private Http $http,
        private string $userAgent,
        private int $throttleUs = 1_100_000,
    ) {}

    /**
     * {@inheritDoc}
     *
     * A street goes to Nominatim's structured search with the ZIP code and a
     * country limit, so a street name shared by several towns lands in the
     * member's. A PO box, or a row with no street, asks for the town.
     *
     * @since   2.0.0
     */
    #[\Override]
    public function geocode(string $street, string $city, string $state, string $country, string $postcode = ''): GeocodeResult
    {
        $query = self::query($street, $city, $state, $country, $postcode);

        if ($query === []) {
            return GeocodeResult::notFound('EMPTY', 'No address to geocode.');
        }

        $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        try {
            $response = $this->http->get($url, ['User-Agent' => $this->userAgent]);
        } catch (\Throwable $e) {
            $this->throttle();

            return GeocodeResult::error('HTTP_ERROR', $e->getMessage());
        }

        $this->throttle();

        if ((int) $response->code === 429) {
            return GeocodeResult::rateLimited('HTTP 429');
        }

        $json = json_decode((string) $response->body, true);

        if (!\is_array($json)) {
            return GeocodeResult::error('BAD_RESPONSE', 'Response was not valid JSON.');
        }

        return self::parse($json, $state, $postcode, AddressNormalizer::cleanStreet($street) !== '');
    }

    /**
     * The structured search parameters for an address, or [] when there is
     * nothing to look up.
     *
     * @param   string  $street    Street address line.
     * @param   string  $city      City / suburb.
     * @param   string  $state     State / region.
     * @param   string  $country   Country.
     * @param   string  $postcode  ZIP or postal code.
     *
     * @return  array<string, string>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function query(string $street, string $city, string $state, string $country, string $postcode = ''): array
    {
        $parts = array_filter([
            'street'     => AddressNormalizer::cleanStreet($street),
            'city'       => trim($city),
            'state'      => trim($state),
            'postalcode' => AddressNormalizer::zip($postcode),
        ], static fn(string $value): bool => $value !== '');

        // A state alone would pin the middle of the state.
        if (!isset($parts['street']) && !isset($parts['city']) && !isset($parts['postalcode'])) {
            return [];
        }

        $code = AddressNormalizer::countryCode($country);

        if ($code !== '') {
            $parts['countrycodes'] = $code;
        } elseif (trim($country) !== '') {
            $parts['country'] = trim($country);
        }

        return $parts + ['format' => 'jsonv2', 'addressdetails' => '1', 'limit' => '1'];
    }

    /**
     * Map Nominatim's answer to a result. Places ranked 26 and up are streets
     * and buildings; anything broader is the town or ZIP area, which is a
     * ROUGH pin when the town was asked for and VAGUE when a street was.
     *
     * @param   array    $json        Decoded response: a list of places.
     * @param   string   $state       The member's state.
     * @param   string   $postcode    The member's ZIP code.
     * @param   boolean  $wantStreet  Whether a street was asked for.
     *
     * @return  GeocodeResult
     *
     * @since   2.0.0
     */
    public static function parse(array $json, string $state = '', string $postcode = '', bool $wantStreet = true): GeocodeResult
    {
        $first = $json[0] ?? null;

        if (!\is_array($first) || !isset($first['lat'], $first['lon'])) {
            return GeocodeResult::notFound();
        }

        $address  = \is_array($first['address'] ?? null) ? $first['address'] : [];
        $gotState = (string) ($address['ISO3166-2-lvl4'] ?? '');
        $gotState = str_contains($gotState, '-') ? substr($gotState, strpos($gotState, '-') + 1) : (string) ($address['state'] ?? '');
        $mismatch = AddressNormalizer::mismatch($state, $postcode, $gotState, (string) ($address['postcode'] ?? ''));

        if ($mismatch !== '') {
            return GeocodeResult::notFound(
                GeocodeResult::MISMATCH,
                'The place found is in another ' . $mismatch . ': ' . (string) ($first['display_name'] ?? ''),
            );
        }

        // An answer without a rank can't be judged, so it is taken as asked.
        $street = !isset($first['place_rank']) || (int) $first['place_rank'] >= 26;

        if ($wantStreet && !$street) {
            return GeocodeResult::notFound(GeocodeResult::VAGUE, 'Only the town was found for this street.');
        }

        return GeocodeResult::found(
            (float) $first['lat'],
            (float) $first['lon'],
            $wantStreet ? GeocodeResult::STREET : GeocodeResult::ROUGH,
        );
    }

    /**
     * {@inheritDoc}
     *
     * @since   2.0.0
     */
    #[\Override]
    public static function composeAddress(string $street, string $city, string $state, string $country, string $postcode = ''): string
    {
        return AddressNormalizer::compose($street, $city, $state, $country, $postcode);
    }

    /**
     * Sleep to stay within the public server's one request a second.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function throttle(): void
    {
        if ($this->throttleUs > 0) {
            usleep($this->throttleUs);
        }
    }
}
