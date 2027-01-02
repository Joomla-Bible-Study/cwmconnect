<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Install;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * What earlier builds installed and this one no longer ships.
 *
 * Joomla's update copies each of the package's folders over the installed
 * one, but it never deletes a file that has gone from the package. So a file
 * a change deletes or renames stays on every updated site until it is listed
 * here, and the component's install script removes the list on update.
 *
 * Paths are from the site root, as Joomla installs them. ObsoleteFilesTest
 * refuses an entry the package still ships, and anything in the photo cache.
 *
 * @since  2.0.1
 */
final readonly class ObsoleteFiles
{
    /**
     * Files to delete.
     *
     * @var    list<string>
     * @since  2.0.1
     */
    public const array FILES = [
        // Builds before the first release installed it. The custom-field
        // writer that replaced it writes the values directly.
        '/administrator/components/com_cwmconnect/src/Service/Pc/FieldsHelperWriter.php',
        // Leaflet.markercluster 2.0 dropped its animation stylesheet; the
        // animations moved into the script.
        '/media/com_cwmconnect/vendor/leaflet.markercluster/MarkerCluster.css',
        // Layouts no template ever rendered.
        '/components/com_cwmconnect/layouts/cwmconnect/pageheader.php',
        '/components/com_cwmconnect/layouts/cwmconnect/sectioncard.php',
        // The Info page: what it said is on the dashboard now.
        '/administrator/components/com_cwmconnect/src/Controller/InfoController.php',
    ];

    /**
     * Folders to delete, with everything in them.
     *
     * @var    list<string>
     * @since  2.0.1
     */
    public const array FOLDERS = [
        // The Info page's view and template.
        '/administrator/components/com_cwmconnect/src/View/Info',
        '/administrator/components/com_cwmconnect/tmpl/info',
    ];

    /**
     * @param   string        $root     The site root.
     * @param   list<string>  $files    Files to delete, from the root.
     * @param   list<string>  $folders  Folders to delete, from the root.
     *
     * @since   2.0.1
     */
    public function __construct(
        private string $root,
        private array $files = self::FILES,
        private array $folders = self::FOLDERS,
    ) {}

    /**
     * Delete whichever listed files and folders are present.
     *
     * A path whose folder leads out of the site root through a symlink is left
     * alone. A linked development site has such links into the source tree,
     * and a deletion there would reach the repository.
     *
     * @return  array{removed: list<string>, failed: list<string>, skipped: list<string>}
     *          The listed paths that were deleted, that could not be deleted,
     *          and that lead out of the site.
     *
     * @since   2.0.1
     */
    public function remove(): array
    {
        $result = ['removed' => [], 'failed' => [], 'skipped' => []];
        $root   = realpath($this->root);

        if ($root === false) {
            return $result;
        }

        foreach ($this->files as $path) {
            $full = $this->root . $path;

            if (!is_file($full) && !is_link($full)) {
                continue;
            }

            if (!$this->isInside(\dirname($full), $root)) {
                $result['skipped'][] = $path;

                continue;
            }

            $gone = @unlink($full) && !file_exists($full);

            $result[$gone ? 'removed' : 'failed'][] = $path;
        }

        foreach ($this->folders as $path) {
            $full = $this->root . $path;

            if (!is_dir($full) || is_link($full)) {
                continue;
            }

            if (!$this->isInside($full, $root)) {
                $result['skipped'][] = $path;

                continue;
            }

            $result[$this->deleteFolder($full) ? 'removed' : 'failed'][] = $path;
        }

        return $result;
    }

    /**
     * Whether a folder, with every link on the way to it resolved, is inside
     * the site root.
     *
     * @param   string  $folder  The folder.
     * @param   string  $root    The site root, resolved.
     *
     * @return  bool
     *
     * @since   2.0.1
     */
    private function isInside(string $folder, string $root): bool
    {
        $real = realpath($folder);

        return $real !== false && str_starts_with($real . '/', $root . '/');
    }

    /**
     * Delete a folder and what is in it. A link inside is deleted as a link;
     * what it points to is never touched.
     *
     * @param   string  $folder  The folder.
     *
     * @return  bool  Whether the folder is gone.
     *
     * @since   2.0.1
     */
    private function deleteFolder(string $folder): bool
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            $path = $entry->getPathname();

            if ($entry->isLink() || !$entry->isDir()) {
                @unlink($path);
            } else {
                @rmdir($path);
            }
        }

        @rmdir($folder);

        return !file_exists($folder);
    }
}
