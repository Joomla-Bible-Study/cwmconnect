<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Geocode;

use CWM\Component\Cwmconnect\Administrator\Service\Geocode\AddressNormalizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Coverage for the pure address tidying used before a geocode lookup.
 */
#[CoversClass(AddressNormalizer::class)]
final class AddressNormalizerTest extends TestCase
{
    /**
     * @return  array<string, array{0: string, 1: string}>
     */
    public static function streetProvider(): array
    {
        return [
            'unit suffix'      => ['5170 Hickory Hollow Pkwy Unit 202', '5170 Hickory Hollow Pkwy'],
            'apt suffix'       => ['19902 Crystal Rock Dr Apt 302', '19902 Crystal Rock Dr'],
            'hash suffix'      => ['3486 Highway 155 N # 369', '3486 Highway 155 N'],
            'suite abbrev'     => ['100 Main St Ste 4', '100 Main St'],
            'building'         => ['12 Oak Ave Bldg C', '12 Oak Ave'],
            'po box dropped'   => ['PO Box 981', ''],
            'po box dotted'    => ['P.O. Box 12', ''],
            'post office box'  => ['Post Office Box 7', ''],
            'clean unchanged'  => ['1464 Ohara Dr', '1464 Ohara Dr'],
            'street word safe' => ['100 Floor Street', '100 Floor Street'],
            'empty'            => ['  ', ''],
        ];
    }

    #[Test]
    #[DataProvider('streetProvider')]
    public function cleanStreetTidiesUnitsAndPoBoxes(string $input, string $expected): void
    {
        self::assertSame($expected, AddressNormalizer::cleanStreet($input));
    }

    #[Test]
    public function composeJoinsCleanedPartsAndDropsEmpties(): void
    {
        self::assertSame(
            '5170 Hickory Hollow Pkwy, Antioch, TN, US',
            AddressNormalizer::compose('5170 Hickory Hollow Pkwy Unit 202', 'Antioch', 'TN', 'US'),
        );
    }

    #[Test]
    public function poBoxFallsBackToCityState(): void
    {
        // Street drops out, leaving a city/state pin rather than nothing.
        self::assertSame(
            'Hendersonville, TN, US',
            AddressNormalizer::compose('PO Box 981', 'Hendersonville', 'TN', 'US'),
        );
    }


    #[Test]
    public function theZipGoesIntoTheQuery(): void
    {
        self::assertSame('12 Example Rd, Sampletown, TN, 37015, US', AddressNormalizer::compose('12 Example Rd', 'Sampletown', 'TN', 'US', '37015-0001'));
    }

    #[Test]
    public function zipCountryAndStateAreNormalised(): void
    {
        self::assertSame('37015', AddressNormalizer::zip('37015-0872'));
        self::assertSame('SW1A 1AA', AddressNormalizer::zip(' SW1A 1AA '));
        self::assertSame('us', AddressNormalizer::countryCode('U.S.A.'));
        self::assertSame('ca', AddressNormalizer::countryCode('CA'));
        self::assertSame('', AddressNormalizer::countryCode('Canada'));
        self::assertSame('TN', AddressNormalizer::stateCode('tennessee'));
        self::assertSame('TN', AddressNormalizer::stateCode('tn'));
        self::assertSame('', AddressNormalizer::stateCode('Ontario'));
    }

    #[Test]
    public function mismatchNamesWhatDisagrees(): void
    {
        self::assertSame('state', AddressNormalizer::mismatch('Tennessee', '37015', 'AL', '35401'));
        self::assertSame('ZIP', AddressNormalizer::mismatch('TN', '37015', 'TN', '38401'));
        self::assertSame('', AddressNormalizer::mismatch('TN', '37015', 'TN', '37035'));
        self::assertSame('', AddressNormalizer::mismatch('', '', 'AL', '35401'));
    }

    #[Test]
    public function poBoxesAreRecognised(): void
    {
        self::assertTrue(AddressNormalizer::isPoBox('P.O. Box 44'));
        self::assertTrue(AddressNormalizer::isPoBox('Post Office Box 9'));
        self::assertFalse(AddressNormalizer::isPoBox('12 Boxwood Ln'));
    }
}
