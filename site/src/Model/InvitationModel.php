<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\MVC\Model\FormModel;

/**
 * The account form an invitation shows someone without an account.
 *
 * @since  __DEPLOY_VERSION__
 */
class InvitationModel extends FormModel
{
    /**
     * Where what was typed waits after a refusal, without the passwords.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string STATE = 'com_cwmconnect.invitation.data';

    /**
     * @param   array<string, mixed>  $data      Unused.
     * @param   bool                  $loadData  Whether to fill it with what was typed before.
     *
     * @return  Form|false
     *
     * @since   __DEPLOY_VERSION__
     */
    #[\Override]
    public function getForm($data = [], $loadData = true): Form|false
    {
        return $this->loadForm('com_cwmconnect.invitation', 'invitation', ['control' => 'jform', 'load_data' => $loadData]);
    }

    /**
     * What was typed before a refusal, so it needn't be typed again. Passwords
     * are never kept.
     *
     * @return  array<string, mixed>
     *
     * @since   __DEPLOY_VERSION__
     */
    #[\Override]
    protected function loadFormData(): array
    {
        $data = (array) Factory::getApplication()->getUserState(self::STATE, []);
        unset($data['password1'], $data['password2']);

        return $data;
    }
}
