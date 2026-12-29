<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Rule;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\AccessCode\AccessCodeService;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Form\FormRule;
use Joomla\CMS\Language\Text;
use Joomla\Registry\Registry;

/**
 * Refuses a shared access code too short to withstand guessing.
 *
 * An empty code is allowed, and so is any code while the feature is switched
 * off: those cannot be redeemed. The check is on the stored form, so it holds
 * however the options are posted, not only through the Generate button.
 *
 * @since  __DEPLOY_VERSION__
 */
final class AccesscodeRule extends FormRule
{
    /**
     * @param   \SimpleXMLElement  $element  The field's XML.
     * @param   mixed              $value    The submitted code.
     * @param   string|null        $group    Field group.
     * @param   Registry|null      $input    All submitted values.
     * @param   Form|null          $form     The form.
     *
     * @return  bool
     *
     * @throws  \UnexpectedValueException  With the message to show, when the code is too short.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function test(\SimpleXMLElement $element, $value, $group = null, ?Registry $input = null, ?Form $form = null)
    {
        $code = (string) $value;

        if (AccessCodeService::canonical($code) === '' || (int) $input?->get('access_code_enabled', 0) !== 1) {
            return true;
        }

        if (!AccessCodeService::isStrongEnough($code)) {
            throw new \UnexpectedValueException(Text::sprintf('COM_CWMCONNECT_ACCESS_CODE_TOO_SHORT', AccessCodeService::MIN_LENGTH));
        }

        return true;
    }
}
