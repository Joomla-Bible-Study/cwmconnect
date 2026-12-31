<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Enquiry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Limits how many profile enquiries one account sends in an hour.
 *
 * The count is kept in the database, so it holds for the account however it
 * signs in: a new session, or several at once, share the same count.
 *
 * @since  __DEPLOY_VERSION__
 */
final readonly class EnquiryLimit
{
    /**
     * Enquiries one account may send in the window.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const LIMIT = 5;

    /**
     * How long an enquiry counts, in seconds.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const WINDOW_SECONDS = 3600;

    /**
     * How long a row is kept before it is pruned, in seconds.
     *
     * @since  __DEPLOY_VERSION__
     */
    private const KEEP_SECONDS = 86400;

    /**
     * @param   DatabaseInterface  $db  Database.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(private DatabaseInterface $db) {}

    /**
     * Count an enquiry from this account if it is still under the limit.
     *
     * @param   int  $userId  Joomla user id; a guest (0) is never counted.
     *
     * @return  bool  False when the account has reached the limit.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function take(int $userId): bool
    {
        if ($userId <= 0) {
            return true;
        }

        // Record first, then count: two enquiries sent at once both see each
        // other's row, so they can only be refused, never slip past the limit.
        $now   = self::at(0);
        $query = $this->db->createQuery()
            ->insert($this->db->quoteName('#__cwmconnect_enquiry_log'))
            ->columns($this->db->quoteName(['user_id', 'sent_at']))
            ->values(':user, :at')
            ->bind(':user', $userId, ParameterType::INTEGER)
            ->bind(':at', $now);
        $this->db->setQuery($query)->execute();
        $rowId = (int) $this->db->insertid();

        if ($this->sentInWindow($userId) > self::LIMIT) {
            $undo = $this->db->createQuery()
                ->delete($this->db->quoteName('#__cwmconnect_enquiry_log'))
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':id', $rowId, ParameterType::INTEGER);
            $this->db->setQuery($undo)->execute();

            return false;
        }

        $old   = self::at(self::KEEP_SECONDS);
        $prune = $this->db->createQuery()
            ->delete($this->db->quoteName('#__cwmconnect_enquiry_log'))
            ->where($this->db->quoteName('sent_at') . ' < :old')
            ->bind(':old', $old);
        $this->db->setQuery($prune)->execute();

        return true;
    }

    /**
     * Enquiries this account sent in the window.
     *
     * @param   int  $userId  Joomla user id.
     *
     * @return  int
     *
     * @since   __DEPLOY_VERSION__
     */
    private function sentInWindow(int $userId): int
    {
        $since = self::at(self::WINDOW_SECONDS);
        $query = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__cwmconnect_enquiry_log'))
            ->where($this->db->quoteName('user_id') . ' = :user')
            ->where($this->db->quoteName('sent_at') . ' >= :since')
            ->bind(':user', $userId, ParameterType::INTEGER)
            ->bind(':since', $since);

        return (int) $this->db->setQuery($query)->loadResult();
    }

    /**
     * A UTC database time this many seconds ago.
     *
     * @param   int  $secondsAgo  Seconds before now.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function at(int $secondsAgo): string
    {
        return new \DateTimeImmutable('@' . (time() - $secondsAgo))->format('Y-m-d H:i:s');
    }
}
