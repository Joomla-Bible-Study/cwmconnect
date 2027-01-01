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

/** @var \CWM\Component\Cwmconnect\Site\Service\DirectoryPdfPresenter $this */

$currentLetter = null;

// The width inside the margins: the layouts narrow to it on booklet pages.
$contentWidth = $this->pageSize[0] - $this->margins['left'] - $this->margins['right'];
$narrow       = $contentWidth < 150;

// Base body size drives everything else via em units, so the "large print"
// option scales the whole document.
$fontBase = $this->appearance['fontBasePt'] ?? 10.0;

/**
 * An alphabetical (A, B, C…) surname divider when the leading letter changes,
 * else ''. Shares $currentLetter by reference across the listing passes.
 */
$divider = function (object $item) use (&$currentLetter): string {
    $surname = trim((string) ($item->surname ?? '')) ?: trim((string) ($item->lname ?? ''));
    $letter  = strtoupper(mb_substr($surname, 0, 1)) ?: '#';

    if ($letter === $currentLetter) {
        return '';
    }

    $currentLetter = $letter;

    return $letter;
};

/**
 * Photo-detail entry: photo left, details right. $isStaff adds the position
 * line. Used by the staff section and the photo_detail listing.
 */
$renderEntry = function (object $item, string $role = '', string $heading = ''): void {
    // No photo: the details stand alone rather than beside a blank tile.
    $photo = $this->memberPhotoPath($item);
    ?>
    <table class="entry">
        <?php if ($heading !== '') : ?>
            <?php // A section's heading is the first row of its first entry, which never splits, so it never ends a page alone.?>
            <tr><td colspan="<?php echo $photo !== null ? 2 : 1; ?>" class="section-heading-cell"><?php echo $this->showContents ? '<tocentry content="' . $this->escape($heading) . '" />' : ''; ?><?php echo $this->escape($heading); ?></td></tr>
            <tr><td colspan="<?php echo $photo !== null ? 2 : 1; ?>" style="height: 4mm;"></td></tr>
        <?php endif; ?>
        <tr>
            <?php if ($photo !== null) : ?>
                <td class="photo-cell">
                    <img class="photo" src="<?php echo $this->escape($photo); ?>" width="106" alt="" />
                </td>
            <?php endif; ?>
            <td class="details<?php echo $photo === null ? ' fam-nophoto' : ''; ?>">
                <div class="name"><?php echo $this->escape($this->memberName($item)); ?><?php if ($this->isHidden($item)) : ?> <span class="hidden-badge">hidden</span><?php endif; ?></div>

                <?php if ($role !== '') : ?>
                    <div class="line position"><?php echo $this->escape($role); ?></div>
                <?php endif; ?>

                <?php foreach (array_filter([(string) ($item->telephone ?? ''), (string) ($item->mobile ?? '')]) as $phone) : ?>
                    <div class="line"><?php echo $this->escape($this->phone($phone)); ?></div>
                <?php endforeach; ?>

                <?php if (!empty($item->email_to)) : ?>
                    <div class="line email"><?php echo $this->escape((string) $item->email_to); ?></div>
                <?php endif; ?>
            </td>
        </tr>
    </table>
    <div class="rule"></div>
    <?php
};

/**
 * Compact member block for one cell of the two-column photo-detail grid:
 * a small photo beside name/address/anniversary/phone/email. No staff
 * position line (that section stays full-width via $renderEntry).
 */
$renderCellInner = function (object $item): void {
    $photo    = $this->memberPhotoPath($item);
    $locality = $this->memberLocality($item);
    ?>
    <table class="cell-entry">
        <tr>
            <?php if ($photo !== null) : ?>
                <td class="cell-photo-cell">
                    <img class="photo" src="<?php echo $this->escape($photo); ?>" width="83" alt="" />
                </td>
            <?php endif; ?>
            <td class="cell-details<?php echo $photo === null ? ' fam-nophoto' : ''; ?>">
                <div class="name"><?php echo $this->indexEntry($item); ?><?php echo $this->escape($this->memberName($item)); ?><?php if ($this->isHidden($item)) : ?> <span class="hidden-badge">hidden</span><?php endif; ?></div>

                <?php if (!empty($item->address)) : ?>
                    <div class="line"><?php echo $this->escape((string) $item->address); ?></div>
                <?php endif; ?>

                <?php if ($locality !== '') : ?>
                    <div class="line"><?php echo $this->escape($locality); ?></div>
                <?php endif; ?>

                <?php if ($anniversary = $this->memberAnniversary($item)) : ?>
                    <div class="line muted"><?php echo Text::sprintf('COM_CWMCONNECT_PDF_ANNIVERSARY', $this->escape($anniversary)); ?></div>
                <?php endif; ?>

                <?php foreach (array_filter([(string) ($item->telephone ?? ''), (string) ($item->mobile ?? '')]) as $phone) : ?>
                    <div class="line"><?php echo $this->escape($this->phone($phone)); ?></div>
                <?php endforeach; ?>

                <?php if (!empty($item->email_to)) : ?>
                    <div class="line email"><?php echo $this->escape((string) $item->email_to); ?></div>
                <?php endif; ?>
            </td>
        </tr>
    </table>
    <?php
};

/**
 * Render a list of members as a two-column grid (two entries per row). The
 * outer table paginates between rows; each cell avoids splitting internally.
 * A letter heading shares an unbreakable block with the first row, so it
 * never ends a page alone.
 */
