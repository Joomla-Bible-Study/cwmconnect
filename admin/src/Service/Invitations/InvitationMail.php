<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Invitations;

use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Mail\MailTemplate;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The invitation email, from the `com_cwmconnect.invitation` mail template,
 * editable under System > Mail Templates.
 *
 * @since  2.0.0
 */
final class InvitationMail
{
    /**
     * Email an invitation. A failure is reported, never thrown, so the
     * invitation isn't kept and can simply be sent again.
     *
     * @param   object  $member   The entry: `name` and `email_to`.
     * @param   string  $token    The token for its link.
     * @param   Date    $expires  When the link stops working.
     *
     * @return  bool  Whether the email went out.
     *
     * @since   2.0.0
     */
    public function send(object $member, string $token, Date $expires): bool
    {
        try {
            $app = Factory::getApplication();
            $app->getLanguage()->load('com_cwmconnect', JPATH_ADMINISTRATOR);

            $mailer = new MailTemplate('com_cwmconnect.invitation', $app->getLanguage()->getTag());
            $mailer->addRecipient((string) $member->email_to, (string) $member->name);
            $mailer->addUnsafeTags(['name']);
            $mailer->addTemplateData([
                'sitename' => (string) $app->get('sitename'),
                'name'     => (string) $member->name,
                'link'     => Route::link('site', 'index.php?option=com_cwmconnect&view=invitation&token=' . $token, false, Route::TLS_IGNORE, true),
                'expires'  => HTMLHelper::date($expires->toSql(), Text::_('DATE_FORMAT_LC3')),
            ]);

            return $mailer->send();
        } catch (\Throwable) {
            return false;
        }
    }
}
