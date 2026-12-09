<?php

/**
 * @package    Cwmconnect
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\Install\ObsoleteFiles;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\LegacyPhotoNames;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoFileNames;
use CWM\Component\Cwmconnect\Administrator\Service\Search\FinderSearchIndex;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Table\Menu;
use Joomla\Database\ParameterType;

/**
 * Script file for com_cwmconnect.
 *
 * Companion extensions (mod_birthdayanniversary, plg_finder_cwmconnect) ship
 * via the pkg_cwmconnect package wrapper, so the legacy in-script
 * "installation_queue" sub-extension installer is gone. Schema lives in
 * sql/install.mysql.utf8.sql and per-version updates under sql/updates/mysql/.
 *
 * @since  2.0.0
 */
class Com_cwmconnectInstallerScript
{
    /**
     * Minimum PHP version required.
     *
     * @since  2.0.0
     */
    protected string $minimumPhp = '8.4.0';

    /**
     * Minimum Joomla version required. The tables call Table::getDatabase(),
     * which Joomla 5.4.0 added. The package's install script checks the same
     * version first, before any part of the package installs.
     *
     * @since  2.0.0
     */
    protected string $minimumJoomla = '5.4.0';

    /**
     * Method to install the extension.
     *
     * @since  2.0.0
     */
    public function install(InstallerAdapter $adapter): bool
    {
        return true;
    }

    /**
     * Method to uninstall the extension.
     *
     * @since  2.0.0
     */
    public function uninstall(InstallerAdapter $adapter): bool
    {
        return true;
    }

    /**
     * Method to update the extension.
     *
     * @since  2.0.0
     */
    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    /**
     * Function called before extension installation/update/removal.
     *
     * @param  string  $route  Which action is happening (install|uninstall|update)
     *
     * @since  2.0.0
     */
    public function preflight(string $route, InstallerAdapter $adapter): bool
    {
        if (version_compare(PHP_VERSION, $this->minimumPhp, '<')) {
            Factory::getApplication()->enqueueMessage(
                Text::sprintf('COM_CWMCONNECT requires PHP %s or later. You are running PHP %s.', $this->minimumPhp, PHP_VERSION),
                'error'
            );

            return false;
        }

        if (version_compare(JVERSION, $this->minimumJoomla, '<')) {
            Factory::getApplication()->enqueueMessage(
                Text::sprintf('COM_CWMCONNECT requires Joomla %s or later.', $this->minimumJoomla),
                'error'
            );

            return false;
        }

        return true;
    }

    /**
     * Function called after extension installation/update/removal.
     *
     * @param  string  $route  Which action is happening (install|uninstall|update)
     *
     * @since  2.0.0
     */
    public function postflight(string $route, InstallerAdapter $adapter): bool
    {
        if ($route === 'install' || $route === 'update') {
            $this->ensureHiddenMenu();
            $this->removePublicExports();
        }

        if ($route === 'update') {
            $this->removeChildrenFromSearch();
            $this->renameLegacyPhotos();
            $this->removeObsoleteFiles();
        }

        // The version comes from the manifest being installed, so the message
        // stays right from one release to the next.
        $version = (string) $adapter->getManifest()->version;

        if ($route === 'install') {
            Factory::getApplication()->enqueueMessage(
                'CWM Connect ' . $version . ' has been installed successfully.',
                'message'
            );
        }

        if ($route === 'update') {
            Factory::getApplication()->enqueueMessage(
                'CWM Connect has been updated to version ' . $version . '.',
                'message'
            );
        }

        return true;
    }

