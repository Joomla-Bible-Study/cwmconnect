<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\View\Request;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Model\RequestModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Helper\ContentHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;

/**
 * One directory request, with the checks a reviewer needs, and the buttons to
 * approve or decline it.
 *
 * @since  __DEPLOY_VERSION__
 */
class HtmlView extends BaseHtmlView
{
    /**
     * The request and its checks (see {@see RequestModel::getItem()}).
     *
     * @var    object
     * @since  __DEPLOY_VERSION__
     */
    public object $item;

    /**
     * Whether the viewer may approve or decline it.
     *
     * @var    bool
     * @since  __DEPLOY_VERSION__
     */
    public bool $canDecide = false;

    /**
     * @param   string|null  $tpl  The template name.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   __DEPLOY_VERSION__
     */
    #[\Override]
    public function display($tpl = null): void
    {
        /** @var RequestModel $model */
        $model = $this->getModel();
        $item  = $model->getItem(Factory::getApplication()->getInput()->getInt('id', 0));

        if ($item === null) {
            throw new \RuntimeException(Text::_('COM_CWMCONNECT_REQUEST_ERROR_NOT_FOUND'), 404);
        }

        $this->item      = $item;
        $this->canDecide = ContentHelper::getActions('com_cwmconnect')->get('core.edit');

        ToolbarHelper::title(Text::_('COM_CWMCONNECT_MANAGER_REQUEST'), 'envelope');
        $this->getDocument()->getToolbar()->linkButton('back', 'JTOOLBAR_BACK')
            ->url('index.php?option=com_cwmconnect&view=requests')
            ->icon('icon-arrow-left');

        parent::display($tpl);
    }
}
