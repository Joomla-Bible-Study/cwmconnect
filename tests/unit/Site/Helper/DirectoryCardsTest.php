<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Helper;

use CWM\Component\Cwmconnect\Site\Helper\DirectoryCards;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The directory's grid shows a card per household, naming its adults with the
 * head of the household first, then a card for each person in no household.
 */
#[CoversClass(DirectoryCards::class)]
final class DirectoryCardsTest extends TestCase
{
    #[Test]
    public function householdsComeFirstInTheOrderGivenThenPeopleInNoHousehold(): void
    {
        $cards = DirectoryCards::build([
            self::member(1, 'Ann Adams', 7, 'Adams household'),
            self::member(2, 'Bob Baker', 4, 'Baker household'),
            self::member(3, 'Cy Cole', null, null),
            self::member(4, 'Di Dunn', null, null),
        ]);

        self::assertSame(['household', 'household', 'member', 'member'], array_column($cards, 'type'));
        self::assertSame([7, 4], [$cards[0]['id'], $cards[1]['id']]);
        self::assertSame([3, 4], [$cards[2]['member']->id, $cards[3]['member']->id]);
    }

    #[Test]
    public function theHeadOfTheHouseholdIsNamedFirstThenTheOtherAdultsByName(): void
    {
        $cards = DirectoryCards::build([
            self::member(1, 'Amy Smith', 7, 'Smith household', pc: 101, primary: 103),
            self::member(2, 'Zed Smith', 7, 'Smith household', pc: 102, primary: 103),
            self::member(3, 'Mark Smith', 7, 'Smith household', pc: 103, primary: 103),
        ]);

        self::assertSame(['Mark Smith', 'Amy Smith', 'Zed Smith'], $cards[0]['names']);
    }

    #[Test]
    public function withoutAListedPrimaryContactTheAdultsAreNamedByName(): void
    {
        $cards = DirectoryCards::build([
            self::member(1, 'Zed Smith', 7, 'Smith household', pc: 102, primary: 999),
            self::member(2, 'Amy Smith', 7, 'Smith household', pc: 101, primary: 999),
        ]);

        self::assertSame(['Amy Smith', 'Zed Smith'], $cards[0]['names']);
    }

    #[Test]
    public function aCardCarriesTheHouseholdsNameAndPhoto(): void
    {
        $cards = DirectoryCards::build([
            self::member(1, 'Amy Smith', 7, ' Smith household ', image: ' family.jpg '),
            self::member(2, 'Ann Jones', 8, '', image: ''),
        ]);

        self::assertSame(['Smith household', 'family.jpg'], [$cards[0]['name'], $cards[0]['image']]);
        self::assertSame(['', ''], [$cards[1]['name'], $cards[1]['image']]);
    }

    #[Test]
    public function aMemberWithNoNameFallsBackToTheSurnameAndAnEmptyNameIsLeftOff(): void
    {
        $noName    = self::member(1, '', 7, 'Smith household');
        $noName->lname = 'Smith';
        $blank     = self::member(2, '', 7, 'Smith household');

        self::assertSame(['Smith'], DirectoryCards::build([$noName, $blank])[0]['names']);
    }

    #[Test]
    public function theSameRowsAlwaysMakeTheSameCards(): void
    {
        $rows = [
            self::member(1, 'Ann Adams', 7, 'Adams household'),
            self::member(2, 'Al Adams', 7, 'Adams household'),
            self::member(3, 'Cy Cole', null, null),
        ];

        self::assertEquals(DirectoryCards::build($rows), DirectoryCards::build($rows));
        self::assertSame(['Al Adams', 'Ann Adams'], DirectoryCards::build($rows)[0]['names']);
    }

    #[Test]
    public function aCardListsUpToFourAdultsPhotosInTheOrderTheyAreNamed(): void
    {
        $rows = [];

        foreach (['Amy', 'Bea', 'Cal', 'Dot', 'Eve', 'Fay'] as $i => $first) {
            $rows[] = self::member($i + 1, $first . ' Smith', 7, 'Smith household', pc: 100 + $i, primary: 105, photo: $first !== 'Bea' ? $first . '.jpg' : '');
        }

        // Fay heads the household; Bea has no photo, or hid it.
        self::assertSame([6 => 'Fay Smith', 1 => 'Amy Smith', 3 => 'Cal Smith', 4 => 'Dot Smith'], DirectoryCards::build($rows)[0]['photos']);
    }

    #[Test]
    public function aHouseholdWhoseAdultsHaveNoPhotosListsNone(): void
    {
        self::assertSame([], DirectoryCards::build([self::member(1, 'Amy Smith', 7, 'Smith household')])[0]['photos']);
    }

    #[Test]
    public function noMembersMakeNoCards(): void
    {
        self::assertSame([], DirectoryCards::build([]));
    }

    private static function member(
        int $id,
        string $name,
        ?int $household,
        ?string $householdName,
        int $pc = 0,
        int $primary = 0,
        string $image = '',
        string $photo = '',
    ): object {
        return (object) [
            'id'                           => $id,
            'name'                         => $name,
            'lname'                        => '',
            'image'                        => $photo,
            'is_child'                     => 0,
            'pc_person_id'                 => $pc ?: null,
            'household_id'                 => $household,
            'household_name'               => $householdName,
            'household_image'              => $household === null ? null : $image,
            'household_primary_contact_id' => $household === null ? null : ($primary ?: null),
        ];
    }
}
