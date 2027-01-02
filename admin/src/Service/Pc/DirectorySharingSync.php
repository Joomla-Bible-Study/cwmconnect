<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Search\FinderSearchIndex;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryPrivacy;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\MemberVisibility;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Makes members' hide choices follow what they share in Church Center, or
 * gives them back their own.
 *
 * While the church follows Church Center, each synced member's choices are
 * what {@see DirectorySharing} makes of their switches, and the choices they
 * had set themselves are kept aside (`own_hidden_fields`) the first time.
 * When the church stops, those are put back. Writing the choices themselves,
 * rather than reading the switches wherever details are shown, means every
 * page, feed, search and PDF follows at once.
 *
 * A member whose choices change is indexed again in Smart Search, with their
 * household, whose shared details their choice covers.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DirectorySharingSync
{
    /**
     * @param   Client                  $client       The Planning Center client.
     * @param   DatabaseInterface       $db           The database.
     * @param   FinderSearchIndex|null  $searchIndex  Smart Search, to index changed members again.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(
        private readonly Client $client,
        private readonly DatabaseInterface $db,
        private readonly ?FinderSearchIndex $searchIndex = null,
    ) {}

    /**
     * Follow Church Center, or stop following it.
     *
     * @param   bool  $enabled  Whether the church follows Church Center.
     *
     * @return  int  How many members' choices changed.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function run(bool $enabled): int
    {
        return $enabled ? $this->follow($this->client->listDirectorySharing()) : $this->restore();
    }

    /**
     * Set each synced member's choices from their Church Center switches.
     * A member Planning Center didn't send (not active there) is left alone.
     *
     * @param   array<int, array<string, mixed>|null>  $shared  By Planning Center person id.
     *
     * @return  int  How many members' choices changed.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function follow(array $shared): int
    {
        if ($shared === []) {
            return 0;
        }

        $db      = $this->db;
        $changed = [];

        foreach (array_chunk(array_keys($shared), 500) as $ids) {
            $rows = $db->setQuery(
                $db->createQuery()
                    ->select($db->quoteName(['id', 'pc_person_id', 'funitid', 'hidden_fields', 'own_hidden_fields']))
                    ->from($db->quoteName('#__cwmconnect_details'))
                    ->whereIn($db->quoteName('pc_person_id'), $ids, ParameterType::INTEGER),
            )->loadObjectList() ?: [];

            foreach ($rows as $row) {
                $info = $shared[(int) $row->pc_person_id] ?? null;

                // The member's own choices: kept aside the first time, read from there after.
                $own     = $row->own_hidden_fields ?? null;
                $ownKeys = MemberVisibility::parse($own ?? $row->hidden_fields);
                $hidden  = MemberVisibility::encode(DirectorySharing::hiddenKeys($info, $ownKeys));

                $infoJson = \is_array($info) ? (string) json_encode($info) : null;
                $rowId    = (int) $row->id;
                $ownValue = (string) $row->hidden_fields;

                $query = $db->createQuery()
                    ->update($db->quoteName('#__cwmconnect_details'))
                    ->set($db->quoteName('pc_shared_info') . ' = :info')
                    ->set($db->quoteName('hidden_fields') . ' = :hidden')
                    ->where($db->quoteName('id') . ' = :id')
                    ->bind(':info', $infoJson, $infoJson === null ? ParameterType::NULL : ParameterType::STRING)
                    ->bind(':hidden', $hidden)
                    ->bind(':id', $rowId, ParameterType::INTEGER);

                if ($own === null) {
                    $query->set($db->quoteName('own_hidden_fields') . ' = :own')->bind(':own', $ownValue);
                }

                $db->setQuery($query)->execute();

                if ($hidden !== (string) $row->hidden_fields) {
                    $changed[(int) $row->id] = (int) ($row->funitid ?? 0);
                }
            }
        }

        $this->reindex($changed);

        return \count($changed);
    }

    /**
     * Give members back the choices they had before the church followed
     * Church Center.
     *
     * @return  int  How many members' choices changed.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function restore(): int
    {
        $db   = $this->db;
        $rows = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName(['id', 'funitid', 'hidden_fields', 'own_hidden_fields']))
                ->from($db->quoteName('#__cwmconnect_details'))
                ->where($db->quoteName('own_hidden_fields') . ' IS NOT NULL'),
        )->loadObjectList() ?: [];

        $changed = [];

        foreach ($rows as $row) {
            $db->setQuery(
                $db->createQuery()
                    ->update($db->quoteName('#__cwmconnect_details'))
                    ->set($db->quoteName('hidden_fields') . ' = ' . $db->quoteName('own_hidden_fields'))
                    ->set($db->quoteName('own_hidden_fields') . ' = NULL')
                    ->where($db->quoteName('id') . ' = :id')
                    ->bind(':id', $row->id, ParameterType::INTEGER),
            )->execute();

            if ((string) $row->own_hidden_fields !== (string) $row->hidden_fields) {
                $changed[(int) $row->id] = (int) ($row->funitid ?? 0);
            }
        }

        $this->reindex($changed);

        return \count($changed);
    }

    /**
     * Index changed members again, with everyone in their households.
     *
     * @param   array<int, int>  $changed  Member id => household id.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function reindex(array $changed): void
    {
        if ($this->searchIndex === null || $changed === []) {
            return;
        }

        $ids = array_keys($changed);

        foreach (new DirectoryPrivacy($this->db)->householdMembers(array_values(array_filter($changed))) as $memberId) {
            $ids[] = $memberId;
        }

        foreach (array_unique($ids) as $memberId) {
            $this->searchIndex->memberChanged((int) $memberId);
        }
    }
}
