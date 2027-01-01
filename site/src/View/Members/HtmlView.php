<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\View\Members;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Helper\DbHelper;
use CWM\Component\Cwmconnect\Site\Helper\MapMarkers;
use CWM\Component\Cwmconnect\Site\Helper\RouteHelper;
use CWM\Component\Cwmconnect\Site\Model\MembersModel;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\GenericDataException;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Pagination\Pagination;
use Joomla\CMS\Router\Route;

/**
 * Phase G: members-only directory list view.
 *
 * @since  2.0.0
 */
class HtmlView extends BaseHtmlView
{
    /** @var list<object> */
    public array $items = [];

    public ?Pagination $pagination = null;

    public mixed $state = null;

    public string $layoutMode = 'grid';

    /**
     * The permission that opens the member map.
     *
     * @var    string
     * @since  2.1.0
     */
    public const MAP_PERMISSION = 'cwmconnect.directory.map';

    /**
     * Whether the viewer may open the member map.
     *
     * @var    bool
     * @since  2.1.0
     */
    public bool $canViewMap = false;

    /**
     * The map's pins, for the map layout.
     *
     * @var    list<array<string, mixed>>
     * @since  2.1.0
     */
    public array $pins = [];

    /**
     * Whether the grid shows household cards rather than people. It does
     * when nothing narrows the list: a search or a filter lists people.
     *
     * @var    bool
     * @since  2.2.0
     */
    public bool $cardsMode = false;

    /**
     * This page's cards, when the grid shows household cards.
     *
     * @var    list<array<string, mixed>>
     * @since  2.2.0
     */
    public array $cards = [];

    #[\Override]
    public function display($tpl = null): void
    {
        /** @var MembersModel $model */
        $model = $this->getModel();

        $this->canViewMap = $this->getCurrentUser()->authorise(self::MAP_PERMISSION, 'com_cwmconnect');

        // The "Preparing" page only starts the build and waits; it loads no list.
        if ($this->getLayout() === 'prepare') {
            parent::display($tpl);

            return;
        }

        if ($this->getLayout() === 'map') {
            $this->prepareMap($model);
            parent::display($tpl);

            return;
        }

        $this->state      = $model->getState();
        $this->layoutMode = (string) $this->state->get('list.layout', 'grid');
        $this->cardsMode  = $this->layoutMode !== 'table'
            && trim((string) $this->state->get('filter.search', '')) === ''
            && !(int) $this->state->get('filter.category_id')
            && !(int) $this->state->get('filter.dirheader_id')
            && !(int) $this->state->get('filter.household_id');

        if ($this->cardsMode) {
            $this->prepareCards($model);
        } else {
            $this->items      = $model->getItems() ?: [];
            $this->pagination = $model->getPagination();
        }

        if (\count($errors = $model->getErrors())) {
            throw new GenericDataException(implode("\n", $errors), 500);
        }

        parent::display($tpl);
    }

    /**
     * Load the directory's cards and keep this page's. The cards are paged by
     * card, not by person, so a household never splits across pages. The
     * start kept from paging through people may lie past the last card.
     *
     * @param   MembersModel  $model  The members list.
     *
     * @return  void
     *
     * @since   2.2.0
     */
    private function prepareCards(MembersModel $model): void
    {
        $cards = $model->getDirectoryCards();
        $total = \count($cards);
        $limit = max(0, (int) $this->state->get('list.limit'));
        $start = max(0, (int) $this->state->get('list.start'));

        if ($limit === 0) {
            $start = 0;
        } else {
            $start -= $start % $limit;

            if ($start >= $total) {
                $start = max(0, intdiv($total - 1, $limit) * $limit);
            }
        }

        $this->cards      = $limit === 0 ? $cards : \array_slice($cards, $start, $limit);
        $this->pagination = new Pagination($total, $start, $limit);
    }

    /**
     * Load every member the viewer may see and turn them into the map's pins.
     *
     * @param   MembersModel  $model  The members list.
     *
     * @return  void
     *
     * @throws  \RuntimeException  403 when the viewer lacks the map permission.
     * @since   2.1.0
     */
    private function prepareMap(MembersModel $model): void
    {
        if (!$this->canViewMap) {
            throw new \RuntimeException(Text::_('COM_CWMCONNECT_MAP_ACCESS_DENIED'), 403);
        }

        // populateState() runs lazily and restores the list's page size and
        // its filters from the session, so a search made on the directory
        // would otherwise quietly narrow the map. The map shows everyone.
        $model->getState();
        $model->setState('list.start', 0);
        $model->setState('list.limit', 0);
        $model->setState('filter.search', '');
        $model->setState('filter.category_id', 0);
        $model->setState('filter.dirheader_id', 0);
        $model->setState('filter.household_id', 0);

        $items = $model->getItems() ?: [];

        if (\count($errors = $model->getErrors())) {
            throw new GenericDataException(implode("\n", $errors), 500);
        }

        $this->state = $model->getState();
        // The map's script sets these as properties, which take no HTML
        // escaping, so they are routed without it: an escaped '&amp;' would
        // reach the photo proxy as part of a parameter's name, and no photo
        // would come back.
        $this->pins  = MapMarkers::build(
            $items,
            static fn(int $id): string => Route::_(RouteHelper::getMemberRoute($id), false),
            static fn(int $id): string => Route::_(RouteHelper::getPhotoRoute($id, 'thumb'), false),
        );

        $settings = new DbHelper()->getKmlSettings();
        $centre   = [(float) ($settings->lat ?? 0), (float) ($settings->lng ?? 0)];

        $this->getDocument()->addScriptOptions('com_cwmconnect.map', [
            'pins'        => $this->pins,
            'centre'      => $centre === [0.0, 0.0] ? null : $centre,
            'tiles'       => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
            'attribution' => '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
            'text'        => [
                'directions' => Text::_('COM_CWMCONNECT_MAP_DIRECTIONS'),
            ],
        ]);
    }
}
