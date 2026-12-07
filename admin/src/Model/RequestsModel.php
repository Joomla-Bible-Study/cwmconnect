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

use CWM\Component\Cwmconnect\Administrator\Service\Requests\DirectoryRequests;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\Database\QueryInterface;

/**
 * Directory requests, waiting ones first by default.
 *
 * @since  __DEPLOY_VERSION__
 */
class RequestsModel extends ListModel
{
    /**
     * @param   array<string, mixed>      $config   Model configuration.
     * @param   MVCFactoryInterface|null  $factory  The MVC factory.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct($config = [], ?MVCFactoryInterface $factory = null)
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = [
                'id', 'a.id',
                'created', 'a.created',
                'type', 'a.type',
                'status', 'a.status',
                'member_name', 'm.name',
                'requester_name', 'u.name',
            ];
        }

        parent::__construct($config, $factory);
    }

    /**
     * @param   string  $ordering   Default column to order by.
     * @param   string  $direction  Default direction.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[\Override]
    protected function populateState($ordering = 'a.created', $direction = 'desc'): void
    {
        parent::populateState($ordering, $direction);
    }

    /**
     * @param   string  $id  A prefix for the store id.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    #[\Override]
    protected function getStoreId($id = ''): string
    {
        $id .= ':' . $this->getState('filter.search');
        $id .= ':' . $this->getState('filter.status');
        $id .= ':' . $this->getState('filter.type');

        return parent::getStoreId($id);
    }

    /**
     * @return  QueryInterface
     *
     * @since   __DEPLOY_VERSION__
     */
    #[\Override]
    protected function getListQuery(): QueryInterface
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName(['a.id', 'a.member_id', 'a.user_id', 'a.type', 'a.hide_entry', 'a.hidden_fields', 'a.status', 'a.created', 'a.reviewed_at']))
            ->select($db->quoteName('m.name', 'member_name'))
            ->select($db->quoteName('u.name', 'requester_name'))
            ->select($db->quoteName('u.email', 'requester_email'))
            ->from($db->quoteName('#__cwmconnect_requests', 'a'))
            ->join('LEFT', $db->quoteName('#__cwmconnect_details', 'm'), $db->quoteName('m.id') . ' = ' . $db->quoteName('a.member_id'))
            ->join('LEFT', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('a.user_id'));

        // Until the filter is changed, the list shows what is waiting.
        $status = (string) $this->getState('filter.status', DirectoryRequests::PENDING);

        if (\in_array($status, [DirectoryRequests::PENDING, DirectoryRequests::APPROVED, DirectoryRequests::DECLINED], true)) {
            $query->where($db->quoteName('a.status') . ' = :status')
                ->bind(':status', $status);
        }

        $type = (string) $this->getState('filter.type');

        if (\in_array($type, [DirectoryRequests::TYPE_HIDE, DirectoryRequests::TYPE_LINK], true)) {
            $query->where($db->quoteName('a.type') . ' = :type')
                ->bind(':type', $type);
        }

        $search = trim((string) $this->getState('filter.search'));

        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where('(' . $db->quoteName('m.name') . ' LIKE :search1 OR ' . $db->quoteName('u.name') . ' LIKE :search2 OR '
                . $db->quoteName('u.email') . ' LIKE :search3)')
                ->bind([':search1', ':search2', ':search3'], $like);
        }

        $query->order($db->escape($this->getState('list.ordering', 'a.created') . ' ' . $this->getState('list.direction', 'desc')));

        return $query;
    }
}
