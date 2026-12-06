<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Controller;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\Requests\DirectoryRequests;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\Database\DatabaseInterface;
use Joomla\Utilities\ArrayHelper;

/**
 * The directory request list's own tasks.
 *
 * @since  __DEPLOY_VERSION__
 */
class RequestsController extends BaseController
{
    /**
     * Delete the selected requests, decided or not; they hold what people
     * wrote about members, so they needn't be kept.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function delete(): void
    {
        $this->checkToken();

        if (!$this->app->getIdentity()?->authorise('core.delete', 'com_cwmconnect')) {
            throw new NotAllowed(Text::_('JLIB_APPLICATION_ERROR_DELETE_NOT_PERMITTED'), 403);
        }

        $ids = (array) $this->input->get('cid', [], 'array');
        ArrayHelper::toInteger($ids);

        $count = new DirectoryRequests(Factory::getContainer()->get(DatabaseInterface::class))->delete($ids);

        $this->setRedirect(
            Route::_('index.php?option=com_cwmconnect&view=requests', false),
            $ids === [] ? Text::_('JGLOBAL_NO_ITEM_SELECTED') : Text::plural('COM_CWMCONNECT_REQUESTS_N_ITEMS_DELETED', $count),
        );
    }
}
