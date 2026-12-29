<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Model;

use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryPrivacy;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryViewer;
use CWM\Component\Cwmconnect\Site\Helper\RenderHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\MVC\Model\FormModel;
use Joomla\Component\Fields\Administrator\Helper\FieldsHelper;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Phase 0: single-member public profile. Backs `view=profile&id=N`, the v2
 * replacement for the legacy `member` view the directory used to link to.
 *
 * Loads one published, in-directory member plus the visibility-scoped members
 * of their household (children's names only render for a viewer in the same
 * household, per spec §7.2).
 *
 * @since  2.0.0
 */
class ProfileModel extends FormModel
{
    /**
     * The current user, as far as members' choices are concerned.
     *
     * @var    DirectoryViewer|null
     * @since  2.0.0
     */
    private ?DirectoryViewer $viewer = null;

    /**
     * Read the requested member id into state.
     *
     * @param   string  $ordering   Unused.
     * @param   string  $direction  Unused.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    protected function populateState($ordering = null, $direction = null): void
    {
        $this->setState('profile.id', (int) Factory::getApplication()->getInput()->getInt('id', 0));
    }

    /**
     * Load the "contact this member" enquiry form. The copy-to-sender field is
     * stripped when the component option disables it. Reuses the shared
     * `member` form definition + its anti-spam validation rules.
     *
     * @param   array    $data      Pre-fill data.
     * @param   boolean  $loadData  Whether to seed from user state.
     *
     * @return  Form|false
     *
     * @since   2.0.0
     */
    public function getForm($data = [], $loadData = true): Form|false
    {
        $form = $this->loadForm('com_cwmconnect.profile.enquiry', 'member', ['control' => 'jform', 'load_data' => $loadData]);

        if (empty($form)) {
            return false;
        }

        if (!ComponentHelper::getParams('com_cwmconnect')->get('show_email_copy', 0)) {
            $form->removeField('cwmconnect_email_copy');
        }

        // A signed-in sender's name and address come from their account, and
        // the controller ignores what is typed there.
        $user = Factory::getApplication()->getIdentity();

        if ($user !== null && (int) $user->id > 0) {
            $form->setValue('cwmconnect_name', null, (string) $user->name);
            $form->setValue('cwmconnect_email', null, (string) $user->email);
            $form->setFieldAttribute('cwmconnect_name', 'readonly', 'true');
            $form->setFieldAttribute('cwmconnect_email', 'readonly', 'true');
        }

        return $form;
    }

    /**
     * Restore in-flight enquiry data from user state after a failed submit.
     *
     * @return  array
     *
     * @since   2.0.0
     */
    protected function loadFormData(): array
    {
        $data = (array) Factory::getApplication()->getUserState('com_cwmconnect.profile.data', []);
        $this->preprocessData('com_cwmconnect.profile', $data);

        return $data;
    }

