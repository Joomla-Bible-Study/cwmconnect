<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Helper;

use CWM\Component\Cwmconnect\Administrator\Service\Image\ImageVariants;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoThumbnailer;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryViewer;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\MemberVisibility;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Gatekeeper for member-photo delivery.
 *
 * Member photos are cached under `media/com_cwmconnect/photos/`, which is
 * blocked from direct web access (.htaccess / web.config). They are served
 * only through the site/admin `photo.serve` proxy, which uses this helper to
 * decide who may see a photo and to stream it from disk. mpdf is unaffected —
 * it reads the files directly off the filesystem.
 *
 * @since  2.0.0
 */
final class PhotoAccess
{
    /**
     * Extensions the proxy is allowed to serve. Anything else (config, source,
     * logs, …) is refused regardless of the stored value.
     *
     * @since  2.0.0
     */
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /**
     * May the viewer see this member's photo? Managers (core.manage) see all.
     * Church leadership, the member and their household see past the member's
     * choices, as on their profile. Everyone else is held to the same gates as
     * the directory listing (published + display_in_directory + directory_scope,
     * with household scope limited to the same household), to the member's
     * choice to hide their photo, and never sees a child's.
     *
     * @param   bool                  $isManager          Viewer has core.manage.
     * @param   object|null           $member             Member row, or null when not found.
     * @param   int|null              $viewerHouseholdId  Viewer's funitid, or null.
     * @param   DirectoryViewer|null  $viewer             Who is asking.
     * @param   list<int>|null        $viewLevels         The view levels the viewer holds (the token
     *                                                    owner's for a feed request); null skips the
     *                                                    row's own `access` test. A row's `access` of 0
     *                                                    means none was set and only the member wall applies.
     *
     * @return  bool
     *
     * @since   2.0.0
     */
    public static function canView(bool $isManager, ?object $member, ?int $viewerHouseholdId, ?DirectoryViewer $viewer = null, ?array $viewLevels = null): bool
    {
        if ($member === null) {
            return false;
        }

        if ($isManager) {
            return true;
        }

        if ((int) ($member->published ?? 0) !== 1) {
            return false;
        }

        if (!self::levelAllows($viewLevels, (int) ($member->access ?? 0), $viewer, $member)) {
            return false;
        }

        if ($viewer?->seesAllOf($member)) {
            return true;
        }

        if (
            (int) ($member->is_child ?? 0) === 1
            || (int) ($member->display_in_directory ?? 0) !== 1
            || \in_array('photo', MemberVisibility::parse($member->hidden_fields ?? ''), true)
        ) {
            return false;
        }

        return match ((string) ($member->directory_scope ?? 'public')) {
            'public'    => true,
            'household' => $viewerHouseholdId !== null && $viewerHouseholdId === (int) ($member->funitid ?? 0),
            default     => false,
        };
    }

    /**
     * The row's own `access` level. It is not enforced for the member's own
     * entry or household, who always see their own.
     *
     * @param   list<int>|null        $viewLevels  The viewer's view levels, or null to skip.
     * @param   int                   $access      The row's `access`; 0 means unset.
     * @param   DirectoryViewer|null  $viewer      Who is asking.
     * @param   object                $member      A member row with `id` and `funitid`.
     *
     * @return  bool
     *
     * @since   2.2.1
     */
    private static function levelAllows(?array $viewLevels, int $access, ?DirectoryViewer $viewer, object $member): bool
    {
        if ($viewLevels === null || $access <= 0 || \in_array($access, $viewLevels, true)) {
            return true;
        }

        $household = (int) ($member->funitid ?? 0);

        return $viewer !== null
            && (\in_array((int) ($member->id ?? 0), $viewer->memberIds, true)
                || ($household > 0 && \in_array($household, $viewer->householdIds, true)));
    }

