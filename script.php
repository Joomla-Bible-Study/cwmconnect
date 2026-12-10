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
use Joomla\CMS\Access\Rules;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Table\Asset;
use Joomla\CMS\Table\Menu;
use Joomla\CMS\Table\Usergroup;
use Joomla\CMS\Table\ViewLevel;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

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
     * Minimum Joomla version required: Joomla 6 only. Joomla 5 sites stay on
     * 2.0.1, the last release for them. The package's install script checks
     * the same version first, before any part of the package installs.
     *
     * @since  2.0.0
     */
    protected string $minimumJoomla = '6.0.0';

    /**
     * The group pairing fills with real members ("Directory member group").
     *
     * @since  __DEPLOY_VERSION__
     */
    private const MEMBER_GROUP = 'Church Members';

    /**
     * The group the shared access code grants. Kept apart from the member
     * group, which pairing manages and would empty of anyone not paired.
     *
     * @since  __DEPLOY_VERSION__
     */
    private const GUEST_GROUP = 'Directory Guests';

    /**
     * The view level both groups hold: the "Member view level".
     *
     * @since  __DEPLOY_VERSION__
     */
    private const MEMBER_LEVEL = 'Church Directory';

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
        // A new site starts with directory access limited to real members.
        // An update leaves access alone: switching an existing site's view
        // level would lock out every member not yet paired.
        $memberLevel = $route === 'install' ? $this->setUpMemberAccess() : 0;

        if ($route === 'install' || $route === 'update') {
            $this->ensureHiddenMenu($memberLevel ?: 2);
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

            if ($memberLevel > 0) {
                Factory::getApplication()->enqueueMessage(
                    'Only church members can see the directory. CWM Connect created the user groups "'
                    . self::MEMBER_GROUP . '" (filled automatically as accounts are paired with members) and "'
                    . self::GUEST_GROUP . '" (for anyone let in with the shared access code), and the access level "'
                    . self::MEMBER_LEVEL . '" that both hold. You can change any of them in CWM Connect\'s Options.',
                    'message'
                );
            }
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
     * @since   2.0.1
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
     * @param   int  $access  The view level new items get: the member level.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function ensureHiddenMenu(int $access = 2): void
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
            'members'   => ['title' => 'Church Directory', 'access' => $access],
            'myprofile' => ['title' => 'My Profile',       'access' => $access],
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
     * Limit a new site's directory to church members.
     *
     * Registering an account must not be enough to see members' addresses and
     * phone numbers, so a new install sets up what an administrator otherwise
     * had to build by hand:
     *  - a "Church Members" group, which pairing fills ("Directory member group");
     *  - a "Directory Guests" group for the shared access code ("Group granted
     *    by the code"), kept apart because pairing empties the member group of
     *    anyone not paired;
     *  - a "Church Directory" view level held by both groups and the Super
     *    Users, as the "Member view level";
     *  - "View the member map" for the Church Members group.
     *
     * Groups and the level are reused when they already exist (a reinstall),
     * and an Option an administrator has already set is left as it is.
     *
     * @return  int  The member view level's id, or 0 when nothing could be set up.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function setUpMemberAccess(): int
    {
        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            $members = $this->findOrCreateGroup($db, self::MEMBER_GROUP);
            $guests  = $this->findOrCreateGroup($db, self::GUEST_GROUP);
            $level   = $this->findOrCreateLevel($db, self::MEMBER_LEVEL, [$members, $guests, ...$this->superUserGroups($db)]);

            $query = $db->createQuery()
                ->select($db->quoteName(['extension_id', 'params']))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_cwmconnect'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $extension = $db->setQuery($query)->loadObject();

            if ($extension === null) {
                return 0;
            }

            $params = new Registry((string) $extension->params);

            foreach (['member_group' => $members, 'access_code_group' => $guests, 'member_access' => $level] as $key => $value) {
                if ((int) $params->get($key, 0) <= 0) {
                    $params->set($key, (string) $value);
                }
            }

            $json = $params->toString();
            $id   = (int) $extension->extension_id;
            $db->setQuery(
                $db->createQuery()
                    ->update($db->quoteName('#__extensions'))
                    ->set($db->quoteName('params') . ' = :params')
                    ->where($db->quoteName('extension_id') . ' = :id')
                    ->bind(':params', $json)
                    ->bind(':id', $id, ParameterType::INTEGER),
            )->execute();

            $this->allow($db, 'cwmconnect.directory.map', $members);

            return (int) $params->get('member_access');
        } catch (\Throwable $e) {
            // The component works without this; tell the administrator what to do.
            Factory::getApplication()->enqueueMessage(
                'CWM Connect could not create its member groups (' . $e->getMessage() . '). Until you set them up in '
                . 'Options, any registered user can see the directory: see the note under "Directory member group".',
                'warning'
            );

            return 0;
        }
    }

    /**
     * A group directly under Registered with this title, created when missing.
     *
     * @param   DatabaseInterface  $db     Database driver.
     * @param   string             $title  Group title.
     *
     * @return  int  The group's id.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function findOrCreateGroup(DatabaseInterface $db, string $title): int
    {
        $registered = 2;
        $query      = $db->createQuery()
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__usergroups'))
            ->where($db->quoteName('title') . ' = :title')
            ->where($db->quoteName('parent_id') . ' = :parent')
            ->bind(':title', $title)
            ->bind(':parent', $registered, ParameterType::INTEGER);

        if ($id = (int) $db->setQuery($query)->loadResult()) {
            return $id;
        }

        $group = new Usergroup($db);

        if (!$group->bind(['parent_id' => $registered, 'title' => $title]) || !$group->check() || !$group->store()) {
            throw new \RuntimeException('group "' . $title . '": ' . $group->getError());
        }

        $group->rebuild();

        return (int) $group->id;
    }

    /**
     * A view level with this title holding these groups, created when missing
     * and given any of the groups it lacks when it exists.
     *
     * @param   DatabaseInterface  $db      Database driver.
     * @param   string             $title   Level title.
     * @param   list<int>          $groups  Groups that must hold it.
     *
     * @return  int  The level's id.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function findOrCreateLevel(DatabaseInterface $db, string $title, array $groups): int
    {
        $level = new ViewLevel($db);
        $level->load(['title' => $title]);

        $rules = array_values(array_unique(array_merge(
            array_map('intval', (array) json_decode((string) ($level->rules ?: '[]'), true)),
            $groups,
        )));

        if (!$level->bind(['title' => $title, 'rules' => json_encode($rules)]) || !$level->check() || !$level->store()) {
            throw new \RuntimeException('access level "' . $title . '": ' . $level->getError());
        }

        return (int) $level->id;
    }

    /**
     * The groups the site's root asset gives core.admin: the Super Users.
     *
     * @param   DatabaseInterface  $db  Database driver.
     *
     * @return  list<int>
     *
     * @since   __DEPLOY_VERSION__
     */
    private function superUserGroups(DatabaseInterface $db): array
    {
        $root = new Asset($db);
        $root->loadByName('root.1');

        $admins = (array) (json_decode((string) $root->rules, true)['core.admin'] ?? []);

        return array_map('intval', array_keys(array_filter($admins, static fn($allowed): bool => (int) $allowed === 1)));
    }

    /**
     * Allow a group one of the component's actions, keeping its other rules.
     *
     * @param   DatabaseInterface  $db      Database driver.
     * @param   string             $action  The action, e.g. cwmconnect.directory.map.
     * @param   int                $group   The group to allow.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function allow(DatabaseInterface $db, string $action, int $group): void
    {
        $asset = new Asset($db);

        if (!$asset->loadByName('com_cwmconnect')) {
            return;
        }

        $rules = new Rules((string) ($asset->rules ?: '{}'));
        $rules->mergeAction($action, [$group => 1]);
        $asset->rules = (string) $rules;
        $asset->store();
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
