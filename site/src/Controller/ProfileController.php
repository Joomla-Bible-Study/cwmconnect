<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Controller;

use CWM\Component\Cwmconnect\Site\Model\ProfileModel;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Mail\MailerFactoryInterface;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\String\PunycodeHelper;
use Joomla\CMS\Uri\Uri;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Phase 0b: handles the "contact this member" enquiry submitted from the v2
 * profile page. Ported from the legacy MemberController (the no-op
 * `onValidateChurchDirectory` plugin hook is dropped; anti-spam lives in the
 * form's validation rules).
 *
 * @since  2.0.0
 */
class ProfileController extends BaseController
{
    /**
     * Enquiries one session may send in an hour: a speed bump, not an
     * account limit, because the count lives in the session and a new login
     * starts it again.
     *
     * @since  __DEPLOY_VERSION__
     */
    private const int RATE_LIMIT = 5;

    /**
     * Send an enquiry email to the member: token check → optional session gate
     * → form validation (anti-spam rules) → delivery → redirect to the profile.
     *
     * @return  boolean
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    public function submit(): bool
    {
        if (!Session::checkToken()) {
            throw new \Exception(Text::_('JINVALID_TOKEN_NOTICE'), 403);
        }

        $app    = Factory::getApplication();
        $params = ComponentHelper::getParams('com_cwmconnect');
        $id     = $app->getInput()->getInt('id', 0);
        $data   = $app->getInput()->post->get('jform', [], 'array');
        $sender = $app->getIdentity();

        // The enquiry task is not one of the wall's public tasks, so a guest
        // is turned away there; this holds when the wall is off as well.
        if ($sender === null || (int) $sender->id <= 0) {
            $app->enqueueMessage(Text::_('COM_CWMCONNECT_LOGIN_REQUIRED'), 'notice');
            $this->setRedirect(Route::_('index.php?option=com_users&view=login', false));

            return false;
        }

        // A sender is who the account says they are: the typed name and
        // address are ignored, so the enquiry can't carry another person's
        // identity, and a copy can only go to the sender's own inbox.
        $data['cwmconnect_name']  = (string) $sender->name;
        $data['cwmconnect_email'] = (string) $sender->email;

        $back = Route::_('index.php?option=com_cwmconnect&view=profile&id=' . $id, false);

        /** @var ProfileModel $model */
        $model  = $this->getModel('Profile', 'Site', ['ignore_request' => true]);
        $member = $model->getItem($id);

        if ($member === false) {
            $app->enqueueMessage(Text::_('COM_CWMCONNECT_PROFILE_NOT_FOUND'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_cwmconnect&view=members', false));

            return false;
        }

        // The same rule as the page: no form, no message. A hidden email is
        // blank here, so a member who hid theirs can't be written to this way.
        if (!$params->get('show_email_form', 0) || trim((string) ($member->email_to ?? '')) === '') {
            $app->enqueueMessage(Text::_('COM_CWMCONNECT_PROFILE_CONTACT_UNAVAILABLE'), 'warning');
            $this->setRedirect($back);

            return false;
        }

        if ($params->get('validate_session', 0) && $app->getSession()->getState() !== 'active') {
            $app->enqueueMessage(Text::_('COM_CWMCONNECT_SESSION_INVALID'), 'warning');
            $app->setUserState('com_cwmconnect.profile.data', $data);
            $this->setRedirect($back);

            return false;
        }

        $form = $model->getForm();

        if (!$form || $model->validate($form, $data) === false) {
            foreach (array_slice($model->getErrors(), 0, 3) as $error) {
                $app->enqueueMessage($error instanceof \Exception ? $error->getMessage() : $error, 'warning');
            }

            $app->setUserState('com_cwmconnect.profile.data', $data);
            $this->setRedirect($back);

            return false;
        }

        $sent = true;

        if (!$params->get('custom_reply')) {
            if (!$this->withinRateLimit((int) $sender->id)) {
                $app->enqueueMessage(Text::_('COM_CWMCONNECT_ENQUIRY_RATE_LIMITED'), 'warning');
                $app->setUserState('com_cwmconnect.profile.data', $data);
                $this->setRedirect($back);

                return false;
            }

            $sent = $this->sendEmail($data, $member, (bool) $params->get('show_email_copy'));
        }

        $app->setUserState('com_cwmconnect.profile.data', null);

        $this->setRedirect($back, $sent instanceof \Throwable ? '' : Text::_('COM_CWMCONNECT_EMAIL_THANKS'));

        return true;
    }

    /**
     * Allow at most {@see self::RATE_LIMIT} enquiries an hour from one session,
     * and count this one. The count is kept in the session itself (no table),
     * so it is a speed bump, not a limit on the account: signing in again
     * resets it.
     * Guests never get here: {@see self::submit()} turns them away.
     *
     * @param   integer  $userId  The sender's account id (a guest is never limited).
     *
     * @return  boolean  False when the limit is reached.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function withinRateLimit(int $userId): bool
    {
        if ($userId <= 0) {
            return true;
        }

        $session = Factory::getApplication()->getSession();
        $now     = time();
        $times   = array_values(array_filter(
            (array) $session->get('com_cwmconnect.enquiry.times', []),
            static fn($t): bool => \is_int($t) && $t > $now - 3600,
        ));

        if (\count($times) >= self::RATE_LIMIT) {
            $session->set('com_cwmconnect.enquiry.times', $times);

            return false;
        }

        $times[] = $now;
        $session->set('com_cwmconnect.enquiry.times', $times);

        return true;
    }

    /**
     * Send the enquiry email and (optionally) a copy back to the sender.
     *
     * @param   array<string, mixed>  $data         Validated form data.
     * @param   object                $member       The target member.
     * @param   boolean               $copyEnabled  Whether to copy the sender.
     *
     * @return  bool|\Throwable  Send result, or the throwable on failure.
     *
     * @since   2.0.0
     */
    private function sendEmail(array $data, object $member, bool $copyEnabled): bool|\Throwable
    {
        $app = Factory::getApplication();

        $mailfrom = $app->get('mailfrom');
        $fromname = $app->get('fromname');
        $sitename = $app->get('sitename');

        $name    = $data['cwmconnect_name'] ?? '';
        $email   = PunycodeHelper::emailToPunycode($data['cwmconnect_email'] ?? '');
        $subject = $data['cwmconnect_subject'] ?? '';
        $body    = $data['cwmconnect_message'] ?? '';

        $body = Text::sprintf('COM_CWMCONNECT_ENQUIRY_TEXT', Uri::base())
            . "\n" . $name . ' <' . $email . '>' . "\r\n\r\n" . stripslashes((string) $body);

        // One address per call: the mailer reads an array as a list of
        // addresses, so the enquirer's name became a reply-to address of its
        // own, which the mailer refused, and no enquiry was ever sent.
        try {
            $mailer = Factory::getContainer()->get(MailerFactoryInterface::class);
            $mail   = $mailer->createMailer();
            $mail->addRecipient((string) $member->email_to);
            $mail->addReplyTo($email, (string) $name);
            $mail->setSender((string) $mailfrom, (string) $fromname);
            $mail->setSubject($sitename . ': ' . $subject);
            $mail->setBody($body);
            $sent = $mail->send();

            if ($copyEnabled && !empty($data['cwmconnect_email_copy'])) {
                $copy = Text::sprintf('COM_CWMCONNECT_COPYTEXT_OF', $member->name, $sitename) . "\r\n\r\n" . $body;

                $mail = $mailer->createMailer();
                $mail->addRecipient($email);
                $mail->addReplyTo($email, (string) $name);
                $mail->setSender((string) $mailfrom, (string) $fromname);
                $mail->setSubject(Text::sprintf('COM_CWMCONNECT_COPYSUBJECT_OF', $subject));
                $mail->setBody($copy);
                $sent = $mail->send();
            }

            return (bool) $sent;
        } catch (\Throwable $e) {
            return $e;
        }
    }
}
