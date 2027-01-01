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

use CWM\Component\Cwmconnect\Site\Exception\FeedException;
use CWM\Component\Cwmconnect\Site\Helper\MemberAccess;
use CWM\Component\Cwmconnect\Site\Model\MembersModel;
use CWM\Component\Cwmconnect\Site\Model\MyprofileModel;
use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfBuilder;
use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfCopies;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;

/**
 * Members list controller with the "name + download a live map feed" task.
 *
 * @since  2.0.0
 */
class MembersController extends BaseController
{
    /** @since 2.0.0 */
    protected $default_view = 'members';

    /**
     * Quick path from the directory: create a named live map feed for the
     * current user (cap-checked, same model as the My Profile panel) and stream
     * the NetworkLink .kml. The feed then shows up in the member's panel for
     * management. On the cap error we redirect back with a message instead of
     * streaming.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    public function kmlFeed(): void
    {
        $this->checkToken();

        $user = $this->app->getIdentity();

        if (!$user || (int) $user->id <= 0) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        if (!MemberAccess::canUseMap($user)) {
            throw new \RuntimeException(Text::_('COM_CWMCONNECT_MYPROFILE_FEED_NO_MAP_PERMISSION'), 403);
        }

        $label = (string) $this->app->getInput()->getString('feed_label', '');

        /** @var MyprofileModel $profile */
        $profile = $this->getModel('Myprofile');

        try {
            $result = $profile->createFeed($label);
        } catch (\Throwable $e) {
            if ($e instanceof FeedException) {
                $this->app->enqueueMessage($e->getMessage(), 'error');
            } else {
                Log::add($e->getMessage(), Log::ERROR, 'com_cwmconnect');
                $this->app->enqueueMessage(Text::_('COM_CWMCONNECT_MYPROFILE_FEED_ERROR'), 'error');
            }

            $this->setRedirect(Route::_('index.php?option=com_cwmconnect&view=members', false));

            return;
        }

        /** @var MembersModel $model */
        $model = $this->getModel('Members');
        $kml   = $model->buildNetworkLinkDocument($result['cleartext']);

        $this->app->setHeader('Content-Type', 'application/vnd.google-earth.kml+xml; charset=UTF-8', true);
        $this->app->setHeader('Content-Disposition', 'attachment; filename="church-directory-feed.kml"', true);
        $this->app->sendHeaders();

        echo $kml;
        $this->app->close();
    }

    /**
     * The "Preparing" page's request: make sure the signed-in member's copy
     * of the printed directory is ready, building it when it isn't, then say
     * so, for the page to send them on to the download. JSON either way.
     *
     * The session is closed before the build, so the member's other pages
     * don't wait on it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function preparepdf(): void
    {
        $this->app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $this->app->setHeader('Cache-Control', 'private, no-store, max-age=0', true);

        if (!Session::checkToken()) {
            $this->app->setHeader('Status', '403', true);
            $this->app->sendHeaders();
            echo new JsonResponse(null, Text::_('JINVALID_TOKEN_NOTICE'), true);
            $this->app->close();
        }

        $db     = Factory::getContainer()->get(DatabaseInterface::class);
        $params = ComponentHelper::getParams('com_cwmconnect');

        [$kind, $levels] = DirectoryPdfCopies::forUser($this->app->getIdentity(), $db);

        $this->app->getSession()->close();

        try {
            $copies = new DirectoryPdfCopies($db, (string) $this->app->get('tmp_path', sys_get_temp_dir()));
            $copy   = $copies->obtain(new DirectoryPdfBuilder($db, $params, $this->app), $params, $kind, $levels);
            $reply  = new JsonResponse(['ready' => true, 'built' => $copy['built']]);
        } catch (\Throwable $e) {
            // The detail can name a path or a query: it goes to the log, not to the member.
            Log::add($e->getMessage(), Log::ERROR, 'com_cwmconnect');
            $reply = new JsonResponse(null, Text::_('COM_CWMCONNECT_PDF_PREPARE_FAILED'), true);
        }

        $this->app->sendHeaders();
        echo $reply;
        $this->app->close();
    }
}
