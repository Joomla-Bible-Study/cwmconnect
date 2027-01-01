<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Pc;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Tells a real photo from the stand-in Planning Center gives a person or
 * household that has none.
 *
 * For a person without a photo, Planning Center's `avatar` is a generated
 * image of their initials (`/uploads/initials/SA.png`); households without
 * one get a coloured square (`/455-square.png`); older accounts used
 * `/static/` and `demographic_avatar` images.
 *
 * @since  __DEPLOY_VERSION__
 */
final class AvatarUrl
{
    /**
     * Whether the address is a generated stand-in rather than an uploaded photo.
     *
     * @param   string  $url  The `avatar` value from Planning Center.
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function isPlaceholder(string $url): bool
    {
        $path = parse_url($url, \PHP_URL_PATH);

        if (!\is_string($path) || $path === '') {
            return false;
        }

        return str_contains($path, '/initials/')
            || str_contains($path, '/static/')
            || str_contains($path, 'demographic_avatar')
            || str_contains($path, 'avatar_default')
            || str_ends_with($path, '-square.png');
    }
}
