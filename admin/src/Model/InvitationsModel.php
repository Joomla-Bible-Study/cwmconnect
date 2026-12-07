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

use CWM\Component\Cwmconnect\Administrator\Service\Invitations\Invitations;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\Database\QueryInterface;

/**
 * The members who can be invited, with their invitation if one was sent.
 * By default only those not invited yet, so selecting them all never sends
 * again to someone still deciding.
 *
 * @since  __DEPLOY_VERSION__
 */
class InvitationsModel extends ListModel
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
                'status',
                'name', 'd.name',
                'sent', 'i.created',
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
    protected function populateState($ordering = 'd.name', $direction = 'asc'): void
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
        $now   = Factory::getDate()->toSql();
        $query = $db->createQuery()
            ->select($db->quoteName(['d.id', 'd.name', 'd.email_to']))
            ->select($db->quoteName(['i.created', 'i.expires'], ['sent', 'expires']))
            ->select('(SELECT COUNT(*) FROM ' . $db->quoteName('#__users', 'u')
                . ' WHERE LOWER(' . $db->quoteName('u.email') . ') = LOWER(TRIM(' . $db->quoteName('d.email_to') . '))) AS '
                . $db->quoteName('has_account'))
            ->from($db->quoteName('#__cwmconnect_details', 'd'))
            ->join(
                'LEFT',
                $db->quoteName('#__cwmconnect_invitations', 'i'),
                $db->quoteName('i.member_id') . ' = ' . $db->quoteName('d.id') . ' AND ' . $db->quoteName('i.accepted') . ' IS NULL',
            )
            ->where(new Invitations($db)->eligibleWhere('d'));

        // Until the filter is changed, the list shows who hasn't been invited.
        switch ((string) $this->getState('filter.status', 'none')) {
            case 'none':
                $query->where($db->quoteName('i.id') . ' IS NULL');
                break;

            case 'waiting':
                $query->where($db->quoteName('i.expires') . ' > :now')
                    ->bind(':now', $now);
                break;

            case 'expired':
                $query->where($db->quoteName('i.expires') . ' <= :now')
                    ->bind(':now', $now);
                break;
        }

        $search = trim((string) $this->getState('filter.search'));

        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where('(' . $db->quoteName('d.name') . ' LIKE :search1 OR ' . $db->quoteName('d.email_to') . ' LIKE :search2)')
                ->bind([':search1', ':search2'], $like);
        }

        $query->order($db->escape($this->getState('list.ordering', 'd.name') . ' ' . $this->getState('list.direction', 'asc')));

        return $query;
    }
}
