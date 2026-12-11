<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * How many cards or rows a page of the directory shows.
 *
 * A visitor picks one of {@see self::CHOICES}; the component's Options set the
 * size a visitor starts with. The directory keeps its own choice, apart from
 * Joomla's site-wide list limit, so a page size picked elsewhere on the site
 * doesn't change it, and it never shows everyone unless the visitor asks.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DirectoryPageSize
{
    /**
     * The sizes a visitor can pick, 0 meaning everyone on one page. Multiples
     * of 12 fill the grid's rows at two, three, four or six cards across.
     *
     * @var    list<int>
     * @since  __DEPLOY_VERSION__
     */
    public const CHOICES = [12, 24, 48, 96, 0];

    /**
     * The size a visitor starts with when the Options name none.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    public const DEFAULT = 24;

    /**
     * The page size to use: the one asked for when it is a choice, otherwise
     * the Options' size when that is one, otherwise {@see self::DEFAULT}.
     *
     * @param   mixed  $requested  The size asked for, from the request or the session.
     * @param   mixed  $configured  The size set in the component's Options.
     *
     * @return  int
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function resolve(mixed $requested, mixed $configured): int
    {
        $default = self::choice($configured) ?? self::DEFAULT;

        return self::choice($requested) ?? $default;
    }

    /**
     * A value as one of the choices, or null.
     *
     * @param   mixed  $value  The value.
     *
     * @return  int|null
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function choice(mixed $value): ?int
    {
        if (\is_int($value) || (\is_string($value) && preg_match('/^\d+$/', trim($value)) === 1)) {
            $size = (int) $value;

            return \in_array($size, self::CHOICES, true) ? $size : null;
        }

        return null;
    }
}
