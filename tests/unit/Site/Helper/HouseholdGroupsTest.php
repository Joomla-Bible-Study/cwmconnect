<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Helper;

use CWM\Component\Cwmconnect\Site\Helper\HouseholdGroups;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The directory shows each household under its own heading, then everyone in
 * no household under one more. The members arrive sorted that way; the groups
 * keep them in that order.
 */
#[CoversClass(HouseholdGroups::class)]
final class HouseholdGroupsTest extends TestCase
{
    #[Test]
    public function membersAreGroupedByHouseholdInTheOrderGiven(): void
    {
        $groups = HouseholdGroups::group([
            self::member(1, 7, 'Adams household'),
            self::member(2, 7, 'Adams household'),
            self::member(3, 4, ' Baker household '),
            self::member(4, null, null),
            self::member(5, null, null),
        ]);

        self::assertSame([7, 4, 0], array_column($groups, 'id'));
        self::assertSame(['Adams household', 'Baker household', ''], array_column($groups, 'name'));
        self::assertSame([[1, 2], [3], [4, 5]], array_map(static fn(array $g): array => array_map(static fn(object $m): int => $m->id, $g['members']), $groups));
    }

    #[Test]
    public function aHouseholdWithNoNameKeepsItsOwnGroup(): void
    {
        $groups = HouseholdGroups::group([self::member(1, 9, ''), self::member(2, 10, '')]);

        self::assertSame([9, 10], array_column($groups, 'id'));
    }

    #[Test]
    public function anEmptyPageHasNoGroups(): void
    {
        self::assertSame([], HouseholdGroups::group([]));
    }

    private static function member(int $id, ?int $household, ?string $name): object
    {
        return (object) ['id' => $id, 'household_id' => $household, 'household_name' => $name];
    }
}
