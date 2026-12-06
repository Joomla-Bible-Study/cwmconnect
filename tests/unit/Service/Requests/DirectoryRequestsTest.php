<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Requests;

use CWM\Component\Cwmconnect\Administrator\Service\Requests\DirectoryRequests;
use CWM\Component\Cwmconnect\Administrator\Service\Requests\RequestRefused;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\QueryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Who may ask what about a directory entry, and what an administrator may
 * approve.
 */
#[CoversClass(DirectoryRequests::class)]
final class DirectoryRequestsTest extends TestCase
{
    /**
     * A database whose waiting requests and linked entries are these.
     *
     * @param   list<string>  $waiting      Kinds of request the account already has waiting about the entry.
     * @param   int           $pending      How many requests the account has waiting in all.
     * @param   object|null   $linkedEntry  The entry the account is linked to.
     */
    private function requests(array $waiting = [], int $pending = 0, ?object $linkedEntry = null, ?\Closure $onInsert = null): DirectoryRequests
    {
        $query = $this->createStub(QueryInterface::class);

        foreach (['select', 'from', 'where', 'whereIn', 'update', 'set', 'bind'] as $method) {
            $query->method($method)->willReturnSelf();
        }

        $db = $this->createStub(DatabaseInterface::class);
        $db->method('quoteName')->willReturnArgument(0);
        $db->method('createQuery')->willReturn($query);
        $db->method('setQuery')->willReturnSelf();
        $db->method('loadColumn')->willReturn($waiting);
        $db->method('loadResult')->willReturn($pending);
        $db->method('loadObject')->willReturn($linkedEntry);
        $db->method('insertObject')->willReturnCallback(static function (string $table, object $row) use ($onInsert): bool {
            $onInsert?->__invoke($table, $row);

            return true;
        });

        return new DirectoryRequests($db);
    }

    private static function entry(int $userId = 0): object
    {
        return (object) ['id' => 7, 'name' => 'Ann Example', 'user_id' => $userId];
    }

    private static function refusal(\Closure $attempt): string
    {
        try {
            $attempt();
        } catch (RequestRefused $e) {
            return $e->getMessage();
        }

        return 'not refused';
    }

    #[Test]
    public function anEntryAnAccountIsLinkedToIsItsMembersToControl(): void
    {
        self::assertSame([], DirectoryRequests::offers(12, 30, false), 'Linked to someone else.');
        self::assertSame([], DirectoryRequests::offers(0, 0, false), 'A guest asks nothing.');
        self::assertSame(['hide', 'link'], DirectoryRequests::offers(0, 30, false), 'An account linked to nothing may ask both.');
        self::assertSame(['hide'], DirectoryRequests::offers(0, 30, true), 'A linked member may only ask for it to be hidden.');
    }

    #[Test]
    public function anApprovedHideKeepsWhatIsHiddenAlready(): void
    {
        $request = (object) ['hidden_fields' => 'photo,email,nonsense'];

        self::assertSame('email,phone,photo', DirectoryRequests::choiceAfter('phone,photo', $request));
        self::assertSame('', DirectoryRequests::choiceAfter('', (object) ['hidden_fields' => '']));
    }

    #[Test]
    public function aRequestIsDescribedInWords(): void
    {
        self::assertSame('COM_CWMCONNECT_REQUEST_DESCRIBE_LINK', DirectoryRequests::describe((object) ['type' => 'link', 'hidden_fields' => 'email']));
        self::assertSame(
            'COM_CWMCONNECT_REQUEST_DESCRIBE_HIDE_ENTRY; COM_CWMCONNECT_REQUEST_DESCRIBE_HIDE_DETAILS',
            DirectoryRequests::describe((object) ['type' => 'hide', 'hide_entry' => 1, 'hidden_fields' => 'email']),
        );
    }

