<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 *
 * A household's picture in a 4:3 frame: the whole family photo, never cropped,
 * or, when the viewer may not see one, the photos of the household's adults
 * side by side, or a placeholder when there are none of those either. Each
 * photo comes through the photo proxy, which checks it again for the viewer.
 *
 * @var  array  $displayData
 *   - id        int                 Household id.
 *   - name      string              Household name, the family photo's alt text.
 *   - hasPhoto  bool                Whether the viewer may see the family photo.
 *   - photos    array<int, string>  Adults with a photo the viewer may see, member id => name.
 *   - sizes     string              The family photo's `sizes` attribute.
 */

use CWM\Component\Cwmconnect\Site\Helper\Layout;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

$id       = (int) ($displayData['id'] ?? 0);
$name     = (string) ($displayData['name'] ?? '');
$hasPhoto = (bool) ($displayData['hasPhoto'] ?? false) && $id > 0;
$photos   = array_slice((array) ($displayData['photos'] ?? []), 0, 4, true);
$sizes    = (string) ($displayData['sizes'] ?? '(max-width: 600px) 50vw, 400px');
$count    = count($photos);

// One row for up to three people, two rows of two for four.
$columns = $count === 4 ? 2 : max(1, $count);
$rows    = $count === 4 ? 2 : 1;
?>
<div class="ratio ratio-4x3 bg-body-tertiary cwmconnect-household-photo">
    <?php if ($hasPhoto) : ?>
        <?php echo Layout::render('photo', [
            'id'       => $id,
            'type'     => 'household',
            'hasPhoto' => true,
            'alt'      => $name,
            'class'    => 'w-100 h-100 object-fit-contain',
            'width'    => 400,
            'height'   => 300,
            'sizes'    => $sizes,
        ]); ?>
    <?php elseif ($count > 0) : ?>
        <div class="d-grid cwmconnect-household-mosaic"
             style="grid-template-columns: repeat(<?php echo $columns; ?>, minmax(0, 1fr)); grid-template-rows: repeat(<?php echo $rows; ?>, minmax(0, 1fr)); gap: 2px;">
            <?php foreach ($photos as $memberId => $memberName) : ?>
                <?php echo Layout::render('photo', [
                    'id'       => (int) $memberId,
                    'hasPhoto' => true,
                    'alt'      => (string) $memberName,
                    'class'    => 'w-100 h-100 object-fit-cover',
                    'sizes'    => $count === 1 ? $sizes : '(max-width: 600px) 25vw, 200px',
                ]); ?>
            <?php endforeach; ?>
        </div>
    <?php else : ?>
        <?php echo Layout::render('photo', [
            'id'       => $id,
            'type'     => 'household',
            'hasPhoto' => false,
            'alt'      => $name,
            'class'    => 'w-100 h-100',
        ]); ?>
    <?php endif; ?>
</div>
