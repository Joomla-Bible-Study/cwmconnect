<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Exception;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * A live map feed request the member can be told about: its message is
 * written for them. Anything else that goes wrong (a database error, say) is
 * not this class and is never shown to the member.
 *
 * @since  __DEPLOY_VERSION__
 */
final class FeedException extends \RuntimeException {}
