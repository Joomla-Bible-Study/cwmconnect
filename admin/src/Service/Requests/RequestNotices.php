<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Requests;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Access\Access;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Mail\MailTemplate;
use Joomla\CMS\Router\Route;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;

/**
 * Emails about directory requests, through the templates under System > Mail
 * Templates. A failure to send never undoes a request: it waits in Directory
 * Requests either way.
 *
 * @since  2.0.0
 */
final class RequestNotices
{
    /**
     * @param   DatabaseInterface  $db  Database the reviewers' accounts are in.
     *
     * @since   2.0.0
     */
    public function __construct(private readonly DatabaseInterface $db) {}

    /**
     * Tell the reviewers a request came in: the active accounts in the group
     * chosen in Options. Without a group, nobody is emailed.
     *
     * @param   object  $request    The request.
     * @param   object  $member     The entry, with `name`.
     * @param   User    $requester  Who asked.
     * @param   int     $groupId    The reviewers' group; 0 for none.
     *
     * @return  int  How many reviewers were emailed.
     *
     * @since   2.0.0
     */
    public function submitted(object $request, object $member, User $requester, int $groupId): int
    {
        if ($groupId <= 0) {
            return 0;
        }

        $ids = array_map('intval', Access::getUsersByGroup($groupId, true) ?: []);

        if ($ids === []) {
            return 0;
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['name', 'email']))
            ->from($this->db->quoteName('#__users'))
            ->whereIn($this->db->quoteName('id'), $ids)
            ->where($this->db->quoteName('block') . ' = 0');

        $this->loadLanguage();

        $data = [
            'requester'       => (string) $requester->name,
            'requester_email' => (string) $requester->email,
            'member'          => (string) $member->name,
            'request'         => DirectoryRequests::describe($request),
            'message'         => (string) $request->message,
            'url'             => Route::link('administrator', 'index.php?option=com_cwmconnect&view=request&id=' . (int) $request->id, false, Route::TLS_IGNORE, true),
        ];

        $sent = 0;

        foreach ($this->db->setQuery($query)->loadObjectList() ?: [] as $reviewer) {
            $sent += (int) $this->send('com_cwmconnect.request.submitted', (string) $reviewer->email, (string) $reviewer->name, $data);
        }

        return $sent;
    }

    /**
     * Tell the requester what was decided.
     *
     * @param   object  $request    The request, decided.
     * @param   string  $member     The entry's name.
     * @param   User    $requester  Who asked.
     *
     * @return  bool  Whether the email went out.
     *
     * @since   2.0.0
     */
    public function decided(object $request, string $member, User $requester): bool
    {
        if ((int) $requester->id <= 0 || (string) $requester->email === '') {
            return false;
        }

        $this->loadLanguage();

        $approved = (string) $request->status === DirectoryRequests::APPROVED;
        $note     = (string) $request->review_note;
        $data     = [
            'name'    => (string) $requester->name,
            'member'  => $member,
            'request' => DirectoryRequests::describe($request),
            'note'    => $note === '' ? '' : Text::sprintf('COM_CWMCONNECT_MAIL_REQUEST_NOTE', $note),
        ];

        if ($approved) {
            // A linked member goes on to choose what others see in My Profile.
            $page        = (string) $request->type === DirectoryRequests::TYPE_LINK ? 'myprofile' : 'members';
            $data['url'] = Route::link('site', 'index.php?option=com_cwmconnect&view=' . $page, false, Route::TLS_IGNORE, true);
        }

        return $this->send(
            $approved ? 'com_cwmconnect.request.approved' : 'com_cwmconnect.request.declined',
            (string) $requester->email,
            (string) $requester->name,
            $data,
        );
    }

    /**
     * The templates' strings are in the administrator language file, which a
     * request sent from the site hasn't loaded.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function loadLanguage(): void
    {
        Factory::getApplication()->getLanguage()->load('com_cwmconnect', JPATH_ADMINISTRATOR);
    }

    /**
     * Send one email.
     *
     * @param   string                $templateId  The mail template.
     * @param   string                $email       To whom.
     * @param   string                $name        Their name.
     * @param   array<string, mixed>  $data        The template's tags.
     *
     * @return  bool  Whether it went out.
     *
     * @since   2.0.0
     */
    private function send(string $templateId, string $email, string $name, array $data): bool
    {
        try {
            $app    = Factory::getApplication();
            $mailer = new MailTemplate($templateId, $app->getLanguage()->getTag());
            $mailer->addRecipient($email, $name);
            $mailer->addUnsafeTags(['name', 'requester', 'requester_email', 'member', 'message', 'note']);
            $mailer->addTemplateData(['sitename' => (string) $app->get('sitename')] + $data);

            return $mailer->send();
        } catch (\Throwable) {
            // Mail switched off, or failing: the request stands regardless.
            return false;
        }
    }
}
