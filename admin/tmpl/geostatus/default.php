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

use CWM\Component\Cwmconnect\Administrator\Service\Geocode\PinStatus;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;

/** @var \CWM\Component\Cwmconnect\Administrator\View\Geostatus\HtmlView $this */

$listOrder = $this->escape($this->state->get('list.ordering'));
$listDirn  = $this->escape($this->state->get('list.direction'));
$canEdit   = $this->canDo && $this->canDo->get('core.edit');
$counts    = $this->counts;
$filterUrl = static fn(string $reason): string => Route::_('index.php?option=com_cwmconnect&view=geostatus&filter[reason]=' . $reason);
$badges    = [
    PinStatus::NOT_FOUND  => 'bg-danger',
    PinStatus::WAITING    => 'bg-warning text-dark',
    PinStatus::RECHECK    => 'bg-warning text-dark',
    PinStatus::ROUGH      => 'bg-info text-dark',
    PinStatus::STREET     => 'bg-success',
    PinStatus::MANUAL     => 'bg-success',
    PinStatus::HOUSEHOLD  => 'bg-secondary',
    PinStatus::NO_ADDRESS => 'bg-secondary',
];
$attention = array_sum(array_intersect_key($counts, array_flip(PinStatus::ATTENTION)));
$toFind    = $counts[PinStatus::WAITING];
$toCheck   = $counts[PinStatus::RECHECK];
$google    = $this->provider['provider'] === 'google';
?>
<?php if ($canEdit) : ?>
    <?php // A plain panel, not a modal: Joomla 7 drops Bootstrap's modal script.?>
    <section class="card mb-3" id="geoupdatePanel" aria-labelledby="geoupdateHeading" tabindex="-1" hidden>
        <div class="card-body">
            <h2 class="h5 card-title" id="geoupdateHeading"
                data-done-label="<?php echo $this->escape(Text::_('COM_CWMCONNECT_LBL_GEOUPDATEDONE')); ?>">
                <?php echo Text::_('COM_CWMCONNECT_LBL_GEOUPDATEINPROGRESS'); ?>
            </h2>
            <p><?php echo Text::_('COM_CWMCONNECT_MAPLOC_RUN_INTRO'); ?></p>
            <div class="progress mb-3" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                <div id="geoupdateBar" class="progress-bar progress-bar-striped progress-bar-animated" style="width: 0%">0%</div>
            </div>
            <p id="geoupdateStatus">&mdash;</p>
            <button type="button" class="btn btn-primary" data-geoupdate-start data-geoupdate-mode="missing">
                <?php echo Text::plural('COM_CWMCONNECT_MAPLOC_RUN_MISSING', $toFind); ?>
            </button>
            <button type="button" class="btn btn-outline-primary" data-geoupdate-start data-geoupdate-mode="recheck">
                <?php echo Text::plural('COM_CWMCONNECT_MAPLOC_RUN_RECHECK', $toCheck); ?>
            </button>
            <button type="button" class="btn btn-secondary" data-geoupdate-close>
                <?php echo Text::_('JCLOSE'); ?>
            </button>
        </div>
    </section>
<?php endif; ?>

<div class="row g-3 mb-3">
    <section class="col-lg-8" aria-labelledby="maplocTotalsHeading">
        <div class="card h-100" id="maploc-totals">
            <div class="card-body">
                <h2 class="h5 card-title" id="maplocTotalsHeading"><?php echo Text::_('COM_CWMCONNECT_MAPLOC_TOTALS'); ?></h2>
                <p class="mb-2">
                    <a href="<?php echo $filterUrl(''); ?>" class="<?php echo $this->reason === '' ? 'fw-bold' : ''; ?>">
                        <?php echo Text::plural('COM_CWMCONNECT_MAPLOC_ATTENTION_N', $attention); ?>
                    </a>
                    &middot;
                    <a href="<?php echo $filterUrl('all'); ?>" class="<?php echo $this->reason === 'all' ? 'fw-bold' : ''; ?>">
                        <?php echo Text::plural('COM_CWMCONNECT_MAPLOC_ALL_N', array_sum($counts)); ?>
                    </a>
                </p>
                <ul class="list-unstyled row row-cols-1 row-cols-md-2 g-1 mb-0">
                    <?php foreach (PinStatus::ALL as $status) : ?>
                        <li class="col" data-status="<?php echo $status; ?>">
                            <a href="<?php echo $filterUrl($status); ?>" class="text-decoration-none<?php echo $this->reason === $status ? ' fw-bold' : ''; ?>">
                                <span class="badge <?php echo $badges[$status]; ?>" data-count><?php echo (int) $counts[$status]; ?></span>
                                <?php echo Text::_('COM_CWMCONNECT_MAPLOC_STATUS_' . strtoupper($status)); ?>
                            </a>
                            <div class="small text-body-secondary"><?php echo Text::_('COM_CWMCONNECT_MAPLOC_STATUS_' . strtoupper($status) . '_DESC'); ?></div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </section>
    <section class="col-lg-4" aria-labelledby="maplocProviderHeading">
        <div class="card h-100" id="maploc-provider">
            <div class="card-body">
                <h2 class="h5 card-title" id="maplocProviderHeading"><?php echo Text::_('COM_CWMCONNECT_MAPLOC_PROVIDER'); ?></h2>
                <?php if ($google) : ?>
                    <p><?php echo Text::_('COM_CWMCONNECT_MAPLOC_PROVIDER_GOOGLE'); ?></p>
                    <?php if (!$this->provider['key']) : ?>
                        <p class="text-danger"><?php echo Text::_('COM_CWMCONNECT_MAPLOC_PROVIDER_NO_KEY'); ?></p>
                    <?php endif; ?>
                <?php else : ?>
                    <p><?php echo Text::_('COM_CWMCONNECT_MAPLOC_PROVIDER_NOMINATIM'); ?></p>
                    <p><?php echo Text::sprintf('COM_CWMCONNECT_MAPLOC_PROVIDER_TIME', $toFind + $toCheck, max(1, (int) ceil(($toFind + $toCheck) * 1.2 / 60))); ?></p>
                    <?php if (!$this->provider['contact']) : ?>
                        <p class="text-danger"><?php echo Text::_('COM_CWMCONNECT_MAPLOC_PROVIDER_NO_CONTACT'); ?></p>
                    <?php endif; ?>
                <?php endif; ?>
                <p class="small text-body-secondary mb-0"><?php echo Text::_('COM_CWMCONNECT_MAPLOC_PROVIDER_CHECKS'); ?></p>
            </div>
        </div>
    </section>
