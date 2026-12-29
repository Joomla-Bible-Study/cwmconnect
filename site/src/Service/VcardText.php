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
 * vCard text values.
 *
 * @since  __DEPLOY_VERSION__
 */
final class VcardText
{
    /**
     * A value as a vCard text value (RFC 6350 section 3.4): backslash,
     * semicolon and comma are escaped, and a line break becomes `\n`, so a
     * value can't end its own line and start a property of its own.
     *
     * @param   string  $value  The raw value.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function escape(string $value): string
    {
        return str_replace(
            ['\\', ';', ',', "\r\n", "\r", "\n"],
            ['\\\\', '\\;', '\\,', '\\n', '\\n', '\\n'],
            $value,
        );
    }
}
