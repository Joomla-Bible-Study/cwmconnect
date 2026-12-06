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

use CWM\Component\Cwmconnect\Administrator\Helper\ActionLog;
use CWM\Component\Cwmconnect\Administrator\Service\Requests\DirectoryRequests;
use CWM\Component\Cwmconnect\Administrator\Service\Requests\RequestNotices;
use CWM\Component\Cwmconnect\Administrator\Service\Requests\RequestRefused;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseInterface;

/**
 * Approves or declines a directory request, logs the decision and tells the
 * person who asked.
 *
 * @since  __DEPLOY_VERSION__
 */
class RequestController extends BaseController
{
    /**
     * Apply the request: hide what it asks, or link the account.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function approve(): void
    {
        $this->decide(true);
    }

    /**
     * Decline the request. Nothing else changes.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function decline(): void
    {
        $this->decide(false);
    }

    /**
     * @param   bool  $approve  Approve, or decline.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function decide(bool $approve): void
    {
        $this->checkToken();

        $reviewer = $this->app->getIdentity();

        // Deciding changes a member's entry, or who it belongs to.
        if (!$reviewer || !$reviewer->authorise('core.edit', 'com_cwmconnect')) {
            throw new NotAllowed(Text::_('JLIB_APPLICATION_ERROR_EDIT_NOT_PERMITTED'), 403);
        }

        $id       = $this->input->getInt('id', 0);
        $db       = Factory::getContainer()->get(DatabaseInterface::class);
        $requests = new DirectoryRequests($db);
        $note     = $this->input->getString('review_note', '');

        try {
            $request = $approve
                ? $requests->approve($id, (int) $reviewer->id, $note)
                : $requests->decline($id, (int) $reviewer->id, $note);
        } catch (RequestRefused $e) {
            $this->setRedirect(Route::_('index.php?option=com_cwmconnect&view=request&id=' . $id, false), Text::_($e->getMessage()), 'warning');

            return;
        }

        $member = (string) ($requests->entry((int) $request->member_id)->name ?? '');

        ActionLog::add(
            $approve ? 'COM_CWMCONNECT_ACTIONLOG_REQUEST_APPROVED' : 'COM_CWMCONNECT_ACTIONLOG_REQUEST_DECLINED',
            ['id' => $id, 'title' => $member, 'itemlink' => 'index.php?option=com_cwmconnect&view=request&id=' . $id],
            'com_cwmconnect.request',
        );

        $requester = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById((int) $request->user_id);
        $told      = new RequestNotices($db)->decided($request, $member, $requester);
        $message   = Text::_($approve ? 'COM_CWMCONNECT_REQUEST_APPROVED' : 'COM_CWMCONNECT_REQUEST_DECLINED');

        $this->setRedirect(
            Route::_('index.php?option=com_cwmconnect&view=requests', false),
            $told ? $message : $message . ' ' . Text::_('COM_CWMCONNECT_REQUEST_NOT_EMAILED'),
        );
    }
}
