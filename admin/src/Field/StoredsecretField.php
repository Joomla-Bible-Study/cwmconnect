<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Field;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Form\Field\TextField;
use Joomla\CMS\Language\Text;

/**
 * A secret the Options page never shows again.
 *
 * The input is always empty, so the stored value is not written into the page
 * where a browser extension, a cached page or a screenshot could take it.
 * Leaving it empty keeps the stored value (the content plugin restores it when
 * the Options are saved); typing a new one replaces it.
 *
 * @since  __DEPLOY_VERSION__
 */
class StoredsecretField extends TextField
{
    /**
     * The form field type.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    protected $type = 'Storedsecret';

    /**
     * Render an empty password input and a line saying whether a value is stored.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function getInput(): string
    {
        $stored = (string) $this->value !== '';
        $hint   = Text::_($stored ? 'COM_CWMCONNECT_SECRET_STORED' : 'COM_CWMCONNECT_SECRET_NOT_STORED');

        $esc = static fn(string $value): string => htmlspecialchars($value, \ENT_QUOTES, 'UTF-8');

        // The stored value is deliberately left out of the markup.
        return '<input type="password" name="' . $esc($this->name) . '" id="' . $esc($this->id) . '" value=""'
            . ' class="form-control" autocomplete="new-password" spellcheck="false"'
            . ($this->disabled ? ' disabled' : '') . '>'
            . '<div class="form-text">' . $esc($hint) . '</div>';
    }
}