    /**
     * May the viewer see this household's family photo? Managers, church
     * leadership and the household's own members always may. Everyone else
     * only while the household is published, its own `access` is among their
     * view levels, and at least one adult in it is listed in the directory
     * (published, not a child, `display_in_directory` on, and a row `access`
     * they hold) - the same households the household page shows them.
     *
     * @param   bool             $isManager     Viewer has core.manage.
     * @param   object|null      $household     Family-unit row, or null.
     * @param   DirectoryViewer  $viewer        Who is asking.
     * @param   list<int>        $viewLevels    The viewer's view levels.
     * @param   bool             $hasListedAdult  Whether an adult of it is listed for this viewer.
     *
     * @return  bool
     *
     * @since   2.2.1
     */
    public static function canViewHousehold(bool $isManager, ?object $household, DirectoryViewer $viewer, array $viewLevels, bool $hasListedAdult): bool
    {
        if ($household === null || (int) ($household->published ?? 0) !== 1) {
            return false;
        }

        if ($isManager || $viewer->seesAll || \in_array((int) $household->id, $viewer->householdIds, true)) {
            return true;
        }

        $access = (int) ($household->access ?? 0);

        return ($access <= 0 || \in_array($access, $viewLevels, true)) && $hasListedAdult;
    }

    /**
     * Whether the household has an adult a viewer outside it may see listed.
     *
     * @param   DatabaseInterface  $db          Database driver.
     * @param   int                $householdId  The family-unit id.
     * @param   list<int>          $viewLevels  The viewer's view levels.
     *
     * @return  bool
     *
     * @since   2.2.1
     */
    public static function hasListedAdult(DatabaseInterface $db, int $householdId, array $viewLevels): bool
    {
        $levels = array_values(array_unique(array_map('intval', $viewLevels)));

        $query = $db->createQuery()
            ->select('1')
            ->from($db->quoteName('#__cwmconnect_details'))
            ->where($db->quoteName('funitid') . ' = :fid')
            ->where($db->quoteName('published') . ' = 1')
            ->where($db->quoteName('is_child') . ' = 0')
            ->where($db->quoteName('display_in_directory') . ' = 1')
            ->bind(':fid', $householdId, ParameterType::INTEGER);

        if ($levels !== []) {
            $query->where('(' . $db->quoteName('access') . ' = 0 OR ' . $db->quoteName('access') . ' IN (' . implode(',', $levels) . '))');
        } else {
            $query->where($db->quoteName('access') . ' = 0');
        }

        return (bool) $db->setQuery($query, 0, 1)->loadResult();
    }

    /**
     * Resolve a member `image` value to an absolute filesystem path, or null
     * when blank / remote / traversing / missing. Mirrors the dual shape used
     * elsewhere (bare PC-avatar filename vs root-relative legacy path).
     *
     * @param   string  $image
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    public static function resolvePath(string $image): ?string
    {
        $image = trim($image);

        if ($image === '' || str_contains($image, '..') || preg_match('~^https?://~i', $image) === 1) {
            return null;
        }

        // Only ever serve real image files — never config, source, or logs,
        // whatever the stored value happens to be.
        if (!\in_array(strtolower(pathinfo($image, \PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)) {
            return null;
        }

        $candidate = str_contains($image, '/')
            ? JPATH_ROOT . '/' . ltrim($image, '/')
            : JPATH_ROOT . '/media/com_cwmconnect/photos/' . $image;

        $real = realpath($candidate);

        if ($real === false || !is_file($real)) {
            return null;
        }

        // Containment: the resolved real path must stay inside the photo
        // cache or the core media folder (`images/`, where a pre-2.0 value may
        // point), never the wider document root. Each base is resolved with
        // realpath() on its own because `composer link` (and some production
        // setups) symlink media/ out of the install root, so a legitimate
        // photo's real path can live outside JPATH_ROOT.
        $allowedBases = array_filter([
            realpath(JPATH_ROOT . '/media/com_cwmconnect/photos'),
            realpath(JPATH_ROOT . '/images'),
        ]);

        foreach ($allowedBases as $base) {
            if (str_starts_with($real, $base . \DIRECTORY_SEPARATOR)) {
                return $real;
            }
        }

        return null;
    }

    /**
     * Resolve a browser-optimized web variant of a member photo, or null when
     * none exists (caller falls back to {@see resolvePath()} on the original).
     * Prefers WebP when the client accepts it, then the JPEG fallback.
     *
     * The stem comes from the stored `image` value via pathinfo, so only the
     * id/hash survives — no path or extension reaches the filesystem lookup.
     *
     * @param   string  $image         The member `image` column value.
     * @param   string  $size          Variant size (e.g. 'thumb', 'medium').
     * @param   bool    $acceptsWebp    Whether the client sent image/webp.
     *
     * @return  string|null  Absolute path to the variant, or null.
     *
     * @since   2.0.0
     */
    public static function resolveVariant(string $image, string $size, bool $acceptsWebp): ?string
    {
        $stem = pathinfo(trim($image), \PATHINFO_FILENAME);

        if ($stem === '' || !isset(ImageVariants::SIZES[$size])) {
            return null;
        }

        $webDir = realpath(JPATH_ROOT . '/media/com_cwmconnect/photos/web');

        if ($webDir === false) {
            return null;
        }

        foreach ($acceptsWebp ? ['webp', 'jpg'] : ['jpg'] as $format) {
            $real = realpath($webDir . '/' . ImageVariants::variantFilename($stem, $size, $format));

            if ($real !== false && is_file($real) && str_starts_with($real, $webDir . \DIRECTORY_SEPARATOR)) {
                return $real;
            }
        }

        return null;
    }

