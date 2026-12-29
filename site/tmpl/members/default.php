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
$this->getDocument()->getWebAssetManager()
    ->useStyle('com_cwmconnect.directory')
    ->useScript('bootstrap.dropdown');
?>
<div class="cwmconnect-members">
    <?php /* The search and its list controls share one form; the controls in the tool row join it by its id. */ ?>
    <form action="<?php echo Route::_('index.php?option=com_cwmconnect&view=members'); ?>" method="get"
          id="cwm-directory-filter" role="search" class="mb-2">
        <input type="hidden" name="option" value="com_cwmconnect">
        <input type="hidden" name="view" value="members">
        <?php /* A new search, layout or page size starts again from the first page. */ ?>
        <input type="hidden" name="limitstart" value="0">

        <label for="filter_search" class="visually-hidden"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_FILTER_SEARCH_LABEL'); ?></label>
        <div class="input-group">
            <span class="input-group-text" aria-hidden="true"><span class="icon-search"></span></span>
            <input type="search" name="filter_search" id="filter_search" class="form-control"
                   value="<?php echo $this->escape($search); ?>"
                   placeholder="<?php echo $this->escape(Text::_('COM_CWMCONNECT_MEMBERS_FILTER_SEARCH_HINT')); ?>">
            <button type="submit" class="btn btn-primary"><?php echo Text::_('JSEARCH_FILTER_SUBMIT'); ?></button>
        </div>
    </form>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 cwmconnect-directory-tools">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <?php /* mb-0: templates such as Cassiopeia give a button group a bottom margin, which lifts it above the row. */ ?>
            <div class="btn-group btn-group-sm mb-0" role="group" aria-label="<?php echo $this->escape(Text::_('COM_CWMCONNECT_MEMBERS_LAYOUT_LABEL')); ?>">
                <button type="submit" form="cwm-directory-filter" name="layout_mode" value="grid"
                        class="btn btn-outline-secondary<?php echo $gridActive; ?>"<?php echo $layoutMode === 'grid' ? ' aria-pressed="true"' : ''; ?>>
                    <span class="icon-grid-2" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_MEMBERS_LAYOUT_GRID'); ?>
                </button>
                <button type="submit" form="cwm-directory-filter" name="layout_mode" value="table"
                        class="btn btn-outline-secondary<?php echo $tableActive; ?>"<?php echo $layoutMode === 'table' ? ' aria-pressed="true"' : ''; ?>>
                    <span class="icon-list" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_MEMBERS_LAYOUT_TABLE'); ?>
                </button>
            </div>

            <div class="d-flex align-items-center gap-2 small">
                <label for="per_page" class="mb-0"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_PER_PAGE_SHOW'); ?></label>
                <select name="per_page" id="per_page" form="cwm-directory-filter" class="form-select form-select-sm w-auto"
                        onchange="this.form.submit()">
                    <?php foreach (DirectoryPageSize::CHOICES as $size) : ?>
                        <option value="<?php echo $size; ?>"<?php echo $size === $perPage ? ' selected' : ''; ?>><?php echo $size === 0 ? Text::_('JALL') : $size; ?></option>
                    <?php endforeach; ?>
                </select>
                <span><?php echo Text::_('COM_CWMCONNECT_MEMBERS_PER_PAGE_SUFFIX'); ?></span>
            </div>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <?php if ($this->canViewMap) : ?>
                <a href="<?php echo Route::_('index.php?option=com_cwmconnect&view=members&layout=map'); ?>"
                   class="btn btn-outline-primary btn-sm"
                   title="<?php echo $this->escape(Text::_('COM_CWMCONNECT_MAP_BUTTON_TITLE')); ?>">
                    <span class="icon-location" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_MAP_BUTTON'); ?>
                </a>
            <?php endif; ?>
            <a href="<?php echo Route::_('index.php?option=com_cwmconnect&view=members&format=pdf'); ?>"
               class="btn btn-outline-primary btn-sm" target="_blank" rel="noopener"
               title="<?php echo $this->escape(Text::_('COM_CWMCONNECT_PDF_DOWNLOAD_BUTTON_TITLE')); ?>">
                <span class="icon-file-pdf" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_PDF_DOWNLOAD_BUTTON'); ?>
            </a>
            <?php if ($this->canViewMap) : ?>
            <div class="dropdown">
                <button type="button" class="btn btn-outline-primary btn-sm dropdown-toggle" id="cwm-directory-more"
                        data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
                    <?php echo Text::_('COM_CWMCONNECT_MEMBERS_MORE'); ?>
                </button>
                <div class="dropdown-menu dropdown-menu-end p-3" aria-labelledby="cwm-directory-more" style="min-width: 18rem;">
                    <form action="<?php echo Route::_('index.php?option=com_cwmconnect&task=members.kmlFeed'); ?>" method="post">
                        <label for="members-feed-label" class="form-label fw-semibold mb-1"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_KML_FEED_HEADING'); ?></label>
                        <p class="small text-body-secondary mb-2"><?php echo Text::_('COM_CWMCONNECT_MEMBERS_KML_FEED_HELP'); ?></p>
                        <input type="text" name="feed_label" id="members-feed-label" class="form-control form-control-sm mb-2" maxlength="120"
                               placeholder="<?php echo $this->escape(Text::_('COM_CWMCONNECT_MEMBERS_KML_FEED_NAME_PLACEHOLDER')); ?>">
                        <button type="submit" class="btn btn-secondary btn-sm w-100"
                                title="<?php echo $this->escape(Text::_('COM_CWMCONNECT_KML_DOWNLOAD_BUTTON_TITLE')); ?>">
                            <span class="icon-location" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_MEMBERS_KML_FEED_DOWNLOAD'); ?>
                        </button>
                        <?php echo HTMLHelper::_('form.token'); ?>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>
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
