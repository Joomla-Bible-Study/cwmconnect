<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Geocode;

use CWM\Component\Cwmconnect\Administrator\Service\Geocode\PinStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where a member stands on the map. Addresses are made up.
 */
#[CoversClass(PinStatus::class)]
final class PinStatusTest extends TestCase
{
    public static function members(): array
    {
        return [
            'street pin'                   => ['12 Example Rd', 36.2, -87.1, 'street', false, 'street'],
            'town pin for a PO box'        => ['PO Box 4', 36.2, -87.1, 'rough', false, 'rough'],
            'set by hand'                  => ['12 Example Rd', 36.2, -87.1, 'manual', false, 'manual'],
            'set by hand beats a failure'  => ['12 Example Rd', 36.2, -87.1, 'manual', true, 'manual'],
            'old pin of unknown source'    => ['12 Example Rd', 36.2, -87.1, '', false, 'recheck'],
            'failed lookup, old pin kept'  => ['12 Example Rd', 36.2, -87.1, '', true, 'notfound'],
            'failed lookup, no pin'        => ['12 Example Rd', 0.0, 0.0, '', true, 'notfound'],
            'address not looked up yet'    => ['12 Example Rd', 0.0, 0.0, '', false, 'waiting'],
            'household pin, no address'    => ['', 36.2, -87.1, 'street', false, 'household'],
            'nothing at all'               => ['  ', 0.0, 0.0, '', false, 'noaddress'],
        ];
    }

    #[Test]
    #[DataProvider('members')]
    public function eachMemberHasOneStatus(string $address, float $lat, float $lng, string $source, bool $failed, string $want): void
    {
        self::assertSame($want, PinStatus::of($address, $lat, $lng, $source, $failed));
    }

    #[Test]
    public function needsAttentionIsFailuresWaitingAndRechecks(): void
    {
        self::assertSame(['notfound', 'waiting', 'recheck'], PinStatus::ATTENTION);
        self::assertSame([], array_diff(PinStatus::ATTENTION, PinStatus::ALL));
        self::assertCount(8, PinStatus::ALL);
    }
}