$renderTwoColumn = function (array $members, string $letter = '') use ($renderCellInner): void {
    $members = array_values($members);
    $count   = \count($members);

    for ($i = 0; $i < $count; $i += 2) {
        if ($i === 0) {
            echo '<table class="entry-grid" style="page-break-inside: avoid;"><tbody>';

            if ($letter !== '') {
                echo '<tr><td colspan="2" class="letter-cell"><div class="letter">' . $this->escape($letter) . '</div></td></tr>';
            }
        } elseif ($i === 2) {
            echo '<table class="entry-grid"><tbody>';
        }

        echo '<tr><td class="entry-cell">';
        $renderCellInner($members[$i]);
        echo '</td><td class="entry-cell">';

        if (isset($members[$i + 1])) {
            $renderCellInner($members[$i + 1]);
        }

        echo '</td></tr>';

        if ($i === 0 || $i + 2 >= $count) {
            echo '</tbody></table>';
        }
    }
};

/**
 * Family-photo grid: one card per household — the family photo + the family
 * headline name ("SURNAME, Given and Given"), three per row. Mirrors the
 * reference directory's pictorial grid.
 */
$familyGrid = function (array $households): void {
    $columns = 3;
    $count   = \count($households);

    for ($i = 0; $i < $count; $i += $columns) :
        ?>
        <table class="grid">
            <tr>
                <?php for ($c = 0; $c < $columns; $c++) : ?>
                    <?php $household = $households[$i + $c] ?? null; ?>
                    <td class="grid-cell">
                        <?php if ($household !== null) : ?>
                            <?php $src = $this->householdTileSrc($household); ?>
                            <?php if ($src !== null) : ?>
                                <img class="grid-photo" src="<?php echo $this->escape($src); ?>" width="178" alt="" />
                            <?php else : ?>
                                <div class="grid-nophoto"><span><?php echo $this->escape(mb_strtoupper(mb_substr((string) $household['surname'], 0, 2))); ?></span></div>
                            <?php endif; ?>
                            <div class="grid-name"><?php echo $this->escape($this->householdDisplayName($household)); ?></div>
                        <?php endif; ?>
                    </td>
                <?php endfor; ?>
            </tr>
        </table>
        <?php
    endfor;
};

/**
 * A household's details: its name over a rule, the shared address, then each
 * member's given name and personal contact.
 */
$familyDetails = function (array $household): void {
    $head     = $this->householdHead($household);
    $locality = $this->householdLocality($household);
    ?>
    <div class="fam-name"><?php echo $this->escape($this->householdDisplayName($household)); ?></div>
    <?php if (!empty($head->address)) : ?>
        <div class="line"><?php echo $this->escape((string) $head->address); ?></div>
    <?php endif; ?>
    <?php if ($locality !== '') : ?>
        <div class="line"><?php echo $this->escape($locality); ?></div>
    <?php endif; ?>
    <?php foreach ($household['members'] as $member) : ?>
        <?php
        $contact = array_values(array_filter([
            $this->phone(trim((string) ($member->telephone ?? '')) ?: trim((string) ($member->mobile ?? ''))),
            trim((string) ($member->email_to ?? '')),
        ]));
        ?>
        <div class="line member">
            <?php echo $this->indexEntry($member); ?><strong><?php echo $this->escape($this->memberGiven($member)); ?></strong><?php if ($contact !== []) : ?> — <?php echo $this->escape(implode(' · ', $contact)); ?><?php endif; ?>
        </div>
    <?php endforeach; ?>
    <?php
};

/**
 * One household's entry, in the style the families-per-page option picks:
 * 8 (small picture beside, two columns), 4 (picture above, two columns) or
 * 2 (large picture beside, one column). Without a picture, the details stand
 * alone instead of beside an empty tile.
 */
$familyEntry = function (array $household) use ($familyDetails, $contentWidth): void {
    $src = $this->householdPhotoSrc($household);

    // The larger styles keep their columns even with a soft card in place of
    // a missing picture; the compact one simply leaves the picture out.
    if ($src === null && $this->familiesPerPage !== 8) {
        $src = $this->householdCardSrc($household);
    }

    if ($this->familiesPerPage === 4) {
        echo '<div class="fam-four">';

        if ($src !== null) {
            echo '<div class="fam-four-photo"><img src="' . $this->escape($src) . '" style="height: 44mm; max-width: 100%;" alt="" /></div>';
        }

        echo '<div class="cell-details fam-details">';
        $familyDetails($household);
        echo '</div></div>';

        return;
    }

    $wide = $this->familiesPerPage === 2;
    // The large picture takes a little under half the width, at 4:3.
    $photoWidth = (int) round($contentWidth * 0.44);
    ?>
    <table class="cell-entry<?php echo $wide ? ' fam-two' : ''; ?>">
        <tr>
            <?php if ($src !== null) : ?>
                <td class="<?php echo $wide ? 'fam-two-photo' : 'cell-photo-cell fam-photo-cell'; ?>"<?php echo $wide ? ' style="width: ' . ($photoWidth + 4) . 'mm;"' : ''; ?>>
                    <img class="photo" src="<?php echo $this->escape($src); ?>" style="<?php echo $wide ? 'height: ' . (int) round($photoWidth * 0.73) . 'mm; max-width: ' . $photoWidth . 'mm;' : 'max-width: 30mm; max-height: 30mm;'; ?>" alt="" />
                </td>
            <?php endif; ?>
            <td class="cell-details fam-details<?php echo $src === null ? ' fam-nophoto' : ''; ?>">
                <?php $familyDetails($household); ?>
            </td>
        </tr>
    </table>
    <?php
};

