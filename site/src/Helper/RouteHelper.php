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

use Joomla\CMS\Language\Multilanguage;

/**
 * Static helper that builds front-end SEF route segments for the directory.
 *
 * @since  2.0.0
 */
abstract class RouteHelper
{
    /**
     * Build the canonical `index.php?option=…&view=profile&id=…` route for a
     * member. (Phase 2: repointed from the retired `member` view to the v2
     * `profile` view; the flat profile ignores the legacy `$catid`.)
     *
     * @param   int|string         $id        Member id (raw or `id:alias` slug).
     * @param   int                $catid     Owning category id (legacy, ignored).
     * @param   int|string|null    $language  Multilanguage code, or 0/null when not multi-lingual.
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public static function getMemberRoute(int|string $id, int $catid = 0, int|string|null $language = 0): string
    {
        $link = 'index.php?option=com_cwmconnect&view=profile&id=' . $id;

        if ($language && $language !== '*' && Multilanguage::isEnabled()) {
            $link .= '&lang=' . $language;
        }

        return $link;
    }

    /**
     * URL to a member's photo via the gated proxy. The photo cache is blocked
     * from direct web access, so member-facing views must point <img> tags at
     * this endpoint rather than the file path.
     *
     * @param   int  $memberId
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public static function getPhotoRoute(int $memberId, string $size = ''): string
    {
        $url = 'index.php?option=com_cwmconnect&task=photo.serve&id=' . $memberId;

        return $size !== '' ? $url . '&size=' . $size : $url;
    }

    /**
     * `srcset` value offering the thumb (300w) and medium (600w) web variants
     * so the browser picks the right resolution; the proxy serves WebP or JPEG
     * per the request's Accept header. Pair with a `sizes` attribute.
     * The URLs are not HTML-escaped; escape the whole value once.
     *
     * @param   int  $memberId
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public static function getPhotoSrcset(int $memberId): string
    {
        return \Joomla\CMS\Router\Route::_(self::getPhotoRoute($memberId, 'thumb'), false) . ' 300w, '
            . \Joomla\CMS\Router\Route::_(self::getPhotoRoute($memberId, 'medium'), false) . ' 600w';
    }

    /**
     * URL to a household's family photo via the gated proxy.
     *
     * @param   int     $funitId  Family-unit id.
     * @param   string  $size     Variant size (thumb / medium), or '' for full.
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public static function getHouseholdPhotoRoute(int $funitId, string $size = ''): string
    {
        $url = 'index.php?option=com_cwmconnect&task=photo.servehousehold&id=' . $funitId;

        return $size !== '' ? $url . '&size=' . $size : $url;
    }

    /**
     * `srcset` for a household family photo (thumb 400w / medium 800w, the
     * widest a whole photo's variants can be).
     * The URLs are not HTML-escaped; escape the whole value once.
     *
     * @param   int  $funitId  Family-unit id.
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public static function getHouseholdPhotoSrcset(int $funitId): string
    {
        return \Joomla\CMS\Router\Route::_(self::getHouseholdPhotoRoute($funitId, 'thumb'), false) . ' 400w, '
            . \Joomla\CMS\Router\Route::_(self::getHouseholdPhotoRoute($funitId, 'medium'), false) . ' 800w';
    }
}
