<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\AccessCode;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Counts wrong access codes per account and per address, in the database.
 *
 * A count kept in the session starts again with every new sign-in, and
 * parallel sessions each get their own. Keeping it here makes the limit hold
 * for the account however it signs in, and a looser limit on the address
 * slows a script that tries many accounts.
 *
 * @since  __DEPLOY_VERSION__
 */
final readonly class RedeemAttempts
{
    /**
     * Wrong codes one account may enter in the window.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const ACCOUNT_LIMIT = 5;

    /**
     * Wrong codes one address may enter in the window, whoever it signs in as.
     * Higher, so a church behind one address is not locked out together.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const ADDRESS_LIMIT = 20;

    /**
     * How long a wrong code counts, in seconds.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const WINDOW_SECONDS = 900;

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
     * Why this account or address may not try again, if it may not.
     *
     * @param   int     $userId  Joomla user id.
     * @param   string  $ip      Client address.
     *
     * @return  string|null  `account`, `address`, or null when it may try.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function lockedBy(int $userId, string $ip): ?string
    {
        if ($this->count('user_id', $userId, ParameterType::INTEGER) >= self::ACCOUNT_LIMIT) {
            return 'account';
        }

        if ($ip !== '' && $this->count('ip', $ip, ParameterType::STRING) >= self::ADDRESS_LIMIT) {
            return 'address';
        }

        return null;
    }

    /**
     * Record a wrong code, and prune rows too old to matter.
     *
     * @param   int     $userId  Joomla user id.
     * @param   string  $ip      Client address.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function recordFailure(int $userId, string $ip): void
    {
        $now = self::at(0);
        $ip  = substr($ip, 0, 45);

        $query = $this->db->createQuery()
            ->insert($this->db->quoteName('#__cwmconnect_redeem_attempts'))
            ->columns($this->db->quoteName(['user_id', 'ip', 'attempted_at']))
            ->values(':user, :ip, :at')
            ->bind(':user', $userId, ParameterType::INTEGER)
            ->bind(':ip', $ip)
            ->bind(':at', $now);
        $this->db->setQuery($query)->execute();

        $old   = self::at(self::KEEP_SECONDS);
        $prune = $this->db->createQuery()
            ->delete($this->db->quoteName('#__cwmconnect_redeem_attempts'))
            ->where($this->db->quoteName('attempted_at') . ' < :old')
            ->bind(':old', $old);
        $this->db->setQuery($prune)->execute();
    }

    /**
     * Forget an account's wrong codes after it enters the right one.
     *
     * @param   int  $userId  Joomla user id.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function clear(int $userId): void
    {
        $query = $this->db->createQuery()
            ->delete($this->db->quoteName('#__cwmconnect_redeem_attempts'))
            ->where($this->db->quoteName('user_id') . ' = :user')
            ->bind(':user', $userId, ParameterType::INTEGER);
        $this->db->setQuery($query)->execute();
    }

    /**
     * Wrong codes in the window for one account or address.
     *
     * @param   string      $column  `user_id` or `ip`.
     * @param   int|string  $value   Its value.
     * @param   string      $type    The bind type.
     *
     * @return  int
     *
     * @since   __DEPLOY_VERSION__
     */
    private function count(string $column, int|string $value, string $type): int
    {
        $since = self::at(self::WINDOW_SECONDS);
        $query = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__cwmconnect_redeem_attempts'))
            ->where($this->db->quoteName($column) . ' = :value')
            ->where($this->db->quoteName('attempted_at') . ' >= :since')
            ->bind(':value', $value, $type)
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
