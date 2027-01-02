<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Controller;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\Image\ImageVariants;
use CWM\Component\Cwmconnect\Site\Helper\PhotoAccess;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\Database\DatabaseInterface;

/**
 * Admin-side gated proxy for member photos (e.g. the member-list thumbnail).
 *
 * The photo cache is blocked from direct web access, and the front-end proxy
 * runs under a separate session, so the backend needs its own delivery path.
 * Gated by `core.manage`; staff see every photo.
 *
 * @since  2.0.0
 */
class PhotoController extends BaseController
{
    /**
     * Stream a member photo (or placeholder) for `task=photo.serve&id=N`.
     *
     * @return  void
     *
     * @throws  NotAllowed
     * @since   2.0.0
     */
    public function serve(): void
    {
        $app = Factory::getApplication();

        if (!$app->getIdentity()?->authorise('core.manage', 'com_cwmconnect')) {
            throw new NotAllowed('JERROR_ALERTNOAUTHOR', 403);
        }

        $db     = Factory::getContainer()->get(DatabaseInterface::class);
        $member = PhotoAccess::loadMember($db, $this->input->getInt('id', 0));

        // Managers see every photo (isManager = true). A list asks for a
        // smaller size: the sync's copy of that size, else (for the thumbnail)
        // one made now, else the original.
        $path = null;

        if (PhotoAccess::canView(true, $member, null)) {
            $image = (string) ($member->image ?? '');
            $size  = $this->input->getWord('size', '');

            if (isset(ImageVariants::SIZES[$size])) {
                $acceptsWebp = str_contains($this->input->server->getString('HTTP_ACCEPT', ''), 'image/webp');
                $path        = PhotoAccess::resolveVariant($image, $size, $acceptsWebp)
                    ?? ($size === 'thumb' ? PhotoAccess::thumbnailPath($image) : null);
            }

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
     * Stream a household's family photo to a manager, for the household's
     * edit form: a copy of the size asked for when the sync made one, else
     * the photo itself, else the placeholder.
     *
     * @return  void
     *
     * @throws  NotAllowed
     * @since   __DEPLOY_VERSION__
     */
    public function servehousehold(): void
    {
        $app = Factory::getApplication();

        if (!$app->getIdentity()?->authorise('core.manage', 'com_cwmconnect')) {
            throw new NotAllowed('JERROR_ALERTNOAUTHOR', 403);
        }

        $db        = Factory::getContainer()->get(DatabaseInterface::class);
        $household = PhotoAccess::loadHousehold($db, $this->input->getInt('id', 0));
        $image     = (string) ($household->image ?? '');
        $size      = $this->input->getWord('size', '');
        $path      = null;

        if ($image !== '') {
            $acceptsWebp = str_contains($this->input->server->getString('HTTP_ACCEPT', ''), 'image/webp');
            $path        = PhotoAccess::resolveHouseholdImage($image, isset(ImageVariants::WHOLE_SIZES[$size]) ? $size : '', $acceptsWebp);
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
