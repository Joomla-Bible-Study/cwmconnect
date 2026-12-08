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
 * The family photos kept for a Planning Center household: what the sync
 * caches under `households/`, named by the household's {@see PhotoFileNames}
 * stem, and the thumbnails the printed directory makes beside the members' in
 * `thumb/`, named after the household's `image` value.
 *
 * @since  __DEPLOY_VERSION__
 */
final readonly class CachedHouseholdPhotos
{
    /**
     * The prefixes the printed directory gives a household's thumbnails, so a
     * household's never collides with a member's of the same name.
     *
     * @var    list<string>
     * @since  __DEPLOY_VERSION__
     */
    public const array PRINT_PREFIXES = ['hh-', 'hhn-'];

    /**
     * @param   string          $root   Absolute path to the photo cache directory (`photos`).
     * @param   PhotoFileNames  $names  Names the household files (the HOUSEHOLD domain).
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(private string $root, private PhotoFileNames $names) {}

    /**
     * Delete every cached file of one household. Best-effort: a file that
     * can't be deleted is left, and not counted.
     *
     * @param   int     $pcHouseholdId  Planning Center household id.
     * @param   string  $image          The household's `image` value, which names
     *                                  its printed-directory thumbnails.
     *
     * @return  int  How many files were deleted.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function forget(int $pcHouseholdId, string $image): int
    {
        $root    = rtrim($this->root, '/');
        $deleted = new CachedPhotos($root . '/households', $this->names)->forget($pcHouseholdId);
        $thumb   = PhotoThumbnailer::thumbFilename($image);

        if ($thumb === '') {
            return $deleted;
        }

        foreach (self::PRINT_PREFIXES as $prefix) {
            $path = $root . '/thumb/' . $prefix . $thumb;

            if (is_file($path) && !is_link($path) && @unlink($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }
}