    /**
     * A member photo's 3:4 thumbnail (300 × 400), made on first use in the
     * photo cache's thumb folder and kept; the original when it can't be
     * made, or null when there is no photo.
     *
     * @param   string  $image  The member's `image` value.
     *
     * @return  string|null  Absolute path.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function thumbnailPath(string $image): ?string
    {
        $image  = trim($image);
        $source = $image !== '' ? self::resolvePath($image) : null;

        if ($source === null) {
            return null;
        }

        $thumb = JPATH_ROOT . '/media/com_cwmconnect/photos/thumb/' . PhotoThumbnailer::thumbFilename($image);

        if (is_file($thumb) || new PhotoThumbnailer()->generate($source, $thumb)) {
            return $thumb;
        }

        return $source;
    }

    /**
     * Load a family-unit row for household-photo serving (id, image,
     * published, access), or null.
     *
     * @param   DatabaseInterface  $db        Database driver.
     * @param   int                $funitId   Family-unit id.
     *
     * @return  object|null
     *
     * @since   2.0.0
     */
    public static function loadHousehold(DatabaseInterface $db, int $funitId): ?object
    {
        if ($funitId <= 0) {
            return null;
        }

        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'image', 'published', 'access']))
            ->from($db->quoteName('#__cwmconnect_familyunit'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $funitId, ParameterType::INTEGER);

        return $db->setQuery($query, 0, 1)->loadObject() ?: null;
    }

    /**
     * Resolve a household family photo to an absolute path — the whole photo's
     * web variant first (WebP when accepted), then the original — under
     * `photos/households/`, or null. Stem comes from pathinfo, so no path or
     * extension from the stored value reaches the filesystem lookup.
     *
     * A family photo is never cropped: its variants keep the whole picture
     * ({@see ImageVariants::WHOLE_SIZES}). Sites that cached a household's
     * photo before that only hold cropped variants, under other names; the
     * whole ones are made from the original the first time they're asked for.
     *
     * @param   string  $image        The family-unit `image` value.
     * @param   string  $size         Variant size, or '' for the original.
     * @param   bool    $acceptsWebp  Whether the client sent image/webp.
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    public static function resolveHouseholdImage(string $image, string $size, bool $acceptsWebp): ?string
    {
        $image    = trim($image);
        $base     = JPATH_ROOT . '/media/com_cwmconnect/photos/households';
        $stem     = pathinfo($image, \PATHINFO_FILENAME);
        $original = self::householdOriginal($image, $base);

        if ($stem === '' || !isset(ImageVariants::WHOLE_SIZES[$size])) {
            return $original;
        }

        $variant = self::householdVariant($base, $stem, $size, $acceptsWebp);

        if ($variant === null && $original !== null) {
            new ImageVariants(whole: true)->generate($original, $base . '/web', $stem);
            $variant = self::householdVariant($base, $stem, $size, $acceptsWebp);
        }

        return $variant ?? $original;
    }

    /**
     * A household photo's whole web variant, or null.
     *
     * @param   string  $base         The households photo folder.
     * @param   string  $stem         The photo's file name without extension.
     * @param   string  $size         Variant size.
     * @param   bool    $acceptsWebp  Whether the client sent image/webp.
     *
     * @return  string|null
     *
     * @since   2.2.0
     */
    private static function householdVariant(string $base, string $stem, string $size, bool $acceptsWebp): ?string
    {
        $webDir = realpath($base . '/web');

        if ($webDir === false) {
            return null;
        }

        foreach ($acceptsWebp ? ['webp', 'jpg'] : ['jpg'] as $format) {
            $real = realpath($webDir . '/' . ImageVariants::variantFilename($stem, $size, $format, true));

            if ($real !== false && is_file($real) && str_starts_with($real, $webDir . \DIRECTORY_SEPARATOR)) {
                return $real;
            }
        }

        return null;
    }

    /**
     * A household photo's original file, or null.
     *
     * @param   string  $image  The family-unit `image` value.
     * @param   string  $base   The households photo folder.
     *
     * @return  string|null
     *
     * @since   2.2.0
     */
    private static function householdOriginal(string $image, string $base): ?string
    {
        if ($image === '' || str_contains($image, '..')
            || !\in_array(strtolower(pathinfo($image, \PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)) {
            return null;
        }

        $real     = realpath($base . '/' . $image);
        $baseReal = realpath($base);

        return ($real !== false && is_file($real) && $baseReal !== false && str_starts_with($real, $baseReal . \DIRECTORY_SEPARATOR))
            ? $real
            : null;
    }

    /**
     * Absolute path to the "no photo available" placeholder, or null.
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    public static function placeholderPath(): ?string
    {
        $path = JPATH_ROOT . '/media/com_cwmconnect/images/200-photo_not_available.jpg';

        return is_file($path) ? $path : null;
    }

    /**
     * MIME type for a served image, by extension.
     *
     * @param   string  $path
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public static function contentType(string $path): string
    {
        return match (strtolower(pathinfo($path, \PATHINFO_EXTENSION))) {
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }

    /**
     * Load the visibility-relevant columns of a member row by id.
     *
     * @param   DatabaseInterface  $db
     * @param   int                $id
     *
     * @return  object|null
     *
     * @since   2.0.0
     */
    public static function loadMember(DatabaseInterface $db, int $id): ?object
    {
        if ($id <= 0) {
            return null;
        }

        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'image', 'published', 'display_in_directory', 'is_child', 'directory_scope', 'funitid', 'hidden_fields', 'access']))
            ->from($db->quoteName('#__cwmconnect_details'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        return $db->setQuery($query)->loadObject() ?: null;
    }

    /**
     * The household (funitid) of the member row paired to a Joomla user, or
     * null when the user has no paired record.
     *
     * @param   DatabaseInterface  $db
     * @param   int                $userId
     *
     * @return  int|null
     *
     * @since   2.0.0
     */
    public static function householdId(DatabaseInterface $db, int $userId): ?int
    {
        if ($userId <= 0) {
            return null;
        }

        $query = $db->createQuery()
            ->select($db->quoteName('funitid'))
            ->from($db->quoteName('#__cwmconnect_details'))
            ->where($db->quoteName('user_id') . ' = :uid')
            ->bind(':uid', $userId, ParameterType::INTEGER);

        $funitid = $db->setQuery($query, 0, 1)->loadResult();

        return $funitid !== null ? (int) $funitid : null;
    }

    /**
     * Stream an image file to the browser with private caching, then close
     * the application.
     *
     * @param   CMSApplicationInterface  $app
     * @param   string                   $path
     *
     * @return  void
     *
     * @since   2.0.0
     */
    public static function stream(CMSApplicationInterface $app, string $path): void
    {
        $app->setHeader('Content-Type', self::contentType($path), true);
        $app->setHeader('X-Content-Type-Options', 'nosniff', true);
        $app->setHeader('Content-Length', (string) (filesize($path) ?: 0), true);
        // Photos are access-gated, so cache privately (browser only). A
        // day-long cache spares the proxy on busy directory pages while
        // keeping a re-synced photo (same filename) fresh within a day. Vary
        // on Accept so a WebP response is never reused for a JPEG-only client.
        $app->setHeader('Cache-Control', 'private, max-age=86400', true);
        $app->setHeader('Vary', 'Accept', true);
        $app->sendHeaders();

        readfile($path);

        $app->close();
    }
}
