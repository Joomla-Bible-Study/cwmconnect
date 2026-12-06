<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\Requests\DirectoryRequests;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\ParameterType;

/**
 * One directory request, with what a reviewer should know before deciding
 * it. Approving a link request gives the account the entry, and with it the
 * directory, so the checks are shown rather than left to memory.
 *
 * @since  __DEPLOY_VERSION__
 */
class RequestModel extends BaseDatabaseModel
{
    /**
     * The request and its checks.
     *
     * @param   int  $id  The request.
     *
     * @return  object|null  Null when there is no such request.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getItem(int $id): ?object
    {
        $db       = $this->getDatabase();
        $requests = new DirectoryRequests($db);
        $request  = $requests->find($id);

        if ($request === null) {
            return null;
        }

        $users   = Factory::getContainer()->get(UserFactoryInterface::class);
        $member  = $requests->entry((int) $request->member_id);
        $account = $users->loadUserById((int) $request->user_id);
        $account = $account->id > 0 ? $account : null;

        $memberEmail  = strtolower(trim((string) ($member->email_to ?? '')));
        $accountEmail = strtolower(trim((string) ($account->email ?? '')));
        $proven       = $account !== null ? $this->provenEmail((int) $account->id) : null;

        return (object) [
            'request'      => $request,
            'describe'     => DirectoryRequests::describe($request),
            'member'       => $member,
            'household'    => $member !== null ? $this->householdName((int) $member->funitid) : '',
            'account'      => $account,
            'linkedEntry'  => $account !== null ? $requests->linkedEntry((int) $account->id) : null,
            'emailMatches' => $memberEmail !== '' && $memberEmail === $accountEmail,
            'proven'       => $proven,
            'emailProven'  => $proven !== null && strtolower(trim((string) $proven->email)) === $accountEmail,
            'sharedEmail'  => $memberEmail !== '' ? $this->othersWithEmail($memberEmail, (int) $member->id) : 0,
            'reviewer'     => (int) $request->reviewed_by > 0 ? (string) $users->loadUserById((int) $request->reviewed_by)->name : '',
            'blockers'     => $requests->blockers($request, $member, $account),
        ];
    }

    /**
     * The email an account last proved it holds: confirmed through its
     * activation link, or set by an administrator.
     *
     * @param   int  $userId  The account.
     *
     * @return  object|null  Its `email`, `source` and `verified_at`.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function provenEmail(int $userId): ?object
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName(['email', 'source', 'verified_at']))
            ->from($db->quoteName('#__cwmconnect_verified_emails'))
            ->where($db->quoteName('user_id') . ' = :userId')
            ->bind(':userId', $userId, ParameterType::INTEGER);

        return $db->setQuery($query)->loadObject() ?: null;
    }

    /**
     * How many other entries list this email, as housemates often share one.
     *
     * @param   string  $email     The email, lower-cased.
     * @param   int     $memberId  The entry to leave out.
     *
     * @return  int
     *
     * @since   __DEPLOY_VERSION__
     */
    private function othersWithEmail(string $email, int $memberId): int
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__cwmconnect_details'))
            ->where('LOWER(TRIM(' . $db->quoteName('email_to') . ')) = :email')
            ->where($db->quoteName('id') . ' <> :id')
            ->bind(':email', $email)
            ->bind(':id', $memberId, ParameterType::INTEGER);

        return (int) $db->setQuery($query)->loadResult();
    }

    /**
     * @param   int  $householdId  The household.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private function householdName(int $householdId): string
    {
        if ($householdId <= 0) {
            return '';
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName('name'))
            ->from($db->quoteName('#__cwmconnect_familyunit'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $householdId, ParameterType::INTEGER);

        return (string) $db->setQuery($query)->loadResult();
    }
}
