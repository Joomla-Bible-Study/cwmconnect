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

/**
 * The HTTP client mPDF gets for a directory PDF: it refuses every request.
 *
 * mPDF fetches the images and stylesheets its HTML names, over the network when
 * the address says so. Everything a directory PDF shows is a local file, so
 * nothing there may reach out. mPDF treats the refusal as a failed fetch, logs
 * it, and renders without the resource.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DirectoryPdfNoHttpClient implements \Mpdf\Http\ClientInterface
{
    /**
     * @param   \Psr\Http\Message\RequestInterface  $request
     *
     * @return  never
     *
     * @throws  \InvalidArgumentException  Always.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function sendRequest(\Psr\Http\Message\RequestInterface $request)
    {
        throw new \InvalidArgumentException('Remote requests are not allowed in a directory PDF.');
    }
}
