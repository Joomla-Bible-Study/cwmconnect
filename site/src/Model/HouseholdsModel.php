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
use CWM\Component\Cwmconnect\Site\Helper\RenderHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\Database\QueryInterface;

/**
 * Phase G: paginated household list. Each row is a `#__cwmconnect_familyunit`
 * with a count of the members the viewer finds by following it to the members
 * list: published adults who show themselves in the directory, and, for church
 * leadership, those who hid themselves too. A household with none of them, such
 * as one whose every member is hidden or gone, isn't listed at all, so its name
 * isn't shown either.
 *
 * @since  2.0.0
 */
class HouseholdsModel extends ListModel
{
    /**
     * Who the list is for, worked out once.
     *
     * @since  2.0.0
     */
    private ?DirectoryViewer $viewer = null;

    public function __construct($config = [])
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = [
                'id', 'a.id',
                'name', 'a.name',
                'member_count',
            ];
        }

        parent::__construct($config);
    }

    protected function populateState($ordering = 'a.name', $direction = 'asc'): void
    {
        $app = Factory::getApplication();
        $this->setState('filter.search', $app->getUserStateFromRequest($this->context . '.filter.search', 'filter_search', '', 'string'));

        parent::populateState($ordering, $direction);
    }

    protected function getStoreId($id = ''): string
    {
        return parent::getStoreId($id . ':' . $this->getState('filter.search'));
    }

    protected function getListQuery(): QueryInterface
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery();

        // The members MembersModel lists for this viewer: children never, and
        // members who hid themselves only for church leadership.
        // A member's own access level, and their category's, count as well.
        $levels = implode(',', $query->bindArray(RenderHelper::viewLevels($this->getCurrentUser())));
        $listed = ' FROM ' . $db->quoteName('#__cwmconnect_details', 'm')
            . ' LEFT JOIN ' . $db->quoteName('#__categories', 'mc') . ' ON mc.id = m.catid'
            . ' WHERE ' . $db->quoteName('m.funitid') . ' = ' . $db->quoteName('a.id')
            . ' AND ' . $db->quoteName('m.published') . ' = 1'
            . ' AND ' . $db->quoteName('m.is_child') . ' = 0'
            . ' AND (m.access = 0 OR m.access IN (' . $levels . '))'
            . ' AND (m.catid = 0 OR (mc.published = 1 AND mc.access IN (' . $levels . ')))'
            . ($this->getViewer()->seesAll
                ? '' : ' AND ' . $db->quoteName('m.display_in_directory') . ' = 1');

        $query->select([
            $db->quoteName('a.id'),
            $db->quoteName('a.name'),
            $db->quoteName('a.alias'),
            $db->quoteName('a.description'),
            $db->quoteName('a.image'),
        ])
        ->select('(SELECT COUNT(*)' . $listed . ') AS ' . $db->quoteName('visible_count'))
        ->from($db->quoteName('#__cwmconnect_familyunit', 'a'))
        ->where($db->quoteName('a.published') . ' = 1')
        ->where('EXISTS (SELECT 1' . $listed . ')');

        $search = (string) $this->getState('filter.search');

        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $query->where($db->quoteName('a.name') . ' LIKE :search')
                ->bind(':search', $like);
        }

        $orderCol  = $this->state->get('list.ordering', 'a.name');
        $orderDirn = $this->state->get('list.direction', 'asc');

        $query->order($db->escape($orderCol . ' ' . $orderDirn));

        return $query;
    }

    /**
     * The households on the list. A household photo shows everyone in it, so
     * it is left out when any of them hides their own photo, except for church
     * leadership and the household itself.
     *
     * @return  array<int, object>|false
     *
     * @since   2.0.0
     */
    #[\Override]
    public function getItems(): array|false
    {
        $store = $this->getStoreId();

        if (isset($this->cache[$store])) {
            return $this->cache[$store];
        }

        $items = parent::getItems();

        if ($items) {
            $db     = $this->getDatabase();
            $hidden = new DirectoryPrivacy($db)->hiddenHouseholdPhotos(
                array_map(static fn(object $item): int => (int) $item->id, $items),
                $this->getViewer(),
            );

            foreach ($items as $item) {
                if (\in_array((int) $item->id, $hidden, true)) {
                    $item->image = '';
                }
            }
        }

        return $this->cache[$store] = $items;
    }

    /**
     * Who the list is for.
     *
     * @return  DirectoryViewer
     *
     * @since   2.0.0
     */
    private function getViewer(): DirectoryViewer
    {
        return $this->viewer ??= DirectoryViewer::forUser($this->getCurrentUser(), $this->getDatabase());
    }
}
