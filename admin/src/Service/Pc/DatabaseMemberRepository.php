<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Geocode\PinChange;
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\MemberGroupSync;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\Exception\PcException;
use CWM\Component\Cwmconnect\Administrator\Service\Search\SearchIndexInterface;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Production `MemberRepositoryInterface` implementation backed by Joomla's
 * `DatabaseInterface`.
 *
 * Lives in this file (not under `/Repository/`) because Phase C ships exactly
 * one persistence pathway; if more land later, this is the moment to fan out
 * a sub-namespace.
 *
 * @since  2.0.0
 */
final class DatabaseMemberRepository implements MemberRepositoryInterface
{
    /**
     * Fully-qualified table name (Joomla prefix-substituted at query time).
     *
     * @since  2.0.0
     */
    private const TABLE = '#__cwmconnect_details';

    /**
     * Defaults for NOT-NULL columns that have no DB-level DEFAULT clause.
     * Without these, INSERTs from a mapped PC payload would fail strict-mode
     * MySQL (the legacy schema predates DEFAULT-everywhere conventions).
     *
     * @var    array<string, mixed>
     * @since  2.0.0
     */
    private const INSERT_DEFAULTS = [
        'con_position'     => '',
        'spouse'           => '',
        'children'         => '',
        'sortname1'        => '',
        'sortname2'        => '',
        'sortname3'        => '',
        'created_by_alias' => '',
        'xreference'       => '',
        'attribs'          => '',
        'params'           => '',
        'metakey'          => '',
        'metadesc'         => '',
        'metadata'         => '',
        'lat'              => 0,
        'lng'              => 0,
        'language'         => '*',
        // Registered (2), not Public (1): members-only directory. See
        // PersonMapper::map() — keeps member PII out of guest-visible Smart
        // Search results and any other access-respecting surface.
        'access'           => 2,
        'published'        => 1,
        'kmlid'            => 1,
    ];

