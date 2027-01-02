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

use CWM\Component\Cwmconnect\Administrator\View\Cpanel\HtmlView;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var HtmlView $this */

$stats   = $this->stats;
$isAdmin = $this->canDo !== null && $this->canDo->get('core.admin');
$mapped  = (int) ($stats['mapped'] ?? 0);
$toMap   = $mapped + (int) ($stats['unmapped'] ?? 0);

/**
 * One figure on the dashboard, as a card that opens the page it counts.
 */
$tile = function (string $link, string $icon, string $label, string $value, string $detail = ''): void {
    ?>
    <div class="col-6 col-lg-3 mb-3">
        <a class="card h-100 text-decoration-none cwm-tile" href="<?php echo Route::_($link); ?>">
            <div class="card-body">
                <div class="text-muted small text-uppercase"><span class="<?php echo $icon; ?> me-1" aria-hidden="true"></span><?php echo $label; ?></div>
                <div class="fs-3 fw-bold"><?php echo $value; ?></div>
                <?php if ($detail !== '') : ?>
                    <div class="small text-muted"><?php echo $detail; ?></div>
                <?php endif; ?>
            </div>
        </a>
    </div>
    <?php
};
?>
<form action="<?php echo Route::_('index.php?option=com_cwmconnect'); ?>"
      method="post" name="adminForm" id="adminForm">
    <div id="j-main-container" class="cwm-dashboard">
        <?php if ($this->schemaFindings) : ?>
            <div class="alert alert-warning" role="alert">
                <h4 class="alert-heading"><?php echo Text::_('COM_CWMCONNECT_CPANEL_SCHEMA_FINDINGS_HEADING'); ?></h4>
                <p class="mb-2"><?php echo Text::_('COM_CWMCONNECT_CPANEL_SCHEMA_FINDINGS_BODY'); ?></p>
                <a class="btn btn-warning"
                   href="<?php echo Route::_('index.php?option=com_installer&view=database'); ?>">
                    <?php echo Text::_('COM_CWMCONNECT_CPANEL_SCHEMA_FINDINGS_LINK'); ?>
                </a>
            </div>
        <?php endif; ?>

        <?php // ── The directory at a glance ─────────────────────────────?>
        <div class="row" id="dashboard-figures">
            <?php
            $tile('index.php?option=com_cwmconnect&view=members', 'icon-users', Text::_('COM_CWMCONNECT_DASHBOARD_MEMBERS'),
                (string) (int) $stats['listed'], Text::sprintf('COM_CWMCONNECT_DASHBOARD_MEMBERS_DETAIL', (int) $stats['hidden'], (int) $stats['children']));
$tile('index.php?option=com_cwmconnect&view=familyunits', 'icon-home', Text::_('COM_CWMCONNECT_DASHBOARD_HOUSEHOLDS'), (string) (int) $stats['households']);
$tile(
    'index.php?option=com_cwmconnect&view=requests',
    'icon-envelope',
    Text::_('COM_CWMCONNECT_DASHBOARD_REQUESTS'),
    (string) (int) $stats['requests'],
    Text::_('COM_CWMCONNECT_DASHBOARD_REQUESTS_DETAIL')
);
$tile(
    'index.php?option=com_cwmconnect&view=invitations',
    'icon-mail',
    Text::_('COM_CWMCONNECT_DASHBOARD_INVITATIONS'),
    (string) (int) $stats['invitesPending'],
    Text::sprintf('COM_CWMCONNECT_DASHBOARD_INVITATIONS_DETAIL', (int) $stats['invitesAccepted'])
);
$tile(
    'index.php?option=com_cwmconnect&view=geostatus',
    'icon-location',
    Text::_('COM_CWMCONNECT_DASHBOARD_MAP'),
    $toMap > 0 ? Text::sprintf('COM_CWMCONNECT_DASHBOARD_MAP_VALUE', $mapped, $toMap) : '0',
    Text::sprintf('COM_CWMCONNECT_DASHBOARD_MAP_DETAIL', (int) $stats['noAddress'])
);

if ($this->pcEnabled) {
    $lastSync = (string) ($stats['lastSync'] ?? '');
    $tile(
        'index.php?option=com_cwmconnect&view=cpanel#pc-sync-card',
        'icon-refresh',
        Text::_('COM_CWMCONNECT_DASHBOARD_LAST_SYNC'),
        $lastSync !== '' ? HTMLHelper::_('date', $lastSync, Text::_('DATE_FORMAT_LC4')) : Text::_('COM_CWMCONNECT_DASHBOARD_NEVER'),
        $lastSync === '' ? '' : ($stats['lastSyncOk'] === false ? Text::_('COM_CWMCONNECT_DASHBOARD_SYNC_PARTIAL') : HTMLHelper::_('date', $lastSync, 'H:i'))
    );
}

