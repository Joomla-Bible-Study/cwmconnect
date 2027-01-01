<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

/** @var \CWM\Component\Cwmconnect\Site\View\Members\HtmlView $this */

// The download itself always answers with the PDF, so without scripts the
// link below still works; it just waits on the build.
$download  = Route::_('index.php?option=com_cwmconnect&view=members&format=pdf');
$build     = Route::_('index.php?option=com_cwmconnect&task=members.preparepdf', false);
$directory = Route::_('index.php?option=com_cwmconnect&view=members');

$this->getDocument()->getWebAssetManager()->addInlineScript(<<<'JS'
    (() => {
        const page = document.getElementById('cwm-prepare');

        if (!page) {
            return;
        }

        const show = (state) => page.querySelectorAll('[data-state]').forEach((el) => el.classList.toggle('d-none', el.dataset.state !== state));
        const body = new FormData();
        body.append(page.dataset.token, '1');

        fetch(page.dataset.build, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then((reply) => reply.json())
            .then((reply) => {
                if (!reply.success || !reply.data || !reply.data.ready) {
                    throw new Error(reply.message || '');
                }

                show('ready');
                window.location.href = page.dataset.download;
            })
            .catch(() => show('failed'));
    })();
    JS);
?>
<div class="com-cwmconnect-prepare text-center py-5" id="cwm-prepare"
     data-build="<?php echo $this->escape($build); ?>"
     data-download="<?php echo $this->escape($download); ?>"
     data-token="<?php echo $this->escape(Session::getFormToken()); ?>">
    <div data-state="working">
        <div class="spinner-border text-primary mb-3" role="status" aria-hidden="true"></div>
        <h1 class="h3"><?php echo Text::_('COM_CWMCONNECT_PDF_PREPARE_HEADING'); ?></h1>
        <p class="text-muted" role="status"><?php echo Text::_('COM_CWMCONNECT_PDF_PREPARE_WAIT'); ?></p>
    </div>
    <div data-state="ready" class="d-none">
        <h1 class="h3"><?php echo Text::_('COM_CWMCONNECT_PDF_PREPARE_READY'); ?></h1>
        <p class="text-muted" role="status"><?php echo Text::sprintf('COM_CWMCONNECT_PDF_PREPARE_READY_HINT', $this->escape($download)); ?></p>
    </div>
    <div data-state="failed" class="d-none">
        <div class="alert alert-warning d-inline-block" role="alert">
            <?php echo Text::sprintf('COM_CWMCONNECT_PDF_PREPARE_FAILED_HINT', $this->escape($download)); ?>
        </div>
    </div>
    <noscript>
        <p><a class="btn btn-primary" href="<?php echo $this->escape($download); ?>"><?php echo Text::_('COM_CWMCONNECT_PDF_DOWNLOAD_BUTTON'); ?></a></p>
    </noscript>
    <p class="mt-4"><a href="<?php echo $this->escape($directory); ?>"><?php echo Text::_('COM_CWMCONNECT_PDF_PREPARE_BACK'); ?></a></p>
</div>
