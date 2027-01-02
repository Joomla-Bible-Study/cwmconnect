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
 * Immutable outcome of a single geocode lookup. Decouples the worker from any
 * one provider's response shape: each provider maps its API result into one of
 * the four factory states (found / not-found / rate-limited / error).
 *
 * @since  2.0.0
 */
final readonly class GeocodeResult
{
    /**
     * A pin on the street address itself.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string STREET = 'street';

    /**
     * A pin on the town or ZIP code only, as a PO box gets.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string ROUGH = 'rough';

    /**
     * The geocoder found a place in another state or ZIP area than the
     * member's, so the answer was refused.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string MISMATCH = 'MISMATCH';

    /**
     * The geocoder found only the town for a street address.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string VAGUE = 'VAGUE';

    /**
     * @param   bool        $found        Coordinates were resolved.
     * @param   bool        $rateLimited  Provider asked us to slow down / back off.
     * @param   float|null  $lat          Latitude when found.
     * @param   float|null  $lng          Longitude when found.
     * @param   string      $status       Short machine status (OK, ZERO_RESULTS, …).
     * @param   string      $message      Human-readable detail for the error log.
     * @param   string      $precision    STREET or ROUGH when found, else ''.
     *
     * @since   2.0.0
     */
    private function __construct(
        public bool $found,
        public bool $rateLimited,
        public ?float $lat,
        public ?float $lng,
        public string $status,
        public string $message,
        public string $precision = '',
    ) {}

    /**
     * Coordinates resolved.
     *
     * @param   float   $lat        Latitude.
     * @param   float   $lng        Longitude.
     * @param   string  $precision  STREET, or ROUGH for a town-level pin.
     *
     * @return  self
     *
     * @since   2.0.0
     */
    public static function found(float $lat, float $lng, string $precision = self::STREET): self
    {
        return new self(true, false, $lat, $lng, 'OK', '', $precision);
    }

    /**
     * No match for the address (a real answer, not a failure).
     *
     * @param   string  $status   Provider status.
     * @param   string  $message  Detail.
     *
     * @return  self
     *
     * @since   2.0.0
     */
    public static function notFound(string $status = 'ZERO_RESULTS', string $message = ''): self
    {
        return new self(false, false, null, null, $status, $message);
    }

    /**
     * Provider rate-limited us; the caller should back off and retry.
     *
     * @param   string  $message  Detail.
     *
     * @return  self
     *
     * @since   2.0.0
     */
    public static function rateLimited(string $message = ''): self
    {
        return new self(false, true, null, null, 'RATE_LIMITED', $message);
    }

    /**
     * A genuine error (bad key, transport failure, malformed response).
     *
     * @param   string  $status   Provider/transport status.
     * @param   string  $message  Detail.
     *
     * @return  self
     *
     * @since   2.0.0
     */
    public static function error(string $status, string $message = ''): self
    {
        return new self(false, false, null, null, $status, $message);
    }
}
