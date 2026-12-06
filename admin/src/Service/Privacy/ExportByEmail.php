<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Privacy;

use Joomla\Database\DatabaseInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Finds the directory entry a privacy export may include by email, when the
 * request's account is linked to no entry or there is no account at all.
 *
 * A household often shares one address, so an address alone doesn't say whose
 * entry is whose. An entry is included only when it is the one entry with the
 * request's address, whatever its state, and no other account is linked to
 * it. Otherwise nothing is included, and the reason says why.
 *
 * @since  __DEPLOY_VERSION__
 */
final class ExportByEmail
{
    /**
     * More than one entry has the address.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string SHARED = 'shared';

    /**
     * The one entry with the address is linked to another account.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string LINKED_ELSEWHERE = 'linked';

    /**
     * @param   DatabaseInterface  $db  The site database.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(private readonly DatabaseInterface $db) {}

    /**
     * The entry to include for an address, or why there is none.
     *
     * @param   string  $email   The request's email address.
     * @param   int     $userId  The request's account, or 0 for none.
     *
     * @return  array{member: ?int, reason: string}  `reason` is empty when an
     *                                               entry is found, or when no
     *                                               entry has the address.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function find(string $email, int $userId): array
    {
        return self::decide($this->entriesWith($email), $userId);
    }

    /**
     * Decide from the entries that have the address.
     *
     * @param   array<int, int>  $entries  Entry id => the account linked to it, 0 for none.
     * @param   int              $userId   The request's account, or 0 for none.
     *
     * @return  array{member: ?int, reason: string}
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function decide(array $entries, int $userId): array
    {
        if ($entries === []) {
            return ['member' => null, 'reason' => ''];
        }

        if (\count($entries) > 1) {
            return ['member' => null, 'reason' => self::SHARED];
        }

        $memberId = (int) array_key_first($entries);
        $linkedTo = $entries[$memberId];

        if ($linkedTo !== 0 && $linkedTo !== $userId) {
            return ['member' => null, 'reason' => self::LINKED_ELSEWHERE];
        }

        return ['member' => $memberId, 'reason' => ''];
    }

    /**
     * The entries whose email is the address, ignoring case and surrounding
     * spaces.
     *
     * @param   string  $email  The address.
     *
     * @return  array<int, int>  Entry id => the account linked to it, 0 for none.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function entriesWith(string $email): array
    {
        $address = mb_strtolower(trim($email));

        if ($address === '') {
            return [];
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'user_id']))
            ->from($this->db->quoteName('#__cwmconnect_details'))
            ->where('LOWER(TRIM(' . $this->db->quoteName('email_to') . ')) = :address')
            ->bind(':address', $address);

        $entries = [];

        foreach ($this->db->setQuery($query)->loadObjectList() as $row) {
            $entries[(int) $row->id] = (int) ($row->user_id ?? 0);
        }

        return $entries;
    }
}