    /**
     * Constructor.
     *
     * @param   DatabaseInterface          $db           Joomla database connection.
     * @param   MemberGroupSync            $groupSync    Takes the directory-member group from
     *                                                   whoever was paired to a row the sweep
     *                                                   deletes.
     * @param   CachedPhotos|null          $photos       The member photo cache, whose files the
     *                                                   sweep deletes with the rows. Null leaves them.
     * @param   SearchIndexInterface|null  $searchIndex  Smart Search, which the sweep takes the
     *                                                   deleted rows out of. Null leaves them.
     *
     * @since   2.0.0
     */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly MemberGroupSync $groupSync,
        private readonly ?CachedPhotos $photos = null,
        private readonly ?SearchIndexInterface $searchIndex = null,
    ) {}

    /**
     * Insert or update a member row keyed on `pc_person_id`. Returns whether
     * the row was added, updated in place, left as it was, or un-archived from
     * a prior sweep.
     *
     * @param   array<string, mixed>  $attrs
     *
     * @return  UpsertOutcome
     *
     * @throws  PcException  When `pc_person_id` is missing or non-positive.
     *
     * @since   2.0.0
     */
    public function upsertByPcPersonId(array $attrs): UpsertOutcome
    {
        $pcPersonId = (int) ($attrs['pc_person_id'] ?? 0);

        if ($pcPersonId <= 0) {
            throw new PcException('Cannot upsert PC member: pc_person_id is missing or non-positive.');
        }

        $existing = $this->findExistingByPcPersonId($pcPersonId);

        if ($existing === null) {
            $this->insert($attrs);

            return UpsertOutcome::Added;
        }

        $changed = $this->update($existing['id'], $attrs);

        return match (true) {
            $existing['display_in_directory'] === 0 => UpsertOutcome::Unarchived,
            $changed                                => UpsertOutcome::Updated,
            default                                 => UpsertOutcome::Unchanged,
        };
    }

    /**
     * Hard-delete every PC-synced member row whose `pc_person_id` is NOT in
     * the given list — people who went inactive in PC (no longer fetched) or
     * left the org entirely. Re-activating them in PC re-syncs a fresh row.
     * Empty list is treated as a no-op (see implementation note).
     *
     * Only `pc_person_id IS NOT NULL` rows are touched, so hand-entered
     * (manual) members are never deleted by the sweep.
     *
     * @param   list<int>  $seenPcPersonIds
     *
     * @return  int  Number of rows deleted.
     *
     * @since   2.0.0
     */
    public function deleteMissingPcPersonIds(array $seenPcPersonIds): int
    {
        // Empty seen list means PC returned zero people. That could mean "the
        // org is empty" or "filter returned nothing"; either way, deleting
        // every existing PC-synced row from a single bad run is almost never
        // what an operator wants. Skip — admin can re-run after fixing the
        // filter.
        if ($seenPcPersonIds === []) {
            return 0;
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'pc_person_id', 'user_id']))
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('pc_person_id') . ' IS NOT NULL')
            ->where($this->db->quoteName('pc_person_id') . ' NOT IN (' . implode(',', array_map('intval', $seenPcPersonIds)) . ')');

        $rows     = $this->db->setQuery($query)->loadObjectList();
        $departed = array_map(static fn(object $row): int => (int) $row->pc_person_id, $rows);

        if ($departed === []) {
            return 0;
        }

        $query = $this->db->createQuery()
            ->delete($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('pc_person_id') . ' IN (' . implode(',', $departed) . ')');

        $this->db->setQuery($query)->execute();

        $deleted = (int) $this->db->getAffectedRows();

        // Their cached photos are personal data too, and only a cache: a
        // person who comes back gets them downloaded again.
        foreach ($departed as $pcPersonId) {
            $this->photos?->forget($pcPersonId);
        }

        // Someone paired to a member who left is no longer a member themselves.
        foreach ($rows as $row) {
            $this->groupSync->reconcile((int) $row->user_id);
        }

        $memberIds = array_map(static fn(object $row): int => (int) $row->id, $rows);

        // So do the directory requests about them, which say something about
        // them, and the invitations sent to them, which hold their address.
        foreach (['#__cwmconnect_requests', '#__cwmconnect_invitations'] as $table) {
            $query = $this->db->createQuery()
                ->delete($this->db->quoteName($table))
                ->whereIn($this->db->quoteName('member_id'), $memberIds);

            $this->db->setQuery($query)->execute();
        }

        $this->searchIndex?->membersRemoved($memberIds);

        return $deleted;
    }

    public function findIdByPcPersonId(int $pcPersonId): ?int
    {
        $existing = $this->findExistingByPcPersonId($pcPersonId);

        return $existing === null ? null : $existing['id'];
    }

    public function updateImageByPcPersonId(int $pcPersonId, string $relativePath, string $hash): void
    {
        $query = $this->db->createQuery()
            ->update($this->db->quoteName(self::TABLE))
            ->set([
                $this->db->quoteName('image') . ' = :image',
                $this->db->quoteName('image_hash') . ' = :hash',
            ])
            ->where($this->db->quoteName('pc_person_id') . ' = :pcPersonId')
            ->bind(':image', $relativePath, ParameterType::STRING)
            ->bind(':hash', $hash, ParameterType::STRING)
            ->bind(':pcPersonId', $pcPersonId, ParameterType::INTEGER);

        $this->db->setQuery($query)->execute();
    }

    public function findImageHashByPcPersonId(int $pcPersonId): ?string
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('image_hash'))
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('pc_person_id') . ' = :pcPersonId')
            ->bind(':pcPersonId', $pcPersonId, ParameterType::INTEGER);

        $hash = $this->db->setQuery($query)->loadResult();

        return \is_string($hash) && $hash !== '' ? $hash : null;
    }

    /**
     * Look up the id + archive state of an existing row by PC person id.
     *
     * @param   int  $pcPersonId
     *
     * @return  array{id: int, display_in_directory: int}|null
     *
     * @since   2.0.0
     */
    private function findExistingByPcPersonId(int $pcPersonId): ?array
    {
        $query = $this->db->createQuery()
            ->select([
                $this->db->quoteName('id'),
                $this->db->quoteName('display_in_directory'),
            ])
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('pc_person_id') . ' = :pcPersonId')
            ->bind(':pcPersonId', $pcPersonId, ParameterType::INTEGER);

        $row = $this->db->setQuery($query)->loadAssoc();

        if (!\is_array($row) || !isset($row['id'])) {
            return null;
        }

        return [
            'id'                   => (int) $row['id'],
            'display_in_directory' => (int) ($row['display_in_directory'] ?? 1),
        ];
    }

    /**
     * Insert a new row, merging in legacy-schema defaults for NOT-NULL
     * columns the mapper doesn't supply.
     *
     * @param   array<string, mixed>  $attrs
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function insert(array $attrs): void
    {
        $now = new \DateTimeImmutable()->format('Y-m-d H:i:s');

        $row = (object) array_merge(self::INSERT_DEFAULTS, [
            'created'  => $now,
            'modified' => $now,
        ], $attrs);

        $this->db->insertObject(self::TABLE, $row);
    }

    /**
     * Whether a sync's new values change the member's address, in which case
     * the stored pin no longer fits. Also removes the member's failed lookup.
     *
     * @param   int    $id     Member id.
     * @param   array  $attrs  The values the sync writes.
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    private function clearsPin(int $id, array $attrs): bool
    {
        if (array_intersect_key($attrs, array_flip(PinChange::ADDRESS)) === []) {
            return false;
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName([...PinChange::ADDRESS, 'lat', 'lng', 'geo_source']))
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $before = $this->db->setQuery($query)->loadAssoc();

        if (!\is_array($before) || !isset(PinChange::decide($before, $attrs)['set']['lat'])) {
            return false;
        }

        $delete = $this->db->createQuery()
            ->delete($this->db->quoteName('#__cwmconnect_geoupdate'))
            ->where($this->db->quoteName('member_id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $this->db->setQuery($delete)->execute();

        return true;
    }

    /**
     * Update an existing row in place. Its visibility (`display_in_directory`,
     * `published`) is left as it is: see below. `modified` moves only when
     * something Planning Center sent differs from what the row held.
     *
     * @param   int                   $id     Local row id.
     * @param   array<string, mixed>  $attrs  Column → value overrides.
     *
     * @return  bool  Whether anything but the time of the sync changed.
     *
     * @since   2.0.0
     */
    private function update(int $id, array $attrs): bool
    {
        // Visibility is admin-owned once a row exists. The sync sets published
        // + display_in_directory on INSERT (visible by default) but must NOT
        // clobber a later admin hide/unpublish on UPDATE. Inactive people are
        // hard-deleted by the sweep — never kept as published=0 — so there is
        // no PC-driven published change to push here; published=0 on a retained
        // synced row always means "an admin hid this person."
        unset($attrs['display_in_directory'], $attrs['published']);

        // A new address makes the old pin wrong: clear it, and any failed
        // lookup, so the geocoder finds the new place on its next run.
        if ($this->clearsPin($id, $attrs)) {
            $attrs += ['lat' => '0', 'lng' => '0', 'geo_source' => ''];
        }

        // The time of the sync differs on every run, so it is written apart.
        // MySQL counts a row as affected only when one of its values changed,
        // compared as the column stores it, so the first write is the check.
        $stamp = (object) ['id' => $id, 'pc_last_synced_at' => $attrs['pc_last_synced_at'] ?? null];
        unset($attrs['pc_last_synced_at']);

        $attrs['id'] = $id;
        $row         = (object) $attrs;
        $this->db->updateObject(self::TABLE, $row, 'id');
        $changed = $this->db->getAffectedRows() > 0;

        if ($changed) {
            $stamp->modified = new \DateTimeImmutable()->format('Y-m-d H:i:s');
        }

        $this->db->updateObject(self::TABLE, $stamp, 'id');

        return $changed;
    }
}
