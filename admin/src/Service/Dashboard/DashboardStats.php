<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Dashboard;

use CWM\Component\Cwmconnect\Administrator\Service\Geocode\PinStatus;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The figures the component's dashboard shows: the directory at a glance, and
 * what needs someone's attention.
 *
 * Every figure is a count; nothing here names a member.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DashboardStats
{
    /**
     * A sync older than this many days is worth a look.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    public const STALE_SYNC_DAYS = 7;

    /**
     * @param   DatabaseInterface  $db  The database.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(private readonly DatabaseInterface $db) {}

    /**
     * Read the figures.
     *
     * @return  array{
     *     listed: int, hidden: int, children: int, households: int,
     *     requests: int, invitesPending: int, invitesAccepted: int,
     *     mapped: int, unmapped: int, noAddress: int, recheck: int,
     *     lastSync: ?string, lastSyncOk: ?bool
     * }
     *
     * @since   __DEPLOY_VERSION__
     */
    public function collect(): array
    {
        $db = $this->db;

        $members = $db->setQuery(
            $db->createQuery()
                ->select([
                    'SUM(' . $db->quoteName('display_in_directory') . ' = 1 AND ' . $db->quoteName('is_child') . ' = 0) AS listed',
                    'SUM(' . $db->quoteName('display_in_directory') . ' = 0 AND ' . $db->quoteName('is_child') . ' = 0) AS hidden',
                    'SUM(' . $db->quoteName('is_child') . ' = 1) AS children',
                    'SUM(' . $db->quoteName('lat') . ' <> 0 OR ' . $db->quoteName('lng') . ' <> 0) AS mapped',
                    'SUM(' . $db->quoteName('lat') . ' = 0 AND ' . $db->quoteName('lng') . ' = 0 AND TRIM(' . $db->quoteName('address') . ') <> ' . $db->quote('') . ') AS unmapped',
                    'SUM(' . $db->quoteName('lat') . ' = 0 AND ' . $db->quoteName('lng') . ' = 0 AND TRIM(' . $db->quoteName('address') . ') = ' . $db->quote('') . ') AS noAddress',
                    'MAX(' . $db->quoteName('pc_last_synced_at') . ') AS lastSync',
                ])
                ->from($db->quoteName('#__cwmconnect_details'))
                ->where($db->quoteName('published') . ' = 1'),
        )->loadAssoc() ?: [];

        $households = (int) $db->setQuery(
            $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName('#__cwmconnect_familyunit'))
                ->where($db->quoteName('published') . ' = 1'),
        )->loadResult();

        $requests = (int) $db->setQuery(
            $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName('#__cwmconnect_requests'))
                ->where($db->quoteName('status') . ' = ' . $db->quote('pending')),
        )->loadResult();

        $invites = $db->setQuery(
            $db->createQuery()
                ->select([
                    'SUM(' . $db->quoteName('accepted') . ' IS NULL AND ' . $db->quoteName('expires') . ' > UTC_TIMESTAMP()) AS pending',
                    'SUM(' . $db->quoteName('accepted') . ' IS NOT NULL) AS accepted',
                ])
                ->from($db->quoteName('#__cwmconnect_invitations')),
        )->loadAssoc() ?: [];

        return [
            'listed'          => (int) ($members['listed'] ?? 0),
            'hidden'          => (int) ($members['hidden'] ?? 0),
            'children'        => (int) ($members['children'] ?? 0),
            'households'      => $households,
            'requests'        => $requests,
            'invitesPending'  => (int) ($invites['pending'] ?? 0),
            'invitesAccepted' => (int) ($invites['accepted'] ?? 0),
            'mapped'          => (int) ($members['mapped'] ?? 0),
            'unmapped'        => (int) ($members['unmapped'] ?? 0),
            'noAddress'       => (int) ($members['noAddress'] ?? 0),
            'recheck'         => PinStatus::counts($db)[PinStatus::RECHECK],
            'lastSync'        => ($members['lastSync'] ?? null) ?: null,
            'lastSyncOk'      => $this->lastSyncOk(),
        ];
    }

    /**
     * What needs attention, most pressing first: each a language key, the
     * number it counts, the page that deals with it, and how it should look.
     *
     * @param   array<string, mixed>  $stats      From {@see self::collect()}.
     * @param   bool                  $pcEnabled  Whether Planning Center is in use.
     * @param   \DateTimeImmutable    $now        The time now, in UTC.
     *
     * @return  list<array{key: string, count: int, link: string, level: string}>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function attention(array $stats, bool $pcEnabled, \DateTimeImmutable $now): array
    {
        $items = [];

        if ((int) ($stats['requests'] ?? 0) > 0) {
            $items[] = ['key' => 'COM_CWMCONNECT_DASHBOARD_ATTENTION_REQUESTS', 'count' => (int) $stats['requests'],
                'link' => 'index.php?option=com_cwmconnect&view=requests', 'level' => 'warning'];
        }

        if ($pcEnabled) {
            $last = ($stats['lastSync'] ?? null) ? new \DateTimeImmutable((string) $stats['lastSync'], new \DateTimeZone('UTC')) : null;

            if ($last === null) {
                $items[] = ['key' => 'COM_CWMCONNECT_DASHBOARD_ATTENTION_NEVER_SYNCED', 'count' => 0,
                    'link' => 'index.php?option=com_cwmconnect&view=cpanel#pc-sync-card', 'level' => 'warning'];
            } elseif ($now->sub(new \DateInterval('P' . self::STALE_SYNC_DAYS . 'D')) > $last) {
                $items[] = ['key' => 'COM_CWMCONNECT_DASHBOARD_ATTENTION_STALE_SYNC', 'count' => (int) $now->diff($last)->days,
                    'link' => 'index.php?option=com_cwmconnect&view=cpanel#pc-sync-card', 'level' => 'info'];
            }

            if (($stats['lastSyncOk'] ?? null) === false) {
                $items[] = ['key' => 'COM_CWMCONNECT_DASHBOARD_ATTENTION_SYNC_PARTIAL', 'count' => 0,
                    'link' => 'index.php?option=com_actionlogs&view=actionlogs', 'level' => 'warning'];
            }
        }

        if ((int) ($stats['unmapped'] ?? 0) > 0) {
            $items[] = ['key' => 'COM_CWMCONNECT_DASHBOARD_ATTENTION_UNMAPPED', 'count' => (int) $stats['unmapped'],
                'link' => 'index.php?option=com_cwmconnect&view=geostatus', 'level' => 'info'];
        }

        if ((int) ($stats['recheck'] ?? 0) > 0) {
            $items[] = ['key' => 'COM_CWMCONNECT_DASHBOARD_ATTENTION_RECHECK', 'count' => (int) $stats['recheck'],
                'link' => 'index.php?option=com_cwmconnect&view=geostatus&filter[reason]=' . PinStatus::RECHECK, 'level' => 'info'];
        }

        return $items;
    }

    /**
     * Whether the last sync the action log recorded went through in full;
     * null when it recorded none.
     *
     * @return  bool|null
     *
     * @since   __DEPLOY_VERSION__
     */
    private function lastSyncOk(): ?bool
    {
        $db = $this->db;

        try {
            $key = $db->setQuery(
                $db->createQuery()
                    ->select($db->quoteName('message_language_key'))
                    ->from($db->quoteName('#__action_logs'))
                    ->whereIn($db->quoteName('message_language_key'), ['COM_CWMCONNECT_ACTIONLOG_SYNC_OK', 'COM_CWMCONNECT_ACTIONLOG_SYNC_PARTIAL'], ParameterType::STRING)
                    ->order($db->quoteName('id') . ' DESC'),
                0,
                1,
            )->loadResult();
        } catch (\Throwable) {
            return null;
        }

        return $key === null ? null : $key === 'COM_CWMCONNECT_ACTIONLOG_SYNC_OK';
    }
}
