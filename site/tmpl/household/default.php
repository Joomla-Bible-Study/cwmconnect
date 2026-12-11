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

use CWM\Component\Cwmconnect\Site\Helper\Layout;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \CWM\Component\Cwmconnect\Site\View\Household\HtmlView $this */

$this->getDocument()->getWebAssetManager()->useStyle('com_cwmconnect.directory');

$household = $this->item->household;
$members   = $this->item->members;

// The household shares its address and phone; any member who hid them has
// already hidden them for all (MemberVisibility::SHARED).
$shared = null;

foreach ($members as $member) {
    if ((int) $member->is_child === 0 && (trim((string) ($member->address ?? '')) !== '' || trim((string) ($member->telephone ?? '')) !== '')) {
        $shared = $member;
        break;
    }
}

$address = $shared === null ? '' : trim(implode("\n", array_filter([
    trim((string) ($shared->address ?? '')),
    trim(implode(' ', array_filter([(string) ($shared->suburb ?? ''), (string) ($shared->state ?? ''), (string) ($shared->postcode ?? '')]))),
    trim((string) ($shared->country ?? '')),
])));
$phone = $shared === null ? '' : trim((string) ($shared->telephone ?? ''));
?>
<div class="com-cwmconnect-household">
    <div class="d-flex align-items-center gap-3 mb-4">
        <?php if ($this->item->showPhoto) : ?>
            <div class="flex-shrink-0" style="width: 240px; max-width: 40%;">
                <?php echo Layout::render('householdphoto', [
                    'id'       => (int) $household->id,
                    'name'     => (string) $household->name,
                    'hasPhoto' => true,
                    'sizes'    => '240px',
                ]); ?>
            </div>
        <?php else : ?>
            <?php echo Layout::render('photo', [
                'id'       => (int) $household->id,
                'type'     => 'household',
                'hasPhoto' => false,
                'alt'      => (string) $household->name,
                'rounded'  => true,
                'width'    => 96,
                'height'   => 96,
                'sizes'    => '96px',
            ]); ?>
        <?php endif; ?>
        <div>
            <h1 class="h2 mb-1"><?php echo $this->escape((string) $household->name); ?></h1>
            <?php if ($address !== '') : ?>
                <div><?php echo nl2br($this->escape($address)); ?></div>
            <?php endif; ?>
            <?php if ($phone !== '') : ?>
                <div><a href="tel:<?php echo $this->escape($phone); ?>"><?php echo $this->escape($phone); ?></a></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="row row-cols-1 row-cols-md-2 g-3">
        <?php foreach ($members as $member) :
            $profileUrl = Route::_('index.php?option=com_cwmconnect&view=profile&id=' . (int) $member->id);
            $birthdate  = trim((string) ($member->birthdate ?? ''));
            ?>
            <div class="col">
                <div class="card h-100 com-cwmconnect-household-member">
                    <div class="card-body d-flex gap-3">
                        <a href="<?php echo $profileUrl; ?>">
                            <?php echo Layout::render('photo', [
                                'id'       => (int) $member->id,
                                'hasPhoto' => (string) ($member->image ?? '') !== '',
                                'alt'      => (string) $member->name,
                                'width'    => 96,
                                'height'   => 128,
                                'sizes'    => '96px',
                            ]); ?>
                        </a>
                        <div>
                            <h2 class="h5 mb-2"><a href="<?php echo $profileUrl; ?>"><?php echo $this->escape((string) $member->name); ?></a></h2>
                            <dl class="row mb-0 small">
                                <?php if (!empty($member->email_to)) : ?>
                                    <dt class="col-4"><?php echo Text::_('JGLOBAL_EMAIL'); ?></dt>
                                    <dd class="col-8"><a href="mailto:<?php echo $this->escape((string) $member->email_to); ?>"><?php echo $this->escape((string) $member->email_to); ?></a></dd>
                                <?php endif; ?>
                                <?php if (!empty($member->mobile)) : ?>
                                    <dt class="col-4"><?php echo Text::_('COM_CWMCONNECT_MOBILE'); ?></dt>
                                    <dd class="col-8"><a href="tel:<?php echo $this->escape((string) $member->mobile); ?>"><?php echo $this->escape((string) $member->mobile); ?></a></dd>
                                <?php endif; ?>
                                <?php if ($birthdate !== '' && !str_starts_with($birthdate, '0000')) : ?>
                                    <dt class="col-4"><?php echo Text::_('COM_CWMCONNECT_DETAIL_BIRTHDATE'); ?></dt>
                                    <dd class="col-8"><?php echo HTMLHelper::_('date', $birthdate, Text::_('COM_CWMCONNECT_HOUSEHOLD_BIRTHDAY_FORMAT'), 'UTC'); ?></dd>
                                <?php endif; ?>
                            </dl>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($this->item->hiddenCount > 0) : ?>
        <p class="text-body-secondary mt-3 mb-0"><?php echo Text::plural('COM_CWMCONNECT_PROFILE_HOUSEHOLD_OTHERS_N', $this->item->hiddenCount); ?></p>
    <?php endif; ?>
</div>
