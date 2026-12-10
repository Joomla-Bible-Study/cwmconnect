<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Helper;

use CWM\Component\Cwmconnect\Site\Helper\HouseholdOrder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A household shows its head first (Planning Center's primary contact), then
 * the other adults oldest first, then the children oldest first, anyone with
 * no birthdate after those with one.
 */
#[CoversClass(HouseholdOrder::class)]
final class HouseholdOrderTest extends TestCase
{
    #[Test]
    public function theHeadComesFirstThenAdultsThenChildren(): void
    {
        $sorted = HouseholdOrder::sort([
            self::person('Zoe child', 4, '2012-03-01', true),
            self::person('Amy spouse', 2, '1979-01-01'),
            self::person('Ben child', 3, '2010-06-01', true),
            self::person('Zed head', 1, '1981-05-05'),
        ], 1);

        self::assertSame(['Zed head', 'Amy spouse', 'Ben child', 'Zoe child'], self::names($sorted));
    }

    #[Test]
    public function withNoHeadTheOldestAdultLeads(): void
    {
        $sorted = HouseholdOrder::sort([
            self::person('Younger', 2, '1990-01-01'),
            self::person('Older', 3, '1960-01-01'),
        ], null);

        self::assertSame(['Older', 'Younger'], self::names($sorted));
    }

    #[Test]
    public function aHeadWhoIsNotShownOrIsAChildChangesNothing(): void
    {
        $people = [self::person('Younger', 2, '1990-01-01'), self::person('Older', 3, '1960-01-01'), self::person('Kid', 9, '2015-01-01', true)];

        self::assertSame(['Older', 'Younger', 'Kid'], self::names(HouseholdOrder::sort($people, 77)));
        self::assertSame(['Older', 'Younger', 'Kid'], self::names(HouseholdOrder::sort($people, 9)));
    }

    #[Test]
    public function noBirthdateComesLastByName(): void
    {
        $sorted = HouseholdOrder::sort([
            self::person('Cleo', 1, null),
            self::person('Abe', 2, ''),
            self::person('Dated', 3, '1970-01-01'),
        ], null);

        self::assertSame(['Dated', 'Abe', 'Cleo'], self::names($sorted));
    }

    private static function person(string $name, int $pcId, ?string $birthdate, bool $child = false): object
    {
        return (object) ['name' => $name, 'pc_person_id' => $pcId, 'birthdate' => $birthdate, 'is_child' => $child ? 1 : 0];
    }

    /**
     * @param  list<object>  $people
     * @return list<string>
     */
    private static function names(array $people): array
    {
        return array_map(static fn(object $p): string => $p->name, $people);
    }
}
