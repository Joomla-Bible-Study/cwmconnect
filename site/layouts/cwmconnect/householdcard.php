<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 *
 * Directory household card: the family photo, or its adults' photos when the
 * viewer may not see one, the household's name and the names of the adults
 * listed in it, the whole card linking to the household page.
 *
 * @var  array  $displayData
 *   - id        int           Household id.
 *   - name      string        Household name.
 *   - hasPhoto  bool          Whether the viewer may see the household photo.
 *   - photos    array<int, string>  Adults with a photo the viewer may see, member id => name.
 *   - names     list<string>  The adults' names, head of the household first.
 *   - url       string        Link to the household page.
 */

use CWM\Component\Cwmconnect\Site\Helper\Layout;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

$id       = (int) ($displayData['id'] ?? 0);
$name     = (string) ($displayData['name'] ?? '');
$hasPhoto = (bool) ($displayData['hasPhoto'] ?? false);
$photos   = (array) ($displayData['photos'] ?? []);
$names    = array_values(array_map('strval', (array) ($displayData['names'] ?? [])));
$url      = (string) ($displayData['url'] ?? '');
?>
<a class="card h-100 text-decoration-none text-body shadow-sm cwm-member-card cwmconnect-household-card" href="<?php echo htmlspecialchars($url, ENT_QUOTES); ?>">
    <?php
    echo Layout::render('householdphoto', [
        'id'       => $id,
        'name'     => $name,
        'hasPhoto' => $hasPhoto,
        'photos'   => $photos,
        'sizes'    => '(max-width: 600px) 50vw, 300px',
    ]);
?>
    <div class="card-body p-2 text-center">
        <div class="fw-semibold text-truncate"><?php echo htmlspecialchars($name, ENT_QUOTES); ?></div>
        <?php foreach ($names as $person) : ?>
            <div class="small text-body-secondary text-truncate"><?php echo htmlspecialchars($person, ENT_QUOTES); ?></div>
        <?php endforeach; ?>
    </div>
</a>
