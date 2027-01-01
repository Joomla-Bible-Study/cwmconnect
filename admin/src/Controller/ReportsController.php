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

use CWM\Component\Cwmconnect\Administrator\Model\ReportsModel;
use CWM\Component\Cwmconnect\Site\Helper\RenderHelper;
use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfBuilder;
use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfCopies;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;
use Joomla\Component\Actionlogs\Administrator\Model\ActionlogModel;

/**
 * Reports controller — generates CSV/KML/PDF exports of the directory.
 *
 * @since  2.0.0
 */
class ReportsController extends BaseController
{
    /**
     * Default view for the reports page.
     *
     * @var string
     * @since 2.0.0
     */
    protected $default_view = 'reports';

    /**
     * Display the reports page.
     *
     * @param   bool   $cachable   If true, the view output will be cached.
     * @param   array  $urlparams  An array of safe URL parameters.
     *
     * @return  static  This object to support chaining.
     *
     * @since   2.0.0
     */
    public function display($cachable = false, $urlparams = []): static
    {
        $this->input->set('view', 'reports');

        return parent::display($cachable, $urlparams);
    }

    /**
     * Export task — runs a single export and short-circuits the response: the
     * report helper streams CSV, KML and missing-photo exports itself, and the
     * PDF is sent from here.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    public function export(): void
    {
        if (!Session::checkToken('get') && !Session::checkToken()) {
            throw new \Exception(Text::_('JINVALID_TOKEN_NOTICE'), 403);
        }

        $report = (string) $this->input->get('report', 'directory', 'string');
        $type   = (string) $this->input->get('cdtype', 'csv', 'cmd');

        // Logged before the export runs: CSV, KML and missing-photo exports
        // stream and end the request themselves.
        $includeHidden = $this->mayIncludeHidden();

        if ($includeHidden) {
            $this->logHiddenPrintOverride();
        }

        /** @var ReportsModel $model */
        $model = $this->getModel('Reports');
        $pdf   = $model->getExport($type, $report, $includeHidden);