    #[Test]
    public function whatCantBeAskedIsRefused(): void
    {
        $requests = $this->requests();

        self::assertSame('COM_CWMCONNECT_REQUEST_ERROR_NOT_OFFERED', self::refusal(
            static fn() => $requests->submit(self::entry(12), 30, false, 'hide', ['email'], false, ''),
        ), 'Not about an entry someone controls.');
        self::assertSame('COM_CWMCONNECT_REQUEST_ERROR_NOT_OFFERED', self::refusal(
            static fn() => $requests->submit(self::entry(), 30, true, 'link', [], false, ''),
        ), 'Not a second entry for a linked account.');
        self::assertSame('COM_CWMCONNECT_REQUEST_ERROR_NOT_OFFERED', self::refusal(
            static fn() => $requests->submit(self::entry(), 30, false, 'delete', [], false, ''),
        ), 'Nothing but the two kinds.');
        self::assertSame('COM_CWMCONNECT_REQUEST_ERROR_NOTHING_CHOSEN', self::refusal(
            static fn() => $requests->submit(self::entry(), 30, false, 'hide', ['nonsense'], false, ''),
        ), 'A hide request must hide something.');
    }

    #[Test]
    public function anAccountCantPileUpRequests(): void
    {
        self::assertSame('COM_CWMCONNECT_REQUEST_ERROR_WAITING', self::refusal(
            fn() => $this->requests(waiting: ['hide'])->submit(self::entry(), 30, false, 'hide', ['email'], false, ''),
        ));
        self::assertSame('COM_CWMCONNECT_REQUEST_ERROR_TOO_MANY', self::refusal(
            fn() => $this->requests(pending: DirectoryRequests::MAX_PENDING)->submit(self::entry(), 30, false, 'link', [], false, ''),
        ));
    }

    #[Test]
    public function aRequestIsStoredWaiting(): void
    {
        $stored  = [];
        $request = $this->requests(onInsert: static function (string $table, object $row) use (&$stored): void {
            $stored[$table] = $row;
        })->submit(self::entry(), 30, false, 'hide', ['photo', 'email', 'nonsense'], true, '  ' . str_repeat('x', 1200));

        self::assertSame($request, $stored['#__cwmconnect_requests']);
        self::assertSame([7, 30, 'hide', 1, 'email,photo', 'pending'], [
            $request->member_id, $request->user_id, $request->type, $request->hide_entry, $request->hidden_fields, $request->status,
        ]);
        self::assertSame(DirectoryRequests::TEXT_LENGTH, mb_strlen($request->message), 'The message is trimmed to what the column holds.');

        $link = $this->requests()->submit(self::entry(), 30, false, 'link', ['email'], true, 'It is me');

        self::assertSame(['', 0], [$link->hidden_fields, $link->hide_entry], 'A link request hides nothing.');
    }

    #[Test]
    public function onlyAWaitingRequestAboutAnEntryNobodyControlsCanBeApproved(): void
    {
        $hide = (object) ['type' => 'hide', 'status' => 'pending'];
        $link = (object) ['type' => 'link', 'status' => 'pending'];

        $account        = new User(30);
        $blocked        = new User(30);
        $blocked->block = 1;

        $requests = $this->requests();

        self::assertSame(['COM_CWMCONNECT_REQUEST_BLOCK_DECIDED'], $requests->blockers((object) ['type' => 'hide', 'status' => 'declined'], self::entry(), $account));
        self::assertSame(['COM_CWMCONNECT_REQUEST_BLOCK_NO_ENTRY'], $requests->blockers($hide, null, $account));
        self::assertSame(['COM_CWMCONNECT_REQUEST_BLOCK_ENTRY_LINKED'], $requests->blockers($hide, self::entry(12), $account));
        self::assertSame([], $requests->blockers($hide, self::entry(), null), 'A hide request outlives the account that made it.');
        self::assertSame([], $requests->blockers($link, self::entry(), $account));
        self::assertSame(['COM_CWMCONNECT_REQUEST_BLOCK_NO_ACCOUNT'], $requests->blockers($link, self::entry(), null));
        self::assertSame(['COM_CWMCONNECT_REQUEST_BLOCK_ACCOUNT_BLOCKED'], $requests->blockers($link, self::entry(), $blocked));
        self::assertSame(
            ['COM_CWMCONNECT_REQUEST_BLOCK_ACCOUNT_LINKED'],
            $this->requests(linkedEntry: (object) ['id' => 9, 'name' => 'Someone Else'])->blockers($link, self::entry(), $account),
        );
    }
}
