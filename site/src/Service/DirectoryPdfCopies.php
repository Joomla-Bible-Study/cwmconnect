<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Service;

use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryViewer;
use CWM\Component\Cwmconnect\Site\Helper\RenderHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The prepared copies of the printed directory, so a member doesn't wait for
 * the PDF to be built each time.
 *
 * There are two kinds: the staff copy (what church leadership sees) and the
 * members copy (what the general membership sees: everyone's choices applied,
 * no children). A copy is also kept per set of view levels, since a member's
 * own levels decide which rows they may see.
 *
 * A copy is served only while its fingerprint matches what the book would hold
 * now: the rows as the viewer sees them, the options, the version and the day.
 * A copy that no longer matches is deleted as soon as that is noticed, and all
 * copies are deleted when a member is erased, hides a detail, or is synced.
 *
 * The files sit in the site's tmp folder, under random names held only in the
 * database, behind deny rules for the servers that read them; they are served
 * only through the directory's own gated views.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DirectoryPdfCopies
{
    /**
     * The staff copy.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public const STAFF = 'staff';

    /**
     * The members copy.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public const MEMBERS = 'members';

    /**
     * How long a build may hold the lock before another may take it over, in seconds.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    public const LOCK_SECONDS = 600;

    /**
     * @param   DatabaseInterface  $db       The database.
     * @param   string             $tmpPath  The site's tmp folder.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(private readonly DatabaseInterface $db, private readonly string $tmpPath) {}

    /**
     * The key a copy is kept under: its kind and its view levels.
     *
     * @param   string     $kind    {@see self::STAFF} or {@see self::MEMBERS}.
     * @param   list<int>  $levels  The view levels it is for.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function key(string $kind, array $levels): string
    {
        $levels = array_values(array_unique(array_map('intval', $levels)));
        sort($levels);

        return $kind . '-' . substr(hash('sha256', implode(',', $levels)), 0, 24);
    }

    /**
     * What a copy is built from, as one hash: everything the book would hold
     * for its viewer, the component's options and version, the day (the book
     * prints its date), and the photos behind the rows, which keep their file
     * names when they change.
     *
     * @param   DirectoryPdfPresenter  $presenter  What the book would hold now.
     * @param   Registry               $params     The component's options.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public function fingerprint(DirectoryPdfPresenter $presenter, Registry $params): string
    {
        $db = $this->db;

        $members = $db->setQuery(
            $db->createQuery()
                ->select('COUNT(*), MAX(' . $db->quoteName('modified') . '), SUM(CRC32(CONCAT_WS(' . $db->quote('|') . ', '
                    . implode(', ', $db->quoteName(['id', 'image', 'image_hash', 'hidden_fields', 'published', 'display_in_directory'])) . ')))')
                ->from($db->quoteName('#__cwmconnect_details')),
        )->loadRow();

        $households = $db->setQuery(
            $db->createQuery()
                ->select('COUNT(*), MAX(' . $db->quoteName('modified') . '), SUM(CRC32(CONCAT_WS(' . $db->quote('|') . ', '
                    . implode(', ', $db->quoteName(['id', 'image', 'published'])) . ')))')
                ->from($db->quoteName('#__cwmconnect_familyunit')),
        )->loadRow();

        $version = (string) $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('manifest_cache'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_cwmconnect'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component')),
        )->loadResult();

        return hash('sha256', (string) json_encode([
            get_object_vars($presenter),
            $params->toArray(),
            $members,
            $households,
            json_decode($version, true)['version'] ?? '',
            gmdate('Y-m-d'),
        ], \JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * A copy of the book for a kind of viewer and their view levels: the
     * prepared one when it still matches, else a new one, built and kept.
     * While another request builds the same copy, this one waits for it,
     * for up to a minute, rather than building it twice.
     *
     * @param   DirectoryPdfBuilder  $builder  Loads and renders the book.
     * @param   Registry             $params   The component's options.
     * @param   string               $kind     {@see self::STAFF} or {@see self::MEMBERS}.
     * @param   list<int>            $levels   The view levels it is for.
     *
     * @return  array{path: string, built: bool}  The file, and whether it was built just now.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function obtain(DirectoryPdfBuilder $builder, Registry $params, string $kind, array $levels): array
    {
        $presenter   = $builder->prepare(DirectoryPdfBuilder::model($kind, $levels));
        $key         = self::key($kind, $levels);
        $fingerprint = $this->fingerprint($presenter, $params);

        if (($path = $this->fresh($key, $fingerprint)) !== null) {
            return ['path' => $path, 'built' => false];
        }

        $locked = $this->lock($key, $kind);

        for ($waited = 0; !$locked && $waited < 60; $waited += 2) {
            sleep(2);

            if (($path = $this->fresh($key, $fingerprint)) !== null) {
                return ['path' => $path, 'built' => false];
            }

            $locked = $this->lock($key, $kind);
        }

        try {
            return ['path' => $this->store($key, $kind, $fingerprint, $builder->render($presenter)), 'built' => true];
        } finally {
            if ($locked) {
                $this->unlock($key);
            }
        }
    }

    /**
     * The file of a copy that matches its fingerprint, or null. A copy that
     * no longer matches is deleted here, so it never stays on disk.
     *
     * @param   string  $key          {@see self::key()}.
     * @param   string  $fingerprint  {@see self::fingerprint()}.
     *
     * @return  string|null  The file's path.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function fresh(string $key, string $fingerprint): ?string
    {
        $row = $this->row($key);

        if ($row === null || $row->file === '') {
            return null;
        }

        $path = $this->folder() . '/' . $row->file;

        if (hash_equals((string) $row->fingerprint, $fingerprint) && is_file($path)) {
            return $path;
        }

        $this->forget($key, (string) $row->file);

        return null;
    }

    /**
     * Keep a newly built copy, and delete the one it replaces.
     *
     * @param   string  $key          {@see self::key()}.
     * @param   string  $kind         {@see self::STAFF} or {@see self::MEMBERS}.
     * @param   string  $fingerprint  {@see self::fingerprint()}.
     * @param   string  $pdf          The PDF.
     *
     * @return  string  The file's path.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function store(string $key, string $kind, string $fingerprint, string $pdf): string
    {
        $folder = $this->folder();
        $file   = bin2hex(random_bytes(16)) . '.pdf';
        $path   = $folder . '/' . $file;

        if (file_put_contents($path . '.part', $pdf, \LOCK_EX) === false || !rename($path . '.part', $path)) {
            @unlink($path . '.part');

            throw new \RuntimeException('The prepared directory could not be saved.');
        }

        $old = $this->row($key);
        $db  = $this->db;

        $db->setQuery(
            'INSERT INTO ' . $db->quoteName('#__cwmconnect_pdf_copies')
            . ' (' . implode(', ', $db->quoteName(['copy_key', 'kind', 'file', 'fingerprint', 'pages', 'built_at'])) . ')'
            . ' VALUES (' . implode(', ', [$db->quote($key), $db->quote($kind), $db->quote($file), $db->quote($fingerprint),
                (string) self::pageCount($pdf), 'UTC_TIMESTAMP()']) . ')'
            . ' ON DUPLICATE KEY UPDATE ' . implode(', ', [
                $db->quoteName('kind') . ' = VALUES(' . $db->quoteName('kind') . ')',
                $db->quoteName('file') . ' = VALUES(' . $db->quoteName('file') . ')',
                $db->quoteName('fingerprint') . ' = VALUES(' . $db->quoteName('fingerprint') . ')',
                $db->quoteName('pages') . ' = VALUES(' . $db->quoteName('pages') . ')',
                $db->quoteName('built_at') . ' = VALUES(' . $db->quoteName('built_at') . ')',
            ]),
        )->execute();

        if ($old !== null && $old->file !== '' && $old->file !== $file) {
            $this->deleteFile((string) $old->file);
        }

        return $path;
    }

    /**
     * Take the build lock of a copy, unless another build holds it and
     * hasn't run longer than {@see self::LOCK_SECONDS}.
     *
     * @param   string  $key   {@see self::key()}.
     * @param   string  $kind  {@see self::STAFF} or {@see self::MEMBERS}.
     *
     * @return  bool  Whether the lock is now this build's.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function lock(string $key, string $kind): bool
    {
        $db = $this->db;

        $db->setQuery(
            'INSERT IGNORE INTO ' . $db->quoteName('#__cwmconnect_pdf_copies')
            . ' (' . implode(', ', $db->quoteName(['copy_key', 'kind'])) . ') VALUES (' . $db->quote($key) . ', ' . $db->quote($kind) . ')',
        )->execute();

        $db->setQuery(
            $db->createQuery()
                ->update($db->quoteName('#__cwmconnect_pdf_copies'))
                ->set($db->quoteName('building_since') . ' = UTC_TIMESTAMP()')
                ->where($db->quoteName('copy_key') . ' = :key')
                ->where('(' . $db->quoteName('building_since') . ' IS NULL OR ' . $db->quoteName('building_since')
                    . ' < UTC_TIMESTAMP() - INTERVAL ' . self::LOCK_SECONDS . ' SECOND)')
                ->bind(':key', $key),
        )->execute();

        return $db->getAffectedRows() === 1;
    }

    /**
     * Release the build lock of a copy.
     *
     * @param   string  $key  {@see self::key()}.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function unlock(string $key): void
    {
        $db = $this->db;

        $db->setQuery(
            $db->createQuery()
                ->update($db->quoteName('#__cwmconnect_pdf_copies'))
                ->set($db->quoteName('building_since') . ' = NULL')
                ->where($db->quoteName('copy_key') . ' = :key')
                ->bind(':key', $key),
        )->execute();
    }

    /**
     * Delete every prepared copy: after a member is erased, hides a detail,
     * or is synced, a copy may hold what it no longer may. Best-effort: it
     * never stops what called it.
     *
     * @return  int  How many files were deleted.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function purge(): int
    {
        $deleted = 0;

        try {
            $db = $this->db;

            foreach ($db->setQuery($db->createQuery()->select($db->quoteName('file'))->from($db->quoteName('#__cwmconnect_pdf_copies')))->loadColumn() ?: [] as $file) {
                $deleted += $this->deleteFile((string) $file) ? 1 : 0;
            }

            $db->setQuery($db->createQuery()->delete($db->quoteName('#__cwmconnect_pdf_copies')))->execute();

            // A file the table lost track of goes too.
            foreach (glob($this->folder() . '/*.pdf*') ?: [] as $path) {
                $deleted += is_file($path) && !is_link($path) && @unlink($path) ? 1 : 0;
            }
        } catch (\Throwable) {
            // Nothing to purge on a site whose table isn't there yet.
        }

        return $deleted;
    }

    /**
     * {@see self::purge()} for the site's own copies, from anywhere: an
     * erasure, a save, a sync. Best-effort: it never stops what called it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function purgeAll(): void
    {
        try {
            new self(
                Factory::getContainer()->get(DatabaseInterface::class),
                (string) Factory::getApplication()->get('tmp_path', sys_get_temp_dir()),
            )->purge();
        } catch (\Throwable) {
            // No application or database to purge through.
        }
    }

    /**
     * The prepared copies, for the administrator's page: kind, pages and when
     * each was built.
     *
     * @return  list<object>
     *
     * @since   __DEPLOY_VERSION__
     */
    public function copies(): array
    {
        $db = $this->db;

        return $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName(['copy_key', 'kind', 'pages', 'built_at', 'building_since']))
                ->from($db->quoteName('#__cwmconnect_pdf_copies'))
                ->where($db->quoteName('file') . ' <> ' . $db->quote(''))
                ->order($db->quoteName('kind') . ' DESC'),
        )->loadObjectList() ?: [];
    }

    /**
     * The copy a user is given: the staff copy when they may see every
     * member's details, else the members copy; for their own view levels.
     * Decided from who they are, never from the request.
     *
     * @param   User|null          $user  The signed-in user.
     * @param   DatabaseInterface  $db    The database.
     *
     * @return  array{0: string, 1: list<int>}  The kind and the view levels.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function forUser(?User $user, DatabaseInterface $db): array
    {
        return [
            DirectoryViewer::forUser($user, $db)->seesAll ? self::STAFF : self::MEMBERS,
            array_values(array_map('intval', RenderHelper::viewLevels($user))),
        ];
    }

    /**
     * The view levels a user group holds, with those of the groups it sits
     * in, as Joomla works out a user's: what a members copy for that group
     * may show.
     *
     * @param   DatabaseInterface  $db     The database.
     * @param   int                $group  The user group.
     *
     * @return  list<int>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function levelsForGroup(DatabaseInterface $db, int $group): array
    {
        $groups = array_map('intval', $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('p.id'))
                ->from($db->quoteName('#__usergroups', 'g'))
                ->join('INNER', $db->quoteName('#__usergroups', 'p') . ' ON p.lft <= g.lft AND p.rgt >= g.rgt')
                ->where($db->quoteName('g.id') . ' = :group')
                ->bind(':group', $group, ParameterType::INTEGER),
        )->loadColumn() ?: []);

        $levels = [];

        foreach ($db->setQuery($db->createQuery()->select($db->quoteName(['id', 'rules']))->from($db->quoteName('#__viewlevels')))->loadObjectList() ?: [] as $level) {
            $rules = json_decode((string) $level->rules, true);

            if (\is_array($rules) && array_intersect(array_map('intval', $rules), $groups) !== []) {
                $levels[] = (int) $level->id;
            }
        }

        sort($levels);

        return $levels;
    }

    /**
     * The pages of a PDF, as its page tree counts them.
     *
     * @param   string  $pdf
     *
     * @return  int
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function pageCount(string $pdf): int
    {
        return preg_match_all('#/Type\s*/Page\b#', $pdf);
    }

    /**
     * The folder the copies are kept in, made with its deny rules when missing.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public function folder(): string
    {
        $folder = rtrim($this->tmpPath, '/\\') . '/cwmconnect-pdf';

        if (!is_dir($folder)) {
            @mkdir($folder, 0o750, true);
        }

        $guards = [
            '.htaccess'  => "# The directory's prepared PDFs: never served from here.\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n",
            'web.config' => "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<configuration>\n    <system.webServer>\n        <security>\n            <requestFiltering>\n                <hiddenSegments>\n                    <add segment=\"cwmconnect-pdf\" />\n                </hiddenSegments>\n            </requestFiltering>\n        </security>\n    </system.webServer>\n</configuration>\n",
            'index.html' => "<!DOCTYPE html><title></title>\n",
        ];

        foreach ($guards as $name => $content) {
            if (!is_file($folder . '/' . $name)) {
                @file_put_contents($folder . '/' . $name, $content);
            }
        }

        return $folder;
    }

    /**
     * A copy's row, or null.
     *
     * @param   string  $key  {@see self::key()}.
     *
     * @return  object|null
     *
     * @since   __DEPLOY_VERSION__
     */
    private function row(string $key): ?object
    {
        $db = $this->db;

        return $db->setQuery(
            $db->createQuery()
                ->select('*')
                ->from($db->quoteName('#__cwmconnect_pdf_copies'))
                ->where($db->quoteName('copy_key') . ' = :key')
                ->bind(':key', $key),
        )->loadObject() ?: null;
    }

    /**
     * Drop a copy that no longer matches: its file, and its row's note of it.
     *
     * @param   string  $key   {@see self::key()}.
     * @param   string  $file  The copy's file name.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function forget(string $key, string $file): void
    {
        $this->deleteFile($file);

        $db = $this->db;

        $db->setQuery(
            $db->createQuery()
                ->update($db->quoteName('#__cwmconnect_pdf_copies'))
                ->set($db->quoteName('file') . ' = ' . $db->quote(''))
                ->set($db->quoteName('fingerprint') . ' = ' . $db->quote(''))
                ->where($db->quoteName('copy_key') . ' = :key')
                ->bind(':key', $key),
        )->execute();
    }

    /**
     * Delete a copy's file; only a name this class made is accepted.
     *
     * @param   string  $file  The file name.
     *
     * @return  bool  Whether a file was deleted.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function deleteFile(string $file): bool
    {
        if (preg_match('/^[0-9a-f]{32}\.pdf$/', $file) !== 1) {
            return false;
        }

        $path = $this->folder() . '/' . $file;

        return is_file($path) && !is_link($path) && @unlink($path);
    }
}
