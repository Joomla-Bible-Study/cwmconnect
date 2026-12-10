<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Site\Helper\MapMarkers;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \CWM\Component\Cwmconnect\Site\View\Members\HtmlView $this */

// The pins travel in the page's script options (com_cwmconnect.map); the
// script builds the map and every popup from them with textContent, so no
// member's details are ever parsed as HTML.
$this->getDocument()->getWebAssetManager()
    ->useStyle('com_cwmconnect.markercluster-vendor-default-css')
    ->useScript('com_cwmconnect.member-map');

$pinCount    = \count($this->pins);
$memberCount = MapMarkers::memberCount($this->pins);
?>
<div class="cwmconnect-map">
    <div class="d-flex justify-content-between align-items-center gap-2 mb-3 flex-wrap">
        <h1 class="h2 mb-0"><?php echo Text::_('COM_CWMCONNECT_MAP_HEADING'); ?></h1>
        <a href="<?php echo Route::_('index.php?option=com_cwmconnect&view=members'); ?>" class="btn btn-outline-secondary btn-sm">
            <span class="icon-arrow-left" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_MAP_BACK_TO_DIRECTORY'); ?>
        </a>
    </div>

    <?php if ($pinCount === 0) : ?>
        <div class="alert alert-info"><?php echo Text::_('COM_CWMCONNECT_MAP_EMPTY'); ?></div>
    <?php else : ?>
        <p class="text-muted small"><?php echo Text::sprintf('COM_CWMCONNECT_MAP_SUMMARY', $memberCount, $pinCount); ?></p>
        <div id="cwmconnect-member-map" class="border rounded" style="height: 70vh; min-height: 400px;"
             role="region" aria-label="<?php echo $this->escape(Text::_('COM_CWMCONNECT_MAP_HEADING')); ?>">
            <noscript><div class="p-3"><?php echo Text::_('COM_CWMCONNECT_MAP_NOSCRIPT'); ?></div></noscript>
        </div>
    <?php endif; ?>
</div>