        if ($pdf !== null) {
            $this->sendPdf($pdf);
        }
    }

    /**
     * AJAX endpoint: build the directory PDF and send it back. Lets the
     * reports page show a "building…" spinner and then a download link,
     * instead of a frozen full-page navigation while mpdf renders hundreds
     * of members. A failure is a JSON message.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    public function generatepdf(): void
    {
        if (!Session::checkToken()) {
            $this->sendJson(new JsonResponse(new \RuntimeException(Text::_('JINVALID_TOKEN_NOTICE'), 403)), 403);
        }

        $report        = (string) $this->input->get('report', 'directory', 'string');
        $includeHidden = $this->mayIncludeHidden();

        try {
            /** @var ReportsModel $model */
            $model = $this->getModel('Reports');
            $pdf   = $model->getExport('pdf', $report, $includeHidden);

            if ($pdf === null) {
                throw new \RuntimeException(Text::_('COM_CWMCONNECT_REPORTS_PDF_FAILED'));
            }
        } catch (\Throwable $e) {
            $this->sendJson(new JsonResponse(null, $e->getMessage(), true));

            return;
        }

        if ($includeHidden) {
            $this->logHiddenPrintOverride();
        }

        $this->sendPdf($pdf);
    }

    /**
     * Build the prepared copies of the printed directory the administrator
     * ticked, so members download them at once instead of waiting: the
     * members copy (what the general membership sees, for the Church Members
     * group's view levels) and the staff copy (everything, for the building
     * administrator's view levels, the copy they are given themselves). The
     * staff copy needs the same permission as the staff print.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function buildcopies(): void
    {
        $this->checkToken();
        $this->setRedirect(Route::_('index.php?option=com_cwmconnect&view=reports', false));

        $kinds = array_values(array_intersect(
            [DirectoryPdfCopies::STAFF, DirectoryPdfCopies::MEMBERS],
            array_map('strval', (array) $this->input->get('copies', [], 'array')),
        ));

        if (\in_array(DirectoryPdfCopies::STAFF, $kinds, true) && !$this->maySeeAll()) {
            $kinds = array_values(array_diff($kinds, [DirectoryPdfCopies::STAFF]));
            $this->app->enqueueMessage(Text::_('COM_CWMCONNECT_REPORTS_COPIES_STAFF_DENIED'), 'warning');
        }

        if ($kinds === []) {
            $this->app->enqueueMessage(Text::_('COM_CWMCONNECT_REPORTS_COPIES_NONE'), 'warning');

            return;
        }

        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $params  = ComponentHelper::getParams('com_cwmconnect');
        $copies  = new DirectoryPdfCopies($db, (string) $this->app->get('tmp_path', sys_get_temp_dir()));
        $builder = new DirectoryPdfBuilder($db, $params, $this->app);

        foreach ($kinds as $kind) {
            $levels = $kind === DirectoryPdfCopies::STAFF
                ? RenderHelper::viewLevels($this->app->getIdentity())
                // Registered when no member group is set, as on a site not yet using one.
                : DirectoryPdfCopies::levelsForGroup($db, (int) $params->get('member_group', 0) ?: 2);

            try {
                $copy = $copies->obtain($builder, $params, $kind, $levels);
                $this->app->enqueueMessage(Text::sprintf(
                    $copy['built'] ? 'COM_CWMCONNECT_REPORTS_COPIES_BUILT' : 'COM_CWMCONNECT_REPORTS_COPIES_CURRENT',
                    Text::_('COM_CWMCONNECT_REPORTS_COPIES_' . strtoupper($kind)),
                ));
            } catch (\Throwable $e) {
                $this->app->enqueueMessage(Text::sprintf('COM_CWMCONNECT_REPORTS_COPIES_FAILED', Text::_('COM_CWMCONNECT_REPORTS_COPIES_' . strtoupper($kind)), $e->getMessage()), 'error');
            }
        }
    }

    /**
     * Whether the user may see every member's details, as church leadership.
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    private function maySeeAll(): bool
    {
        $user = $this->app->getIdentity();

        return $user !== null
            && ($user->authorise('cwmconnect.directory.full', 'com_cwmconnect') || $user->authorise('core.admin', 'com_cwmconnect'));
    }

    /**
     * Whether this export should include members who chose to be hidden:
     * the request asks for it and the user may see the full directory.
     * Anyone else's request for it is ignored.
     *
     * @return  bool
     *
     * @since   2.2.1
     */
    private function mayIncludeHidden(): bool
    {
        if (!(bool) $this->input->getInt('include_hidden', 0)) {
            return false;
        }

        $user = $this->app->getIdentity();

        return $user !== null
            && ($user->authorise('cwmconnect.directory.full', 'com_cwmconnect') || $user->authorise('core.admin', 'com_cwmconnect'));
    }

    /**
     * Send a directory PDF to the admin who asked for it, and end the request.
     * It holds every member's details, so it is never saved anywhere another
     * request could fetch it from: it exists only in this response.
     *
     * @param   array{content: string, name: string, count: int}  $pdf  From ReportsModel::getExport().
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function sendPdf(array $pdf): void
    {
        // Straight to the browser, not through the component's output buffer.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $this->app->setHeader('Content-Type', 'application/pdf', true);
        $this->app->setHeader('Content-Disposition', 'inline; filename="' . $pdf['name'] . '"', true);
        $this->app->setHeader('Content-Length', (string) \strlen($pdf['content']), true);
        $this->app->setHeader('Cache-Control', 'no-store, private', true);
        $this->app->setHeader('X-Content-Type-Options', 'nosniff', true);
        $this->app->setHeader('X-Cwmconnect-Members', (string) $pdf['count'], true);
        $this->app->sendHeaders();

        echo $pdf['content'];

        $this->app->close();
    }

    /**
     * Stream a JsonResponse envelope and end the request.
     *
     * @param   JsonResponse  $response    The response envelope.
     * @param   int           $httpStatus  HTTP status code to advertise.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function sendJson(JsonResponse $response, int $httpStatus = 200): void
    {
        $this->app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $this->app->setHeader('status', (string) $httpStatus, true);
        $this->app->sendHeaders();

        echo $response;

        $this->app->close();
    }

    /**
     * Log to com_actionlogs when an admin generates a PDF that includes
     * hidden members (spec decision #17).
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function logHiddenPrintOverride(): void
    {
        try {
            $factory = Factory::getApplication()->bootComponent('com_actionlogs')->getMVCFactory();

            /** @var ActionlogModel $model */
            $model = $factory->createModel('Actionlog', 'Administrator');
            $model->addLog(
                [['action' => 'print_with_hidden_members']],
                'COM_CWMCONNECT_ACTIONLOG_PRINT_HIDDEN',
                'com_cwmconnect.reports',
            );
        } catch (\Throwable) {
        }
    }
}
