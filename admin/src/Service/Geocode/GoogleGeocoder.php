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
 * Google Maps Geocoding API backend (JSON endpoint). Requires an API key from a
 * Google Cloud project with the Geocoding API enabled and billing active.
 *
 * @since  2.0.0
 */
final readonly class GoogleGeocoder implements GeocoderInterface
{
    /**
     * @param   Http    $http    HTTP client.
     * @param   string  $apiKey  Google Geocoding API key.
     *
     * @since   2.0.0
     */
    public function __construct(private Http $http, private string $apiKey) {}

    /**
     * Result types that mean the street address itself was found.
     *
     * @since  __DEPLOY_VERSION__
     */
    private const array STREET_TYPES = ['street_address', 'premise', 'subpremise', 'route', 'establishment', 'point_of_interest'];

    /**
     * {@inheritDoc}
     *
     * The country and ZIP code also go in as component filters, so Google
     * keeps to them.
     *
     * @since   2.0.0
     */
    #[\Override]
    public function geocode(string $street, string $city, string $state, string $country, string $postcode = ''): GeocodeResult
    {
        if ($this->apiKey === '') {
            return GeocodeResult::error('REQUEST_DENIED', 'No Google Geocoding API key is configured.');
        }

        $address = self::composeAddress($street, $city, $state, $country, $postcode);

        if ($address === '') {
            return GeocodeResult::notFound('EMPTY', 'No address to geocode.');
        }

        $components = array_filter([
            ($code = AddressNormalizer::countryCode($country)) !== '' ? 'country:' . strtoupper($code) : '',
            ($zip = AddressNormalizer::zip($postcode)) !== '' ? 'postal_code:' . $zip : '',
        ]);
        $url = 'https://maps.googleapis.com/maps/api/geocode/json?address=' . rawurlencode($address)
            . ($components !== [] ? '&components=' . rawurlencode(implode('|', $components)) : '')
            . '&key=' . rawurlencode($this->apiKey);

        try {
            $response = $this->http->get($url);
        } catch (\Throwable $e) {
            return GeocodeResult::error('HTTP_ERROR', $e->getMessage());
        }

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
     * Map Google's answer to a result. A street address, building or road is
     * a street match; anything broader (the town, the ZIP area) is a ROUGH
     * pin when the town was asked for and VAGUE when a street was.
     *
     * @param   array    $json        Decoded response.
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
        $status  = (string) ($json['status'] ?? '');
        $message = (string) ($json['error_message'] ?? '');

        if ($status === 'OVER_QUERY_LIMIT') {
            return GeocodeResult::rateLimited($message);
        }

        if ($status === 'ZERO_RESULTS') {
            return GeocodeResult::notFound($status, $message);
        }

        if ($status !== 'OK') {
            return GeocodeResult::error($status !== '' ? $status : 'UNKNOWN', $message);
        }

        $first    = \is_array($json['results'][0] ?? null) ? $json['results'][0] : [];
        $location = $first['geometry']['location'] ?? null;

        if (!\is_array($location) || !isset($location['lat'], $location['lng'])) {
            return GeocodeResult::error('OK', 'Result contained no location.');
        }

        $gotState = '';
        $gotZip   = '';

        foreach ((array) ($first['address_components'] ?? []) as $component) {
            $types = (array) ($component['types'] ?? []);

            if (\in_array('administrative_area_level_1', $types, true)) {
                $gotState = (string) ($component['short_name'] ?? '');
            } elseif (\in_array('postal_code', $types, true)) {
                $gotZip = (string) ($component['short_name'] ?? '');
            }
        }

        $mismatch = AddressNormalizer::mismatch($state, $postcode, $gotState, $gotZip);

        if ($mismatch !== '') {
            return GeocodeResult::notFound(
                GeocodeResult::MISMATCH,
                'The place found is in another ' . $mismatch . ': ' . (string) ($first['formatted_address'] ?? ''),
            );
        }

        // An answer without types can't be judged, so it is taken as asked.
        $types  = (array) ($first['types'] ?? []);
        $street = $types === [] || array_intersect($types, self::STREET_TYPES) !== [];

        if ($wantStreet && !$street) {
            return GeocodeResult::notFound(GeocodeResult::VAGUE, 'Only the town was found for this street.');
        }

        return GeocodeResult::found(
            (float) $location['lat'],
            (float) $location['lng'],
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
}
