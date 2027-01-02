<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\DirectorySharing;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a member shares in Church Center, as the directory's hide choices.
 */
#[CoversClass(DirectorySharing::class)]
final class DirectorySharingTest extends TestCase
{
    private const EVERYTHING = ['email', 'phone', 'mobile', 'address', 'birthdate', 'anniversary', 'photo', 'extras'];

    private static function shares(array $on): array
    {
        $switches = ['shown_in_directory' => true];

        foreach (array_keys(DirectorySharing::SWITCHES) as $switch) {
            $switches[$switch] = \in_array($switch, $on, true);
        }

        return $switches;
    }

    #[Test]
    public function aMemberWithoutAListingShowsByNameOnly(): void
    {
        self::assertSame(self::EVERYTHING, DirectorySharing::hiddenKeys(null), 'no switches at all');
        self::assertSame(
            self::EVERYTHING,
            DirectorySharing::hiddenKeys(['shown_in_directory' => false, 'shares_emails' => true]),
            'not shown in the directory, whatever else is on'
        );
        self::assertSame(self::EVERYTHING, DirectorySharing::hiddenKeys([]), 'shown_in_directory missing');
        self::assertSame(self::EVERYTHING, DirectorySharing::hiddenKeys(['shown_in_directory' => 'true']), 'only a real true counts');
    }

    #[Test]
    public function eachDetailNotSharedIsHidden(): void
    {
        self::assertSame(
            ['extras'],
            DirectorySharing::hiddenKeys(self::shares(array_keys(DirectorySharing::SWITCHES)), ['extras']),
            'sharing everything hides nothing but their own custom-field choice'
        );
        self::assertSame(
            [],
            DirectorySharing::hiddenKeys(self::shares(array_keys(DirectorySharing::SWITCHES)), ['email']),
            "their own choices for details Church Center covers don't count"
        );
        self::assertSame(
            ['phone', 'mobile', 'photo'],
            DirectorySharing::hiddenKeys(self::shares(['shares_emails', 'shares_addresses', 'shares_birthday', 'shares_anniversary'])),
            'phone numbers cover the home phone and the mobile'
        );
        self::assertSame(
            ['email', 'phone', 'mobile', 'address', 'birthdate', 'anniversary', 'photo'],
            DirectorySharing::hiddenKeys(['shown_in_directory' => true]),
            'listed, but a switch it sent nothing for counts as not shared'
        );
    }
}
