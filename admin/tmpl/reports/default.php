<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;

/** @var \CWM\Component\Cwmconnect\Administrator\View\Reports\HtmlView $this */

$app            = Factory::getApplication();
$user           = $app->getIdentity();
$userGroups     = $user ? (array) $user->groups : [];
$reportsLevel   = (int) ($this->state?->get('reportslevel', 8) ?? 8);
$canRunReports  = \in_array($reportsLevel, $userGroups, true) || ($user && $user->authorise('core.admin'));
$isAdmin        = $user && $user->authorise('core.admin');
$token          = Session::getFormToken();
?>
<form action="<?php echo Route::_('index.php?option=com_cwmconnect&view=reports'); ?>"
      method="post" name="adminForm" id="adminForm">
    <div id="j-main-container">
        <?php if (!$canRunReports) : ?>
            <div class="alert alert-warning">
                <span class="icon-exclamation-triangle" aria-hidden="true"></span>
                <span class="visually-hidden"><?php echo Text::_('WARNING'); ?></span>
                <?php echo Text::_('COM_CWMCONNECT_REPORTS_RESTRICTED'); ?>
            </div>
        <?php else : ?>
            <div class="row">
                <div class="col-md-3">
                    <h2>Members CSV</h2>
                    <p>Download every member as a CSV file.</p>
                    <a class="btn btn-primary"
                       href="<?php echo Route::_('index.php?option=com_cwmconnect&task=reports.export&report=all&cdtype=csv&' . $token . '=1'); ?>">
                        <img src="<?php echo Uri::root() . 'media/com_cwmconnect/images/csv_file.png'; ?>"
                             alt="" style="max-height:48px"/>
                        <span>Report CSV</span>
                    </a>
                </div>
                <div class="col-md-3">
                    <h2>Google Earth KML</h2>
                    <p>Download every member as a KML file for Google Maps or Google Earth.</p>
                    <a class="btn btn-primary"
                       href="<?php echo Route::_('index.php?option=com_cwmconnect&task=reports.export&report=directory&cdtype=kml&' . $token . '=1'); ?>">KML</a>
                </div>
                <div class="col-md-3">
                    <h2><?php echo Text::_('COM_CWMCONNECT_REPORTS_PRINT_DIRECTORY'); ?></h2>
                    <p><?php echo Text::_('COM_CWMCONNECT_REPORTS_PRINT_DIRECTORY_DESC'); ?></p>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="membersOnly" name="members_only" value="1">
                        <label class="form-check-label" for="membersOnly">
                            <?php echo Text::_('COM_CWMCONNECT_REPORTS_MEMBERS_ONLY'); ?>
                        </label>
                    </div>
                    <?php if ($isAdmin) : ?>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" id="includeHidden" name="include_hidden" value="1">
                            <label class="form-check-label" for="includeHidden">
                                <?php echo Text::_('COM_CWMCONNECT_REPORTS_INCLUDE_HIDDEN'); ?>
                            </label>
                        </div>
                    <?php endif; ?>
                    <a class="btn btn-primary" id="pdfExportBtn"
                       href="<?php echo Route::_('index.php?option=com_cwmconnect&task=reports.export&report=directory&cdtype=pdf&' . $token . '=1'); ?>">
                        <span class="icon-file-pdf" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_REPORTS_GENERATE_PDF'); ?>
                    </a>
                    <?php /* AJAX build feedback (admin-reports.js targets these). */ ?>
                    <div id="pdf-build-status" class="mt-2" aria-live="polite"></div>
                    <div id="pdf-build-result" class="mt-2"></div>
                </div>
                <div class="col-md-3">
                    <h2>Missing Photos</h2>
                    <p>Generate a report of members with missing photos.</p>
                    <a class="btn btn-primary"
                       href="<?php echo Route::_('index.php?option=com_cwmconnect&task=reports.export&report=missing&cdtype=missingphotos&' . $token . '=1'); ?>">Missing Photos</a>
                </div>
            </div>

            <?php $canSeeAll = $user && ($user->authorise('cwmconnect.directory.full', 'com_cwmconnect') || $isAdmin); ?>
            <div class="card mt-4" id="pdf-copies">
                <div class="card-body">
                    <h2 class="h4"><?php echo Text::_('COM_CWMCONNECT_REPORTS_COPIES_HEADING'); ?></h2>
                    <p><?php echo Text::_('COM_CWMCONNECT_REPORTS_COPIES_DESC'); ?></p>
                    <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="copyMembers" name="copies[]" value="members" checked>
                            <label class="form-check-label" for="copyMembers"><?php echo Text::_('COM_CWMCONNECT_REPORTS_COPIES_MEMBERS'); ?></label>
                        </div>
                        <?php if ($canSeeAll) : ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="copyStaff" name="copies[]" value="staff" checked>
                                <label class="form-check-label" for="copyStaff"><?php echo Text::_('COM_CWMCONNECT_REPORTS_COPIES_STAFF'); ?></label>
                            </div>
                        <?php endif; ?>
                        <button type="button" class="btn btn-primary" id="buildCopiesBtn"
                                onclick="this.form.task.value = 'reports.buildcopies'; this.disabled = true; this.form.submit();
                                         document.getElementById('buildCopiesStatus').classList.remove('d-none');">
                            <span class="icon-refresh" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_REPORTS_COPIES_BUILD'); ?>
                        </button>
                        <span id="buildCopiesStatus" class="d-none text-muted" role="status">
                            <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
                            <?php echo Text::_('COM_CWMCONNECT_REPORTS_COPIES_BUILDING'); ?>
                        </span>
                    </div>
                    <?php if ($this->copies !== []) : ?>
                        <table class="table table-sm w-auto mb-0">
                            <thead>
                                <tr>
                                    <th scope="col"><?php echo Text::_('COM_CWMCONNECT_REPORTS_COPIES_COPY'); ?></th>
                                    <th scope="col"><?php echo Text::_('COM_CWMCONNECT_REPORTS_COPIES_PAGES'); ?></th>
                                    <th scope="col"><?php echo Text::_('COM_CWMCONNECT_REPORTS_COPIES_BUILT_AT'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($this->copies as $copy) : ?>
                                    <tr>
                                        <td><?php echo Text::_('COM_CWMCONNECT_REPORTS_COPIES_' . strtoupper((string) $copy->kind)); ?></td>
                                        <td><?php echo (int) $copy->pages; ?></td>
                                        <td><?php echo $copy->built_at ? HTMLHelper::_('date', $copy->built_at, Text::_('DATE_FORMAT_LC2')) : ''; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else : ?>
                        <p class="text-muted mb-0"><?php echo Text::_('COM_CWMCONNECT_REPORTS_COPIES_EMPTY'); ?></p>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <input type="hidden" name="task" value=""/>
        <?php echo HTMLHelper::_('form.token'); ?>
    </div>
</form>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var btn = document.getElementById('pdfExportBtn');
    if (!btn) return;
    var base       = btn.href;
    var hiddenCb   = document.getElementById('includeHidden');
    var membersCb  = document.getElementById('membersOnly');
    var refresh = function () {
        var href = base;
        if (hiddenCb && hiddenCb.checked)  { href += '&include_hidden=1'; }
        if (membersCb && membersCb.checked) { href += '&members_only=1'; }
        btn.href = href;
    };
    if (hiddenCb)  { hiddenCb.addEventListener('change', refresh); }
    if (membersCb) { membersCb.addEventListener('change', refresh); }
});
</script>
