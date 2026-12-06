<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Invitations;

use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Invitations an administrator emails to members, so they can make an
 * account, or sign in to theirs, and have it linked to their directory entry.
 *
 * Only an entry whose email no other entry has can be invited: a household
 * often shares one address, and a link sent to a shared address can't say
 * whose entry it is. Following the link proves the address is the
 * reader's, as an activation link does, so accepting needs no further
 * approval. The token is kept only as a hash, a newer invitation for an entry
 * replaces an older one, and accepting re-checks everything the sending did,
 * since a sync or a "This is me" approval may have changed the entry since.
 *
 * @since  __DEPLOY_VERSION__
 */
final class Invitations
{
    /**
     * How many days an invitation's link works.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const int DAYS = 30;

    /**
     * How many invitations one send goes out to, so a long list can't run
     * past the time a request is allowed.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const int PER_SEND = 50;

    /**
     * Why an invitation can't be accepted: no such link, a replaced one, or an entry that is gone.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string GONE = 'gone';

    /**
     * Why an invitation can't be accepted: it already was.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string USED = 'used';

    /**
     * Why an invitation can't be accepted: its time ran out.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string EXPIRED = 'expired';

    /**
     * Why an invitation can't be accepted: an account was linked to the entry since.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string LINKED = 'linked';

    /**
     * Why an invitation can't be accepted: the entry is unpublished, or its
     * address changed or is now another entry's too.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string CHANGED = 'changed';

    /**
     * @param   DatabaseInterface  $db  The site database.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(private readonly DatabaseInterface $db) {}

    /**
     * A new invitation token: 32 random bytes, as hex.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * What is kept of a token.
     *
     * @param   string  $token  The token.
     *
     * @return  string  Its SHA-256, as hex.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The condition an entry must meet to be invited: published, not a child,
     * linked to no account, with an email no other entry has.
     *
     * @param   string  $alias  The entry table's alias in the query.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public function eligibleWhere(string $alias = 'd'): string
    {
        $db    = $this->db;
        $email = $db->quoteName($alias . '.email_to');
        $user  = $db->quoteName($alias . '.user_id');

        return $db->quoteName($alias . '.published') . ' = 1'
            . ' AND ' . $db->quoteName($alias . '.is_child') . ' = 0'
            . ' AND (' . $user . ' IS NULL OR ' . $user . ' = 0)'
            . ' AND TRIM(' . $email . ") <> ''"
            . ' AND (SELECT COUNT(*) FROM ' . $db->quoteName('#__cwmconnect_details', 'other')
            . ' WHERE LOWER(TRIM(' . $db->quoteName('other.email_to') . ')) = LOWER(TRIM(' . $email . '))) = 1';
    }

    /**
     * The entries among these that may be invited now.
     *
     * @param   array<int, int|string>  $memberIds  Entry ids, as posted.
     *
     * @return  list<object>  Each with `id`, `name` and `email_to`.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function eligible(array $memberIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $memberIds), static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['d.id', 'd.name', 'd.email_to']))
            ->from($this->db->quoteName('#__cwmconnect_details', 'd'))
            ->whereIn($this->db->quoteName('d.id'), $ids)
            ->where($this->eligibleWhere('d'))
            ->order($this->db->quoteName('d.id'));

        return $this->db->setQuery($query)->loadObjectList();
    }

    /**
     * When an invitation sent now stops working.
     *
     * @return  Date
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function expiry(): Date
    {
        return Factory::getDate('+' . self::DAYS . ' days');
    }

    /**
     * Keep an invitation that was sent. Earlier invitations to the entry that
     * weren't accepted stop working.
     *
     * @param   int     $memberId  The entry.
     * @param   string  $email     The address it was sent to.
     * @param   string  $token     The token in its link.
     * @param   int     $sentBy    The administrator who sent it.
     * @param   Date    $expires   When it stops working.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function store(int $memberId, string $email, string $token, int $sentBy, Date $expires): void
    {
        $row = (object) [
            'member_id'  => $memberId,
            'email'      => trim($email),
            'token_hash' => self::hash($token),
            'created'    => Factory::getDate()->toSql(),
            'created_by' => $sentBy,
            'expires'    => $expires->toSql(),
            'user_id'    => 0,
        ];

        $this->db->insertObject('#__cwmconnect_invitations', $row, 'id');

        $id    = (int) $row->id;
        $query = $this->db->createQuery()
            ->delete($this->db->quoteName('#__cwmconnect_invitations'))
            ->where($this->db->quoteName('member_id') . ' = :memberId')
            ->where($this->db->quoteName('id') . ' <> :id')
            ->where($this->db->quoteName('accepted') . ' IS NULL')
            ->bind(':memberId', $memberId, ParameterType::INTEGER)
            ->bind(':id', $id, ParameterType::INTEGER);

        $this->db->setQuery($query)->execute();
    }

    /**
     * What a link's token opens: the invitation with its entry, and why it
     * can't be accepted, if it can't. Looking changes nothing, so a mail
     * scanner opening the link leaves it working.
     *
     * @param   string  $token  The token from the link.
     *
     * @return  array{invitation: ?object, refusal: string}  `refusal` is empty when it can be accepted.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function open(string $token): array
    {
        $token = trim($token);

        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return ['invitation' => null, 'refusal' => self::GONE];
        }

        $db    = $this->db;
        $hash  = self::hash($token);
        $query = $db->createQuery()
            ->select($db->quoteName(['i.id', 'i.member_id', 'i.email', 'i.expires', 'i.accepted']))
            ->select($db->quoteName(['d.name', 'd.user_id', 'd.email_to', 'd.published'], ['name', 'entry_user', 'entry_email', 'published']))
            ->select('(SELECT COUNT(*) FROM ' . $db->quoteName('#__cwmconnect_details', 'other')
                . ' WHERE LOWER(TRIM(' . $db->quoteName('other.email_to') . ')) = LOWER(TRIM(' . $db->quoteName('i.email') . '))) AS '
                . $db->quoteName('sharing'))
            ->from($db->quoteName('#__cwmconnect_invitations', 'i'))
            ->join('LEFT', $db->quoteName('#__cwmconnect_details', 'd'), $db->quoteName('d.id') . ' = ' . $db->quoteName('i.member_id'))
            ->where($db->quoteName('i.token_hash') . ' = :hash')
            ->bind(':hash', $hash);

        $row = $db->setQuery($query)->loadObject();

        return ['invitation' => $row, 'refusal' => self::refusal($row, Factory::getDate()->toSql())];
    }

    /**
     * Why an invitation can't be accepted now, or '' when it can.
     *
     * @param   object|null  $row  The invitation and its entry, from {@see open()}.
     * @param   string       $now  The time now, as an SQL date in UTC.
     *
     * @return  string  One of the reason constants, or ''.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function refusal(?object $row, string $now): string
    {
        if ($row === null || ($row->name ?? null) === null) {
            return self::GONE;
        }

        if (($row->accepted ?? null) !== null) {
            return self::USED;
        }

        if ((string) $row->expires <= $now) {
            return self::EXPIRED;
        }

        if ((int) ($row->entry_user ?? 0) !== 0) {
            return self::LINKED;
        }

        if ((int) $row->published !== 1
            || strcasecmp(trim((string) $row->entry_email), trim((string) $row->email)) !== 0
            || (int) $row->sharing !== 1) {
            return self::CHANGED;
        }

        return '';
    }

    /**
     * Mark an invitation accepted by an account, once.
     *
     * @param   int  $id      The invitation.
     * @param   int  $userId  The account it linked.
     *
     * @return  bool  False when it was already accepted, as by a second submit.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function markAccepted(int $id, int $userId): bool
    {
        $now   = Factory::getDate()->toSql();
        $query = $this->db->createQuery()
            ->update($this->db->quoteName('#__cwmconnect_invitations'))
            ->set($this->db->quoteName('accepted') . ' = :now')
            ->set($this->db->quoteName('user_id') . ' = :userId')
            ->where($this->db->quoteName('id') . ' = :id')
            ->where($this->db->quoteName('accepted') . ' IS NULL')
            ->bind(':now', $now)
            ->bind(':userId', $userId, ParameterType::INTEGER)
            ->bind(':id', $id, ParameterType::INTEGER);

        $this->db->setQuery($query)->execute();

        return $this->db->getAffectedRows() === 1;
    }

    /**
     * The entry an account is linked to.
     *
     * @param   int  $userId  The account.
     *
     * @return  int  The entry's id, or 0 for none.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function entryOf(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName('id'))
            ->from($this->db->quoteName('#__cwmconnect_details'))
            ->where($this->db->quoteName('user_id') . ' = :userId')
            ->bind(':userId', $userId, ParameterType::INTEGER);

        return (int) $this->db->setQuery($query, 0, 1)->loadResult();
    }

    /**
     * The account whose email is this address, ignoring case.
     *
     * @param   string  $email  The address.
     *
     * @return  int  The account's id, or 0 for none.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function accountWith(string $email): int
    {
        $address = mb_strtolower(trim($email));

        if ($address === '') {
            return 0;
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName('id'))
            ->from($this->db->quoteName('#__users'))
            ->where('LOWER(' . $this->db->quoteName('email') . ') = :address')
            ->bind(':address', $address);

        return (int) $this->db->setQuery($query, 0, 1)->loadResult();
    }

    /**
     * Delete the invitations to these entries.
     *
     * @param   array<int, int>  $memberIds  Entry ids.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function deleteForMembers(array $memberIds): void
    {
        $ids = array_values(array_filter(array_map('intval', $memberIds), static fn (int $id): bool => $id > 0));

        if ($ids === []) {
            return;
        }

        $query = $this->db->createQuery()
            ->delete($this->db->quoteName('#__cwmconnect_invitations'))
            ->whereIn($this->db->quoteName('member_id'), $ids);

        $this->db->setQuery($query)->execute();
    }

    /**
     * Delete the invitations an account accepted.
     *
     * @param   int  $userId  The account.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function deleteForUser(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        $query = $this->db->createQuery()
            ->delete($this->db->quoteName('#__cwmconnect_invitations'))
            ->where($this->db->quoteName('user_id') . ' = :userId')
            ->bind(':userId', $userId, ParameterType::INTEGER);

        $this->db->setQuery($query)->execute();
    }
}
