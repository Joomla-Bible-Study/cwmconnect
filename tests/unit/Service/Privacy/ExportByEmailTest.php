<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Privacy;

use CWM\Component\Cwmconnect\Administrator\Service\Privacy\ExportByEmail;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\QueryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Which entry a privacy export may include by email: only the one entry with
 * the address, and only if no other account is linked to it.
 */
#[CoversClass(ExportByEmail::class)]
final class ExportByEmailTest extends TestCase
{
    /**
     * @return iterable<string, array{array<int, int>, int, ?int, string}>
     */
    public static function cases(): iterable
    {
        yield 'no entry has the address' => [[], 0, null, ''];
        yield 'one entry, no account asking' => [[7 => 0], 0, 7, ''];
        yield 'one entry, an unlinked account asking' => [[7 => 0], 42, 7, ''];
        yield 'one entry, linked to the account asking' => [[7 => 42], 42, 7, ''];
        yield 'one entry, linked to another account' => [[7 => 9], 42, null, ExportByEmail::LINKED_ELSEWHERE];
        yield 'one entry linked to an account, no account asking' => [[7 => 9], 0, null, ExportByEmail::LINKED_ELSEWHERE];
        yield 'two entries share the address' => [[7 => 0, 8 => 0], 0, null, ExportByEmail::SHARED];
        yield 'two entries, one linked to the account asking' => [[7 => 42, 8 => 0], 42, null, ExportByEmail::SHARED];
    }

    /**
     * @param  array<int, int>  $entries
     */
    #[Test]
    #[DataProvider('cases')]
    public function itIncludesOnlyAnEntryTheAddressCanOnlyMean(array $entries, int $userId, ?int $member, string $reason): void
    {
        self::assertSame(['member' => $member, 'reason' => $reason], ExportByEmail::decide($entries, $userId));
    }

    #[Test]
    public function itMatchesTheAddressWhateverItsCaseAndSpaces(): void
    {
        $bound = null;
        $query = $this->createStub(QueryInterface::class);

        foreach (['select', 'from', 'where'] as $method) {
            $query->method($method)->willReturnSelf();
        }

        $query->method('bind')->willReturnCallback(static function (string $key, mixed $value) use (&$bound, $query): QueryInterface {
            $bound = $value;

            return $query;
        });

        $db = $this->createStub(DatabaseInterface::class);
        $db->method('quoteName')->willReturnArgument(0);
        $db->method('createQuery')->willReturn($query);
        $db->method('setQuery')->willReturnSelf();
        $db->method('loadObjectList')->willReturn([(object) ['id' => '7', 'user_id' => null]]);

        self::assertSame(['member' => 7, 'reason' => ''], new ExportByEmail($db)->find('  Pat.Smith@Example.COM ', 0));
        self::assertSame('pat.smith@example.com', $bound);
    }

    #[Test]
    public function aBlankAddressFindsNothingWithoutAsking(): void
    {
        $db = $this->createMock(DatabaseInterface::class);
        $db->expects(self::never())->method('createQuery');

        self::assertSame(['member' => null, 'reason' => ''], new ExportByEmail($db)->find('   ', 0));
    }
}
