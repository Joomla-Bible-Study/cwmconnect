<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Dashboard;

use CWM\Component\Cwmconnect\Administrator\Service\Dashboard\DashboardStats;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the dashboard says needs attention.
 */
#[CoversClass(DashboardStats::class)]
final class DashboardStatsTest extends TestCase
{
    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2027-01-20 12:00:00', new \DateTimeZone('UTC'));
    }

    private static function keys(array $items): array
    {
        return array_column($items, 'key');
    }

    #[Test]
    public function aTidyDirectoryNeedsNothing(): void
    {
        $stats = ['requests' => 0, 'unmapped' => 0, 'lastSync' => '2027-01-19 08:00:00', 'lastSyncOk' => true];

        self::assertSame([], DashboardStats::attention($stats, true, self::now()));
    }

    #[Test]
    public function requestsComeFirstAndAddressesOffTheMapLast(): void
    {
        $items = DashboardStats::attention(['requests' => 2, 'unmapped' => 3, 'lastSync' => '2027-01-19 08:00:00'], true, self::now());

        self::assertSame(['COM_CWMCONNECT_DASHBOARD_ATTENTION_REQUESTS', 'COM_CWMCONNECT_DASHBOARD_ATTENTION_UNMAPPED'], self::keys($items));
        self::assertSame([2, 3], array_column($items, 'count'));
        self::assertSame('index.php?option=com_cwmconnect&view=requests', $items[0]['link']);
    }

    #[Test]
    public function aSyncNeverRunOldOrWithErrorsIsWorthALook(): void
    {
        self::assertSame(['COM_CWMCONNECT_DASHBOARD_ATTENTION_NEVER_SYNCED'], self::keys(DashboardStats::attention(['lastSync' => null], true, self::now())));

        $stale = DashboardStats::attention(['lastSync' => '2027-01-05 12:00:00'], true, self::now());
        self::assertSame(['COM_CWMCONNECT_DASHBOARD_ATTENTION_STALE_SYNC'], self::keys($stale));
        self::assertSame(15, $stale[0]['count'], 'days since');

        self::assertSame([], DashboardStats::attention(['lastSync' => '2027-01-14 12:00:00'], true, self::now()), 'six days is fine');
        self::assertSame(
            ['COM_CWMCONNECT_DASHBOARD_ATTENTION_SYNC_PARTIAL'],
            self::keys(DashboardStats::attention(['lastSync' => '2027-01-19 12:00:00', 'lastSyncOk' => false], true, self::now()))
        );
    }

    #[Test]
    public function withoutPlanningCenterTheSyncIsNotMentioned(): void
    {
        self::assertSame([], DashboardStats::attention(['lastSync' => null, 'lastSyncOk' => false], false, self::now()));
    }

    #[Test]
    public function oldPinsToRecheckAreListedAfterAddressesOffTheMap(): void
    {
        $items = DashboardStats::attention(['requests' => 0, 'unmapped' => 2, 'recheck' => 5, 'lastSync' => '2027-01-19 08:00:00', 'lastSyncOk' => true], true, self::now());

        self::assertSame(['COM_CWMCONNECT_DASHBOARD_ATTENTION_UNMAPPED', 'COM_CWMCONNECT_DASHBOARD_ATTENTION_RECHECK'], self::keys($items));
        self::assertStringEndsWith('filter[reason]=recheck', $items[1]['link']);
    }
}
