<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Requests;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\Pairing\DatabaseMemberPairing;
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\MemberGroupSync;
use CWM\Component\Cwmconnect\Administrator\Service\Search\FinderSearchIndex;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryPrivacy;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\MemberVisibility;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Requests an administrator reviews before anything changes.
 *
 * A linked member controls their own entry in My Profile. Anyone else signed
 * in may ask for details of an entry no account is linked to, or the whole
 * entry, to be hidden from the general membership; an account linked to no
 * entry may also ask to be linked to it. Nothing is applied until an
 * administrator approves the request, because some are made in bad faith.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DirectoryRequests
{
    /**
     * Hide details of the entry, or all of it.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string TYPE_HIDE = 'hide';

    /**
     * Link the requester's account to the entry.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string TYPE_LINK = 'link';

    /**
     * @since  __DEPLOY_VERSION__
     */
    public const string PENDING = 'pending';

    /**
     * @since  __DEPLOY_VERSION__
     */
    public const string APPROVED = 'approved';

    /**
     * @since  __DEPLOY_VERSION__
     */
    public const string DECLINED = 'declined';

    /**
     * How many requests one account may have waiting at once, so nobody can
     * bury the reviewers in notices.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const int MAX_PENDING = 5;

    /**
     * The longest message or review note kept, as the columns hold.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const int TEXT_LENGTH = 1000;

    /**
     * @param   DatabaseInterface  $db  Database the requests and members are in.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(private readonly DatabaseInterface $db) {}

    /**
     * What a viewer may ask about an entry. Nothing about an entry an account
     * is linked to: its member controls it. Anyone signed in may ask for it to
     * be hidden; only an account linked to no entry may ask to be linked to it.
     *
     * @param   int   $entryUserId   The account the entry is linked to; 0 for none.
     * @param   int   $viewerId      The viewer's account; 0 for a guest.
     * @param   bool  $viewerLinked  Whether the viewer's account is linked to an entry.
     *
     * @return  list<string>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function offers(int $entryUserId, int $viewerId, bool $viewerLinked): array
    {
        if ($viewerId <= 0 || $entryUserId > 0) {
            return [];
        }

        return $viewerLinked ? [self::TYPE_HIDE] : [self::TYPE_HIDE, self::TYPE_LINK];
    }

    /**
     * An entry's stored choice once a hide request is applied to it.
     *
     * @param   string  $current  The entry's stored choice.
     * @param   object  $request  The request, with `hidden_fields`.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function choiceAfter(string $current, object $request): string
    {
        return MemberVisibility::encode([
            ...MemberVisibility::parse($current),
            ...MemberVisibility::parse((string) ($request->hidden_fields ?? '')),
        ]);
    }

    /**
     * What a request asks, in words.
     *
     * @param   object  $request  The request.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function describe(object $request): string
    {
        if ((string) $request->type === self::TYPE_LINK) {
            return Text::_('COM_CWMCONNECT_REQUEST_DESCRIBE_LINK');
        }

        $parts = [];

        if ((int) ($request->hide_entry ?? 0) === 1) {
            $parts[] = Text::_('COM_CWMCONNECT_REQUEST_DESCRIBE_HIDE_ENTRY');
        }

        $details = array_map(
            static fn(string $detail): string => Text::_('COM_CWMCONNECT_DETAIL_' . strtoupper($detail)),
            MemberVisibility::parse((string) ($request->hidden_fields ?? '')),
        );

        if ($details !== []) {
            $parts[] = Text::sprintf('COM_CWMCONNECT_REQUEST_DESCRIBE_HIDE_DETAILS', implode(', ', $details));
        }

        return implode('; ', $parts);
    }

    /**
     * Record a request.
     *
     * @param   object  $member      The entry, as its viewer may see it, with `id` and `user_id`.
     * @param   int     $userId      The requester's account.
     * @param   bool    $userLinked  Whether that account is linked to an entry.
     * @param   string  $type        TYPE_HIDE or TYPE_LINK.
     * @param   mixed   $details     For TYPE_HIDE, the details to hide.
     * @param   bool    $wholeEntry  For TYPE_HIDE, whether to hide the whole entry.
     * @param   string  $message     The requester's note to the reviewers.
     *
     * @return  object  The request as stored.
     *
     * @throws  RequestRefused  When the request may not be made.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function submit(object $member, int $userId, bool $userLinked, string $type, mixed $details, bool $wholeEntry, string $message): object
    {
        if (!\in_array($type, self::offers((int) ($member->user_id ?? 0), $userId, $userLinked), true)) {
            throw new RequestRefused('COM_CWMCONNECT_REQUEST_ERROR_NOT_OFFERED');
        }

        $request = (object) [
            'member_id'     => (int) $member->id,
            'user_id'       => $userId,
            'type'          => $type,
            'hide_entry'    => (int) ($type === self::TYPE_HIDE && $wholeEntry),
            'hidden_fields' => $type === self::TYPE_HIDE ? MemberVisibility::encode($details) : '',
            'message'       => mb_substr(trim($message), 0, self::TEXT_LENGTH),
            'status'        => self::PENDING,
            'created'       => Factory::getDate()->toSql(),
            'reviewed_by'   => 0,
            'review_note'   => '',
        ];

        if ($type === self::TYPE_HIDE && $request->hidden_fields === '' && $request->hide_entry === 0) {
            throw new RequestRefused('COM_CWMCONNECT_REQUEST_ERROR_NOTHING_CHOSEN');
        }

        if (\in_array($type, $this->pendingTypes($userId, (int) $member->id), true)) {
            throw new RequestRefused('COM_CWMCONNECT_REQUEST_ERROR_WAITING');
        }

        if ($this->pendingCount($userId) >= self::MAX_PENDING) {
            throw new RequestRefused('COM_CWMCONNECT_REQUEST_ERROR_TOO_MANY');
        }

        $this->db->insertObject('#__cwmconnect_requests', $request, 'id');

        return $request;
    }

    /**
     * A request.
     *
     * @param   int  $requestId  Its id.
     *
     * @return  object|null
     *
     * @since   __DEPLOY_VERSION__
     */
    public function find(int $requestId): ?object
    {
        $query = $this->db->createQuery()
            ->select('*')
            ->from($this->db->quoteName('#__cwmconnect_requests'))
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':id', $requestId, ParameterType::INTEGER);

        return $this->db->setQuery($query)->loadObject() ?: null;
    }

    /**
     * The kinds of request an account has waiting about an entry.
     *
     * @param   int  $userId    The account.
     * @param   int  $memberId  The entry.
     *
     * @return  list<string>
     *
     * @since   __DEPLOY_VERSION__
     */
    public function pendingTypes(int $userId, int $memberId): array
    {
        $status = self::PENDING;
        $query  = $this->db->createQuery()
            ->select('DISTINCT ' . $this->db->quoteName('type'))
            ->from($this->db->quoteName('#__cwmconnect_requests'))
            ->where($this->db->quoteName('user_id') . ' = :userId')
            ->where($this->db->quoteName('member_id') . ' = :memberId')
            ->where($this->db->quoteName('status') . ' = :status')
            ->bind(':userId', $userId, ParameterType::INTEGER)
            ->bind(':memberId', $memberId, ParameterType::INTEGER)
            ->bind(':status', $status);

        return $this->db->setQuery($query)->loadColumn() ?: [];
    }

    /**
     * How many requests are waiting, from one account or from everyone.
     *
     * @param   int|null  $userId  The account; null for everyone.
     *
     * @return  int
     *
     * @since   __DEPLOY_VERSION__
     */
    public function pendingCount(?int $userId = null): int
    {
        $status = self::PENDING;
        $query  = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__cwmconnect_requests'))
            ->where($this->db->quoteName('status') . ' = :status')
            ->bind(':status', $status);

        if ($userId !== null) {
            $query->where($this->db->quoteName('user_id') . ' = :userId')
                ->bind(':userId', $userId, ParameterType::INTEGER);
        }

        return (int) $this->db->setQuery($query)->loadResult();
    }

    /**
     * Why a request can't be approved as things stand, as language keys. A
     * link request can't take an entry or an account that is linked already,
     * nor go to an account that is gone or blocked; and once an entry is
     * linked, its member decides what it shows.
     *
     * @param   object       $request  The request.
     * @param   object|null  $member   The entry, with `user_id`; null if it is gone.
     * @param   User|null    $account  The requester's account; null if it is gone.
     *
     * @return  list<string>
     *
     * @since   __DEPLOY_VERSION__
     */
    public function blockers(object $request, ?object $member, ?User $account): array
    {
        if ((string) $request->status !== self::PENDING) {
            return ['COM_CWMCONNECT_REQUEST_BLOCK_DECIDED'];
        }

        if ($member === null) {
            return ['COM_CWMCONNECT_REQUEST_BLOCK_NO_ENTRY'];
        }

        $blockers = [];

        if ((int) ($member->user_id ?? 0) > 0) {
            $blockers[] = 'COM_CWMCONNECT_REQUEST_BLOCK_ENTRY_LINKED';
        }

        if ((string) $request->type === self::TYPE_LINK) {
            if ($account === null || (int) $account->id <= 0) {
                $blockers[] = 'COM_CWMCONNECT_REQUEST_BLOCK_NO_ACCOUNT';
            } else {
                if ((int) $account->block === 1) {
                    $blockers[] = 'COM_CWMCONNECT_REQUEST_BLOCK_ACCOUNT_BLOCKED';
                }

                if ($this->linkedEntry((int) $account->id) !== null) {
                    $blockers[] = 'COM_CWMCONNECT_REQUEST_BLOCK_ACCOUNT_LINKED';
                }
            }
        }

        return $blockers;
    }

    /**
     * The entry an account is linked to.
     *
     * @param   int  $userId  The account.
     *
     * @return  object|null  The entry's `id` and `name`.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function linkedEntry(int $userId): ?object
    {
        if ($userId <= 0) {
            return null;
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'name']))
            ->from($this->db->quoteName('#__cwmconnect_details'))
            ->where($this->db->quoteName('user_id') . ' = :userId')
            ->bind(':userId', $userId, ParameterType::INTEGER);

        return $this->db->setQuery($query)->loadObject() ?: null;
    }

    /**
     * The entry a request is about.
     *
     * @param   int  $memberId  The entry's id.
     *
     * @return  object|null  Its `id`, `name`, `user_id`, `funitid`, `hidden_fields` and `display_in_directory`.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function entry(int $memberId): ?object
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'name', 'user_id', 'funitid', 'email_to', 'hidden_fields', 'display_in_directory']))
            ->from($this->db->quoteName('#__cwmconnect_details'))
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':id', $memberId, ParameterType::INTEGER);

        return $this->db->setQuery($query)->loadObject() ?: null;
    }

    /**
     * Apply a request and record the decision.
     *
     * @param   int     $requestId   The request.
     * @param   int     $reviewerId  The administrator approving it.
     * @param   string  $note        A note for the requester.
     *
     * @return  object  The request as decided.
     *
     * @throws  RequestRefused  When it can't be approved as things stand.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function approve(int $requestId, int $reviewerId, string $note): object
    {
        $request = $this->find($requestId) ?? throw new RequestRefused('COM_CWMCONNECT_REQUEST_ERROR_NOT_FOUND');
        $member  = $this->entry((int) $request->member_id);
        $account = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById((int) $request->user_id);

        $blockers = $this->blockers($request, $member, $account->id > 0 ? $account : null);

        if ($blockers !== []) {
            throw new RequestRefused($blockers[0]);
        }

        if ((string) $request->type === self::TYPE_LINK) {
            $pairing = new DatabaseMemberPairing($this->db, MemberGroupSync::configured($this->db));

            if (!$pairing->pairMemberToUser((int) $member->id, (int) $account->id)) {
                throw new RequestRefused('COM_CWMCONNECT_REQUEST_BLOCK_ENTRY_LINKED');
            }
        } else {
            $this->hide($member, $request);
        }

        return $this->decide($request, self::APPROVED, $reviewerId, $note);
    }

    /**
     * Record that a request is declined. Nothing else changes.
     *
     * @param   int     $requestId   The request.
     * @param   int     $reviewerId  The administrator declining it.
     * @param   string  $note        A note for the requester.
     *
     * @return  object  The request as decided.
     *
     * @throws  RequestRefused  When it is already decided.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function decline(int $requestId, int $reviewerId, string $note): object
    {
        $request = $this->find($requestId) ?? throw new RequestRefused('COM_CWMCONNECT_REQUEST_ERROR_NOT_FOUND');

        if ((string) $request->status !== self::PENDING) {
            throw new RequestRefused('COM_CWMCONNECT_REQUEST_BLOCK_DECIDED');
        }

        return $this->decide($request, self::DECLINED, $reviewerId, $note);
    }

    /**
     * Delete requests.
     *
     * @param   list<int>  $requestIds  The requests.
     *
     * @return  int  How many were deleted.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function delete(array $requestIds): int
    {
        return $this->deleteWhere('id', $requestIds);
    }

    /**
     * Delete everything an account asked, when the account or its data goes.
     *
     * @param   int  $userId  The account.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function deleteForUser(int $userId): void
    {
        $this->deleteWhere('user_id', [$userId]);
    }

    /**
     * Delete every request about entries that are erased or deleted, since a
     * requester's message says something about the person.
     *
     * @param   list<int>  $memberIds  The entries.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function deleteForMembers(array $memberIds): void
    {
        $this->deleteWhere('member_id', $memberIds);
    }

    /**
     * Hide what a request asks, keeping what the entry hides already, and
     * re-index the entry and, since its household shares some details, the
     * rest of the household.
     *
     * @param   object  $member   The entry.
     * @param   object  $request  The request.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function hide(object $member, object $request): void
    {
        $choice  = self::choiceAfter((string) $member->hidden_fields, $request);
        $display = (int) $request->hide_entry === 1 ? 0 : (int) $member->display_in_directory;
        $id      = (int) $member->id;

        $query = $this->db->createQuery()
            ->update($this->db->quoteName('#__cwmconnect_details'))
            ->set($this->db->quoteName('hidden_fields') . ' = :choice')
            ->set($this->db->quoteName('display_in_directory') . ' = :display')
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':choice', $choice)
            ->bind(':display', $display, ParameterType::INTEGER)
            ->bind(':id', $id, ParameterType::INTEGER);

        $this->db->setQuery($query)->execute();

        $index = new FinderSearchIndex($this->db);
        $index->memberChanged($id);

        if ($choice !== (string) $member->hidden_fields) {
            foreach (new DirectoryPrivacy($this->db)->householdMembers([(int) $member->funitid]) as $mateId) {
                if ($mateId !== $id) {
                    $index->memberChanged($mateId);
                }
            }
        }
    }

    /**
     * Record a decision, unless another administrator decided it first.
     *
     * @param   object  $request     The request.
     * @param   string  $status      APPROVED or DECLINED.
     * @param   int     $reviewerId  The administrator.
     * @param   string  $note        A note for the requester.
     *
     * @return  object  The request as decided.
     *
     * @throws  RequestRefused  When another administrator decided it first.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function decide(object $request, string $status, int $reviewerId, string $note): object
    {
        $request->status      = $status;
        $request->reviewed_by = $reviewerId;
        $request->reviewed_at = Factory::getDate()->toSql();
        $request->review_note = mb_substr(trim($note), 0, self::TEXT_LENGTH);

        $pending = self::PENDING;
        $id      = (int) $request->id;
        $query   = $this->db->createQuery()
            ->update($this->db->quoteName('#__cwmconnect_requests'))
            ->set($this->db->quoteName('status') . ' = :status')
            ->set($this->db->quoteName('reviewed_by') . ' = :reviewer')
            ->set($this->db->quoteName('reviewed_at') . ' = :reviewedAt')
            ->set($this->db->quoteName('review_note') . ' = :note')
            ->where($this->db->quoteName('id') . ' = :id')
            ->where($this->db->quoteName('status') . ' = :pending')
            ->bind(':status', $request->status)
            ->bind(':reviewer', $request->reviewed_by, ParameterType::INTEGER)
            ->bind(':reviewedAt', $request->reviewed_at)
            ->bind(':note', $request->review_note)
            ->bind(':id', $id, ParameterType::INTEGER)
            ->bind(':pending', $pending);

        $this->db->setQuery($query)->execute();

        if ($this->db->getAffectedRows() !== 1) {
            throw new RequestRefused('COM_CWMCONNECT_REQUEST_BLOCK_DECIDED');
        }

        return $request;
    }

    /**
     * Delete the requests whose column holds one of these ids.
     *
     * @param   string     $column  id, user_id or member_id.
     * @param   list<int>  $ids     The ids.
     *
     * @return  int  How many were deleted.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function deleteWhere(string $column, array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0));

        if ($ids === []) {
            return 0;
        }

        $query = $this->db->createQuery()
            ->delete($this->db->quoteName('#__cwmconnect_requests'))
            ->whereIn($this->db->quoteName($column), $ids);

        $this->db->setQuery($query)->execute();

        return $this->db->getAffectedRows();
    }
}
