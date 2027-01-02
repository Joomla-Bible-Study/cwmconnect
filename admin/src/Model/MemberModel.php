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

use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfCopies;
use CWM\Component\Cwmconnect\Administrator\Helper\PcLockedFields;
use CWM\Component\Cwmconnect\Administrator\Service\Geocode\PinChange;
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\MemberGroupSync;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseFieldMapRepository;
use CWM\Component\Cwmconnect\Administrator\Service\Privacy\DatabasePrivacySuppressions;
use CWM\Component\Cwmconnect\Administrator\Service\Search\FinderSearchIndex;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryPrivacy;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\MemberVisibility;
use Joomla\CMS\Application\ApplicationHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\Component\Categories\Administrator\Helper\CategoriesHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Helper\TagsHelper;
use Joomla\CMS\Language\Associations;
use Joomla\CMS\Language\LanguageHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\String\PunycodeHelper;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Versioning\VersionableModelTrait;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;
use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;

/**
 * Item model for a Member.
 *
 * @since  2.0.0
 */
class MemberModel extends AdminModel
{
    use VersionableModelTrait;

    /**
     * The type alias for this content type.
     *
     * @var    string
     * @since  2.0.0
     */
    public $typeAlias = 'com_cwmconnect.member';

    /**
     * The context used for the associations table
     *
     * @var    string
     * @since  2.0.0
     */
    protected $associationsContext = 'com_cwmconnect.item';

    /**
     * Batch copy/move command.
     *
     * @var  string
     * @since  2.0.0
     */
    protected $batch_copymove = 'category_id';

    /**
     * Allowed batch commands.
     *
     * @var array
     * @since 2.0.0
     */
    protected $batch_commands = [
        'assetgroup_id' => 'batchAccess',
        'language_id'   => 'batchLanguage',
        'tag'           => 'batchTag',
        'user_id'       => 'batchUser',
    ];

    /**
     * Method to perform batch operations on an item or a set of items.
     *
     * @param   array  $commands  An array of commands to perform.
     * @param   array  $pks       An array of item ids.
     * @param   array  $contexts  An array of item contexts.
     *
     * @return  bool
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    public function batch($commands, $pks, $contexts): bool
    {
        $pks = array_unique($pks);
        ArrayHelper::toInteger($pks);

        if (\array_search(0, $pks, true) !== false) {
            unset($pks[\array_search(0, $pks, true)]);
        }

        if (empty($pks)) {
            Factory::getApplication()->enqueueMessage(Text::_('JGLOBAL_NO_ITEM_SELECTED'), 'error');

            return false;
        }

        $done = false;

        if (!empty($commands['category_id'])) {
            $cmd = ArrayHelper::getValue($commands, 'move_copy', 'c');

            if ($cmd === 'c') {
                $result = $this->batchCopy($commands['category_id'], $pks, $contexts);

                if (\is_array($result)) {
                    $pks = $result;
                } else {
                    return false;
                }
            } elseif ($cmd === 'm' && !$this->batchMove($commands['category_id'], $pks, $contexts)) {
                return false;
            }

            $done = true;
        }

        if (!empty($commands['assetgroup_id'])) {
            if (!$this->batchAccess($commands['assetgroup_id'], $pks, $contexts)) {
                return false;
            }

            $done = true;
        }

        if (!empty($commands['language_id'])) {
            if (!$this->batchLanguage($commands['language_id'], $pks, $contexts)) {
                return false;
            }

            $done = true;
        }

        if (isset($commands['user_id']) && \strlen((string) $commands['user_id']) > 0) {
            if (!$this->batchUser($commands['user_id'], $pks, $contexts)) {
                return false;
            }

            $done = true;
        }

        if (!$done) {
            Factory::getApplication()->enqueueMessage(
                Text::_('JLIB_APPLICATION_ERROR_INSUFFICIENT_BATCH_INFORMATION'),
                'error'
            );

            return false;
        }

        $this->cleanCache();

        return true;
    }

    /**
     * Batch copy items to a new category or current.
     *
     * @param   int    $value     The new category.
     * @param   array  $pks       An array of row IDs.
     * @param   array  $contexts  An array of item contexts.
     *
     * @return  array|false  An array of new IDs on success, false on failure.
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    protected function batchCopy($value, $pks, $contexts)
    {
        $categoryId = (int) $value;
        $newIds     = [];

        /** @var \CWM\Component\Cwmconnect\Administrator\Table\MemberTable $table */
        $table = $this->getTable();