    /**
     * Load the target member, or false when not found or not visible to the
     * viewer (a child is visible only to their household and church
     * leadership), with what the viewer may not see blanked
     * ({@see DirectoryPrivacy}).
     *
     * @param   integer|null  $pk  Optional member id (defaults to state).
     *
     * @return  object|false
     *
     * @since   2.0.0
     */
    public function getItem($pk = null): object|false
    {
        $id = (int) ($pk ?: $this->getState('profile.id'));

        if ($id <= 0) {
            return false;
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select([
                $db->quoteName('a.id'),
                $db->quoteName('a.name'),
                $db->quoteName('a.fname'),
                $db->quoteName('a.nickname'),
                $db->quoteName('a.surname'),
                $db->quoteName('a.lname'),
                $db->quoteName('a.alias'),
                $db->quoteName('a.image'),
                $db->quoteName('a.email_to'),
                $db->quoteName('a.telephone'),
                $db->quoteName('a.mobile'),
                $db->quoteName('a.fax'),
                $db->quoteName('a.address'),
                $db->quoteName('a.suburb'),
                $db->quoteName('a.state'),
                $db->quoteName('a.postcode'),
                $db->quoteName('a.country'),
                $db->quoteName('a.funitid'),
                $db->quoteName('a.con_position'),
                $db->quoteName('a.pc_positions'),
                $db->quoteName('a.pc_office_role'),
                $db->quoteName('a.pc_social'),
                $db->quoteName('a.spouse'),
                $db->quoteName('a.misc'),
                $db->quoteName('a.anniversary'),
                $db->quoteName('a.user_id'),
                $db->quoteName('a.hidden_fields'),
                $db->quoteName('a.display_in_directory'),
                $db->quoteName('a.is_child'),
                $db->quoteName('fu.name', 'household_name'),
            ])
            ->from($db->quoteName('#__cwmconnect_details', 'a'))
            ->join('LEFT', $db->quoteName('#__cwmconnect_familyunit', 'fu') . ' ON fu.id = a.funitid')
            ->join('LEFT', $db->quoteName('#__categories', 'c') . ' ON c.id = a.catid')
            ->where($db->quoteName('a.id') . ' = :id')
            ->where($db->quoteName('a.published') . ' = 1')
            ->bind(':id', $id, ParameterType::INTEGER);

        // The member's own access level, and their category's, must be the viewer's.
        RenderHelper::restrictToLevels($query, RenderHelper::viewLevels($this->getCurrentUser()), true);

        $item   = $db->setQuery($query)->loadObject();
        $viewer = $this->getViewer();

        // A member who hid themselves is still there for church leadership,
        // themselves and their household, as their household cards already are.
        // So is a child, whom nobody else sees.
        if (!$item || (((int) $item->display_in_directory !== 1 || (int) $item->is_child === 1) && !$viewer->seesAllOf($item))) {
            return false;
        }

        new DirectoryPrivacy($db)->apply([$item], $viewer);

        return $item;
    }

    /**
     * Who is looking: the current user.
     *
     * @return  DirectoryViewer
     *
     * @since   2.0.0
     */
    public function getViewer(): DirectoryViewer
    {
        return $this->viewer ??= DirectoryViewer::forUser($this->getCurrentUser(), $this->getDatabase());
    }

    /**
     * Resolve a viewer's own household id from their linked member row.
     *
     * @param   integer  $userId  The viewer's Joomla user id (0 for guests).
     *
     * @return  integer|null
     *
     * @since   2.0.0
     */
    public function viewerHouseholdId(int $userId): ?int
    {
        if ($userId <= 0) {
            return null;
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName('funitid'))
            ->from($db->quoteName('#__cwmconnect_details'))
            ->where($db->quoteName('user_id') . ' = :uid')
            ->bind(':uid', $userId, ParameterType::INTEGER);

        return (int) ($db->setQuery($query)->loadResult() ?? 0) ?: null;
    }

    /**
     * Members sharing the target's household (excluding the target). Hidden /
     * child rows are included by name only when the viewer is in the same
     * household; otherwise they're filtered out and counted separately.
     *
     * @param   integer  $funitId        The household id.
     * @param   integer  $excludeId      The target member id to omit.
     * @param   boolean  $sameHousehold  Whether the viewer shares the household.
     *
     * @return  list<object>
     *
     * @since   2.0.0
     */
    public function getHouseholdMembers(int $funitId, int $excludeId, bool $sameHousehold): array
    {
        if ($funitId <= 0) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select([
                $db->quoteName('a.id'),
                $db->quoteName('a.name'),
                $db->quoteName('a.fname'),
                $db->quoteName('a.surname'),
                $db->quoteName('a.alias'),
                $db->quoteName('a.image'),
                $db->quoteName('a.display_in_directory'),
                $db->quoteName('a.is_child'),
                $db->quoteName('a.funitid'),
                $db->quoteName('a.hidden_fields'),
            ])
            ->from($db->quoteName('#__cwmconnect_details', 'a'))
            ->join('LEFT', $db->quoteName('#__categories', 'c') . ' ON c.id = a.catid')
            ->where($db->quoteName('a.funitid') . ' = :fid')
            ->where($db->quoteName('a.published') . ' = 1')
            ->where($db->quoteName('a.id') . ' <> :exclude')
            ->bind(':fid', $funitId, ParameterType::INTEGER)
            ->bind(':exclude', $excludeId, ParameterType::INTEGER)
            ->order($db->quoteName('a.surname') . ' ASC, ' . $db->quoteName('a.name') . ' ASC');

        RenderHelper::restrictToLevels($query, RenderHelper::viewLevels($this->getCurrentUser()), true);

        if (!$sameHousehold) {
            $query->where($db->quoteName('a.display_in_directory') . ' = 1')
                ->where($db->quoteName('a.is_child') . ' = 0');
        }

        $members = $db->setQuery($query)->loadObjectList() ?: [];

        new DirectoryPrivacy($db)->apply($members, $this->getViewer());

        return $members;
    }

    /**
     * Count household members an out-of-household viewer may not see by name
     * (children + hidden rows), for the "…and N others" aggregate.
     *
     * @param   integer  $funitId    The household id.
     * @param   integer  $excludeId  The target member id to omit.
     *
     * @return  integer
     *
     * @since   2.0.0
     */
    public function getHiddenHouseholdCount(int $funitId, int $excludeId): int
    {
        if ($funitId <= 0) {
            return 0;
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__cwmconnect_details', 'a'))
            ->join('LEFT', $db->quoteName('#__categories', 'c') . ' ON c.id = a.catid')
            ->where($db->quoteName('a.funitid') . ' = :fid')
            ->where($db->quoteName('a.published') . ' = 1')
            ->where($db->quoteName('a.id') . ' <> :exclude')
            ->where('(' . $db->quoteName('a.display_in_directory') . ' = 0 OR ' . $db->quoteName('a.is_child') . ' = 1)')
            ->bind(':fid', $funitId, ParameterType::INTEGER)
            ->bind(':exclude', $excludeId, ParameterType::INTEGER);

        // Someone the viewer's levels don't reach is not counted either.
        RenderHelper::restrictToLevels($query, RenderHelper::viewLevels($this->getCurrentUser()), true);

        return (int) $db->setQuery($query)->loadResult();
    }

    /**
     * The member's custom fields that have a value, rendered for the page.
     *
     * Core's field list keeps to the viewer's access levels, so a field set to
     * a level the viewer lacks is left out. A member who hid their other
     * details from this viewer shows none; leadership, who see everything,
     * are never shown a member as hidden.
     *
     * @param   object  $item  The member, after DirectoryPrivacy has applied their choices.
     *
     * @return  list<object>  Fields, each with its `label` and rendered `value`.
     *
     * @since   2.2.0
     */
    public function getExtraFields(object $item): array
    {
        if (\in_array('extras', (array) ($item->hidden_details ?? []), true)) {
            return [];
        }

        return array_values(array_filter(
            FieldsHelper::getFields('com_cwmconnect.member', $item, true),
            static fn(object $field): bool => trim(strip_tags((string) ($field->value ?? ''))) !== '',
        ));
    }
}
