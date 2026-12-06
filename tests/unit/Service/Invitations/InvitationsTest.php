<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Invitations;

use CWM\Component\Cwmconnect\Administrator\Service\Invitations\Invitations;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\QueryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Invitations: the token, what stops one being accepted, and that accepting
 * happens once.
 */
#[CoversClass(Invitations::class)]
final class InvitationsTest extends TestCase
{
    private const string NOW = '2026-12-06 12:00:00';

    #[Test]
    public function aTokenIsLongRandomHexAndOnlyItsHashIsKept(): void
    {
        $token = Invitations::newToken();

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        self::assertNotSame($token, Invitations::newToken());
        self::assertSame(hash('sha256', $token), Invitations::hash($token));
        self::assertNotSame($token, Invitations::hash($token));
    }

    /**
     * An invitation that can be accepted, with one thing changed.
     *
     * @param  array<string, mixed>  $change
     */
    private static function row(array $change = []): object
    {
        return (object) ($change + [
            'id'          => 5,
            'member_id'   => 7,
            'email'       => 'pat@example.com',
            'expires'     => '2027-01-05 12:00:00',
            'accepted'    => null,
            'name'        => 'Pat Smith',
            'entry_user'  => null,
            'entry_email' => 'pat@example.com',
            'published'   => 1,
            'sharing'     => 1,
        ]);
    }

    /**
     * @return iterable<string, array{object|null, string}>
     */
    public static function invitations(): iterable
    {
        yield 'one that can be accepted' => [self::row(), ''];
        yield 'the same address, in other case and spaces' => [self::row(['entry_email' => ' Pat@Example.COM ']), ''];
        yield 'no such link, or a replaced one' => [null, Invitations::GONE];
        yield 'an entry that is gone' => [self::row(['name' => null]), Invitations::GONE];
        yield 'one already accepted' => [self::row(['accepted' => '2026-12-01 09:00:00']), Invitations::USED];
        yield 'one that ran out' => [self::row(['expires' => '2026-12-06 11:59:59']), Invitations::EXPIRED];
        yield 'one that runs out this second' => [self::row(['expires' => self::NOW]), Invitations::EXPIRED];
        yield 'an entry linked since' => [self::row(['entry_user' => 42]), Invitations::LINKED];
        yield 'an entry unpublished since' => [self::row(['published' => 0]), Invitations::CHANGED];
        yield 'an entry whose address changed' => [self::row(['entry_email' => 'pat.new@example.com']), Invitations::CHANGED];
        yield 'an address another entry now has too' => [self::row(['sharing' => 2]), Invitations::CHANGED];
    }

    #[Test]
    #[DataProvider('invitations')]
    public function itIsAcceptedOnlyWhileNothingChanged(?object $row, string $refusal): void
    {
        self::assertSame($refusal, Invitations::refusal($row, self::NOW));
    }

    #[Test]
    public function aLinkThatIsNotATokenIsRefusedWithoutLookingItUp(): void
    {
        $db = $this->createMock(DatabaseInterface::class);
        $db->expects(self::never())->method('createQuery');

        foreach (['', 'abc', str_repeat('g', 64), str_repeat('a', 63), str_repeat('A', 64)] as $token) {
            self::assertSame(['invitation' => null, 'refusal' => Invitations::GONE], new Invitations($db)->open($token));
        }
    }

    #[Test]
    public function noOneSelectedFindsNoOneWithoutAsking(): void
    {
        $db = $this->createMock(DatabaseInterface::class);
        $db->expects(self::never())->method('createQuery');

        self::assertSame([], new Invitations($db)->eligible([]));
        self::assertSame([], new Invitations($db)->eligible(['x', 0, -3]));
    }

    #[Test]
    public function itIsAcceptedOnceEvenIfSubmittedTwice(): void
    {
        foreach ([1 => true, 0 => false] as $rows => $accepted) {
            $query = $this->createStub(QueryInterface::class);

            foreach (['update', 'set', 'where', 'bind'] as $method) {
                $query->method($method)->willReturnSelf();
            }

            $db = $this->createStub(DatabaseInterface::class);
            $db->method('quoteName')->willReturnArgument(0);
            $db->method('createQuery')->willReturn($query);
            $db->method('setQuery')->willReturnSelf();
            $db->method('getAffectedRows')->willReturn($rows);

            self::assertSame($accepted, new Invitations($db)->markAccepted(5, 42));
        }
    }
}
