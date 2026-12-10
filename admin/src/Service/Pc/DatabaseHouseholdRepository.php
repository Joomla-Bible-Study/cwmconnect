<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\Exception\PcException;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * `HouseholdRepositoryInterface` backed by Joomla's `DatabaseInterface`.
 * Households live as `#__cwmconnect_familyunit` rows (the table reserves
 * `pc_household_id` + `pc_last_synced_at`); this links members to them.
 *
 * @since  2.0.0
 */
final class DatabaseHouseholdRepository implements HouseholdRepositoryInterface
{
    /**
     * @since  2.0.0
     */
    private const TABLE = '#__cwmconnect_familyunit';

    /**
     * Column defaults for an inserted family-unit row. Covers the NOT NULL
     * columns that carry no SQL default, and publishes the household so the
     * directory can group it immediately.
     *
     * @var array<string, mixed>
     * @since 2.0.0
     */
    private const INSERT_DEFAULTS = [
        'description' => '',
        'metakey'     => '',
        'metadesc'    => '',
        'metadata'    => '',
        'params'      => '',
        'published'   => 1,
        'language'    => '*',
    ];

    /**
     * @param   DatabaseInterface           $db      Component database driver.
     * @param   CachedHouseholdPhotos|null  $photos  The family photo cache, whose files
     *                                               go with a deleted household.
     * @param   int                         $access  The member view level (Options), which
     *                                               every household gets, as every member
     *                                               does, at each sync.
     *
     * @since   2.0.0
     */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly ?CachedHouseholdPhotos $photos = null,
        private readonly int $access = 2,
    ) {}

    public function upsertByPcHouseholdId(array $fields): int
    {
        $pcHouseholdId = (int) ($fields['pc_household_id'] ?? 0);

        if ($pcHouseholdId <= 0) {
            throw new PcException('Household upsert requires a positive pc_household_id.');
        }

        $now        = gmdate('Y-m-d H:i:s');
        $existingId = $this->findRowIdByHouseholdId($pcHouseholdId);

        // Update touches only the name, the head, the access level and the sync stamp,
        // leaving alias (SEF-stable) and published (an admin may have
        // unpublished it) untouched. The row must be a variable: updateObject()
        // takes it by reference.
        if ($existingId !== null) {
            $row = (object) [
                'id'                => $existingId,
                'name'              => (string) $fields['name'],
                'access'            => $this->access,
                'pc_last_synced_at' => $now,
                'modified'          => $now,
            ];

            // The head can change; a household Planning Center names none for keeps its last.
            if (!empty($fields['pc_primary_contact_id'])) {
                $row->pc_primary_contact_id = (int) $fields['pc_primary_contact_id'];
            }

            $this->db->updateObject(self::TABLE, $row, 'id');

            return $existingId;
        }

        $row = (object) array_merge(self::INSERT_DEFAULTS, [
            'pc_household_id'   => $pcHouseholdId,
            'pc_primary_contact_id' => !empty($fields['pc_primary_contact_id']) ? (int) $fields['pc_primary_contact_id'] : null,
            'name'              => (string) $fields['name'],
            'alias'             => (string) ($fields['alias'] ?? ''),
            'access'            => $this->access,
            'pc_last_synced_at' => $now,
            'created'           => $now,
            'modified'          => $now,
        ]);

        $this->db->insertObject(self::TABLE, $row);

        return (int) $this->db->insertid();
    }

    public function findImageHashByPcHouseholdId(int $pcHouseholdId): ?string
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('image_hash'))
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('pc_household_id') . ' = :householdId')
            ->bind(':householdId', $pcHouseholdId, ParameterType::INTEGER);

        $hash = $this->db->setQuery($query, 0, 1)->loadResult();

        return ($hash !== null && $hash !== '') ? (string) $hash : null;
    }

    public function updateImageByPcHouseholdId(int $pcHouseholdId, string $relativePath, string $hash): void
    {
        $query = $this->db->createQuery()
            ->update($this->db->quoteName(self::TABLE))
            ->set([
                $this->db->quoteName('image') . ' = :image',
                $this->db->quoteName('image_hash') . ' = :hash',
            ])
            ->where($this->db->quoteName('pc_household_id') . ' = :householdId')
            ->bind(':image', $relativePath, ParameterType::STRING)
            ->bind(':hash', $hash, ParameterType::STRING)
            ->bind(':householdId', $pcHouseholdId, ParameterType::INTEGER);

        $this->db->setQuery($query)->execute();
    }

    public function deleteEmpty(): int
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['f.id', 'f.pc_household_id', 'f.image']))
            ->from($this->db->quoteName(self::TABLE, 'f'))
            ->where($this->db->quoteName('f.pc_household_id') . ' IS NOT NULL')
            ->where('NOT EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__cwmconnect_details', 'm')
                . ' WHERE ' . $this->db->quoteName('m.funitid') . ' = ' . $this->db->quoteName('f.id') . ')');

        $rows = $this->db->setQuery($query)->loadObjectList() ?: [];

        if ($rows === []) {
            return 0;
        }

        $query = $this->db->createQuery()
            ->delete($this->db->quoteName(self::TABLE))
            ->whereIn($this->db->quoteName('id'), array_map(static fn(object $row): int => (int) $row->id, $rows));

        $this->db->setQuery($query)->execute();

        // A family photo is personal data too, and only a cache: a household
        // that comes back gets it downloaded again.
        foreach ($rows as $row) {
            $this->photos?->forget((int) $row->pc_household_id, (string) ($row->image ?? ''));
        }

        return \count($rows);
    }

    /**
     * Row id of the family-unit linked to a PC household, or null.
     *
     * @param   int  $pcHouseholdId
     *
     * @return  int|null
     *
     * @since   2.0.0
     */
    private function findRowIdByHouseholdId(int $pcHouseholdId): ?int
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('id'))
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('pc_household_id') . ' = :householdId')
            ->bind(':householdId', $pcHouseholdId, ParameterType::INTEGER);

        $id = $this->db->setQuery($query)->loadResult();

        return $id !== null ? (int) $id : null;
    }
}
