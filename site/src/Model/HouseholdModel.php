<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryPrivacy;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryViewer;
use CWM\Component\Cwmconnect\Site\Helper\HouseholdOrder;
use CWM\Component\Cwmconnect\Site\Helper\HouseholdVisibility;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\Database\ParameterType;

/**
 * One household and its people, as the viewer may see them.
 *
 * It follows the profile page's rules: people who hid their entry and children
 * show only to their own household and to leadership; everyone else's choices
 * are applied by DirectoryPrivacy before anything is shown or sorted. The
 * household isn't shown at all to a viewer who may see none of its adults.
 *
 * @since  __DEPLOY_VERSION__
 */
class HouseholdModel extends BaseDatabaseModel
{
    /**
     * Who is looking, worked out once.
     *
     * @var    DirectoryViewer|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DirectoryViewer $viewer = null;

    /**
     * Take the household's id from the request.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[\Override]
    protected function populateState(): void
    {
        $this->setState('household.id', Factory::getApplication()->getInput()->getInt('id'));
    }

    /**
     * Who is looking: the current user.
     *
     * @return  DirectoryViewer
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getViewer(): DirectoryViewer
    {
        return $this->viewer ??= DirectoryViewer::forUser($this->getCurrentUser(), $this->getDatabase());
    }

    /**
     * The household, its people in household order, and how many of them the
     * viewer may not see; false when it doesn't exist or the viewer may see
     * none of its adults.
     *
     * @return  object|false  With `household`, `members`, `hiddenCount` and `scope`.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getItem(): object|false
    {
        $id = (int) $this->getState('household.id');

        if ($id <= 0) {
            return false;
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'name', 'image', 'pc_primary_contact_id']))
            ->from($db->quoteName('#__cwmconnect_familyunit'))
            ->where($db->quoteName('id') . ' = :id')
            ->where($db->quoteName('published') . ' = 1')
            ->bind(':id', $id, ParameterType::INTEGER);

        $household = $db->setQuery($query)->loadObject();

        if (!$household) {
            return false;
        }

        $viewer = $this->getViewer();
        $scope  = $viewer->seesAll
            ? HouseholdVisibility::SAME_HOUSEHOLD
            : HouseholdVisibility::scope($this->viewerHouseholdId(), $id);
        $same    = $scope === HouseholdVisibility::SAME_HOUSEHOLD;
        $members = $this->members($id, $same);

        if (array_filter($members, static fn(object $m): bool => (int) $m->is_child === 0) === []) {
            return false;
        }

        new DirectoryPrivacy($db)->apply($members, $viewer);

        $primary = $household->pc_primary_contact_id !== null ? (int) $household->pc_primary_contact_id : null;
        $hidden  = $same ? [] : new DirectoryPrivacy($db)->hiddenHouseholdPhotos([$id], $viewer);

        return (object) [
            'household'   => $household,
            'members'     => HouseholdOrder::sort($members, $primary),
            'hiddenCount' => $same ? 0 : $this->hiddenCount($id),
            'scope'       => $scope,
            'showPhoto'   => trim((string) ($household->image ?? '')) !== '' && !\in_array($id, $hidden, true),
        ];
    }

    /**
     * The household's people the viewer may see listed.
     *
     * @param   int   $householdId  The household.
     * @param   bool  $same         Whether the viewer sees it as its own members do.
     *
     * @return  list<object>
     *
     * @since   __DEPLOY_VERSION__
     */
    private function members(int $householdId, bool $same): array
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName([
                'id', 'name', 'image', 'email_to', 'telephone', 'fax', 'mobile', 'address', 'suburb', 'state', 'postcode',
                'country', 'lat', 'lng', 'birthdate', 'anniversary', 'display_in_directory', 'is_child', 'funitid',
                'hidden_fields', 'pc_person_id',
            ]))
            ->from($db->quoteName('#__cwmconnect_details'))
            ->where($db->quoteName('funitid') . ' = :fid')
            ->where($db->quoteName('published') . ' = 1')
            ->bind(':fid', $householdId, ParameterType::INTEGER);

        if (!$same) {
            $query->where($db->quoteName('display_in_directory') . ' = 1')
                ->where($db->quoteName('is_child') . ' = 0');
        }

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * How many of the household's people a viewer from outside it may not see:
     * children and those who hid their entry.
     *
     * @param   int  $householdId  The household.
     *
     * @return  int
     *
     * @since   __DEPLOY_VERSION__
     */
    private function hiddenCount(int $householdId): int
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__cwmconnect_details'))
            ->where($db->quoteName('funitid') . ' = :fid')
            ->where($db->quoteName('published') . ' = 1')
            ->where('(' . $db->quoteName('display_in_directory') . ' = 0 OR ' . $db->quoteName('is_child') . ' = 1)')
            ->bind(':fid', $householdId, ParameterType::INTEGER);

        return (int) $db->setQuery($query)->loadResult();
    }

    /**
     * The viewer's own household, from the member they are linked to.
     *
     * @return  int|null
     *
     * @since   __DEPLOY_VERSION__
     */
    private function viewerHouseholdId(): ?int
    {
        $userId = (int) ($this->getCurrentUser()->id ?? 0);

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
}
