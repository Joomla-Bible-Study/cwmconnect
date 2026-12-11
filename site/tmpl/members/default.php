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

use CWM\Component\Cwmconnect\Site\Helper\DirectoryCards;
use CWM\Component\Cwmconnect\Site\Helper\DirectoryPageSize;
use CWM\Component\Cwmconnect\Site\Helper\HouseholdGroups;
use CWM\Component\Cwmconnect\Site\Helper\Layout;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \CWM\Component\Cwmconnect\Site\View\Members\HtmlView $this */

$search      = (string) $this->state->get('filter.search', '');
$perPage     = (int) $this->state->get('list.limit', DirectoryPageSize::DEFAULT);
$layoutMode  = $this->layoutMode === 'table' ? 'table' : 'grid';
$groups      = HouseholdGroups::group($this->items);
$groupTitle  = static fn(array $group): string => $group['id'] === 0
    ? Text::_('COM_CWMCONNECT_MEMBERS_NO_HOUSEHOLD')
    : ($group['name'] !== '' ? $group['name'] : Text::_('COM_CWMCONNECT_MEMBERS_HOUSEHOLD_UNNAMED'));
$gridActive  = $layoutMode === 'grid' ? ' active' : '';
$tableActive = $layoutMode === 'table' ? ' active' : '';

$profileLink = static fn(int $id): string => Route::_('index.php?option=com_cwmconnect&view=profile&id=' . $id);

