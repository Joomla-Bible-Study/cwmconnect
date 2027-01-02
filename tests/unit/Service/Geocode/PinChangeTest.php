<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Geocode;

use CWM\Component\Cwmconnect\Administrator\Service\Geocode\PinChange;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a save does to a member's pin. Addresses are made up.
 */
#[CoversClass(PinChange::class)]
final class PinChangeTest extends TestCase
{
    private const array STORED = [
        'address' => '12 Example Rd', 'suburb' => 'Sampletown', 'state' => 'TN', 'postcode' => '37015',
        'country' => 'US', 'lat' => '36.270000', 'lng' => '-87.060000', 'geo_source' => 'street',
    ];

    #[Test]
    public function anUnchangedAddressKeepsItsPinWithoutALookup(): void
    {
        self::assertSame(['geocode' => false, 'set' => []], PinChange::decide(self::STORED, self::STORED));
    }

    #[Test]
    public function aChangeOfCaseOrSpacingIsNotAMove(): void
    {
        $data = ['address' => ' 12 EXAMPLE RD ', 'lat' => '36.27', 'lng' => '-87.06'] + self::STORED;

        self::assertSame(['geocode' => false, 'set' => []], PinChange::decide(self::STORED, $data));
    }

    #[Test]
    public function aNewAddressDropsTheOldPinAndLooksUpTheNewOne(): void
    {
        $r = PinChange::decide(self::STORED, ['address' => '40 Other St'] + self::STORED);

        self::assertTrue($r['geocode']);
        self::assertSame(['lat' => '0', 'lng' => '0', 'geo_source' => ''], $r['set']);
    }

    #[Test]
    public function typedCoordinatesAreKeptAsSetByHand(): void
    {
        $r = PinChange::decide(self::STORED, ['lat' => '36.3', 'lng' => '-87.1'] + self::STORED);

        self::assertFalse($r['geocode']);
        self::assertSame(['geo_source' => 'manual'], $r['set']);
    }

    #[Test]
    public function aMemberWithNoPinIsLookedUp(): void
    {
        $r = PinChange::decide(['lat' => '0', 'lng' => '0'] + self::STORED, ['lat' => '', 'lng' => ''] + self::STORED);

        self::assertTrue($r['geocode']);
    }

    #[Test]
    public function aLockedAddressTheFormDoesNotSendIsUnchanged(): void
    {
        // A synced member's address is left out of the saved data.
        $data = self::STORED;
        unset($data['address'], $data['suburb'], $data['postcode']);

        self::assertSame(['geocode' => false, 'set' => []], PinChange::decide(self::STORED, $data));
    }

    #[Test]
    public function aNewMemberWithAnAddressIsLookedUp(): void
    {
        self::assertTrue(PinChange::decide(null, ['address' => '12 Example Rd', 'lat' => '', 'lng' => ''])['geocode']);
        self::assertFalse(PinChange::decide(null, ['address' => '', 'lat' => '', 'lng' => ''])['geocode']);
    }

    #[Test]
    public function aZipWithOrWithoutItsFourDigitsIsTheSamePlace(): void
    {
        self::assertSame(['geocode' => false, 'set' => []], PinChange::decide(self::STORED, ['postcode' => '37015-0872'] + self::STORED));
    }
}
