<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Geocode;

use CWM\Component\Cwmconnect\Administrator\Service\Geocode\NominatimGeocoder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Coverage for the pure response mapping {@see NominatimGeocoder::parse()} and
 * the shared address composer.
 */
#[CoversClass(NominatimGeocoder::class)]
final class NominatimGeocoderTest extends TestCase
{
    #[Test]
    public function firstMatchIsFound(): void
    {
        // Nominatim returns a list; lat/lon are strings, hence the float cast.
        $r = NominatimGeocoder::parse([
            ['lat' => '36.131973', 'lon' => '-86.812370', 'display_name' => 'Nashville'],
            ['lat' => '1.0', 'lon' => '2.0'],
        ]);

        self::assertTrue($r->found);
        self::assertSame(36.131973, $r->lat);
        self::assertSame(-86.81237, $r->lng);
    }

    #[Test]
    public function emptyListIsNotFound(): void
    {
        $r = NominatimGeocoder::parse([]);

        self::assertFalse($r->found);
        self::assertFalse($r->rateLimited);
        self::assertSame('ZERO_RESULTS', $r->status);
    }

    #[Test]
    public function matchWithoutCoordinatesIsNotFound(): void
    {
        $r = NominatimGeocoder::parse([['display_name' => 'Somewhere']]);

        self::assertFalse($r->found);
    }

    #[Test]
    public function composeAddressJoinsAndDropsEmpties(): void
    {
        self::assertSame(
            '2800 Blair Blvd, Nashville, TN, USA',
            NominatimGeocoder::composeAddress('2800 Blair Blvd', 'Nashville', 'TN', 'USA'),
        );
        self::assertSame('', NominatimGeocoder::composeAddress('', '', '', ''));
    }


    /**
     * A made-up place in Nominatim's jsonv2 shape.
     */
    private static function place(int $rank, string $iso = 'US-TN', string $zip = '37015'): array
    {
        return [[
            'lat' => '36.27', 'lon' => '-87.06', 'place_rank' => $rank, 'display_name' => 'Example',
            'address' => ['ISO3166-2-lvl4' => $iso, 'state' => 'Tennessee', 'postcode' => $zip],
        ]];
    }

    #[Test]
    public function aStreetMatchInTheMembersStateIsAStreetPin(): void
    {
        $r = NominatimGeocoder::parse(self::place(30), 'TN', '37015-1234');

        self::assertTrue($r->found);
        self::assertSame('street', $r->precision);
    }

    #[Test]
    public function anAnswerInAnotherStateIsRefused(): void
    {
        // A street name shared by towns in two states, answered in the wrong one.
        $r = NominatimGeocoder::parse(self::place(30, 'US-AL', '35401'), 'TN', '37015');

        self::assertFalse($r->found);
        self::assertSame('MISMATCH', $r->status);
    }

    #[Test]
    public function anAnswerInAFarZipAreaIsRefusedButANeighbouringZipIsNot(): void
    {
        self::assertSame('MISMATCH', NominatimGeocoder::parse(self::place(30, 'US-TN', '38401'), 'TN', '37015')->status);
        self::assertTrue(NominatimGeocoder::parse(self::place(30, 'US-TN', '37035'), 'TN', '37015')->found);
    }

    #[Test]
    public function onlyTheTownForAStreetIsVague(): void
    {
        $r = NominatimGeocoder::parse(self::place(16), 'TN', '37015');

        self::assertFalse($r->found);
        self::assertSame('VAGUE', $r->status);
    }

    #[Test]
    public function theTownAskedForIsARoughPin(): void
    {
        $r = NominatimGeocoder::parse(self::place(16), 'TN', '37015', false);

        self::assertTrue($r->found);
        self::assertSame('rough', $r->precision);
    }

    #[Test]
    public function aStreetIsAskedForWithItsZipAndCountry(): void
    {
        $q = NominatimGeocoder::query('12 Example Rd Apt 4', 'Sampletown', 'TN', 'USA', '37015-1234');

        self::assertSame('12 Example Rd', $q['street']);
        self::assertSame('37015', $q['postalcode']);
        self::assertSame('us', $q['countrycodes']);
        self::assertSame('1', $q['addressdetails']);
    }

    #[Test]
    public function aPoBoxAsksForTheTownAndAStateAloneAsksForNothing(): void
    {
        $q = NominatimGeocoder::query('PO Box 123', 'Sampletown', 'TN', 'US', '37015');

        self::assertArrayNotHasKey('street', $q);
        self::assertSame('Sampletown', $q['city']);
        self::assertSame([], NominatimGeocoder::query('', '', 'TN', 'US'));
    }
}
