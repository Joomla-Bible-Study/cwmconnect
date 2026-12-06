<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Factory;
use Joomla\Component\Actionlogs\Administrator\Model\ActionlogModel;

/**
 * Writes to Users > User Actions Log.
 *
 * @since  __DEPLOY_VERSION__
 */
final class ActionLog
{
    /**
     * Record what the current user did. The message's `{username}` and
     * `{accountlink}` are filled in for them; a value starting `index.php?`
     * becomes a link. The record never gets in the way of what it records,
     * so a failure to write it is ignored.
     *
     * @param   string                $messageKey  Language key of the message.
     * @param   array<string, mixed>  $message     Its values; `id` is the item's id.
     * @param   string                $context     What it is about, e.g. com_cwmconnect.request.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function add(string $messageKey, array $message, string $context): void
    {
        try {
            $app  = Factory::getApplication();
            $user = $app->getIdentity();

            /** @var ActionlogModel $model */
            $model = $app->bootComponent('com_actionlogs')->getMVCFactory()
                ->createModel('Actionlog', 'Administrator', ['ignore_request' => true]);

            $model->addLog([$message + [
                'username'    => (string) ($user->username ?? ''),
                'accountlink' => 'index.php?option=com_users&task=user.edit&id=' . (int) ($user->id ?? 0),
            ]], $messageKey, $context);
        } catch (\Throwable) {
        }
    }
}
