<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Image\ImageVariants;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Renames the photo caches made before their names were keyed.
 *
 * Earlier versions named each cached photo by Planning Center id. The cache
 * folder sits in the web root, and nginx ignores the `.htaccess` that closes
 * it, so there anyone could fetch a member's photo by counting ids. Now each
 * name comes from {@see PhotoFileNames}, and the update renames what is
 * already cached:
 *
 * - For every member or household whose `image` is still `<id>.<ext>`, the
 *   original, its web copies and its thumbnails take the keyed name, and the
 *   row's `image` follows once the original has moved.
 * - Any file still named by id afterwards belongs to no row, and is deleted.
 *
 * It is safe to run again. A file already renamed is left alone, and an old
 * file whose renamed twin exists is deleted instead of overwriting it. Rows
 * whose `image` is anything else, such as a photo picked from Media, are
 * never touched.
 *
 * @since  __DEPLOY_VERSION__
 */
final readonly class LegacyPhotoNames
{
    /**
     * The extensions the cache writes for an original photo.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string EXTENSIONS = 'jpg|jpeg|png|gif|webp';

    /**
     * @param   DatabaseInterface  $db          The site database.
     * @param   string             $root        Absolute path to the photo cache (`photos`).
     * @param   PhotoFileNames     $people      Names for people's photos.
     * @param   PhotoFileNames     $households  Names for household photos.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(
        private DatabaseInterface $db,
        private string $root,
        private PhotoFileNames $people,
        private PhotoFileNames $households,
    ) {}

    /**
     * Rename every legacy cache, update the rows that name them, and delete
     * the id-named files left over.
     *
     * @return  array{rows: int, files: int, removed: int}  Rows updated, files
     *                                                     renamed, leftover
     *                                                     files deleted.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function migrate(): array
    {
        $rows  = 0;
        $files = 0;

        foreach ([['#__cwmconnect_details', 'pc_person_id'], ['#__cwmconnect_familyunit', 'pc_household_id']] as [$table, $idColumn]) {
            foreach ($this->rowsWithAnImage($table, $idColumn) as $row) {
                $moved = $table === '#__cwmconnect_details'
                    ? $this->renamePerson((int) $row->pc_id, (string) $row->image)
                    : $this->renameHousehold((int) $row->pc_id, (string) $row->image);

                if ($moved === null) {
                    continue;
                }

                $this->setImage($table, (int) $row->id, $moved['image']);
                $rows++;
                $files += $moved['files'];
            }
        }

        return ['rows' => $rows, 'files' => $files, 'removed' => $this->removeLeftovers($this->referencedStems())];
    }

    /**
     * Rename one person's cached files: the original, its web copies and its
     * thumbnail.
     *
     * @param   int     $pcPersonId  Planning Center person id.
     * @param   string  $image       The member's `image` value.
     *
     * @return  array{image: string, files: int}|null  The new `image` value and
     *                                                 how many files moved, or
     *                                                 null when `image` isn't
     *                                                 `<id>.<ext>` or the original
     *                                                 isn't there under either name.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function renamePerson(int $pcPersonId, string $image): ?array
    {
        return $this->rename($this->root, $pcPersonId, $image, $this->people->stem($pcPersonId), []);
    }

    /**
     * Rename one household's cached files: the original, its web copies, its
     * thumbnail and the printed directory's thumbnails of it.
     *
     * @param   int     $pcHouseholdId  Planning Center household id.
     * @param   string  $image          The household's `image` value.
     *
     * @return  array{image: string, files: int}|null  As {@see renamePerson()}.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function renameHousehold(int $pcHouseholdId, string $image): ?array
    {
        return $this->rename(
            $this->root . '/households',
            $pcHouseholdId,
            $image,
            $this->households->stem($pcHouseholdId),
            CachedHouseholdPhotos::PRINT_PREFIXES,
        );
    }

    /**
     * Delete the files under the cache that are still named by id and that no
     * row names. Only the exact names the cache used are matched, so the
     * `.htaccess`, `web.config`, the printed directory's placeholders and the
     * thumbnails of photos picked from Media are never touched.
     *
     * @param   array<string, true>  $keep  Id stems a row still names.
     *
     * @return  int  How many files were deleted.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function removeLeftovers(array $keep): int
    {
        $sizes   = implode('|', array_keys(ImageVariants::SIZES));
        $formats = implode('|', ImageVariants::FORMATS);
        $deleted = 0;

        $patterns = [
            ''                => '/^(\d+)\.(?:' . self::EXTENSIONS . ')(?:\.tmp)?$/',
            'web'             => '/^(\d+)-(?:' . $sizes . ')\.(?:' . $formats . ')$/',
            'thumb'           => '/^(?:hhn?-)?(\d+)\.jpg$/',
            'households'      => '/^(\d+)\.(?:' . self::EXTENSIONS . ')(?:\.tmp)?$/',
            'households/web'  => '/^(\d+)-(?:' . $sizes . ')\.(?:' . $formats . ')$/',
            'households/thumb' => '/^(\d+)\.jpg$/',
        ];

        foreach ($patterns as $dir => $pattern) {
            $path  = rtrim($this->root . '/' . $dir, '/');
            $names = is_dir($path) ? (scandir($path) ?: []) : [];

            foreach ($names as $name) {
                if (preg_match($pattern, $name, $match) !== 1 || isset($keep[$match[1]])) {
                    continue;
                }

                $file = $path . '/' . $name;

                if (is_file($file) && !is_link($file) && @unlink($file)) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    /**
     * Move one set of cached files from the id's name to the keyed one.
     *
     * @param   string        $dir       The folder holding the original (`photos`
     *                                   or `photos/households`), with `web/` and
     *                                   `thumb/` inside.
     * @param   int           $id        The Planning Center id.
     * @param   string        $image     The row's `image` value.
     * @param   string        $stem      The keyed name.
     * @param   list<string>  $prefixes  The printed directory's thumbnail
     *                                   prefixes, kept in `photos/thumb`.
     *
     * @return  array{image: string, files: int}|null
     *
     * @since   __DEPLOY_VERSION__
     */
    private function rename(string $dir, int $id, string $image, string $stem, array $prefixes): ?array
    {
        if ($id <= 0 || preg_match('/^' . $id . '\.(' . self::EXTENSIONS . ')$/', $image, $match) !== 1) {
            return null;
        }

        $newImage = $stem . '.' . $match[1];
        $moved    = $this->move($dir . '/' . $image, $dir . '/' . $newImage);

        if (!$moved && !is_file($dir . '/' . $newImage)) {
            return null;
        }

        $files = (int) $moved;

        foreach (array_keys(ImageVariants::SIZES) as $size) {
            foreach (ImageVariants::FORMATS as $format) {
                $files += (int) $this->move(
                    $dir . '/web/' . ImageVariants::variantFilename((string) $id, $size, $format),
                    $dir . '/web/' . ImageVariants::variantFilename($stem, $size, $format),
                );
            }
        }

        $oldThumb = PhotoThumbnailer::thumbFilename($image);
        $newThumb = PhotoThumbnailer::thumbFilename($newImage);
        $files += (int) $this->move($dir . '/thumb/' . $oldThumb, $dir . '/thumb/' . $newThumb);

        foreach ($prefixes as $prefix) {
            $files += (int) $this->move($this->root . '/thumb/' . $prefix . $oldThumb, $this->root . '/thumb/' . $prefix . $newThumb);
        }

        return ['image' => $newImage, 'files' => $files];
    }

    /**
     * Move a file to a new name. When something is already there, keep it and
     * delete the old file instead.
     *
     * @param   string  $from  The old path.
     * @param   string  $to    The new path.
     *
     * @return  bool  True when the file now has the new name because of this move.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function move(string $from, string $to): bool
    {
        if (!is_file($from) || is_link($from)) {
            return false;
        }

        if (is_file($to)) {
            @unlink($from);

            return false;
        }

        return @rename($from, $to);
    }

    /**
     * The rows of one table that have a Planning Center id and an image.
     *
     * @param   string  $table     The table.
     * @param   string  $idColumn  Its Planning Center id column.
     *
     * @return  list<object>  Each with `id`, `pc_id` and `image`.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function rowsWithAnImage(string $table, string $idColumn): array
    {
        $query = $this->db->createQuery()
            ->select([$this->db->quoteName('id'), $this->db->quoteName($idColumn, 'pc_id'), $this->db->quoteName('image')])
            ->from($this->db->quoteName($table))
            ->where($this->db->quoteName($idColumn) . ' > 0')
            ->where($this->db->quoteName('image') . ' <> ' . $this->db->quote(''));

        return $this->db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * Point a row at its renamed photo.
     *
     * @param   string  $table  The table.
     * @param   int     $id     The row id.
     * @param   string  $image  The new `image` value.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function setImage(string $table, int $id, string $image): void
    {
        $query = $this->db->createQuery()
            ->update($this->db->quoteName($table))
            ->set($this->db->quoteName('image') . ' = :image')
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':image', $image)
            ->bind(':id', $id, ParameterType::INTEGER);

        $this->db->setQuery($query)->execute();
    }

    /**
     * The id stems rows still name after the renaming, whose files must stay.
     *
     * @return  array<string, true>
     *
     * @since   __DEPLOY_VERSION__
     */
    private function referencedStems(): array
    {
        $keep = [];

        foreach (['#__cwmconnect_details', '#__cwmconnect_familyunit'] as $table) {
            $query = $this->db->createQuery()
                ->select($this->db->quoteName('image'))
                ->from($this->db->quoteName($table))
                ->where($this->db->quoteName('image') . ' <> ' . $this->db->quote(''));

            foreach ($this->db->setQuery($query)->loadColumn() ?: [] as $image) {
                if (preg_match('/^(\d+)\.(?:' . self::EXTENSIONS . ')$/', (string) $image, $match) === 1) {
                    $keep[$match[1]] = true;
                }
            }
        }

        return $keep;
    }
}
