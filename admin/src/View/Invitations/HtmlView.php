<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\View\Invitations;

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
 * Directory Invitations: who can be invited, and what was sent.
 *
 * @since  __DEPLOY_VERSION__
 */
class HtmlView extends BaseHtmlView
{
    /**
     * @var    list<object>
     * @since  __DEPLOY_VERSION__
     */
    public array $items = [];

    /**
     * @var    Pagination|null
     * @since  __DEPLOY_VERSION__
     */
    public ?Pagination $pagination = null;

    /**
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    public mixed $state = null;

    /**
     * @var    Form|null
     * @since  __DEPLOY_VERSION__
     */
    public ?Form $filterForm = null;

    /**
     * @var    array<string, mixed>
     * @since  __DEPLOY_VERSION__
     */
    public array $activeFilters = [];

    /**
     * @param   string|null  $tpl  The template name.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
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
     * @since   __DEPLOY_VERSION__
     */
    protected function addToolbar(): void
    {
        ToolbarHelper::title(Text::_('COM_CWMCONNECT_MANAGER_INVITATIONS'), 'envelope');

        if (ContentHelper::getActions('com_cwmconnect')->get('core.edit')) {
            ToolbarHelper::custom('invitations.send', 'envelope', '', 'COM_CWMCONNECT_INVITATIONS_SEND', true);
        }
    }
}
