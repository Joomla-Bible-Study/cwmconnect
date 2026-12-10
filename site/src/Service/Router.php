<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Service;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Categories\CategoryFactoryInterface;
use Joomla\CMS\Component\Router\RouterView;
use Joomla\CMS\Component\Router\RouterViewConfiguration;
use Joomla\CMS\Component\Router\Rules\MenuRules;
use Joomla\CMS\Component\Router\Rules\NomenuRules;
use Joomla\CMS\Component\Router\Rules\StandardRules;
use Joomla\CMS\Menu\AbstractMenu;
use Joomla\Database\DatabaseInterface;

/**
 * Site router for com_cwmconnect.
 *
 * Flat scheme (Phase 1 of the legacy-view retirement): the v2 directory is
 * menu-driven (`members` / `myprofile` / `households`), and a single id-keyed
 * `profile` view carries the per-member SEF segment. The legacy
 * categories→category→member hierarchy and the home/directory/featured views
 * were dropped here ahead of deleting those view stacks.
 *
 * A profile's segment is the member's id and nothing else. The member's alias
 * holds their name and Planning Center id, and Joomla builds these URLs for
 * anyone, guests included. With the SEF plugin's Strict Routing on, a guest's
 * `?option=com_cwmconnect&view=profile&id=N` is redirected to its SEF form
 * before the login wall runs, so an alias there would name every member,
 * children included, to anyone counting through the ids.
 *
 * @since  2.0.0
 */
class Router extends RouterView
{
    /**
     * The 4-arg signature is fixed by the core RouterFactory, which always
     * calls `new Router($app, $menu, $categoryFactory, $db)` positionally.
     * Neither the category factory (the category hierarchy was dropped in
     * Phase 1) nor the database (segments carry only the id) is used, but both
     * stay in the signature so each argument keeps its meaning.
     *
     * @param   SiteApplication           $app              The site application.
     * @param   AbstractMenu              $menu             The site menu.
     * @param   CategoryFactoryInterface  $categoryFactory  Unused.
     * @param   DatabaseInterface         $db               Unused.
     *
     * @since   2.0.0
     */
    public function __construct(
        SiteApplication $app,
        AbstractMenu $menu,
        CategoryFactoryInterface $categoryFactory,
        DatabaseInterface $db,
    ) {
        // Single-member profile, reached from the directory list.
        $this->registerView(new RouterViewConfiguration('profile')->setKey('id'));

        // A household's page, also by id alone: its alias holds the family name
        // and Planning Center id.
        $this->registerView(new RouterViewConfiguration('household')->setKey('id'));

        parent::__construct($app, $menu);

        $this->attachRule(new MenuRules($this));
        $this->attachRule(new StandardRules($this));
        $this->attachRule(new NomenuRules($this));
    }

    /**
     * Segment for a profile: the member's id alone, never the alias, even
     * when given an `id:alias` slug (see the class comment).
     *
     * @param   int|string            $id     Member id (optionally `id:alias`).
     * @param   array<string, mixed>  $query  The (mutable) URL query.
     *
     * @return  array<int, string>
     *
     * @since   2.0.0
     */
    public function getProfileSegment(int|string $id, array $query): array
    {
        $id = (int) $id;

        return [$id => (string) $id];
    }

    /**
     * Resolve a profile segment back to its member id: its leading integer.
     * Older links end in `-<alias>` after the id, and still resolve.
     *
     * @param   string                $segment  The URL segment.
     * @param   array<string, mixed>  $query    The (mutable) URL query.
     *
     * @return  int
     *
     * @since   2.0.0
     */
    public function getProfileId(string $segment, array $query): int
    {
        return (int) $segment;
    }

    /**
     * Segment for a household: its id alone, never the alias (see the class comment).
     *
     * @param   int|string            $id     Household id (optionally `id:alias`).
     * @param   array<string, mixed>  $query  The (mutable) URL query.
     *
     * @return  array<int, string>
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getHouseholdSegment(int|string $id, array $query): array
    {
        $id = (int) $id;

        return [$id => (string) $id];
    }

    /**
     * Resolve a household segment back to its id: its leading integer.
     *
     * @param   string                $segment  The URL segment.
     * @param   array<string, mixed>  $query    The (mutable) URL query.
     *
     * @return  int
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getHouseholdId(string $segment, array $query): int
    {
        return (int) $segment;
    }
}
