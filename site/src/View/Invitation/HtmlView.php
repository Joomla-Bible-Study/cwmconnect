<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\View\Invitation;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\Invitations\Invitations;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

/**
 * The page an invitation's link opens. Opening it changes nothing, so a mail
 * scanner following the link leaves it working; only its form accepts.
 *
 * What it shows depends on who opens it:
 *  - `refused`: the link is unknown, used, replaced or expired, or the entry
 *    changed since. Nothing about the entry is shown.
 *  - `create`: a visitor with no account makes one.
 *  - `signin`: an account already has the address, so its owner signs in.
 *  - `link`: a signed-in account is linked with one click.
 *  - `has-entry`: the signed-in account already has an entry.
 *
 * @since  __DEPLOY_VERSION__
 */
class HtmlView extends BaseHtmlView
{
    /**
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public string $token = '';

    /**
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public string $mode = 'refused';

    /**
     * The invitation with its entry, once its link is known to work.
     *
     * @var    object|null
     * @since  __DEPLOY_VERSION__
     */
    public ?object $invitation = null;

    /**
     * @var    Form|null
     * @since  __DEPLOY_VERSION__
     */
    public ?Form $form = null;

    /**
     * The signed-in account, as shown before linking it.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public string $account = '';

    /**
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public string $loginUrl = '';

    /**
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public string $resetUrl = '';

    /**
     * @param   string|null  $tpl  The template name.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[\Override]
    public function display($tpl = null): void
    {
        $app         = Factory::getApplication();
        $invitations = new Invitations(Factory::getContainer()->get(DatabaseInterface::class));
        $this->token = $app->getInput()->getCmd('token', '');
        $opened      = $invitations->open($this->token);
        $document    = $this->getDocument();

        $document->setTitle(Text::_('COM_CWMCONNECT_INVITATION_TITLE'));
        $document->setMetaData('robots', 'noindex, nofollow');

        if ($opened['refusal'] === '') {
            $this->invitation = $opened['invitation'];
            $user             = $app->getIdentity();

            if ($user !== null && (int) $user->id > 0) {
                $this->mode    = $invitations->entryOf((int) $user->id) > 0 ? 'has-entry' : 'link';
                $this->account = $user->name . ' (' . $user->username . ')';
            } elseif ($invitations->accountWith((string) $this->invitation->email) > 0) {
                $this->mode     = 'signin';
                $this->loginUrl = Route::_('index.php?option=com_users&view=login&return=' . base64_encode(Uri::getInstance()->toString()));
                $this->resetUrl = Route::_('index.php?option=com_users&view=reset');
            } else {
                $this->mode = 'create';
                $this->form = $this->getModel()->getForm() ?: null;

                if ($this->form !== null && (string) $this->form->getValue('name') === '') {
                    $this->form->setValue('name', null, (string) $this->invitation->name);
                }

                $document->getWebAssetManager()->useScript('keepalive')->useScript('form.validate');
            }
        }

        parent::display($tpl);
    }
}
