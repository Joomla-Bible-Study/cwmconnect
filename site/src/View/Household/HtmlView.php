<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\View\Household;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Site\Model\HouseholdModel;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;

/**
 * A household's page: its photo, the address and phone its people share, and
 * a section for each person, head of the household first.
 *
 * @since  __DEPLOY_VERSION__
 */
class HtmlView extends BaseHtmlView
{
    /**
     * The household and its people, from HouseholdModel::getItem().
     *
     * @var    object|null
     * @since  __DEPLOY_VERSION__
     */
    public ?object $item = null;

    /**
     * Render the view.
     *
     * @param   string|null  $tpl  The template name.
     *
     * @return  void
     *
     * @throws  \RuntimeException  404 when the household isn't there for this viewer.
     * @since   __DEPLOY_VERSION__
     */
    #[\Override]
    public function display($tpl = null): void
    {
        /** @var HouseholdModel $model */
        $model = $this->getModel();
        $item  = $model->getItem();

        // Not found, rather than not allowed, so a closed household's existence isn't confirmed.
        if ($item === false) {
            throw new \RuntimeException(Text::_('COM_CWMCONNECT_HOUSEHOLD_NOT_FOUND'), 404);
        }

        $this->item = $item;
        $this->setDocumentTitle((string) $item->household->name);

        parent::display($tpl);
    }
}
