<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Helper;

use CWM\Component\Cwmconnect\Administrator\Service\Visibility\MemberVisibility;
use CWM\Component\Cwmconnect\Site\Helper\MapMarkers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The member map's pins: one per address, none for a hidden or unknown one.
 */
#[CoversClass(MapMarkers::class)]
final class MapMarkersTest extends TestCase
{
    /**
     * @param   list<object>  $items
     *
     * @return  list<array<string, mixed>>
     */
    private static function build(array $items): array
    {
        return MapMarkers::build(
            $items,
            static fn(int $id): string => '/profile/' . $id,
            static fn(int $id): string => '/photo/' . $id,
        );
    }

    private static function member(int $id, array $overrides = []): object
    {
        return (object) array_merge([
            'id'             => $id,
            'name'           => 'Member ' . $id,
            'alias'          => 'member-' . $id,
            'lname'          => '',
            'lat'            => 36.1,
            'lng'            => -86.8,
            'address'        => '1 Main St',
            'suburb'         => 'Nashville',
            'state'          => 'TN',
            'postcode'       => '37201',
            'image'          => 'photo.jpg',
            'household_name' => 'Smith',
            'con_position'   => '',
        ], $overrides);
    }

    #[Test]
    public function membersAtTheSameAddressShareOnePin(): void
    {
        $pins = self::build([self::member(1), self::member(2), self::member(3, ['lat' => 36.2])]);

        self::assertCount(2, $pins);
        self::assertSame(['Member 1', 'Member 2'], array_column($pins[0]['members'], 'name'));
        self::assertSame(3, MapMarkers::memberCount($pins));
        self::assertSame('1 Main St, Nashville, TN, 37201', $pins[0]['address']);
    }

    #[Test]
    public function aHiddenAddressGetsNoPin(): void
    {
        $hidden = self::member(1, ['hidden_fields' => 'address']);
        MemberVisibility::scrub($hidden, MemberVisibility::hiddenFor($hidden));

        self::assertSame([], self::build([$hidden]));
    }

    #[Test]
    public function aMemberWithoutAPositionOrWithAnImpossibleOneGetsNoPin(): void
    {
        self::assertSame([], self::build([
            self::member(1, ['lat' => 0, 'lng' => 0]),
            self::member(2, ['lat' => null, 'lng' => null]),
            self::member(3, ['lat' => 120.0]),
        ]));
    }

    #[Test]
    public function aPhotoIsLinkedOnlyWhenTheMemberHasOneTheViewerMaySee(): void
    {
        $pins = self::build([self::member(1), self::member(2, ['image' => ''])]);

        self::assertSame('/photo/1', $pins[0]['members'][0]['photo']);
        self::assertSame('', $pins[0]['members'][1]['photo']);
        self::assertSame('/profile/2', $pins[0]['members'][1]['url']);
    }

    #[Test]
    public function aProfileLinkCarriesTheIdAloneNeverTheAlias(): void
    {
        // The alias holds the member's name; profile URLs must not.
        $pins = self::build([self::member(7, ['alias' => 'ann-vizier-990123'])]);

        self::assertSame('/profile/7', $pins[0]['members'][0]['url']);
    }

    #[Test]
    public function theNoPositionPlaceholderIsDropped(): void
    {
        $pins = self::build([self::member(1, ['con_position' => '-1']), self::member(2, ['con_position' => 'Elder'])]);

        self::assertSame(['', 'Elder'], array_column($pins[0]['members'], 'position'));
    }
}
