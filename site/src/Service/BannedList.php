<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Service;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The enquiry form's banned lists: a semicolon-separated list of words, where
 * a value is refused when it contains any of them, in any case.
 *
 * @since  __DEPLOY_VERSION__
 */
final class BannedList
{
    /**
     * Whether the value contains an entry of the list.
     *
     * The list's entries are what is looked for inside the value. (The rules
     * once passed them the other way round, so banning `spam.com` never
     * stopped `x@spam.com`.)
     *
     * @param   string  $value  What was typed.
     * @param   string  $list   The semicolon-separated banned entries.
     *
     * @return  boolean
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function matches(string $value, string $list): bool
    {
        foreach (explode(';', $list) as $entry) {
            $entry = trim($entry);

            if ($entry !== '' && mb_stripos($value, $entry) !== false) {
                return true;
            }
        }

        return false;
    }
}