$built = array_column($this->pdfCopies, 'built_at', 'kind');
$tile(
    'index.php?option=com_cwmconnect&view=reports#pdf-copies',
    'icon-file-pdf',
    Text::_('COM_CWMCONNECT_DASHBOARD_PDF'),
    (string) \count($this->pdfCopies),
    isset($built['members']) ? Text::sprintf('COM_CWMCONNECT_DASHBOARD_PDF_DETAIL', HTMLHelper::_('date', $built['members'], Text::_('DATE_FORMAT_LC4'))) : Text::_('COM_CWMCONNECT_DASHBOARD_PDF_NONE')
);
?>
        </div>

        <div class="row">
            <?php // ── What needs attention ─────────────────────────────?>
            <div class="col-lg-6 mb-3">
                <div class="card h-100" id="dashboard-attention">
                    <div class="card-header"><h3 class="card-title mb-0 h5"><?php echo Text::_('COM_CWMCONNECT_DASHBOARD_ATTENTION'); ?></h3></div>
                    <?php if ($this->attention === []) : ?>
                        <div class="card-body text-muted">
                            <span class="icon-check text-success me-1" aria-hidden="true"></span><?php echo Text::_('COM_CWMCONNECT_DASHBOARD_ATTENTION_NONE'); ?>
                        </div>
                    <?php else : ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($this->attention as $item) : ?>
                                <a class="list-group-item list-group-item-action" href="<?php echo Route::_($item['link']); ?>">
                                    <span class="badge bg-<?php echo $item['level'] === 'warning' ? 'warning text-dark' : 'info'; ?> me-2">!</span>
                                    <?php echo Text::plural($item['key'], $item['count']); ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php // ── Things to do ─────────────────────────────────────?>
            <div class="col-lg-6 mb-3">
                <div class="card h-100" id="directory-tools-card">
                    <div class="card-header"><h3 class="card-title mb-0 h5"><?php echo Text::_('COM_CWMCONNECT_DASHBOARD_ACTIONS'); ?></h3></div>
                    <div class="card-body d-flex flex-wrap gap-2 align-content-start">
                        <a class="btn btn-outline-secondary" href="<?php echo Route::_('index.php?option=com_cwmconnect&view=reports#pdf-copies'); ?>">
                            <span class="icon-file-pdf" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_DASHBOARD_BUILD_PDF'); ?>
                        </a>
                        <a class="btn btn-outline-secondary" href="<?php echo Route::_('index.php?option=com_cwmconnect&view=geostatus'); ?>">
                            <span class="icon-location" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_CPANEL_BTN_GEOSTATUS'); ?>
                        </a>
                        <a class="btn btn-outline-secondary" href="<?php echo Route::_('index.php?option=com_cwmconnect&view=reports'); ?>">
                            <span class="icon-download" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_DASHBOARD_EXPORTS'); ?>
                        </a>
                        <a class="btn btn-outline-secondary" href="<?php echo Route::_('index.php?option=com_cwmconnect&task=member.add'); ?>">
                            <span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_DASHBOARD_ADD_MEMBER'); ?>
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($this->pcEnabled) : ?>
            <div class="card mb-3" id="pc-sync-card">
                <div class="card-header"><h3 class="card-title mb-0 h5"><?php echo Text::_('COM_CWMCONNECT_PC_CARD_TITLE'); ?></h3></div>
                <div class="card-body">
                    <p class="text-muted"><?php echo Text::_('COM_CWMCONNECT_PC_CARD_INTRO'); ?></p>
                    <div class="btn-group flex-wrap" role="group" aria-label="<?php echo $this->escape(Text::_('COM_CWMCONNECT_PC_CARD_TITLE')); ?>">
                        <button type="button" class="btn btn-outline-secondary" data-pc-action="test">
                            <span class="icon-link" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_PC_BTN_TEST'); ?>
                        </button>
                        <button type="button" class="btn btn-primary" data-pc-action="sync">
                            <span class="icon-refresh" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_PC_BTN_SYNC'); ?>
                        </button>
                    </div>
                    <div class="mt-3" id="pc-sync-status" role="status" aria-live="polite"></div>
                    <div class="mt-2" id="pc-sync-result"></div>
                </div>
            </div>
        <?php endif; ?>

        <?php // ── Setup: the pages used now and then, moved off the menu ────?>
        <div class="card mb-3" id="dashboard-setup">
            <div class="card-header"><h3 class="card-title mb-0 h5"><?php echo Text::_('COM_CWMCONNECT_DASHBOARD_SETUP'); ?></h3></div>
            <div class="card-body d-flex flex-wrap gap-2">
                <?php
    $setup = [
        ['index.php?option=com_categories&extension=com_cwmconnect', 'icon-folder', 'COM_CWMCONNECT_CATEGORIES'],
        ['index.php?option=com_cwmconnect&view=dirheaders', 'icon-bookmark', 'COM_CWMCONNECT_DIRHEADER'],
        ['index.php?option=com_cwmconnect&view=positions', 'icon-briefcase', 'COM_CWMCONNECT_POSITIONS'],
        ['index.php?option=com_cwmconnect&view=kmls', 'icon-location', 'COM_CWMCONNECT_KML'],
        ['index.php?option=com_cwmconnect&view=feedtokens', 'icon-key', 'COM_CWMCONNECT_FEEDTOKENS'],
    ];

if ($this->pcEnabled) {
    $setup[] = ['index.php?option=com_cwmconnect&view=pcmappings', 'icon-list', 'COM_CWMCONNECT_PCMAPPINGS'];
    $setup[] = ['index.php?option=com_cwmconnect&view=reconcile', 'icon-users', 'COM_CWMCONNECT_RECONCILE'];
}

if ($isAdmin) {
    $setup[] = ['index.php?option=com_config&view=component&component=com_cwmconnect', 'icon-options', 'JOPTIONS'];
}
?>
                <?php foreach ($setup as [$link, $icon, $label]) : ?>
                    <a class="btn btn-sm btn-outline-secondary" href="<?php echo Route::_($link); ?>">
                        <span class="<?php echo $icon; ?>" aria-hidden="true"></span> <?php echo Text::_($label); ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>

        <?php // ── About: what the Info page used to say ───────────────────?>
        <p class="small text-muted mt-2" id="dashboard-about">
            <?php echo Text::sprintf('COM_CWMCONNECT_DASHBOARD_ABOUT', $this->xml !== null ? $this->escape((string) $this->xml->version) : ''); ?>
        </p>
    </div>
</form>