// The component's own front-end stylesheet was registered but never actually
// requested by any site view, so none of it has been reaching the browser. The
// directory grid below depends on it.
$this->getDocument()->getWebAssetManager()->useStyle('com_cwmconnect.directory');
?>
<div class="cwmconnect-members">
    <form action="<?php echo Route::_('index.php?option=com_cwmconnect&view=members'); ?>" method="get" class="row g-2 align-items-end mb-3">
        <input type="hidden" name="option" value="com_cwmconnect">
        <input type="hidden" name="view" value="members">
        <?php // A new search or page size starts again from the first page.?>
        <input type="hidden" name="limitstart" value="0">

        <div class="col-md-5">
            <label for="filter_search" class="form-label"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_FILTER_SEARCH_LABEL'); ?></label>
            <input type="search" name="filter_search" id="filter_search" class="form-control"
                   value="<?php echo $this->escape($search); ?>"
                   placeholder="<?php echo $this->escape(Text::_('COM_CWMCONNECT_MEMBERS_FILTER_SEARCH_HINT')); ?>">
        </div>

        <div class="col-md-3">
            <label class="form-label"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_LAYOUT_LABEL'); ?></label>
            <div class="btn-group d-flex" role="group" aria-label="<?php echo $this->escape(Text::_('COM_CWMCONNECT_MEMBERS_LAYOUT_LABEL')); ?>">
                <button type="submit" name="layout_mode" value="grid" class="btn btn-outline-secondary<?php echo $gridActive; ?>">
                    <span class="icon-grid-2" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_MEMBERS_LAYOUT_GRID'); ?>
                </button>
                <button type="submit" name="layout_mode" value="table" class="btn btn-outline-secondary<?php echo $tableActive; ?>">
                    <span class="icon-list" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_MEMBERS_LAYOUT_TABLE'); ?>
                </button>
            </div>
        </div>

        <div class="col-6 col-md-2">
            <label for="per_page" class="form-label"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_PER_PAGE_LABEL'); ?></label>
            <select name="per_page" id="per_page" class="form-select" onchange="this.form.submit()">
                <?php foreach (DirectoryPageSize::CHOICES as $size) : ?>
                    <option value="<?php echo $size; ?>"<?php echo $size === $perPage ? ' selected' : ''; ?>>
                        <?php echo $size === 0 ? Text::_('JALL') : $size; ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="col-6 col-md-2 text-end">
            <button type="submit" class="btn btn-primary">
                <span class="icon-search" aria-hidden="true"></span> <?php echo Text::_('JSEARCH_FILTER_SUBMIT'); ?>
            </button>
        </div>
    </form>

    <div class="d-flex justify-content-end align-items-end gap-2 mb-3 flex-wrap">
        <?php if ($this->canViewMap) : ?>
            <a href="<?php echo Route::_('index.php?option=com_cwmconnect&view=members&layout=map'); ?>"
               class="btn btn-outline-primary btn-sm"
               title="<?php echo $this->escape(Text::_('COM_CWMCONNECT_MAP_BUTTON_TITLE')); ?>">
                <span class="icon-location" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_MAP_BUTTON'); ?>
            </a>
        <?php endif; ?>
        <a href="<?php echo Route::_('index.php?option=com_cwmconnect&view=members&format=pdf'); ?>"
           class="btn btn-primary btn-sm" target="_blank" rel="noopener"
           title="<?php echo $this->escape(Text::_('COM_CWMCONNECT_PDF_DOWNLOAD_BUTTON_TITLE')); ?>">
            <span class="icon-file-pdf" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_PDF_DOWNLOAD_BUTTON'); ?>
        </a>
        <form action="<?php echo Route::_('index.php?option=com_cwmconnect&task=members.kmlFeed'); ?>" method="post"
              class="d-flex align-items-end gap-2">
            <div>
                <label for="members-feed-label" class="form-label small mb-0"><?php echo Text::_('COM_CWMCONNECT_KML_DOWNLOAD_BUTTON'); ?></label>
                <input type="text" name="feed_label" id="members-feed-label" class="form-control form-control-sm" maxlength="120"
                       style="max-width:16rem;"
                       placeholder="<?php echo $this->escape(Text::_('COM_CWMCONNECT_MEMBERS_KML_FEED_NAME_PLACEHOLDER')); ?>">
            </div>
            <button type="submit" class="btn btn-outline-secondary btn-sm text-nowrap"
                    title="<?php echo $this->escape(Text::_('COM_CWMCONNECT_KML_DOWNLOAD_BUTTON_TITLE')); ?>">
                <span class="icon-location" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_MEMBERS_KML_FEED_DOWNLOAD'); ?>
            </button>
            <?php echo HTMLHelper::_('form.token'); ?>
        </form>
    </div>

    <?php if ($this->cardsMode) :
        $householdCards = array_filter($this->cards, static fn(array $card): bool => $card['type'] === 'household');
        $personCards    = array_filter($this->cards, static fn(array $card): bool => $card['type'] === 'member');
        ?>
        <p class="small text-body-secondary cwmconnect-cards-hint"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_CARDS_HINT'); ?></p>
        <?php if ($this->cards === []) : ?>
            <?php echo Layout::render('emptystate', [
                'icon'    => 'icon-users',
                'message' => Text::_('COM_CWMCONNECT_MEMBERS_EMPTY'),
            ]); ?>
        <?php endif; ?>
        <?php if ($householdCards !== []) : ?>
            <div class="cwmconnect-photo-grid cwmconnect-household-cards">
                <?php foreach ($householdCards as $card) : ?>
                    <?php echo Layout::render('householdcard', [
                        'id'       => (int) $card['id'],
                        'name'     => $card['name'] !== '' ? $card['name'] : Text::_('COM_CWMCONNECT_MEMBERS_HOUSEHOLD_UNNAMED'),
                        'hasPhoto' => $card['image'] !== '',
                        'names'    => $card['names'],
                        'photos'   => $card['photos'],
                        'url'      => Route::_('index.php?option=com_cwmconnect&view=household&id=' . (int) $card['id']),
                    ]); ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($personCards !== []) : ?>
            <h2 class="h5 mt-4 mb-3 cwmconnect-household-heading"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_NO_HOUSEHOLD'); ?></h2>
            <div class="cwmconnect-photo-grid">
                <?php foreach ($personCards as $card) :
                    $item = $card['member'];
                    ?>
                    <?php echo Layout::render('membercard', [
                        'id'         => (int) $item->id,
                        'name'       => DirectoryCards::name($item),
                        'hasPhoto'   => (string) ($item->image ?? '') !== '',
                        'profileUrl' => $profileLink((int) $item->id),
                        'household'  => '',
                    ]); ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php elseif ($this->items === []) : ?>
        <?php echo Layout::render('emptystate', [
            'icon'    => 'icon-users',
            'message' => Text::_('COM_CWMCONNECT_MEMBERS_EMPTY'),
        ]); ?>
    <?php elseif ($layoutMode === 'grid') : ?>
        <?php foreach ($groups as $group) : ?>
            <h2 class="h5 mt-4 mb-3 cwmconnect-household-heading">
                <?php if ($group['id'] > 0) : ?>
                    <a href="<?php echo Route::_('index.php?option=com_cwmconnect&view=household&id=' . $group['id']); ?>"><?php echo $this->escape($groupTitle($group)); ?></a>
                <?php else : ?>
                    <?php echo $this->escape($groupTitle($group)); ?>
                <?php endif; ?>
            </h2>
            <div class="cwmconnect-photo-grid">
                <?php foreach ($group['members'] as $item) : ?>
                    <?php echo Layout::render('membercard', [
                        'id'         => (int) $item->id,
                        'name'       => trim(($item->name ?: '') ?: ($item->lname ?: '')),
                        'hasPhoto'   => (string) ($item->image ?? '') !== '',
                        'profileUrl' => $profileLink((int) $item->id),
                        'household'  => '',
                    ]); ?>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    <?php else : ?>
        <table class="table table-striped">
            <caption class="visually-hidden"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_TABLE_CAPTION'); ?></caption>
            <thead>
                <tr>
                    <th scope="col"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_TABLE_NAME'); ?></th>
                    <th scope="col" class="d-none d-md-table-cell"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_TABLE_CATEGORY'); ?></th>
                    <th scope="col" class="d-none d-md-table-cell"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_TABLE_HOUSEHOLD'); ?></th>
                    <th scope="col" class="d-none d-lg-table-cell"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_TABLE_CONTACT'); ?></th>
                </tr>
            </thead>
            <?php foreach ($groups as $group) : ?>
            <tbody>
                <tr class="cwmconnect-household-heading">
                    <th scope="rowgroup" colspan="4" class="table-active">
                        <?php if ($group['id'] > 0) : ?>
                            <a href="<?php echo Route::_('index.php?option=com_cwmconnect&view=household&id=' . $group['id']); ?>"><?php echo $this->escape($groupTitle($group)); ?></a>
                        <?php else : ?>
                            <?php echo $this->escape($groupTitle($group)); ?>
                        <?php endif; ?>
                    </th>
                </tr>
            <?php foreach ($group['members'] as $item) :
                $profileUrl = $profileLink((int) $item->id);
                ?>
                <tr>
                    <td>
                        <a href="<?php echo $profileUrl; ?>">
                            <?php echo $this->escape(trim(($item->name ?: '') ?: ($item->lname ?: ''))); ?>
                        </a>
                    </td>
                    <td class="d-none d-md-table-cell"><?php echo $this->escape((string) ($item->category_title ?? '')); ?></td>
                    <td class="d-none d-md-table-cell"><?php echo $this->escape((string) ($item->household_name ?? '')); ?></td>
                    <td class="d-none d-lg-table-cell">
                        <?php if (!empty($item->email_to)) : ?>
                            <a href="mailto:<?php echo $this->escape((string) $item->email_to); ?>"><?php echo $this->escape((string) $item->email_to); ?></a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>

    <?php echo $this->pagination?->getListFooter(); ?>
</div>