/**
 * Render households as entries, two to a row (one for the large style). When
 * a letter heads the group, it shares a block with the first row, so the
 * heading never ends a page alone.
 */
$familyDetail = function (array $households, string $letter = '') use ($familyEntry): void {
    $households = array_values($households);
    $count      = \count($households);
    $perRow     = $this->familiesPerPage === 2 ? 1 : 2;
    $width      = $perRow === 1 ? '100%' : '50%';

    for ($i = 0; $i < $count; $i += $perRow) {
        $first = $i === 0;

        if ($first || $i === $perRow) {
            echo $first ? '<table class="entry-grid" style="page-break-inside: avoid;"><tbody>' : '<table class="entry-grid"><tbody>';
        }

        if ($first && $letter !== '') {
            echo '<tr><td colspan="' . $perRow . '" class="letter-cell"><div class="letter">' . $this->escape($letter) . '</div></td></tr>';
        }

        echo '<tr>';

        for ($c = 0; $c < $perRow; $c++) {
            echo '<td class="entry-cell" style="width: ' . $width . ';">';

            if (isset($households[$i + $c])) {
                $familyEntry($households[$i + $c]);
            }

            echo '</td>';
        }

        echo '</tr>';

        if ($first || $i + $perRow >= $count) {
            echo '</tbody></table>';
        }
    }
};

/**
 * Photo grid: compact cards (photo + name + primary phone), three per row.
 * Contact detail is intentionally minimal — pair with an appended roster for
 * full contact info.
 */
$renderGrid = function (array $items): void {
    $columns = 3;
    $count   = \count($items);

    for ($i = 0; $i < $count; $i += $columns) :
        ?>
        <table class="grid">
            <tr>
                <?php for ($c = 0; $c < $columns; $c++) : ?>
                    <?php $item = $items[$i + $c] ?? null; ?>
                    <td class="grid-cell">
                        <?php if ($item !== null) : ?>
                            <?php $src = $this->memberPhotoSrc($item); ?>
                            <?php if ($src !== null) : ?>
                                <img class="grid-photo" src="<?php echo $this->escape($src); ?>" width="178" alt="" />
                            <?php else : ?>
                                <div class="grid-nophoto"><span><?php echo $this->escape($this->memberInitials($item)); ?></span></div>
                            <?php endif; ?>
                            <div class="grid-name"><?php echo $this->indexEntry($item); ?><?php echo $this->escape($this->memberName($item)); ?><?php if ($this->isHidden($item)) : ?> <span class="hidden-badge">hidden</span><?php endif; ?></div>
                            <?php $phone = $this->phone(trim((string) ($item->telephone ?? '')) ?: trim((string) ($item->mobile ?? ''))); ?>
                            <?php if ($phone !== '') : ?>
                                <div class="grid-line"><?php echo $this->escape($phone); ?></div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                <?php endfor; ?>
            </tr>
        </table>
        <?php
    endfor;
};

/**
 * Text roster, compact and in two columns: the name in bold, then a line for
 * the address and a line for phone and email. $index puts each name in the
 * index, for when the roster is the main listing (not a repeat at the back).
 * Each entry is a one-cell table, which mPDF never splits across columns; a
 * letter heading shares its first entry's table, so it never stands alone.
 */
$renderRoster = function (array $items, bool $dividers, bool $index = false) use (&$currentLetter, $divider): void {
    $currentLetter = null;

    echo '<columns column-count="2" column-gap="8" />';

    foreach ($items as $item) :
        $heading = $dividers ? $divider($item) : '';
        $where   = array_filter([trim((string) ($item->address ?? '')), $this->memberLocality($item)]);
        $contact = array_filter([
            $this->phone((string) ($item->telephone ?? '')),
            $this->phone((string) ($item->mobile ?? '')),
            trim((string) ($item->email_to ?? '')),
        ]);
        ?>
        <table class="roster-row">
            <?php if ($heading !== '') : ?>
                <tr><td class="roster-letter"><?php echo $this->escape($heading); ?></td></tr>
            <?php endif; ?>
            <tr><td class="roster-cell">
                <span class="roster-name"><?php echo $index ? $this->indexEntry($item) : ''; ?><?php echo $this->escape($this->memberName($item)); ?></span><?php if ($this->isHidden($item)) : ?> <span class="hidden-badge">hidden</span><?php endif; ?>
                <?php if ($where !== []) : ?>
                    <br /><span class="roster-info"><?php echo $this->escape(implode(', ', $where)); ?></span>
                <?php endif; ?>
                <?php if ($contact !== []) : ?>
                    <br /><span class="roster-info"><?php echo $this->escape(implode(' · ', $contact)); ?></span>
                <?php endif; ?>
            </td></tr>
        </table>
        <?php
    endforeach;

    echo '<columns column-count="1" />';
};

/**
 * Birthdays or anniversaries month by month, in three columns: the month's
 * name, then a line per date with the day and the name. Never a year.
 *
 * @param  array<int, list<array{day: int, name: string}>>  $months
 */
