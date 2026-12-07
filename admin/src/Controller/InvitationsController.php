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
use CWM\Component\Cwmconnect\Administrator\Service\Invitations\InvitationMail;
use CWM\Component\Cwmconnect\Administrator\Service\Invitations\Invitations;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\Database\DatabaseInterface;
use Joomla\Utilities\ArrayHelper;

/**
 * Sends invitations from Directory Invitations.
 *
 * @since  __DEPLOY_VERSION__
 */
class InvitationsController extends BaseController
{
    /**
     * Email an invitation to each selected member who can still be invited,
     * up to {@see Invitations::PER_SEND} at a time. An invitation is kept only
     * once its email went out, and replaces any earlier one to the entry.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function send(): void
    {
        $this->checkToken();

        $identity = $this->app->getIdentity();

        if (!$identity?->authorise('core.edit', 'com_cwmconnect')) {
            throw new NotAllowed(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 403);
        }

        $ids = (array) $this->input->get('cid', [], 'array');
        ArrayHelper::toInteger($ids);

        $this->setRedirect(Route::_('index.php?option=com_cwmconnect&view=invitations', false));

        if ($ids === []) {
            $this->setMessage(Text::_('JGLOBAL_NO_ITEM_SELECTED'), 'warning');

            return;
        }

        $invitations = new Invitations(Factory::getContainer()->get(DatabaseInterface::class));
        $mail        = new InvitationMail();
        $eligible    = $invitations->eligible($ids);
        $now         = \array_slice($eligible, 0, Invitations::PER_SEND);
        $sent        = 0;
        $failed      = 0;

        foreach ($now as $member) {
            $token   = Invitations::newToken();
            $expires = Invitations::expiry();

            if (!$mail->send($member, $token, $expires)) {
                $failed++;

                continue;
            }

            $invitations->store((int) $member->id, (string) $member->email_to, $token, (int) $identity->id, $expires);
            $sent++;

            ActionLog::add('COM_CWMCONNECT_ACTIONLOG_INVITATION_SENT', [
                'id'       => (int) $member->id,
                'title'    => (string) $member->name,
                'itemlink' => 'index.php?option=com_cwmconnect&task=member.edit&id=' . (int) $member->id,
            ], 'com_cwmconnect.invitation');
        }

        $this->app->enqueueMessage(Text::plural('COM_CWMCONNECT_INVITATIONS_N_SENT', $sent), $sent > 0 ? 'success' : 'info');

        if ($failed > 0) {
            $this->app->enqueueMessage(Text::plural('COM_CWMCONNECT_INVITATIONS_N_NOT_SENT', $failed), 'warning');
        }

        if (\count(array_unique($ids)) > \count($eligible)) {
            $this->app->enqueueMessage(Text::plural('COM_CWMCONNECT_INVITATIONS_N_NOT_ELIGIBLE', \count(array_unique($ids)) - \count($eligible)), 'notice');
        }

        if (\count($eligible) > \count($now)) {
            $this->app->enqueueMessage(Text::plural('COM_CWMCONNECT_INVITATIONS_N_LEFT', \count($eligible) - \count($now)), 'notice');
        }
    }
}
