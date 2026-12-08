<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\View\Requests;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Form\Form;
use Joomla\CMS\Helper\ContentHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\GenericDataException;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Pagination\Pagination;
use Joomla\CMS\Toolbar\ToolbarHelper;

/**
 * Directory requests: asks to hide an entry or to link an account to one.
 *
 * @since  2.0.0
 */
class HtmlView extends BaseHtmlView
{
    /**
     * @var    list<object>
     * @since  2.0.0
     */
    public array $items = [];

    /**
     * @var    Pagination|null
     * @since  2.0.0
     */
    public ?Pagination $pagination = null;

    /**
     * @var    mixed
     * @since  2.0.0
     */
    public mixed $state = null;

    /**
     * @var    Form|null
     * @since  2.0.0
     */
    public ?Form $filterForm = null;

    /**
     * @var    array<string, mixed>
     * @since  2.0.0
     */
    public array $activeFilters = [];

    /**
     * @param   string|null  $tpl  The template name.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    #[\Override]
    public function display($tpl = null): void
    {
        $model = $this->getModel();

        $this->items         = $model->getItems() ?: [];
        $this->pagination    = $model->getPagination();
        $this->state         = $model->getState();
        $this->filterForm    = $model->getFilterForm();
        $this->activeFilters = $model->getActiveFilters();

        if (\count($errors = $model->getErrors())) {
            throw new GenericDataException(implode("\n", $errors), 500);
        }

        $this->addToolbar();
        parent::display($tpl);
    }

    /**
     * @return  void
     *
     * @since   2.0.0
     */
    protected function addToolbar(): void
    {
        ToolbarHelper::title(Text::_('COM_CWMCONNECT_MANAGER_REQUESTS'), 'envelope');

        if (ContentHelper::getActions('com_cwmconnect')->get('core.delete')) {
            ToolbarHelper::deleteList('JGLOBAL_CONFIRM_DELETE', 'requests.delete');
        }
    }
}
