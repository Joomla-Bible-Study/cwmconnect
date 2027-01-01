<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\View\Members;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfBuilder;
use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfCopies;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\Database\DatabaseInterface;

/**
 * The printed directory, as a PDF download.
 *
 * Who is signed in decides the copy: the staff copy for church leadership,
 * the members copy for everyone else ({@see DirectoryPdfCopies::forUser()}).
 * A prepared copy that still matches is sent at once; otherwise it is built
 * in this request ({@see DirectoryPdfBuilder}), kept, and sent. The directory
 * page's button goes through the "Preparing" page first, so the wait has
 * something to show; this address itself always answers with the PDF.
 *
 * @since  2.0.0
 */
class PdfView extends BaseHtmlView
{
    /**
     * Send the directory PDF.
     *
     * @param   string|null  $tpl  Unused.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    #[\Override]
    public function display($tpl = null): void
    {
        $app    = Factory::getApplication();
        $db     = Factory::getContainer()->get(DatabaseInterface::class);
        $params = ComponentHelper::getParams('com_cwmconnect');

        [$kind, $levels] = DirectoryPdfCopies::forUser($app->getIdentity(), $db);

        $copies = new DirectoryPdfCopies($db, (string) $app->get('tmp_path', sys_get_temp_dir()));
        $copy   = $copies->obtain(new DirectoryPdfBuilder($db, $params, $app), $params, $kind, $levels);
        $pdf    = (string) file_get_contents($copy['path']);

        $app->setHeader('Content-Type', 'application/pdf', true);
        $app->setHeader('Content-Disposition', 'attachment; filename="' . DirectoryPdfBuilder::filename($kind === DirectoryPdfCopies::STAFF) . '"', true);
        // Members' details: never kept by a browser or a proxy.
        $app->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $app->setHeader('Content-Length', (string) \strlen($pdf), true);
        $app->sendHeaders();

        echo $pdf;

        $app->close();
    }
}