    /**
     * Delete the directory PDFs that earlier versions saved in the public
     * media folder, where anyone could download them. They hold members'
     * details. PDFs are now kept privately, so the folder has no use.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function removePublicExports(): void
    {
        $folder = JPATH_ROOT . '/media/com_cwmconnect/exports';

        if (!is_dir($folder)) {
            return;
        }

        foreach (scandir($folder) ?: [] as $name) {
            if (is_file($folder . '/' . $name)) {
                @unlink($folder . '/' . $name);
            }
        }

        @rmdir($folder);
    }

    /**
     * Delete what earlier builds installed and this one no longer ships (see
     * ObsoleteFiles). Joomla's update copies each folder over the installed
     * one but never deletes a file that has gone from it. A file that can't be
     * deleted only warns: the update itself has succeeded.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function removeObsoleteFiles(): void
    {
        try {
            $failed = new ObsoleteFiles(JPATH_ROOT)->remove()['failed'];
        } catch (\Throwable $e) {
            $failed = [$e->getMessage()];
        }

        if ($failed !== []) {
            Factory::getApplication()->enqueueMessage(
                'CWM Connect could not delete files it no longer uses: ' . implode(', ', $failed)
                . '. They do no harm, and can be deleted by hand.',
                'warning'
            );
        }
    }

    /**
     * Rename the photos earlier versions cached under Planning Center ids. On
     * a server that ignores the cache folder's `.htaccess`, such as nginx,
     * anyone could fetch those by counting ids (see LegacyPhotoNames). A
     * failure must not fail the update, so it is named in a warning instead.
     * The sync downloads any photo it can't find under its new name again.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function renameLegacyPhotos(): void
    {
        try {
            new LegacyPhotoNames(
                Factory::getContainer()->get('DatabaseDriver'),
                JPATH_ROOT . '/media/com_cwmconnect/photos',
                PhotoFileNames::forSite(PhotoFileNames::PERSON),
                PhotoFileNames::forSite(PhotoFileNames::HOUSEHOLD),
            )->migrate();
        } catch (\Throwable $e) {
            Factory::getApplication()->enqueueMessage(
                'Cached member photos could not be renamed: ' . $e->getMessage()
                . ' Until they are, a server that ignores .htaccess, such as nginx, must block direct access to media/com_cwmconnect/photos.',
                'warning'
            );
        }
    }

    /**
     * Take children out of Smart Search. Earlier versions indexed them like
     * every other member, but a child is shown only to their own household,
     * and the index serves everyone who searches. Removing an entry that
     * isn't there changes nothing, so this runs on every update.
     *
     * The member search plugin does the removing, so with the plugin off
     * nothing is removed. Whatever is still in the index afterwards is named
     * in a warning that says to rebuild the index, as is any failure here,
     * which must not fail the update.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function removeChildrenFromSearch(): void
    {
        $rebuild = ' Open Smart Search and select Clear Index, then Index.';

        try {
            $db    = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->createQuery()
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__cwmconnect_details'))
                ->where($db->quoteName('is_child') . ' = 1');

            $children = array_map('intval', $db->setQuery($query)->loadColumn());

            if ($children === []) {
                return;
            }

            if (class_exists(FinderSearchIndex::class)) {
                new FinderSearchIndex($db)->membersRemoved($children);
            }

            $query = $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName('#__finder_links'))
                ->whereIn(
                    $db->quoteName('url'),
                    array_map(static fn(int $id): string => 'index.php?option=com_cwmconnect&view=member&id=' . $id, $children),
                    ParameterType::STRING,
                );

            $left = (int) $db->setQuery($query)->loadResult();

            if ($left > 0) {
                Factory::getApplication()->enqueueMessage(
                    \sprintf('Smart Search still lists %d children, which it no longer should.', $left) . $rebuild,
                    'warning'
                );
            }
        } catch (\Throwable $e) {
            Factory::getApplication()->enqueueMessage(
                'Children could not be taken out of Smart Search: ' . $e->getMessage() . $rebuild,
                'warning'
            );
        }
    }

    /**
     * Create a hidden menu type with frontend menu items for the component's
     * site views. Admins can alias or link to these from their main menu.
     * The router needs at least one menu item per view to build SEF URLs.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function ensureHiddenMenu(): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $menuType = 'cwmconnect-hidden';

        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__menu_types'))
            ->where($db->quoteName('menutype') . ' = ' . $db->quote($menuType));

        if ((int) $db->setQuery($query)->loadResult() === 0) {
            $row = (object) [
                'asset_id'    => 0,
                'menutype'    => $menuType,
                'title'       => 'Church Directory (hidden)',
                'description' => 'Auto-created menu items for Church Directory SEF routing. Do not delete — alias these items from your main menu.',
                'client_id'   => 0,
            ];
            $db->insertObject('#__menu_types', $row);
        }

        // v2 front-end views that need a routing-target menu item so the router
        // can build SEF URLs. The legacy member/category/directory/home views
        // were retired; the directory (members) + self-service myprofile are
        // what remain.
        //
        // The per-member `profile` view deliberately gets NO menu item: it's a
        // detail view reached from the directory and is keyed by `id`. A menu
        // item of `view=profile` with no id would 404 when opened and — worse —
        // when the router anchored a profile link on it, it treated the menu
        // item as the complete profile and dropped the id segment. Profile URLs
        // route from the directory item instead.
        $views = [
            'members'   => ['title' => 'Church Directory', 'access' => 2],
            'myprofile' => ['title' => 'My Profile',       'access' => 2],
        ];

        $componentId = $this->getComponentId($db);

        if ($componentId <= 0) {
            return;
        }

        foreach ($views as $view => $meta) {
            $link  = 'index.php?option=com_cwmconnect&view=' . $view;
            $alias = 'cwmconnect-' . $view;

            // Self-heal upgrades from the legacy layout: an older version
            // created routing items for the now-removed home/member/directory
            // views, and one of them holds this view's canonical alias (e.g.
            // the old "home" item kept `cwmconnect-members`). Joomla's alias
            // uniqueness — which counts trashed rows too — would then block the
            // new item. Retire any mismatched holder of the alias first.
            $db->setQuery(
                $db->createQuery()
                    ->update($db->quoteName('#__menu'))
                    ->set($db->quoteName('alias') . " = CONCAT(" . $db->quoteName('alias') . ", '-legacy')")
                    ->set($db->quoteName('published') . ' = -2')
                    ->where($db->quoteName('menutype') . ' = ' . $db->quote($menuType))
                    ->where($db->quoteName('client_id') . ' = 0')
                    ->where($db->quoteName('alias') . ' = ' . $db->quote($alias))
                    ->where($db->quoteName('link') . ' <> ' . $db->quote($link)),
            )->execute();

            $exists = $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('menutype') . ' = ' . $db->quote($menuType))
                ->where($db->quoteName('link') . ' = ' . $db->quote($link))
                ->where($db->quoteName('client_id') . ' = 0');

            if ((int) $db->setQuery($exists)->loadResult() > 0) {
                continue;
            }

            $table = new Menu($db);
            $table->menutype     = $menuType;
            $table->title        = $meta['title'];
            $table->alias        = 'cwmconnect-' . $view;
            $table->link         = $link;
            $table->type         = 'component';
            $table->published    = 1;
            $table->parent_id    = 1;
            $table->component_id = $componentId;
            $table->access       = $meta['access'];
            $table->language     = '*';
            $table->client_id    = 0;
            $table->img          = '';
            $table->params       = '{}';
            $table->setLocation(1, 'last-child');
            $table->check();
            $table->store();
        }
    }

    /**
     * @param   object  $db  Database driver.
     *
     * @return  int
     *
     * @since   2.0.0
     */
    private function getComponentId(object $db): int
    {
        $query = $db->createQuery()
            ->select($db->quoteName('extension_id'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_cwmconnect'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));

        return (int) $db->setQuery($query)->loadResult();
    }
}
