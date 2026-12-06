<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Controller;

use CWM\Component\Cwmconnect\Administrator\Helper\ActionLog;
use CWM\Component\Cwmconnect\Administrator\Service\Requests\DirectoryRequests;
use CWM\Component\Cwmconnect\Administrator\Service\Requests\RequestNotices;
use CWM\Component\Cwmconnect\Administrator\Service\Requests\RequestRefused;
use CWM\Component\Cwmconnect\Site\Model\ProfileModel;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\Database\DatabaseInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Directory requests from the profile page: someone signed in asks for an
 * entry no account is linked to to be hidden, or for their own account to be
 * linked to it. An administrator reviews each one before anything changes.
 *
 * @since  __DEPLOY_VERSION__
 */
class RequestController extends BaseController
{
    /**
     * Record a request, log it, tell the reviewers, and go back to the entry.
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    public function submit(): bool
    {
        $this->checkToken();

        $user = $this->app->getIdentity();
        $id   = $this->input->getInt('id', 0);
        $back = Route::_('index.php?option=com_cwmconnect&view=profile&id=' . $id, false);

        if ((int) ($user->id ?? 0) <= 0) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        // Only an entry this viewer may see can be asked about.
        /** @var ProfileModel $model */
        $model  = $this->getModel('Profile', 'Site', ['ignore_request' => true]);
        $member = $model->getItem($id);

        if ($member === false) {
            $this->app->enqueueMessage(Text::_('COM_CWMCONNECT_PROFILE_NOT_FOUND'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_cwmconnect&view=members', false));

            return false;
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);

        try {
            $request = new DirectoryRequests($db)->submit(
                $member,
                (int) $user->id,
                $model->getViewer()->memberIds !== [],
                $this->input->getCmd('type', ''),
                $this->input->get('details', [], 'array'),
                $this->input->getBool('hide_entry', false),
                $this->input->getString('message', ''),
            );
        } catch (RequestRefused $e) {
            $this->app->enqueueMessage(Text::_($e->getMessage()), 'warning');
            $this->setRedirect($back);

            return false;
        }

        ActionLog::add(
            $request->type === DirectoryRequests::TYPE_LINK ? 'COM_CWMCONNECT_ACTIONLOG_REQUEST_LINK' : 'COM_CWMCONNECT_ACTIONLOG_REQUEST_HIDE',
            [
                'id'       => (int) $request->id,
                'title'    => (string) $member->name,
                'itemlink' => 'index.php?option=com_cwmconnect&view=request&id=' . (int) $request->id,
            ],
            'com_cwmconnect.request',
        );

        new RequestNotices($db)->submitted(
            $request,
            $member,
            $user,
            (int) ComponentHelper::getParams('com_cwmconnect')->get('request_notify_group', 0),
        );

        $this->setRedirect($back, Text::_('COM_CWMCONNECT_REQUEST_SENT'));

        return true;
    }
}
