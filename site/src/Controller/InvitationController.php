<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Controller;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Helper\ActionLog;
use CWM\Component\Cwmconnect\Administrator\Service\Invitations\Invitations;
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\DatabaseMemberPairing;
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\MemberGroupSync;
use CWM\Component\Cwmconnect\Site\Model\InvitationModel;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseInterface;

/**
 * Accepts an invitation: links the signed-in account to the invited entry, or
 * makes an account for a visitor and links that.
 *
 * Everything the invitation page checked is checked again here, because the
 * entry may have changed since the page was opened, and the invitation is
 * marked used before anything is linked, so a second submit can't link twice.
 * Whatever stops it, the invitation page says so.
 *
 * @since  2.0.0
 */
class InvitationController extends BaseController
{
    /**
     * @return  void
     *
     * @since   2.0.0
     */
    public function accept(): void
    {
        $this->checkToken();

        $token       = $this->input->getCmd('token', '');
        $db          = Factory::getContainer()->get(DatabaseInterface::class);
        $invitations = new Invitations($db);
        $opened      = $invitations->open($token);

        $this->setRedirect(Route::_('index.php?option=com_cwmconnect&view=invitation&token=' . $token, false));

        if ($opened['refusal'] !== '') {
            return;
        }

        $invitation = $opened['invitation'];
        $pairing    = new DatabaseMemberPairing($db, MemberGroupSync::configured($db));
        $user       = $this->app->getIdentity();

        if ($user !== null && (int) $user->id > 0) {
            if ($invitations->entryOf((int) $user->id) > 0) {
                return;
            }

            if (!$this->link($invitations, $pairing, $invitation, (int) $user->id)) {
                return;
            }

            // Only an address the account uses counts as proven for it.
            if (strcasecmp(trim((string) $user->email), trim((string) $invitation->email)) === 0) {
                $pairing->recordVerifiedEmail((int) $user->id, trim((string) $user->email), 'invitation');
            }

            // Linking added the member group: the session's copy of the account
            // must have it too, or the directory turns them away until they
            // sign in again.
            $fresh = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById((int) $user->id);
            $this->app->getSession()->set('user', $fresh);
            $this->app->loadIdentity($fresh);

            $this->welcome($invitation);

            return;
        }

        // Someone who has an account signs in to it first; the page says so.
        if ($invitations->accountWith((string) $invitation->email) > 0) {
            return;
        }

        $this->createAccount($invitations, $pairing, $invitation);
    }

    /**
     * Make an account for a visitor, link it, then sign them in to it.
     *
     * @param   Invitations            $invitations  The invitations.
     * @param   DatabaseMemberPairing  $pairing      Links accounts to entries.
     * @param   object                 $invitation   The invitation, from {@see Invitations::open()}.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function createAccount(Invitations $invitations, DatabaseMemberPairing $pairing, object $invitation): void
    {
        /** @var InvitationModel $model */
        $model = $this->getModel('Invitation', 'Site', ['ignore_request' => true]);
        $form  = $model->getForm([], false);
        $data  = (array) $this->input->post->get('jform', [], 'array');
        $valid = $form instanceof Form ? $model->validate($form, $data) : false;

        // Never kept in the session, whether the form is refused or not.
        unset($data['password1'], $data['password2']);

        if ($valid === false) {
            foreach ($model->getErrors() as $error) {
                $this->app->enqueueMessage($error instanceof \Throwable ? $error->getMessage() : (string) $error, 'warning');
            }

            $this->app->setUserState(InvitationModel::STATE, $data);

            return;
        }

        // The invitation is the administrators' approval, and following its
        // link proved the address, so the account is active at once, in the
        // group the site gives new accounts.
        $account = new User();
        $fields  = [
            'name'      => (string) $valid['name'],
            'username'  => (string) $valid['username'],
            'email'     => trim((string) $invitation->email),
            'password'  => (string) $valid['password1'],
            'password2' => (string) $valid['password2'],
            'groups'    => [(int) ComponentHelper::getParams('com_users')->get('new_usertype', 2)],
            'block'     => 0,
        ];
        $bound = $account->bind($fields);

        if (!$bound || !$account->save()) {
            $this->app->enqueueMessage(Text::sprintf('COM_CWMCONNECT_INVITATION_ACCOUNT_FAILED', (string) $account->getError()), 'warning');
            $this->app->setUserState(InvitationModel::STATE, $data);

            return;
        }

        $this->app->setUserState(InvitationModel::STATE, null);
        $userId = (int) $account->id;

        if (!$this->link($invitations, $pairing, $invitation, $userId)) {
            return;
        }

        $pairing->recordVerifiedEmail($userId, trim((string) $invitation->email), 'invitation');

        // Signed in only now, so the session's account already has the member group.
        $signedIn = $this->app->login(
            ['username' => (string) $valid['username'], 'password' => (string) $valid['password1']],
            ['remember' => false, 'silent' => true],
        );

        if ($signedIn !== true) {
            $this->setRedirect(Route::_('index.php?option=com_users&view=login', false), Text::_('COM_CWMCONNECT_INVITATION_SIGN_IN_NOW'));

            return;
        }

        $this->welcome($invitation);
    }

    /**
     * Mark the invitation used, then link the account to its entry.
     *
     * @param   Invitations            $invitations  The invitations.
     * @param   DatabaseMemberPairing  $pairing      Links accounts to entries.
     * @param   object                 $invitation   The invitation.
     * @param   int                    $userId       The account.
     *
     * @return  bool  False when it was used meanwhile, or the entry was linked meanwhile.
     *
     * @since   2.0.0
     */
    private function link(Invitations $invitations, DatabaseMemberPairing $pairing, object $invitation, int $userId): bool
    {
        if (!$invitations->markAccepted((int) $invitation->id, $userId)) {
            return false;
        }

        if (!$pairing->pairMemberToUser((int) $invitation->member_id, $userId)) {
            $this->setMessage(Text::_('COM_CWMCONNECT_INVITATION_LINK_FAILED'), 'error');

            return false;
        }

        return true;
    }

    /**
     * Log the acceptance and take them to their entry.
     *
     * @param   object  $invitation  The invitation.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function welcome(object $invitation): void
    {
        ActionLog::add('COM_CWMCONNECT_ACTIONLOG_INVITATION_ACCEPTED', [
            'id'       => (int) $invitation->member_id,
            'title'    => (string) $invitation->name,
            'itemlink' => 'index.php?option=com_cwmconnect&task=member.edit&id=' . (int) $invitation->member_id,
        ], 'com_cwmconnect.invitation');

        $this->setRedirect(Route::_('index.php?option=com_cwmconnect&view=myprofile', false), Text::_('COM_CWMCONNECT_INVITATION_WELCOME'));
    }
}