$monthList = function (array $months) use ($narrow): void {
    $names = [1 => 'JANUARY', 'FEBRUARY', 'MARCH', 'APRIL', 'MAY', 'JUNE', 'JULY', 'AUGUST', 'SEPTEMBER', 'OCTOBER', 'NOVEMBER', 'DECEMBER'];

    echo '<columns column-count="' . ($narrow ? 2 : 3) . '" column-gap="6" />';

    foreach ($months as $month => $lines) {
        foreach (array_values($lines) as $n => $line) {
            // The month's name shares a table with its first line, so it never
            // ends a column alone; mPDF doesn't split a table across columns.
            echo '<table class="cal">';

            if ($n === 0) {
                echo '<tr><td class="cal-month">' . $this->escape(Text::_($names[$month] ?? '')) . '</td></tr>';
            }

            echo '<tr><td class="cal-line"><span class="cal-day">' . (int) $line['day'] . '</span>&nbsp;&nbsp;' . $this->escape($line['name']) . '</td></tr>';
            echo '</table>';
        }
    }

    echo '<columns column-count="1" />';
};

/**
 * A section heading, listed on the contents page when there is one.
 */
$sectionHeading = function (string $text): void {
    if ($this->showContents) {
        echo '<tocentry content="' . $this->escape($text) . '" />';
    }

    echo '<h2 class="section-heading">' . $this->escape($text) . '</h2>';
};

$accent   = $this->accent;
$margins  = $this->margins;
$pageMm   = $this->pageSize;
$furnish  = $this->furniture !== [];
$cover    = $this->cover;
$hasCover = !empty($cover['enabled']);
$verse    = trim((string) ($cover['verse'] ?? ''));
$services = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $this->serviceTimes) ?: [])));
$hasInside = trim((string) $this->welcome) !== '' || $verse !== '' || $services !== [];
$hasFront  = $hasCover || $hasInside;
// The cover frame fills the page inside the margins.
$frameHeight = max(120, (int) floor($pageMm[1] - $margins['top'] - $margins['bottom'] - 4));
$pageMargins = $margins['top'] . 'mm ' . $margins['right'] . 'mm ' . $margins['bottom'] . 'mm ' . $margins['left'] . 'mm';
?>
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: <?php echo $fontBase; ?>pt; color: #2b2b2b; }
<?php if ($furnish) : ?>
    /* Front pages (cover, welcome) carry no header or footer; the contents page
       has the footer; the directory pages have both. */
    @page front { margin: <?php echo $pageMargins; ?>; }
    @page contents { margin: <?php echo $pageMargins; ?>; margin-footer: <?php echo $margins['footer']; ?>mm;
        odd-footer-name: html_cwmFooter; even-footer-name: html_cwmFooter; }
    @page main { margin: <?php echo $pageMargins; ?>; margin-header: <?php echo $margins['header']; ?>mm; margin-footer: <?php echo $margins['footer']; ?>mm;
        odd-header-name: html_cwmHeader; even-header-name: html_cwmHeader;
        odd-footer-name: html_cwmFooter; even-footer-name: html_cwmFooter; }
