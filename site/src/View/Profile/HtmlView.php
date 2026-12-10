<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\View\Profile;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\Requests\DirectoryRequests;
use CWM\Component\Cwmconnect\Site\Helper\HouseholdVisibility;
use CWM\Component\Cwmconnect\Site\Model\ProfileModel;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\Database\DatabaseInterface;

/**
 * Phase 0: single-member public profile (the v2 replacement for the legacy
 * `member` view). Renders one directory member with their household and
 * PC-synced contact + social details.
 *
 * @since  2.0.0
 */
class HtmlView extends BaseHtmlView
{
    /**
     * The target member.
     *
     * @var    object
     * @since  2.0.0
     */
    public object $item;

    /**
     * Visibility scope of the current viewer relative to the member's
     * household (drives whether children's names render).
     *
     * @var    string
     * @since  2.0.0
     */
    public string $householdScope = HouseholdVisibility::OTHER_HOUSEHOLD;

    /**
     * Other members of the target's household.
     *
     * @var    list<object>
     * @since  2.0.0
     */
    public array $householdMembers = [];

    /**
     * Count of household members the viewer can't see by name.
     *
     * @var    integer
     * @since  2.0.0
     */
    public int $hiddenHouseholdCount = 0;

    /**
     * The member's custom fields to show, each with its label and rendered value.
     *
     * @var    list<object>
     * @since  __DEPLOY_VERSION__
     */
    public array $extraFields = [];

    /**
     * The "contact this member" enquiry form, or null when disabled / the
     * member has no email to receive it.
     *
     * @var    Form|null
     * @since  2.0.0
     */
    public ?Form $enquiryForm = null;

    /**
     * Whether a vCard download is offered for this member.
     *
     * @var    boolean
     * @since  2.0.0
     */
    public bool $showVcard = false;

    /**
     * What the viewer may ask the church office about this entry
     * (DirectoryRequests::TYPE_HIDE, TYPE_LINK).
     *
     * @var    list<string>
     * @since  2.0.0
     */
    public array $requestOffers = [];

    /**
     * The kinds of request the viewer has waiting about this entry.
     *
     * @var    list<string>
     * @since  2.0.0
     */
    public array $pendingRequests = [];

    /**
     * Render the profile.
     *
     * @param   string|null  $tpl  The template name.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    #[\Override]
    public function display($tpl = null): void
    {
        /** @var ProfileModel $model */
        $model = $this->getModel();
        $item  = $model->getItem();

        if ($item === false) {
            throw new \RuntimeException(Text::_('COM_CWMCONNECT_PROFILE_NOT_FOUND'), 404);
        }

        $this->item        = $item;
        $this->extraFields = $model->getExtraFields($item);

        $viewerUserId      = (int) ($this->getCurrentUser()->id ?? 0);
        $viewerHouseholdId = $model->viewerHouseholdId($viewerUserId);
        $targetHouseholdId = (int) ($item->funitid ?? 0);

        // Church leadership sees a household as its own members do.
        $this->householdScope = $model->getViewer()->seesAll
            ? HouseholdVisibility::SAME_HOUSEHOLD
            : HouseholdVisibility::scope($viewerHouseholdId, $targetHouseholdId ?: null);

        if ($targetHouseholdId > 0) {
            $sameHousehold          = $this->householdScope === HouseholdVisibility::SAME_HOUSEHOLD;
            $this->householdMembers = $model->getHouseholdMembers($targetHouseholdId, (int) $item->id, $sameHousehold);

            if (!$sameHousehold) {
                $this->hiddenHouseholdCount = $model->getHiddenHouseholdCount($targetHouseholdId, (int) $item->id);
            }
        }

        $params = ComponentHelper::getParams('com_cwmconnect');

        $this->showVcard = (bool) $params->get('allow_vcard', 0);

        $this->requestOffers = DirectoryRequests::offers((int) ($item->user_id ?? 0), $viewerUserId, $model->getViewer()->memberIds !== []);

        if ($this->requestOffers !== []) {
            $this->pendingRequests = new DirectoryRequests(Factory::getContainer()->get(DatabaseInterface::class))
                ->pendingTypes($viewerUserId, (int) $item->id);
        }

        if ((bool) $params->get('show_email_form', 0) && trim((string) ($item->email_to ?? '')) !== '') {
            $this->enquiryForm = $model->getForm() ?: null;
        }

        $this->setDocumentTitle((string) $item->name);

        parent::display($tpl);
    }
}
