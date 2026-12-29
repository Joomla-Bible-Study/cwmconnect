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

/**
 * Ownership rules for the form controllers whose records carry a created_by column.
 *
 * The owner always comes from the stored record, never from the posted form, so a
 * user with only "Edit own" cannot claim someone else's record by posting their own id.
 *
 * @since  __DEPLOY_VERSION__
 */
trait OwnedRecordTrait
{
    /**
     * Method override to check if you can edit an existing record.
     *
     * @param   array   $data  An array of input data.
     * @param   string  $key   The name of the key for the primary key.
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function allowEdit($data = [], $key = 'id'): bool
    {
        $recordId = isset($data[$key]) ? (int) $data[$key] : 0;

        if (!$recordId) {
            return parent::allowEdit($data, $key);
        }

        $user = $this->app->getIdentity();

        if (!$user) {
            return false;
        }

        if ($user->authorise('core.edit', 'com_cwmconnect')) {
            return true;
        }

        if (!$user->authorise('core.edit.own', 'com_cwmconnect')) {
            return false;
        }

        $record = $this->getModel()->getItem($recordId);

        if (empty($record)) {
            return false;
        }

        return (int) ($record->created_by ?? 0) === (int) $user->id;
    }

    /**
     * Method to save a record. A user who may not edit everything cannot change the owner.
     *
     * @param   string|null  $key     The name of the primary key of the URL variable.
     * @param   string|null  $urlVar  The name of the URL variable if different from the primary key.
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    public function save($key = null, $urlVar = null)
    {
        $user = $this->app->getIdentity();

        if (!$user || (!$user->authorise('core.edit', 'com_cwmconnect') && !$user->authorise('core.admin', 'com_cwmconnect'))) {
            $jform = $this->input->post->get('jform', [], 'array');

            if (\array_key_exists('created_by', $jform)) {
                unset($jform['created_by']);
                $this->input->post->set('jform', $jform);
            }
        }

        return parent::save($key, $urlVar);
    }
}