<?php endif; ?>
    h1 { font-size: 1.8em; margin: 0 0 2mm; color: #1a1a1a; }
    .meta { font-size: 0.8em; color: #888; margin-bottom: 6mm; }

    /* Running header and footer. */
    .furniture { font-size: 0.7em; color: #777; }
    .furniture-church { letter-spacing: 1pt; text-transform: uppercase; }

    /* Cover: a framed page — "CHURCH DIRECTORY" between rules, the church's
       name, a tagline, the photo, the edition and the address. */
    .cover { border: 0.75pt solid #c9ced6; height: <?php echo $frameHeight; ?>mm; padding: 9mm 9mm 0; text-align: center; }
    .cover-eyebrow { width: 100%; margin: 0 0 4mm; }
    .cover-eyebrow td { font-size: 0.72em; letter-spacing: 2pt; color: #555; text-transform: uppercase; white-space: nowrap; padding: 0 3mm; }
    .cover-eyebrow td.rule { width: 30%; border-bottom: 0.75pt solid <?php echo $accent; ?>; padding: 0; }
    .cover-name { font-size: 2.7em; font-weight: bold; color: #1a1a1a; line-height: 1.15; }
    .cover-tagline { font-size: 1em; font-style: italic; color: #444; margin-top: 2mm; }
    .cover-photo { margin-top: 7mm; }
    .cover-nophoto { margin: 18mm auto 0; border-top: 1.5pt solid <?php echo $accent; ?>; width: 40%; }
    .cover-edition { font-size: 1.05em; font-weight: bold; color: #1a1a1a; margin-top: 7mm; }
    .cover-line { font-size: 0.85em; color: #444; line-height: 1.6; }

    /* Welcome page. */
    .welcome-title { width: 100%; border-bottom: 1pt solid <?php echo $accent; ?>; margin-bottom: 6mm; }
    .welcome-title td { padding: 0 0 1.5mm; vertical-align: bottom; }
    .welcome-heading { font-size: 1.9em; font-weight: bold; color: #1a1a1a; }
    .welcome-church { font-size: 0.7em; letter-spacing: 1.5pt; text-transform: uppercase; color: <?php echo $accent; ?>; text-align: right; }
    .welcome-body { font-size: 1em; line-height: 1.55; color: #2b2b2b; }
    .welcome-body p { margin: 0 0 3mm; }
    .verse { margin: 10mm 0 0; padding: 4mm 5mm; background: #f2f4f7; border-left: 2pt solid <?php echo $accent; ?>; }
    .verse-text { font-style: italic; font-size: 1.05em; line-height: 1.5; color: #222; }
    .verse-ref { font-size: 0.8em; color: #555; margin-top: 2mm; }
    .gather { width: 100%; margin-top: 14mm; }
    .gather td { vertical-align: top; width: 50%; padding-right: 6mm; }
    .gather-head { font-size: 0.78em; letter-spacing: 1.5pt; text-transform: uppercase; color: <?php echo $accent; ?>; margin-bottom: 2mm; }
    .gather-line { font-size: 0.92em; line-height: 1.5; }

    /* Contents page (mPDF's own table of contents). */
    .contents-heading { font-size: 1.9em; font-weight: bold; color: #1a1a1a; border-bottom: 1pt solid <?php echo $accent; ?>; padding-bottom: 1.5mm; margin-bottom: 6mm; }
    div.mpdf_toc { font-family: DejaVu Sans, sans-serif; }
    div.mpdf_toc_level_0 { line-height: 1.9; margin: 0; }
    span.mpdf_toc_t_level_0 { font-size: 1.05em; font-weight: normal; color: #1a1a1a; }
    span.mpdf_toc_p_level_0 { font-size: 1.05em; color: <?php echo $accent; ?>; }

    /* Section heading (e.g. "Church Board", "Church Families"); as a table
       row where it opens the section's first entry. */
    td.section-heading-cell { font-size: 1.6em; font-weight: bold; color: #1a1a1a; border-bottom: 1pt solid <?php echo $accent; ?>; padding: 0 0 1mm; }
    .section-heading {
        font-size: 1.6em; font-weight: bold; color: #1a1a1a;
        border-bottom: 1pt solid <?php echo $accent; ?>;
        margin: 0 0 4mm; padding-bottom: 1mm;
    }

    /* Alphabetical section divider. */
    .letter {
        font-size: 1.4em; font-weight: bold; color: <?php echo $accent; ?>;
        border-bottom: 0.5pt solid #c9ced6;
        margin: 4mm 0 2mm; padding-bottom: 1mm;
        page-break-after: avoid;
    }

    /* Photo-detail entry — a 2-cell table so the photo and details sit side by
       side and the whole block never splits across a page. */
    .entry { width: 100%; page-break-inside: avoid; margin-bottom: 4mm; }
    .entry td { vertical-align: top; padding: 0; }
    .photo-cell { width: 32mm; }
    /* mpdf only reliably honours sizing as an inline attribute, so photo width
       is set inline on the <img>; this just styles the border. */
    .entry img.photo { border: 0.5pt solid #ccc; }
    .no-photo {
        width: 28mm; height: 37mm;
        background: #eef0f2; border: 0.5pt solid #ccc;
        color: #9aa0a6; font-size: 1.8em; font-weight: bold;
        text-align: center;
    }
    .no-photo span { vertical-align: middle; }

    .details { padding-left: 4mm; }
    .details .name { font-size: 1.2em; font-weight: bold; color: #1a1a1a; }
    .details .line { font-size: 0.95em; line-height: 1.35; }
    .details .position { font-style: italic; color: #555; }
    .details .muted { color: #777; }
    .details .email { color: <?php echo $accent; ?>; }

    .rule { border-bottom: 0.25pt solid #e2e2e2; margin-bottom: 4mm; }

    /* Photo-detail two-column member grid. */
    .entry-grid { width: 100%; }
    .entry-grid td.entry-cell {
        width: 50%; vertical-align: top;
        padding: 0 4mm 4mm 0;
        page-break-inside: avoid;
    }
    .cell-entry { width: 100%; }
    .cell-entry td { vertical-align: top; padding: 0; }
    .cell-photo-cell { width: 25mm; }
    .cell-entry img.photo { border: 0.5pt solid #ccc; }
    .cell-no-photo {
        width: 22mm; height: 29mm;
        background: #eef0f2; border: 0.5pt solid #ccc;
        color: #9aa0a6; font-size: 1.4em; font-weight: bold; text-align: center;
    }
    .cell-no-photo span { vertical-align: middle; }
    .cell-details { padding-left: 3mm; }
    .cell-details .name { font-size: 1.05em; font-weight: bold; color: #1a1a1a; }
    .cell-details .line { font-size: 0.82em; line-height: 1.3; }
    .cell-details .muted { color: #777; }
    .cell-details .email { color: <?php echo $accent; ?>; }

    /* Family entries. The name sits over a thin rule; without a picture the
       details take the whole cell. */
    .fam-name { font-size: 1.05em; font-weight: bold; color: #1a1a1a; border-bottom: 0.5pt solid #c9ced6; padding-bottom: 0.8mm; margin-bottom: 1mm; }
    .fam-photo-cell { width: 33mm; }
    .fam-nophoto { padding-left: 0; }
    td.letter-cell { padding: 0; border-bottom: 0.5pt solid #c9ced6; }
    td.letter-cell .letter { border-bottom: 0; margin-bottom: 0; }
    .fam-two td { vertical-align: top; }
    .fam-two-photo { padding-right: 5mm; }
    .fam-two .fam-name { font-size: 1.35em; }
    .fam-two .line { font-size: 0.95em; }
    .fam-four { page-break-inside: avoid; }
    .fam-four-photo { text-align: center; margin-bottom: 2mm; }
    .fam-four .fam-details { padding-left: 0; }

    /* Photo grid (compact cards). */
    .grid { width: 100%; page-break-inside: avoid; }
    .grid td.grid-cell { width: 33%; text-align: center; vertical-align: top; padding: 0 2mm 6mm; }
    .grid img.grid-photo { border: 0.5pt solid #ccc; }
    .grid .grid-nophoto {
        width: 47mm; height: 63mm; margin: 0 auto;
        background: #eef0f2; border: 0.5pt solid #ccc;
        color: #9aa0a6; font-size: 2.6em; font-weight: bold; text-align: center;
    }
    .grid .grid-name { font-weight: bold; font-size: 0.95em; margin-top: 2mm; }
    .grid .grid-line { font-size: 0.85em; color: #555; }

    /* Text roster: compact, in two columns. */
    table.roster-row { width: 100%; border-collapse: collapse; page-break-inside: avoid; }
    td.roster-letter { font-size: 1.3em; font-weight: bold; color: <?php echo $accent; ?>; border-bottom: 0.5pt solid #c9ced6; padding: 3mm 0 0.8mm; }
    td.roster-cell { font-size: 1em; line-height: 1.3; padding: 1.2mm 0 1.2mm; border-bottom: 0.25pt solid #e6e8eb; }
    span.roster-name { font-size: 0.92em; font-weight: bold; color: #1a1a1a; }
    span.roster-info { font-size: 0.8em; color: #555; }

    /* Birthdays and anniversaries, month by month. */
    table.cal { width: 100%; border-collapse: collapse; page-break-inside: avoid; }
    td.cal-month { font-size: 0.85em; font-weight: bold; letter-spacing: 1.2pt; text-transform: uppercase; color: <?php echo $accent; ?>;
        border-bottom: 0.5pt solid #c9ced6; padding: 3.5mm 0 0.6mm; }
    td.cal-line { font-size: 0.85em; line-height: 1.45; padding: 0.4mm 0 0; }
    span.cal-day { font-weight: bold; color: #1a1a1a; }

    /* Index of names: each name a one-row table, its letter in the first. */
    div.mpdf_index_main { font-family: DejaVu Sans, sans-serif; }
    table.idx { width: 100%; border-collapse: collapse; page-break-inside: avoid; }
    td.idx-letter { font-size: 1em; font-weight: bold; color: <?php echo $accent; ?>; border-bottom: 0.5pt solid #c9ced6; padding: 3mm 0 0.6mm; }
    td.idx-entry { font-size: 0.85em; line-height: 1.4; color: #2b2b2b; padding: 0.3mm 0 0; }

    /* Back cover. */
    .back { border: 0.75pt solid #c9ced6; height: <?php echo $frameHeight; ?>mm; padding: 30mm 14mm 0; text-align: center; }
    .back-name { font-size: 2em; font-weight: bold; color: #1a1a1a; }
    .back-rule { width: 30%; margin: 5mm auto 7mm; border-top: 1.5pt solid <?php echo $accent; ?>; }
    .back-verse { font-style: italic; font-size: 1.02em; line-height: 1.5; color: #333; }
    .back-ref { font-size: 0.8em; color: #555; margin-top: 1.5mm; }
    .back-head { font-size: 0.72em; letter-spacing: 1.5pt; text-transform: uppercase; color: <?php echo $accent; ?>; margin: 11mm 0 1.5mm; }
    .back-line { font-size: 0.9em; line-height: 1.55; color: #333; }
    .back-printed { font-size: 0.72em; color: #888; margin-top: 14mm; }

    .hidden-badge { background: #dc3545; color: #fff; font-size: 0.7em; padding: 0 1mm; border-radius: 1mm; }

    .pagebreak { page-break-after: always; }
</style>

<?php // ── Running header and footer (mPDF named blocks, used by the page rules) ─?>
<?php if ($furnish) : ?>
    <htmlpageheader name="cwmHeader">
        <?php if (($this->furniture['header'] ?? '') !== '') : ?>
            <div class="furniture" style="text-align: center; font-weight: bold;"><?php echo $this->escape($this->furniture['header']); ?></div>
        <?php endif; ?>
    </htmlpageheader>
    <htmlpagefooter name="cwmFooter">
        <table width="100%" class="furniture" style="border-top: 0.5pt solid #c9ced6;">
            <tr>
                <td width="40%" class="furniture-church" style="padding-top: 1.5mm;"><?php echo $this->escape((string) ($cover['name'] ?? '')); ?></td>
                <td width="35%" align="center" style="padding-top: 1.5mm;"><?php echo $this->escape($this->furniture['footerCentre'] ?? ''); ?></td>
                <td width="25%" align="right" style="padding-top: 1.5mm;"><?php echo $this->escape($this->furniture['footerRight'] ?? '{PAGENO}'); ?></td>
            </tr>
        </table>
    </htmlpagefooter>
<?php endif; ?>

<?php // ── Cover page ────────────────────────────────────────────────?>
<?php if ($hasCover) : ?>
    <div class="cover"<?php echo $furnish ? ' style="page: front;"' : ''; ?>>
        <table class="cover-eyebrow">
            <tr>
                <td class="rule">&nbsp;</td>
                <td><?php echo $this->escape((string) ($cover['title'] ?? '')); ?></td>
                <td class="rule">&nbsp;</td>
            </tr>
        </table>
        <div class="cover-name"><?php echo $this->escape((string) ($cover['name'] ?? '')); ?></div>
        <?php if (trim((string) ($cover['tagline'] ?? '')) !== '') : ?>
            <div class="cover-tagline"><?php echo $this->escape(trim((string) $cover['tagline'])); ?></div>
        <?php endif; ?>
        <?php if (!empty($cover['image'])) : ?>
            <div class="cover-photo">
                <img src="<?php echo $this->escape((string) $cover['image']); ?>" style="width: 100%;" alt="" />
            </div>
        <?php else : ?>
            <div class="cover-nophoto"></div>
        <?php endif; ?>
        <?php if (trim((string) ($cover['edition'] ?? '')) !== '') : ?>
            <div class="cover-edition"><?php echo $this->escape(trim((string) $cover['edition'])); ?></div>
        <?php endif; ?>
        <?php $addressLines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) ($cover['address'] ?? '')) ?: []))); ?>
        <?php if ($addressLines !== []) : ?>
            <div class="cover-line"><?php echo $this->escape(implode(' · ', $addressLines)); ?></div>
        <?php endif; ?>
        <?php $coverContact = array_values(array_filter([$this->phone((string) ($cover['phone'] ?? '')), trim((string) ($cover['website'] ?? ''))])); ?>
        <?php if ($coverContact !== []) : ?>
            <div class="cover-line"><?php echo $this->escape(implode(' · ', $coverContact)); ?></div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php // ── Welcome page: the letter, a verse, service times and where to find us ─?>
<?php if ($hasInside) : ?>
    <?php if ($hasCover) : ?>
        <?php echo $furnish ? '<pagebreak page-selector="front" />' : '<div class="pagebreak"></div>'; ?>
    <?php endif; ?>
    <table class="welcome-title">
        <tr>
            <td class="welcome-heading"><?php echo Text::_('COM_CWMCONNECT_PDF_WELCOME_HEADING'); ?></td>
            <td class="welcome-church"><?php echo $this->escape((string) ($cover['name'] ?? '')); ?></td>
        </tr>
    </table>
    <?php if (trim((string) $this->welcome) !== '') : ?>
        <div class="welcome-body"><?php echo $this->welcome; ?></div>
    <?php endif; ?>
    <?php if ($verse !== '') : ?>
        <div class="verse">
            <div class="verse-text"><?php echo nl2br($this->escape($verse)); ?></div>
            <?php if (trim((string) ($cover['verseRef'] ?? '')) !== '') : ?>
                <div class="verse-ref"><?php echo $this->escape(trim((string) $cover['verseRef'])); ?></div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php
    $findUs = array_values(array_filter(array_merge(
        array_map('trim', preg_split('/\r\n|\r|\n/', (string) ($cover['address'] ?? '')) ?: []),
        [$this->phone((string) ($cover['phone'] ?? '')), trim((string) ($cover['email'] ?? '')), trim((string) ($cover['website'] ?? ''))],
    )));
    ?>
    <?php if ($services !== [] || $findUs !== []) : ?>
        <table class="gather">
            <tr>
                <?php if ($services !== []) : ?>
                    <td>
                        <div class="gather-head"><?php echo Text::_('COM_CWMCONNECT_PDF_WHEN_WE_GATHER'); ?></div>
                        <?php foreach ($services as $serviceLine) : ?>
                            <div class="gather-line"><?php echo $this->escape($serviceLine); ?></div>
                        <?php endforeach; ?>
                    </td>
                <?php endif; ?>
                <?php if ($findUs !== []) : ?>
                    <td>
                        <div class="gather-head"><?php echo Text::_('COM_CWMCONNECT_PDF_WHERE_TO_FIND_US'); ?></div>
                        <?php foreach ($findUs as $findLine) : ?>
                            <div class="gather-line"><?php echo $this->escape($findLine); ?></div>
                        <?php endforeach; ?>
                    </td>
                <?php endif; ?>
            </tr>
        </table>
    <?php endif; ?>
<?php endif; ?>

<?php // ── Contents, then the directory pages with their header and footer ────?>
<?php
// The directory pages are numbered from 1, as a printed directory is, and the
// contents page in roman numerals. The index reads its numbers the same way,
// so they still match the footers once mPDF moves the contents page into place.
?>
<?php if ($this->showContents && $furnish) : ?>
    <tocpagebreak links="off" toc-page-selector="contents" page-selector="main" resetpagenum="1" pagenumstyle="1" toc-resetpagenum="1" toc-pagenumstyle="i"
        toc-preHTML="<?php echo $this->escape('<div class="contents-heading">' . $this->escape(Text::_('COM_CWMCONNECT_PDF_CONTENTS_HEADING')) . '</div>'); ?>" />
<?php elseif ($furnish && $hasFront) : ?>
    <pagebreak page-selector="main" resetpagenum="1" />
<?php elseif ($furnish) : ?>
    <sethtmlpageheader name="cwmHeader" value="on" show-this-page="1" />
    <sethtmlpagefooter name="cwmFooter" value="on" show-this-page="1" />
<?php elseif ($hasFront) : ?>
    <div class="pagebreak"></div>
<?php endif; ?>
<?php // ── Front-matter sections: Church Board, Officers, Staff ───────────?>
<?php
$frontSections = [
    ['heading' => Text::_('COM_CWMCONNECT_PDF_BOARD_HEADING'),    'members' => $this->board],
    ['heading' => Text::_('COM_CWMCONNECT_PDF_OFFICERS_HEADING'), 'members' => $this->officers],
    ['heading' => Text::_('COM_CWMCONNECT_PDF_STAFF_HEADING'),    'members' => $this->staff],
];

$renderedSection = false;

foreach ($frontSections as $section) {
    if ($section['members'] === []) {
        continue;
    }

    $renderedSection = true;

    foreach (array_values($section['members']) as $n => $sectionMember) {
        $renderEntry($sectionMember, $this->memberRole($sectionMember), $n === 0 ? $section['heading'] : '');
    }
}

if ($renderedSection) {
    echo '<div class="pagebreak"></div>';
}
?>

<?php // ── Member listing ───────────────────────────────────────────────?>
<?php if ($this->showTitleBlock) : ?>
    <?php $sectionHeading(Text::_('COM_CWMCONNECT_PDF_TITLE')); ?>
    <div class="meta">
        <?php echo Text::sprintf('COM_CWMCONNECT_PDF_GENERATED', date('F j, Y'), \count($this->items)); ?>
    </div>
<?php endif; ?>

<?php
$currentLetter = null;

if ($this->pdfLayout === 'photo_grid') {
    $renderGrid($this->items);
} elseif ($this->pdfLayout === 'roster') {
    $renderRoster($this->items, $this->showSectionHeaders, true);
} elseif ($this->pdfLayout === 'family') {
    // Family-centric: optionally a photo grid of every household first, then
    // the households grouped under alphabetical surname dividers.
    $households = $this->households();

    if ($this->showFamilyGrid) {
        $familyGrid($households);

        echo '<div class="pagebreak"></div>';
        $sectionHeading(Text::_('COM_CWMCONNECT_PDF_FAMILIES_HEADING'));
    }

    if ($this->showSectionHeaders) {
        $groupedFamilies = [];

        foreach ($households as $household) {
            $letter                     = strtoupper(mb_substr((string) $household['surname'], 0, 1)) ?: '#';
            $groupedFamilies[$letter][] = $household;
        }

        foreach ($groupedFamilies as $letter => $group) {
            $familyDetail($group, (string) $letter);
        }
    } else {
        $familyDetail($households);
    }
} else {
    // photo_detail — two columns, with full-width alphabetical dividers
    // between letter groups so the columns reset cleanly under each header.
    $grouped = [];

    if ($this->showSectionHeaders) {
        foreach ($this->items as $item) {
            $surname            = trim((string) ($item->surname ?? '')) ?: trim((string) ($item->lname ?? ''));
            $letter             = strtoupper(mb_substr($surname, 0, 1)) ?: '#';
            $grouped[$letter][] = $item;
        }
    } else {
        $grouped[''] = $this->items;
    }

    foreach ($grouped as $letter => $members) {
        $renderTwoColumn($members, (string) $letter);
    }
}

// Photos-front / roster-back: append a text roster after the photo pages.
if ($this->appendRoster && $this->pdfLayout !== 'roster') {
    echo '<div class="pagebreak"></div>';
    $sectionHeading(Text::_('COM_CWMCONNECT_PDF_ROSTER_HEADING'));
    $renderRoster($this->items, $this->showSectionHeaders);
}

// ── Back of the book: birthdays, anniversaries, the index of names ──────
$backSections = [
    ['heading' => Text::_('COM_CWMCONNECT_PDF_BIRTHDAYS_HEADING'),     'months' => $this->showBirthdays ? $this->birthdaysByMonth() : []],
    ['heading' => Text::_('COM_CWMCONNECT_PDF_ANNIVERSARIES_HEADING'), 'months' => $this->showAnniversaries ? $this->anniversariesByMonth() : []],
];

foreach ($backSections as $backSection) {
    if ($backSection['months'] === []) {
        continue;
    }

    echo '<div class="pagebreak"></div>';
    $sectionHeading($backSection['heading']);
    $monthList($backSection['months']);
}

if ($this->showIndex) {
    echo '<div class="pagebreak"></div>';
    $sectionHeading(Text::_('COM_CWMCONNECT_PDF_INDEX_HEADING'));
    echo '<columns column-count="2" column-gap="8" />';
    echo '<indexinsert usedivletters="on" links="off" collation="en_US.utf8" collation-group="English_United_States" />';
    echo '<columns column-count="1" />';
}

// ── Back cover: no header or footer, like the front ────────────────────
$churchName = trim((string) ($cover['name'] ?? ''));

if ($this->hasBackCover()) :
    $backAddress = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) ($cover['address'] ?? '')) ?: [])));
    $backContact = array_values(array_filter([$this->phone((string) ($cover['phone'] ?? '')), trim((string) ($cover['email'] ?? '')), trim((string) ($cover['website'] ?? ''))]));
    ?>
    <pagebreak page-selector="front" />
    <div class="back">
        <div class="back-name"><?php echo $this->escape($churchName); ?></div>
        <div class="back-rule"></div>
        <?php if ($verse !== '') : ?>
            <div class="back-verse"><?php echo nl2br($this->escape($verse)); ?></div>
            <?php if (trim((string) ($cover['verseRef'] ?? '')) !== '') : ?>
                <div class="back-ref"><?php echo $this->escape(trim((string) $cover['verseRef'])); ?></div>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($services !== []) : ?>
            <div class="back-head"><?php echo Text::_('COM_CWMCONNECT_PDF_WHEN_WE_GATHER'); ?></div>
            <?php foreach ($services as $serviceLine) : ?>
                <div class="back-line"><?php echo $this->escape($serviceLine); ?></div>
            <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($backAddress !== [] || $backContact !== []) : ?>
            <div class="back-head"><?php echo Text::_('COM_CWMCONNECT_PDF_WHERE_TO_FIND_US'); ?></div>
            <?php foreach (array_merge($backAddress, $backContact) as $backLine) : ?>
                <div class="back-line"><?php echo $this->escape($backLine); ?></div>
            <?php endforeach; ?>
        <?php endif; ?>
        <div class="back-printed"><?php echo $this->escape(Text::sprintf('COM_CWMCONNECT_PDF_PRINTED', date('F j, Y'))); ?></div>
    </div>
<?php endif; ?>
