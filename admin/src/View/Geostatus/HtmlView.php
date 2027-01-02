<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\View\Geostatus;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Controller\GeostatusController;
use CWM\Component\Cwmconnect\Administrator\Model\GeostatusModel;
use CWM\Component\Cwmconnect\Administrator\Service\Geocode\PinStatus;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Helper\ContentHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\CanDo;
use Joomla\CMS\MVC\View\GenericDataException;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Pagination\Pagination;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\Database\DatabaseInterface;

/**
 * Map Locations: where every member stands on the map, what needs looking
 * at, and the tools to fix it.
 *
 * @since  2.0.0
 */
class HtmlView extends BaseHtmlView
{
    /**
     * The members on this page.
     *
     * @var    array<int, object>
     * @since  2.0.0
     */
    protected array $items = [];

    /**
     * The list's pagination.
     *
     * @var    Pagination|null
     * @since  2.0.0
     */
    protected ?Pagination $pagination = null;

    /**
     * The list model's state.
     *
     * @var    \Joomla\Registry\Registry|null
     * @since  2.0.0
     */
    protected mixed $state = null;

    /**
     * The search tools form.
     *
     * @var    \Joomla\CMS\Form\Form|null
     * @since  2.0.0
     */
    public mixed $filterForm = null;

    /**
     * The filters in use.
     *
     * @var    array<string, mixed>
     * @since  2.0.0
     */
    public array $activeFilters = [];

    /**
     * The user's permissions.
     *
     * @var    CanDo|null
     * @since  2.0.0
     */
    protected ?CanDo $canDo = null;

    /**
     * How many published members have each status.
     *
     * @var    array<string, int>
     * @since  __DEPLOY_VERSION__
     */
    protected array $counts = [];

    /**
     * The status filter in use: '' for "needs attention", 'all', or a status.
     *
     * @since  __DEPLOY_VERSION__
     */
    protected string $reason = '';

    /**
     * The geocoding service in use and what the page says about it.
     *
     * @var    array{provider: string, contact: bool, key: bool}
     * @since  __DEPLOY_VERSION__
     */
    protected array $provider = ['provider' => 'nominatim', 'contact' => false, 'key' => false];

    /**
     * Display the view.
     *
     * @param   string|null  $tpl  Template name.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    #[\Override]
    public function display($tpl = null): void
    {
        /** @var GeostatusModel $model */
        $model               = $this->getModel();
        $this->items         = $model->getItems();
        $this->pagination    = $model->getPagination();
        $this->state         = $model->getState();
        $this->filterForm    = $model->getFilterForm();
        $this->activeFilters = $model->getActiveFilters();
        $this->canDo         = ContentHelper::getActions('com_cwmconnect');
        $this->reason        = (string) $this->state->get('filter.reason');
        $this->counts        = PinStatus::counts(Factory::getContainer()->get(DatabaseInterface::class));

        $params         = ComponentHelper::getParams('com_cwmconnect');
        $this->provider = [
            'provider' => (string) $params->get('geocode_provider', 'nominatim') === 'google' ? 'google' : 'nominatim',
            'contact'  => trim((string) $params->get('geocode_contact_email', '')) !== ''
                || trim((string) Factory::getApplication()->get('mailfrom', '')) !== '',
            'key'      => trim((string) $params->get('geocode_api_key', '')) !== '',
        ];

        if (\count($errors = $model->getErrors())) {
            throw new GenericDataException(implode("\n", $errors), 500);
        }

        $this->getDocument()
            ->getWebAssetManager()
            ->useScript('com_cwmconnect.geoupdate');

        $this->addToolbar();

        parent::display($tpl);
    }

    /**
     * Add the page title and toolbar.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    protected function addToolbar(): void
    {
        ToolbarHelper::title(Text::_('COM_CWMCONNECT_TITLE_GEOUPDATE_STATUS'), 'location');

        $toolbar = $this->getDocument()->getToolbar();

        // Finding and changing pins writes member rows, so only users who may
        // edit get the buttons.
        if ($this->canDo && $this->canDo->get('core.edit')) {
            // The batch runs in the browser (geoupdate.js), which shows the
            // panel already on the page and posts to geoupdate.start/slice.
            $toolbar->customButton('geoupdate')
                ->html(
                    '<button type="button" class="btn btn-primary" data-geoupdate-open aria-controls="geoupdatePanel">'
                    . '<span class="icon-location" aria-hidden="true"></span> '
                    . htmlspecialchars(Text::_('COM_CWMCONNECT_GEOUPDATE'), \ENT_QUOTES, 'UTF-8')
                    . '</button>',
                );
            $toolbar->standardButton('lookup', Text::sprintf('COM_CWMCONNECT_MAPLOC_LOOKUP', GeostatusController::LOOKUP_LIMIT), 'geostatus.lookup')
                ->icon('icon-refresh')
                ->listCheck(true);
            $toolbar->standardButton('removepin', 'COM_CWMCONNECT_MAPLOC_REMOVE', 'geostatus.removepin')
                ->icon('icon-times')
                ->listCheck(true);
        }

        if ($this->canDo && $this->canDo->get('core.admin')) {
            ToolbarHelper::preferences('com_cwmconnect');
        }
    }
}