        // The parent loads the category and refuses an empty or missing one.
        if (!parent::checkCategoryId($categoryId)) {
            return false;
        }

        $user = Factory::getApplication()->getIdentity();

        if (!$user || !$user->authorise('core.create', 'com_cwmconnect.category.' . $categoryId)) {
            $this->setError(Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_CREATE'));

            return false;
        }

        $i = 0;

        while (!empty($pks)) {
            $pk = array_shift($pks);

            $table->reset();

            if (!$table->load($pk)) {
                if ($error = $table->getError()) {
                    $this->setError($error);

                    return false;
                }

                $this->setError(Text::sprintf('JLIB_APPLICATION_ERROR_BATCH_MOVE_ROW_NOT_FOUND', $pk));
                continue;
            }

            $data        = $this->generateNewTitle($categoryId, $table->alias, $table->name);
            $table->name  = $data[0];
            $table->alias = $data[1];

            $table->id        = 0;
            $table->catid     = $categoryId;
            $table->published = 0;

            if (!$table->check()) {
                $this->setError($table->getError());

                return false;
            }

            if (!$table->store()) {
                $this->setError($table->getError());

                return false;
            }

            $newIds[$i++] = (int) $table->id;
        }

        $this->cleanCache();

        return $newIds;
    }

    /**
     * Batch change a linked user.
     *
     * @param   int    $value     The new value matching a User ID.
     * @param   array  $pks       An array of row IDs.
     * @param   array  $contexts  An array of item contexts.
     *
     * @return  bool
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    protected function batchUser($value, $pks, $contexts): bool
    {
        $user  = Factory::getApplication()->getIdentity();
        $table = $this->getTable();

        // Whoever these rows are paired to now loses that pairing, so their
        // member group is reconciled along with the new user's.
        $affected = $this->pairedUserIds($pks);
        $affected[] = (int) $value;
        $stored     = true;

        foreach ($pks as $pk) {
            if ($user && $user->authorise('core.edit', $contexts[$pk])) {
                $table->reset();
                $table->load($pk);
                $table->user_id = (int) $value;

                if (!$table->store()) {
                    $this->setError($table->getError());
                    $stored = false;

                    break;
                }
            } else {
                Factory::getApplication()->enqueueMessage(
                    Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_EDIT'),
                    'error'
                );
                $stored = false;

                break;
            }
        }

        $this->cleanCache();

        // Even after a failure: the rows stored before it have changed hands.
        $sync = MemberGroupSync::configured($this->getDatabase());

        foreach (array_unique(array_filter($affected)) as $userId) {
            $sync->reconcile((int) $userId);
        }

        return $stored;
    }

    /**
     * Method to test whether a record can be deleted.
     *
     * @param   object  $record  A record object.
     *
     * @return  bool
     *
     * @since   2.0.0
     */
    protected function canDelete($record): bool
    {
        if (!empty($record->id)) {
            if ((int) $record->published !== -2) {
                return false;
            }

            return $this->getCurrentUser()->authorise(
                'core.delete',
                'com_cwmconnect.category.' . (int) $record->catid
            );
        }

        return false;
    }

    /**
     * Method to test whether a record can have its state edited.
     *
     * @param   object  $record  A record object.
     *
     * @return  bool
     *
     * @since   2.0.0
     */
    protected function canEditState($record): bool
    {
        if (!empty($record->catid)) {
            return $this->getCurrentUser()->authorise(
                'core.edit.state',
                'com_cwmconnect.category.' . (int) $record->catid
            );
        }

        return parent::canEditState($record);
    }

