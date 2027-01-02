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

use CWM\Component\Cwmconnect\Administrator\Model\GeoupdateModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Router\Route;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Utilities\ArrayHelper;

/**
 * Controller for Map Locations (the geostatus view): look selected members up
 * again, or take away their pins.
 *
 * @since  2.0.0
 */
class GeostatusController extends AdminController
{
    /**
     * The most members one request looks up, which keeps it inside a usual
     * PHP time limit at Nominatim's one lookup a second.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const int LOOKUP_LIMIT = 10;

    /**
     * Proxy for getModel.
     *
     * @param   string  $name     The model name.
     * @param   string  $prefix   The class prefix.
     * @param   array   $config   Configuration array.
     *
     * @return  BaseDatabaseModel
     *
     * @since   2.0.0
     */
    public function getModel($name = 'Geostatus', $prefix = 'Administrator', $config = ['ignore_request' => true]): BaseDatabaseModel
    {
        return parent::getModel($name, $prefix, $config);
    }

    /**
     * Look the selected members up again, replacing their pins when the
     * geocoder finds their address.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function lookup(): void
    {
        $this->checkToken();
        $ids = $this->selected();

        if ($ids === null) {
            return;
        }

        if (\count($ids) > self::LOOKUP_LIMIT) {
            $this->back(Text::sprintf('COM_CWMCONNECT_MAPLOC_LOOKUP_TOO_MANY', self::LOOKUP_LIMIT), 'warning');

            return;
        }

        /** @var GeoupdateModel $geocoder */
        $geocoder = $this->getModel('Geoupdate');

        foreach ($ids as $id) {
            $geocoder->run(true, $id);
        }

        $db     = Factory::getContainer()->get(DatabaseInterface::class);
        $failed = (int) $db->setQuery(
            $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName('#__cwmconnect_geoupdate'))
                ->whereIn($db->quoteName('member_id'), $ids)
        )->loadResult();

        $this->back(
            Text::sprintf('COM_CWMCONNECT_MAPLOC_LOOKUP_DONE', \count($ids) - $failed, $failed),
            $failed > 0 ? 'warning' : 'message',
        );
    }

    /**
     * Take the pins off the selected members, for a pin that is plainly
     * wrong. A member with an address is then looked up by the next "Find
     * missing pins".
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function removepin(): void
    {
        $this->checkToken();
        $ids = $this->selected();

        if ($ids === null) {
            return;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $empty = '';
        $db->setQuery(
            $db->createQuery()
                ->update($db->quoteName('#__cwmconnect_details'))
                ->set($db->quoteName('lat') . ' = 0')
                ->set($db->quoteName('lng') . ' = 0')
                ->set($db->quoteName('geo_source') . ' = :empty')
                ->whereIn($db->quoteName('id'), $ids)
                ->bind(':empty', $empty, ParameterType::STRING)
        )->execute();
        $db->setQuery(
            $db->createQuery()
                ->delete($db->quoteName('#__cwmconnect_geoupdate'))
                ->whereIn($db->quoteName('member_id'), $ids)
        )->execute();

        $this->back(Text::plural('COM_CWMCONNECT_MAPLOC_REMOVED', \count($ids)));
    }

    /**
     * The checked member ids, or null (with a message and a redirect back)
     * when the user may not edit members or chose none.
     *
     * @return  int[]|null
     *
     * @since   __DEPLOY_VERSION__
     */
    private function selected(): ?array
    {
        if (!$this->app->getIdentity()?->authorise('core.edit', 'com_cwmconnect')) {
            $this->back(Text::_('JLIB_APPLICATION_ERROR_EDIT_NOT_PERMITTED'), 'error');

            return null;
        }

        $ids = array_values(array_filter(ArrayHelper::toInteger((array) $this->input->get('cid', [], 'array'))));

        if ($ids === []) {
            $this->back(Text::_('JGLOBAL_NO_ITEM_SELECTED'), 'warning');

            return null;
        }

        return $ids;
    }

    /**
     * Go back to Map Locations with a message.
     *
     * @param   string  $message  The message.
     * @param   string  $type     message, warning or error.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function back(string $message, string $type = 'message'): void
    {
        $this->setRedirect(Route::_('index.php?option=com_cwmconnect&view=geostatus', false), $message, $type);
    }
}
