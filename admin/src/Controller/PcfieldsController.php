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

use CWM\Component\Cwmconnect\Administrator\Model\PcfieldsModel;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

/**
 * Saves what the Planning Center field picker's administrator chose.
 *
 * @since  __DEPLOY_VERSION__
 */
class PcfieldsController extends BaseController
{
    /**
     * Make and map the chosen fields, then return to the mappings, or to the
     * picker when nothing could be saved.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function save(): void
    {
        $this->checkToken();

        $picker   = Route::_('index.php?option=com_cwmconnect&view=pcfields', false);
        $mappings = Route::_('index.php?option=com_cwmconnect&view=pcmappings', false);

        if (!$this->app->getIdentity()->authorise('core.create', 'com_cwmconnect')) {
            $this->setRedirect($mappings, Text::_('JLIB_APPLICATION_ERROR_CREATE_RECORD_NOT_PERMITTED'), 'error');

            return;
        }

        // Each choice is '' to leave the field, 'new' to make one, or a Joomla field id.
        $choices = [];

        foreach ((array) $this->input->post->get('choice', [], 'array') as $pcId => $choice) {
            $choice = \is_scalar($choice) ? (string) $choice : '';

            if ((int) $pcId > 0 && ($choice === '' || $choice === 'new' || ctype_digit($choice))) {
                $choices[(int) $pcId] = $choice;
            }
        }

        /** @var PcfieldsModel $model */
        $model = $this->getModel('Pcfields', 'Administrator', ['ignore_request' => true]);

        try {
            $result = $model->saveChoices($choices);
        } catch (\Throwable $e) {
            $this->setRedirect($picker, Text::sprintf('COM_CWMCONNECT_PCFIELDS_FETCH_FAILED', $e->getMessage()), 'error');

            return;
        }

        foreach ($result['errors'] as $error) {
            $this->app->enqueueMessage($error, 'error');
        }

        if ($result['mapped'] > 0) {
            $message = Text::plural('COM_CWMCONNECT_PCFIELDS_N_MAPPED', $result['mapped']);

            if ($result['created'] > 0) {
                $message .= ' ' . Text::plural('COM_CWMCONNECT_PCFIELDS_N_CREATED', $result['created']);
            }

            $this->app->enqueueMessage($message, 'success');
        } elseif ($result['errors'] === []) {
            $this->app->enqueueMessage(Text::_('COM_CWMCONNECT_PCFIELDS_NOTHING'), 'notice');
        }

        $this->setRedirect($result['mapped'] > 0 ? $mappings : $picker);
    }
}