    /**
     * Save data.
     *
     * @param   array  $data  The form data.
     *
     * @return  bool
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    public function save($data): bool
    {
        $input = Factory::getApplication()->getInput();

        // Planning Center owns a synced member's locked fields, which the form
        // shows read-only: whatever a request posts for them, they keep what
        // the sync wrote. Table::bind() skips a column the data doesn't carry,
        // and core's fields plugin keeps a custom field's stored value then.
        $locked = $this->pcLockedFields((int) ($data['id'] ?? 0));

        foreach ($locked['columns'] as $column) {
            unset($data[$column]);
        }

        foreach ($locked['customFields'] as $fieldName) {
            unset($data['com_fields'][$fieldName]);
        }

        // A browser sends nothing for checkboxes left unticked, so no choices
        // posted means none: otherwise the last box could never be cleared.
        // Only the edit form saves through here, and it always shows them.
        $data['hidden_fields'] = MemberVisibility::encode($data['hidden_fields'] ?? []);

        // Remember who this member was paired to before the save so the
        // directory-member group can be reconciled for *both* users when an
        // admin re-points or clears `user_id` — the person losing the pairing
        // has to lose the group too, and that write never goes through the
        // pairing service.
        $previousUserId = $this->pairedUserId((int) ($data['id'] ?? 0));

        // Smart Search holds a household's shared details on each member of
        // it, so a change to this member's choice or household re-indexes the
        // household it leaves and the one it joins.
        $previousVisibility = $this->choiceAndHousehold((int) ($data['id'] ?? 0));

        // A changed address drops its old pin, typed coordinates are kept as
        // set by hand, and the geocoder is asked only when there is no pin.
        $pin  = PinChange::decide($this->storedPlace((int) ($data['id'] ?? 0)), $data);
        $data = array_merge($data, $pin['set']);

        $rawCatid = trim((string) ($data['catid'] ?? ''));
        $catid    = (int) $rawCatid;

        if ($catid > 0) {
            $catid = CategoriesHelper::validateCategoryId($rawCatid, 'com_cwmconnect');
        }

        // The `categoryedit` field posts either an existing category id or a
        // brand-new category *name* typed by the admin. Only a non-numeric
        // value is a new name worth creating. Guarding on that matters here
        // because the show-all directory leaves every member uncategorised
        // (catid 0) — without it, each save created a junk category literally
        // titled "0".
        if ($catid === 0 && $rawCatid !== '' && !is_numeric($rawCatid) && $this->canCreateCategory()) {
            $table = [
                'title'     => $rawCatid,
                'parent_id' => 1,
                'extension' => 'com_cwmconnect',
                'language'  => $data['language'] ?? '*',
                'published' => 1,
            ];

            $catid = (int) CategoriesHelper::createCategory($table);
        }

        $data['catid'] = $catid;

        // Alter the name for save as copy.
        if ($input->get('task') === 'save2copy') {
            $origTable = clone $this->getTable();
            $origTable->load($input->getInt('id'));

            if (($data['name'] ?? '') === $origTable->name) {
                [$name, $alias] = $this->generateNewTitle(
                    (int) $data['catid'],
                    $data['alias'] ?? '',
                    $data['name']
                );
                $data['name']  = $name;
                $data['alias'] = $alias;
            } elseif (($data['alias'] ?? '') === $origTable->alias) {
                $data['alias'] = '';
            }

            $data['published'] = 0;
        }

        if (!empty($data['params']) && \is_array($data['params'])) {
            foreach (['linka', 'linkb', 'linkc', 'linkd', 'linke'] as $link) {
                if (!empty($data['params'][$link])) {
                    $data['params'][$link] = PunycodeHelper::urlToPunycode($data['params'][$link]);
                }
            }
        }

        $save = parent::save($data);

        if ($save) {
            $memberId = (int) ($data['id'] ?? $this->getState($this->getName() . '.id'));

            if ($memberId > 0 && $pin['geocode']) {
                try {
                    $factory = Factory::getApplication()
                        ->bootComponent('com_cwmconnect')
                        ->getMVCFactory();

                    /** @var GeoupdateModel $geoupdate */
                    $geoupdate = $factory->createModel('Geoupdate', 'Administrator', ['ignore_request' => true]);
                    $geoupdate->run(true, $memberId);
                } catch (\Throwable $e) {
                    Factory::getApplication()->enqueueMessage(
                        Text::sprintf('COM_CWMCONNECT_GEOCODE_FAILED', $e->getMessage()),
                        'warning'
                    );
                }
            }

            // The saved row's id, which a new member only has once saved.
            $savedId    = (int) $this->getState($this->getName() . '.id');
            $visibility = $this->choiceAndHousehold($savedId);

            if ($savedId > 0 && $visibility !== $previousVisibility) {
                $db    = $this->getDatabase();
                $index = new FinderSearchIndex($db);

                foreach (new DirectoryPrivacy($db)->householdMembers([$previousVisibility[1], $visibility[1]]) as $mateId) {
                    if ($mateId !== $savedId) {
                        $index->memberChanged($mateId);
                    }
                }
            }

            $newUserId = (int) ($data['user_id'] ?? 0);

            if ($newUserId === 0 && $previousUserId > 0) {
                $this->clearPairing((int) ($data['id'] ?? $this->getState($this->getName() . '.id')));
            }

            $this->reconcileMemberGroups($previousUserId, $newUserId);

            if (isset($data['published']) && $memberId > 0) {
                $this->applyPrivacyRelease([$memberId], (int) $data['published']);
            }

            // A prepared copy of the printed directory may hold what changed.
            DirectoryPdfCopies::purgeAll();
        }

        return $save;
    }

    /**
     * Publish/unpublish, then re-evaluate directory-member group membership
     * for everyone affected.
     *
     * Unpublishing is how an admin retires a member, and a retired member
     * should no longer see everyone else's details — but this path never goes
     * through {@see self::save()}, so without this override the group would
     * only ever be reconciled on pairing changes and the `published` half of
     * the rule would go unenforced.
     *
     * @param   array  &$pks    Member ids being published/unpublished.
     * @param   int    $value  The new published state.
     *
     * @return  bool
     *
     * @since   2.0.0
     */
    #[\Override]
    public function publish(&$pks, $value = 1): bool
    {
        $userIds = $this->pairedUserIds((array) $pks);

        if (!parent::publish($pks, $value)) {
            return false;
        }

        foreach ($userIds as $userId) {
            $this->reconcileMemberGroups($userId, $userId);
        }

        $this->applyPrivacyRelease((array) $pks, (int) $value);

        return true;
    }

    /**
     * Restore, or stop restoring, members removed under a privacy request. A
     * Planning Center member removed that way waits, blank, in the archive:
     * publishing or unpublishing the row releases them, and the next sync
     * refills and lists them; archiving it again before then takes the
     * release back. Trashing it changes nothing.
     *
     * @param   array<int, mixed>  $memberIds  Member ids whose state was set.
     * @param   int                $state      The state they were set to.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function applyPrivacyRelease(array $memberIds, int $state): void
    {
        $suppressions = new DatabasePrivacySuppressions($this->getDatabase());

        if ($state === 2) {
            $suppressions->unreleaseMembers(array_map('intval', $memberIds));

            return;
        }

        if ($state !== 0 && $state !== 1) {
            return;
        }

        $released = $suppressions->releaseMembers(array_map('intval', $memberIds));

        if ($released > 0) {
            Factory::getApplication()->enqueueMessage(Text::plural('COM_CWMCONNECT_MEMBERS_N_PRIVACY_RELEASED', $released), 'info');
        }
    }

    /**
     * The Joomla users paired to any of these member rows.
     *
     * @param   array<int, mixed>  $memberIds  Member ids.
     *
     * @return  list<int>
     *
     * @since   2.0.0
     */
    private function pairedUserIds(array $memberIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $memberIds)));

        if ($ids === []) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName('user_id'))
            ->from($db->quoteName('#__cwmconnect_details'))
            ->whereIn($db->quoteName('id'), $ids)
            ->where($db->quoteName('user_id') . ' IS NOT NULL');

        return array_values(array_unique(array_map('intval', $db->setQuery($query)->loadColumn() ?: [])));
    }

    /**
     * Explicitly NULL a member's `user_id`.
     *
     * Clearing the user field on the edit form otherwise does nothing at all:
     * `AdminModel::save()` calls `Table::store()` without `$updateNulls`, so
     * every null property — including the one the admin just emptied on
     * purpose — is dropped from the UPDATE and the old pairing survives.
     * Forcing `$updateNulls` globally would be far broader, writing NULL into
     * every other nulled column (several of which are NOT NULL in the schema),
     * so the unpair is issued as its own statement instead.
     *
     * @param   int  $memberId  Member id.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function clearPairing(int $memberId): void
    {
        if ($memberId <= 0) {
            return;
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->update($db->quoteName('#__cwmconnect_details'))
            ->set($db->quoteName('user_id') . ' = NULL')
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $memberId, ParameterType::INTEGER);

        $db->setQuery($query)->execute();
    }

    /**
     * A member's stored choice of what to hide, and their household.
     *
     * @param   int  $memberId  Member id; 0 for a new record.
     *
     * @return  array{0: string, 1: int}
     *
     * @since   2.0.0
     */
    private function choiceAndHousehold(int $memberId): array
    {
        if ($memberId <= 0) {
            return ['', 0];
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName(['hidden_fields', 'funitid']))
            ->from($db->quoteName('#__cwmconnect_details'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $memberId, ParameterType::INTEGER);

        $row = $db->setQuery($query)->loadObject();

        return [(string) ($row->hidden_fields ?? ''), (int) ($row->funitid ?? 0)];
    }

    /**
     * A member's stored address, coordinates and pin source, or null for a
     * member not saved yet.
     *
     * @param   int  $memberId  Member id.
     *
     * @return  array<string, string>|null
     *
     * @since   __DEPLOY_VERSION__
     */
    private function storedPlace(int $memberId): ?array
    {
        if ($memberId <= 0) {
            return null;
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName([...PinChange::ADDRESS, 'lat', 'lng', 'geo_source']))
            ->from($db->quoteName('#__cwmconnect_details'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $memberId, ParameterType::INTEGER);

        $row = $db->setQuery($query)->loadAssoc();

        return \is_array($row) ? array_map('strval', array_map(static fn($v) => $v ?? '', $row)) : null;
    }

    /**
     * The Joomla user a member row is currently paired to, before a save.
     *
     * @param   int  $memberId  Member id; 0 for a new record.
     *
     * @return  int  User id, or 0 when unpaired or not found.
     *
     * @since   2.0.0
     */
    private function pairedUserId(int $memberId): int
    {
        if ($memberId <= 0) {
            return 0;
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName('user_id'))
            ->from($db->quoteName('#__cwmconnect_details'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $memberId, ParameterType::INTEGER);

        return (int) $db->setQuery($query)->loadResult();
    }

    /**
     * Bring the directory-member group back in line for the users either side
     * of a pairing change. Both ids are reconciled from the database, so it is
     * safe to pass the same id twice or an id that did not change.
     *
     * @param   int  $previousUserId  Who the row was paired to before.
     * @param   int  $newUserId       Who it is paired to now.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function reconcileMemberGroups(int $previousUserId, int $newUserId): void
    {
        $sync = MemberGroupSync::configured($this->getDatabase());

        foreach (array_unique(array_filter([$previousUserId, $newUserId])) as $userId) {
            $sync->reconcile((int) $userId);
        }
    }

    /**
     * Returns a Table object, always creating it.
     *
     * @param   string  $name     The table name.
     * @param   string  $prefix   The class prefix.
     * @param   array   $options  Configuration array.
     *
     * @return  Table
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    public function getTable($name = 'Member', $prefix = '', $options = []): Table
    {
        return parent::getTable($name, $prefix, $options);
    }

    /**
     * Method to get the row form.
     *
     * @param   array  $data      Data for the form.
     * @param   bool   $loadData  True to load the form data.
     *
     * @return  Form|false
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    public function getForm($data = [], $loadData = true): mixed
    {
        $form = $this->loadForm(
            'com_cwmconnect.member',
            'member',
            ['control' => 'jform', 'load_data' => $loadData]
        );

        if (empty($form)) {
            return false;
        }

        if (!$this->canEditState((object) $data)) {
            $form->setFieldAttribute('featured', 'disabled', 'true');
            $form->setFieldAttribute('ordering', 'disabled', 'true');
            $form->setFieldAttribute('published', 'disabled', 'true');

            $form->setFieldAttribute('featured', 'filter', 'unset');
            $form->setFieldAttribute('ordering', 'filter', 'unset');
            $form->setFieldAttribute('published', 'filter', 'unset');
        }

        // The member being edited. A save request's model doesn't read the id
        // from the request (FormController builds it with ignore_request), so
        // it comes with the posted data there.
        $id = (int) (\is_array($data) && isset($data['id']) ? $data['id'] : $this->getState($this->getName() . '.id', 0));

        $this->applyPcFieldLocks($form, $id);

        return $form;
    }

    /**
     * Phase F: show the fields Planning Center owns read-only on a synced
     * member's form: their own columns ({@see PcLockedFields::forItem()}) and
     * the mapped custom fields. {@see self::save()} is what holds the lock,
     * whatever a request posts; the form only shows it.
     *
     * Columns are `readonly`, not `disabled`: a media field has no disabled
     * state. Custom fields are both, so the browser doesn't post them and
     * core's fields plugin keeps the stored value. Neither stays `required`,
     * as their value is kept regardless.
     *
     * No filter: `unset` gives the field a null rather than dropping it, which
     * fails a required field and tells core's fields plugin to delete a custom
     * field's value. A calendar field ignores it in any case.
     *
     * @param   Form  $form  The member form.
     * @param   int   $id    The member being edited, or 0 for a new one.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function applyPcFieldLocks(Form $form, int $id): void
    {
        $locked = $this->pcLockedFields($id);

        foreach ($locked['columns'] as $fieldName) {
            $form->setFieldAttribute($fieldName, 'readonly', 'true');
            $form->setFieldAttribute($fieldName, 'required', 'false');
        }

        // Church Center decides what they share; say so beside the choices.
        if (\in_array('hidden_fields', $locked['columns'], true)) {
            $form->setFieldAttribute('hidden_fields', 'description', 'COM_CWMCONNECT_FIELD_HIDDEN_FIELDS_PC_DESC');
        }

        foreach ($locked['customFields'] as $fieldName) {
            // com_fields adds custom fields under the `com_fields` form
            // path; the fourth setFieldAttribute() arg targets that path.
            $form->setFieldAttribute($fieldName, 'readonly', 'true', 'com_fields');
            $form->setFieldAttribute($fieldName, 'disabled', 'true', 'com_fields');
            $form->setFieldAttribute($fieldName, 'required', 'false', 'com_fields');
        }
    }

    /**
     * The fields Planning Center owns on a stored member: their own columns,
     * and the custom fields mapped to Planning Center ones. None for a new
     * member or one entered by hand.
     *
     * @param   int  $id  Member row id, or 0 for a new member.
     *
     * @return  array{columns: list<string>, customFields: list<string>}
     *
     * @since   2.0.0
     */
    private function pcLockedFields(int $id): array
    {
        $none  = ['columns' => [], 'customFields' => []];
        $table = $this->getTable();

        if ($id <= 0 || !$table->load($id)) {
            return $none;
        }

        $columns = PcLockedFields::forItem($table);

        if ($columns === []) {
            return $none;
        }

        return [
            'columns'      => $columns,
            'customFields' => new DatabaseFieldMapRepository($this->getDatabase())->lockedJoomlaFieldNames(),
        ];
    }

    /**
     * Method to get a single record.
     *
     * @param   int|null  $pk  The id of the primary key.
     *
     * @return  object|false
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    public function getItem($pk = null)
    {
        $item = parent::getItem($pk);

        if ($item === false) {
            return false;
        }

        $registry        = new Registry();
        $registry->loadString((string) ($item->attribs ?? ''));
        $item->attribs   = $registry->toArray();

        $registry        = new Registry();
        $registry->loadString((string) ($item->metadata ?? ''));
        $item->metadata  = $registry->toArray();

        if (Associations::isEnabled()) {
            $item->associations = [];

            if (!empty($item->id)) {
                $associations = Associations::getAssociations(
                    'com_cwmconnect',
                    '#__cwmconnect_details',
                    'com_cwmconnect.item',
                    (int) $item->id
                );

                foreach ($associations as $tag => $association) {
                    $item->associations[$tag] = $association->id;
                }
            }
        }

        if (!empty($item->id)) {
            $item->tags = new TagsHelper();
            $item->tags->getTagIds($item->id, 'com_cwmconnect.member');
        }

        return $item;
    }

    /**
     * Method to get the data that should be injected in the form.
     *
     * @return  mixed
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    protected function loadFormData(): mixed
    {
        $app  = Factory::getApplication();
        $data = $app->getUserState('com_cwmconnect.edit.member.data', []);

        if (empty($data)) {
            $data = $this->getItem();

            if ($data && !empty($data->con_position) && !\is_array($data->con_position)) {
                $data->con_position = explode(',', (string) $data->con_position);
            }

            if ($data && (int) $this->getState('member.id', 0) === 0) {
                $catid = $app->getInput()->getInt(
                    'catid',
                    (int) $app->getUserState('com_cwmconnect.members.filter.category_id', 0)
                );

                if ($catid && \is_object($data)) {
                    $data->catid = $catid;
                }

                // A new member starts at the member view level, as synced ones
                // do: at Public, a site search would show them to anyone.
                if (\is_object($data)) {
                    $data->access = (int) ComponentHelper::getParams('com_cwmconnect')->get('member_access', 2);
                }
            }
        }

        $this->preprocessData('com_cwmconnect.member', $data);

        return $data;
    }

    /**
     * Prepare and sanitise the table prior to saving.
     *
     * @param   Table  $table  Table object.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    protected function prepareTable($table): void
    {
        $date = Factory::getDate()->toSql();

        $table->name  = htmlspecialchars_decode((string) $table->name, ENT_QUOTES);
        $table->alias = ApplicationHelper::stringURLSafe((string) $table->alias);

        $table->generateAlias();

        if (empty($table->id)) {
            $table->created = $date;

            if (empty($table->ordering)) {
                $db    = $this->getDatabase();
                $query = $db->createQuery()
                    ->select('MAX(' . $db->quoteName('ordering') . ')')
                    ->from($db->quoteName('#__cwmconnect_details'));

                $db->setQuery($query);
                $max = (int) $db->loadResult();

                $table->ordering = $max + 1;
            }
        } else {
            $table->modified    = $date;
            $table->modified_by = (int) (Factory::getApplication()->getIdentity()?->id ?? 0);
        }

        if (isset($table->version)) {
            $table->version++;
        }
    }

    /**
     * A protected method to get a set of ordering conditions.
     *
     * @param   Table  $table  Table object.
     *
     * @return  array
     *
     * @since   2.0.0
     */
    protected function getReorderConditions($table): array
    {
        $db = $this->getDatabase();

        return [$db->quoteName('catid') . ' = ' . (int) $table->catid];
    }

    /**
     * Method to toggle the featured setting of members.
     *
     * @param   array  $pks    The ids to toggle.
     * @param   int    $value  The value to toggle to.
     *
     * @return  bool
     *
     * @since   2.0.0
     */
    public function featured($pks, $value = 0): bool
    {
        $pks = ArrayHelper::toInteger((array) $pks);

        if (empty($pks)) {
            $this->setError(Text::_('COM_CWMCONNECT_NO_ITEM_SELECTED'));

            return false;
        }

        $table = $this->getTable();

        try {
            $db    = $this->getDatabase();
            $query = $db->createQuery()
                ->update($db->quoteName('#__cwmconnect_details'))
                ->set($db->quoteName('featured') . ' = ' . (int) $value)
                ->whereIn($db->quoteName('id'), $pks);
            $db->setQuery($query);

            $db->execute();
        } catch (\Exception $e) {
            $this->setError($e->getMessage());

            return false;
        }

        $table->reorder();
        $this->cleanCache();

        return true;
    }

    /**
     * Preprocess the form.
     *
     * @param   Form    $form   Form object.
     * @param   mixed   $data   Data object.
     * @param   string  $group  Group name.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    protected function preprocessForm(Form $form, $data, $group = 'content'): void
    {
        if ($this->getState('member.id')) {
            $form->setFieldAttribute('catid', 'action', 'core.edit');
        } else {
            $form->setFieldAttribute('catid', 'action', 'core.create');
        }

        if ($this->canCreateCategory()) {
            $form->setFieldAttribute('catid', 'allowAdd', 'true');
        }

        if (Associations::isEnabled()) {
            $languages = LanguageHelper::getContentLanguages(false, true, null, 'ordering', 'asc');

            if (\count($languages) > 1) {
                $addform  = new \SimpleXMLElement('<form />');
                $fields   = $addform->addChild('fields');
                $fields->addAttribute('name', 'associations');
                $fieldset = $fields->addChild('fieldset');
                $fieldset->addAttribute('name', 'item_associations');

                foreach ($languages as $language) {
                    $field = $fieldset->addChild('field');
                    $field->addAttribute('name', $language->lang_code);
                    $field->addAttribute('type', 'modal_contact');
                    $field->addAttribute('language', $language->lang_code);
                    $field->addAttribute('label', $language->title);
                    $field->addAttribute('translate_label', 'false');
                    $field->addAttribute('select', 'true');
                    $field->addAttribute('new', 'true');
                    $field->addAttribute('edit', 'true');
                    $field->addAttribute('clear', 'true');
                }

                $form->load($addform, false);
            }
        }

        parent::preprocessForm($form, $data, $group);
    }

    /**
     * Method to change the title and alias.
     *
     * @param   int     $categoryId  The id of the parent.
     * @param   string  $alias       The alias.
     * @param   string  $name        The title.
     *
     * @return  array  [name, alias]
     *
     * @since   2.0.0
     */
    protected function generateNewTitle($categoryId, $alias, $name): array
    {
        $table = $this->getTable();

        while ($table->load(['alias' => $alias, 'catid' => $categoryId])) {
            if ($name === $table->name) {
                $name = StringHelper::increment($name);
            }

            $alias = StringHelper::increment($alias, 'dash');
        }

        return [$name, $alias];
    }

    /**
     * Is the user allowed to create an on-the-fly category?
     *
     * @return  bool
     *
     * @since   2.0.0
     */
    private function canCreateCategory(): bool
    {
        $user = Factory::getApplication()->getIdentity();

        return $user !== null && $user->authorise('core.create', 'com_cwmconnect');
    }

    /**
     * Custom clean the cache of com_cwmconnect and the birthday/anniversary module.
     *
     * @param   string|null  $group     Cache group.
     * @param   int          $clientId  Client id.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    protected function cleanCache($group = null, $clientId = 0): void
    {
        parent::cleanCache('com_cwmconnect');
        parent::cleanCache('mod_birthdayanniversary');
    }
}
