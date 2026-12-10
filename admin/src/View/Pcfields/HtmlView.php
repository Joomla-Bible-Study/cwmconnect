<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\View\Pcfields;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Model\PcfieldsModel;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\CMS\Toolbar\ToolbarHelper;

/**
 * The Planning Center field picker: each Planning Center field, what it is
 * mapped to, and a choice for each one that isn't.
 *
 * @since  __DEPLOY_VERSION__
 */
class HtmlView extends BaseHtmlView
{
    /**
     * One row per Planning Center field that holds member data.
     *
     * @var    list<array{definition: array{id: int, slug: string, name: string, data_type: string, tab: string}, joomlaType: string, mappedTo: int|null, suggestion: int|null, reservedFor: string|null}>
     * @since  __DEPLOY_VERSION__
     */
    protected array $rows = [];

    /**
     * The Joomla fields that can still be mapped.
     *
     * @var    list<array{id: int, title: string, name: string, type: string}>
     * @since  __DEPLOY_VERSION__
     */
    protected array $freeFields = [];

    /**
     * Every Joomla field's title by id.
     *
     * @var    array<int, string>
     * @since  __DEPLOY_VERSION__
     */
    protected array $fieldTitles = [];

    /**
     * Why Planning Center's fields couldn't be read, when they couldn't.
     *
     * @var    string|null
     * @since  __DEPLOY_VERSION__
     */
    protected ?string $fetchError = null;

    /**
     * Render the view.
     *
     * @param   string|null  $tpl  The template name.
     *
     * @return  void
     *
     * @throws  NotAllowed  For someone who may not create mappings.
     * @since   __DEPLOY_VERSION__
     */
    #[\Override]
    public function display($tpl = null): void
    {
        if (!$this->getCurrentUser()->authorise('core.create', 'com_cwmconnect')) {
            throw new NotAllowed(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        /** @var PcfieldsModel $model */
        $model = $this->getModel();

        $this->rows       = $model->getPlan();
        $this->fetchError = $model->getFetchError();

        if ($this->fetchError === null) {
            $this->freeFields  = $model->getFreeFields();
            $this->fieldTitles = $model->getFieldTitles();
        }

        $this->addToolbar();

        parent::display($tpl);
    }

    /**
     * Configure the toolbar.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function addToolbar(): void
    {
        ToolbarHelper::title(Text::_('COM_CWMCONNECT_MANAGER_PCFIELDS'), 'cwmconnect');

        if ($this->fetchError === null && $this->rows !== []) {
            ToolbarHelper::custom('pcfields.save', 'save', '', 'COM_CWMCONNECT_PCFIELDS_SAVE', false);
        }

        Toolbar::getInstance('toolbar')
            ->link('JTOOLBAR_BACK', 'index.php?option=com_cwmconnect&view=pcmappings')
            ->icon('icon-arrow-left');
    }
}