</div>

<form action="<?php echo Route::_('index.php?option=com_cwmconnect&view=geostatus'); ?>" method="post" name="adminForm" id="adminForm">
    <div id="j-main-container">
        <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>

        <?php if (empty($this->items)) : ?>
            <div class="alert alert-info">
                <span class="icon-info-circle" aria-hidden="true"></span>
                <span class="visually-hidden"><?php echo Text::_('INFO'); ?></span>
                <?php echo Text::_($this->reason === '' ? 'COM_CWMCONNECT_MAPLOC_NOTHING_NEEDED' : 'JGLOBAL_NO_MATCHING_RESULTS'); ?>
            </div>
        <?php else : ?>
            <table class="table" id="memberList">
                <caption class="visually-hidden"><?php echo Text::_('COM_CWMCONNECT_TITLE_GEOUPDATE_STATUS'); ?></caption>
                <thead>
                    <tr>
                        <td class="w-1 text-center"><?php echo HTMLHelper::_('grid.checkall'); ?></td>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'JGLOBAL_TITLE', 'a.name', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_CWMCONNECT_FIELD_ADDRESS', 'a.address', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_CWMCONNECT_FIELD_STATUS', 'pin_status', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-md-table-cell"><?php echo Text::_('COM_CWMCONNECT_MAPLOC_PIN'); ?></th>
                        <th scope="col" class="w-1"><?php echo HTMLHelper::_('searchtools.sort', 'JGRID_HEADING_ID', 'a.id', $listDirn, $listOrder); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($this->items as $i => $item) :
                        $status   = (string) $item->pin_status;
                        $pinned   = (float) $item->lat != 0.0 && (float) $item->lng != 0.0;
                        $place    = implode(', ', array_filter(array_map('trim', [(string) $item->suburb, trim((string) $item->state . ' ' . (string) $item->postcode)])));
                        $editLink = Route::_('index.php?option=com_cwmconnect&task=member.edit&id=' . (int) $item->id);
                        ?>
                        <tr class="row<?php echo $i % 2; ?>" data-member="<?php echo (int) $item->id; ?>">
                            <td class="text-center"><?php echo HTMLHelper::_('grid.id', $i, $item->id); ?></td>
                            <td>
                                <a href="<?php echo $editLink; ?>"><?php echo $this->escape((string) $item->name); ?></a>
                                <?php if ($canEdit) : ?>
                                    <div class="small"><a href="<?php echo $editLink; ?>"><?php echo Text::_('COM_CWMCONNECT_MAPLOC_SET_BY_HAND'); ?></a></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php echo $this->escape((string) $item->address) ?: '<span class="text-body-secondary">' . Text::_('COM_CWMCONNECT_LBL_EMPTY') . '</span>'; ?>
                                <?php if ($place !== '') : ?>
                                    <div class="small"><?php echo $this->escape($place); ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?php echo $badges[$status] ?? 'bg-secondary'; ?>" data-status="<?php echo $this->escape($status); ?>">
                                    <?php echo Text::_('COM_CWMCONNECT_MAPLOC_STATUS_' . strtoupper($status)); ?>
                                </span>
                                <?php if ($status === PinStatus::NOT_FOUND && (string) $item->lookup_message !== '') : ?>
                                    <div class="small text-break"><?php echo $this->escape((string) $item->lookup_message); ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="d-none d-md-table-cell small">
                                <?php if ($pinned) : ?>
                                    <?php echo $this->escape(sprintf('%.5f, %.5f', (float) $item->lat, (float) $item->lng)); ?>
                                    <div>
                                        <a href="<?php echo $this->escape(sprintf('https://www.openstreetmap.org/?mlat=%.6f&mlon=%.6f#map=17/%.6f/%.6f', (float) $item->lat, (float) $item->lng, (float) $item->lat, (float) $item->lng)); ?>"
                                           target="_blank" rel="noopener noreferrer"><?php echo Text::_('COM_CWMCONNECT_MAPLOC_VIEW_PIN'); ?></a>
                                    </div>
                                <?php else : ?>
                                    <span class="text-body-secondary"><?php echo Text::_('COM_CWMCONNECT_MAPLOC_NO_PIN'); ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center"><?php echo (int) $item->id; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <?php echo $this->pagination?->getListFooter(); ?>
        <?php endif; ?>

        <input type="hidden" name="task" value=""/>
        <input type="hidden" name="boxchecked" value="0"/>
        <?php echo HTMLHelper::_('form.token'); ?>
    </div>
</form>
