<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Controller;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\FeedToken\FeedTokenService;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryPrivacy;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryViewer;
use CWM\Component\Cwmconnect\Site\Helper\MemberAccess;
use CWM\Component\Cwmconnect\Site\Helper\PhotoAccess;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseInterface;

/**
 * Gated proxy that serves member photos to logged-in members.
 *
 * The photo cache is blocked from direct web access; this is the only public
 * path to a member photo. Guests are refused; members get a photo only for
 * rows they are allowed to see (the photo-not-available placeholder otherwise),
 * while managers see every photo.
 *
 * @since  2.0.0
 */
class PhotoController extends BaseController
{
    /**
     * Stream a member photo (or the placeholder) for `task=photo.serve&id=N`.
     *
     * @return  void
     *
     * @throws  NotAllowed
     * @since   2.0.0
     */
    public function serve(): void
    {
        $app  = Factory::getApplication();
        $db   = Factory::getContainer()->get(DatabaseInterface::class);
        $user = $app->getIdentity();

        $isLoggedIn = $user !== null && (int) $user->id > 0;

        // External clients (e.g. Google Earth loading the KML feed) have no
        // session, so accept the same signed feed token that authenticates the
        // feed and act as that token's user.
        $tokenUserId = null;

        if (!$isLoggedIn) {
            $token = (string) $this->input->getString('token', '');

            if ($token !== '') {
                $inactivityDays = (int) ComponentHelper::getParams('com_cwmconnect')->get('kml_feed_inactivity_days', 90);
                $tokenRow       = new FeedTokenService($db)->validate($token, $inactivityDays);
                $tokenUserId    = $tokenRow !== null ? (int) $tokenRow->user_id : null;
            }

            if ($tokenUserId === null) {
                throw new NotAllowed('JERROR_ALERTNOAUTHOR', 403);
            }
        }

        // A token authorises as its owner, so judge it by that account.
        $viewUser = $user;

        if (!$isLoggedIn) {
            $owner    = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById((int) $tokenUserId);
            $viewUser = $owner->id > 0 && (int) $owner->block === 0 ? $owner : null;

            // A token whose owner is gone or blocked authorises nobody. A feed
            // token backs the map's KML balloons, so its owner needs
            // the map permission, as for the feed itself.
            if ($viewUser === null || $viewUser->authorise('cwmconnect.directory.map', 'com_cwmconnect') !== true) {
                throw new NotAllowed('JERROR_ALERTNOAUTHOR', 403);
            }
        }

        // This route bypasses the dispatcher's member-access wall (it has to:
        // Google Earth fetches balloon photos without a session), so apply the
        // same test here.
        if (!MemberAccess::userHas($viewUser)) {
            throw new NotAllowed('JERROR_ALERTNOAUTHOR', 403);
        }

        $member    = PhotoAccess::loadMember($db, $this->input->getInt('id', 0));
        $isManager = $isLoggedIn && $user->authorise('core.manage', 'com_cwmconnect') === true;
        $viewerId  = $isLoggedIn ? (int) $user->id : (int) $tokenUserId;
        $household = $isManager ? null : PhotoAccess::householdId($db, $viewerId);

        // Members' choices depend on who is looking, and a token looks as its owner.
        $viewer = $isLoggedIn ? DirectoryViewer::forUser($user, $db) : DirectoryViewer::forUserId($viewerId, $db);

        $path = null;

        if (PhotoAccess::canView($isManager, $member, $household, $viewer, array_map('intval', $viewUser->getAuthorisedViewLevels()))) {
            $image       = (string) ($member->image ?? '');
            $size        = $this->input->getWord('size', '');
            $acceptsWebp = str_contains($this->input->server->getString('HTTP_ACCEPT', ''), 'image/webp');

            // Prefer an optimized web variant (smaller, WebP when accepted);
            // fall back to the full-size original when no variant exists yet
            // (e.g. a photo cached before the variant pipeline landed).
            $path = $size !== '' ? PhotoAccess::resolveVariant($image, $size, $acceptsWebp) : null;
            $path ??= PhotoAccess::resolvePath($image);
        }

        $path ??= PhotoAccess::placeholderPath();

        if ($path === null) {
            $app->setHeader('status', '404', true);
            $app->sendHeaders();
            $app->close();
        }

        PhotoAccess::stream($app, $path);
    }

    /**
     * Stream a household family photo for `task=photo.servehousehold&id=N`
     * (N = family-unit id). Family group photos sit behind the directory's
     * member wall: the viewer needs the member view level, and outside the
     * household the photo is shown only while an adult in it is listed in the
     * directory and none of them hides their photo. Guests are refused.
     *
     * @return  void
     *
     * @throws  NotAllowed
     * @since   2.0.0
     */
    public function servehousehold(): void
    {
        $app  = Factory::getApplication();
        $user = $app->getIdentity();

        if ($user === null || (int) $user->id <= 0 || !MemberAccess::userHas($user)) {
            throw new NotAllowed('JERROR_ALERTNOAUTHOR', 403);
        }

        $db        = Factory::getContainer()->get(DatabaseInterface::class);
        $household = PhotoAccess::loadHousehold($db, $this->input->getInt('id', 0));
        $viewer    = DirectoryViewer::forUser($user, $db);
        $levels    = array_map('intval', $user->getAuthorisedViewLevels());
        $isManager = $user->authorise('core.manage', 'com_cwmconnect') === true;

        $path = null;

        if ($household !== null
            && PhotoAccess::canViewHousehold(
                $isManager,
                $household,
                $viewer,
                $levels,
                PhotoAccess::hasListedAdult($db, (int) $household->id, $levels),
            )
        ) {
            // A household photo shows everyone in it, so it is held back when
            // any of them hides their own photo, as on the households page.
            $hidden = !$isManager
                && new DirectoryPrivacy($db)->hiddenHouseholdPhotos([(int) $household->id], $viewer) !== [];

            if (!$hidden) {
                $size        = $this->input->getWord('size', '');
                $acceptsWebp = str_contains($this->input->server->getString('HTTP_ACCEPT', ''), 'image/webp');
                $path        = PhotoAccess::resolveHouseholdImage((string) ($household->image ?? ''), $size, $acceptsWebp);
            }
        }

        $path ??= PhotoAccess::placeholderPath();

        if ($path === null) {
            $app->setHeader('status', '404', true);
            $app->sendHeaders();
            $app->close();
        }

        PhotoAccess::stream($app, $path);
    }
}
