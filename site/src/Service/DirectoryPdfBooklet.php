<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Service;

use setasign\Fpdi\PdfParser\StreamReader;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Turns a directory printed on booklet pages into one ready to print and fold.
 *
 * A folded booklet needs a page count that is a multiple of four, so Notes
 * pages are added, before the back cover when there is one, so that it stays
 * the outside back. The pages can then be placed two to a side of a sheet in
 * saddle-stitch order: printed double-sided, flipping on the short edge, the
 * stack folds in half into the booklet.
 *
 * The rendered PDF is read from memory; nothing is written to disk.
 * mPDF's autoloader has to be loaded first.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DirectoryPdfBooklet
{
    /**
     * The page order once padded to a multiple of four: the book's pages by
     * number, with null for each Notes page added.
     *
     * @param   int   $pages      The book's page count.
     * @param   bool  $backCover  Whether the last page is the back cover, which stays last.
     *
     * @return  list<int|null>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function padded(int $pages, bool $backCover): array
    {
        $order = $pages > 0 ? range(1, $pages) : [];
        $notes = array_fill(0, (4 - $pages % 4) % 4, null);

        if ($backCover && $pages > 1) {
            return [...\array_slice($order, 0, -1), ...$notes, $pages];
        }

        return [...$order, ...$notes];
    }

    /**
     * The sides of the sheets in print order, each the positions (1-based,
     * in the padded book) of the left and right page. Sheet `s` carries
     * pages N−2s and 1+2s on its front, 2+2s and N−1−2s on its back, so
     * every side's two pages add up to N+1.
     *
     * @param   int  $pages  The padded page count, a multiple of four.
     *
     * @return  list<array{0: int, 1: int}>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function sides(int $pages): array
    {
        if ($pages <= 0 || $pages % 4 !== 0) {
            throw new \InvalidArgumentException('A folded booklet needs a multiple of four pages.');
        }

        $sides = [];

        for ($sheet = 0; $sheet < intdiv($pages, 4); $sheet++) {
            $sides[] = [$pages - 2 * $sheet, 1 + 2 * $sheet];
            $sides[] = [2 + 2 * $sheet, $pages - 1 - 2 * $sheet];
        }

        return $sides;
    }

    /**
     * Pad the book to a multiple of four pages and, when a sheet is given,
     * place it two pages a side in fold order.
     *
     * @param   string                      $pdf        The rendered book.
     * @param   array<string, mixed>        $config     The mPDF settings it was rendered with.
     * @param   array{0: float, 1: float}|null  $sheet  The landscape sheet (width, height) in mm, or null for single pages.
     * @param   string                      $notesHtml  The HTML of a Notes page.
     * @param   bool                        $backCover  Whether the book's last page is its back cover.
     *
     * @return  string  The finished PDF.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function finish(string $pdf, array $config, ?array $sheet, string $notesHtml, bool $backCover): string
    {
        // mPDF turns a format given upright on its side for 'L'.
        $out   = new \Mpdf\Mpdf(array_merge($config, $sheet !== null ? ['format' => [$sheet[1], $sheet[0]], 'orientation' => 'L'] : [], [
            'margin_top' => 0, 'margin_right' => 0, 'margin_bottom' => 0, 'margin_left' => 0, 'margin_header' => 0, 'margin_footer' => 0,
        ]));
        $count = $out->setSourceFile(StreamReader::createByString($pdf));
        $order = self::padded($count, $backCover);

        if ($sheet === null && \count($order) === $count) {
            return $pdf;
        }

        $templates = [];

        for ($page = 1; $page <= $count; $page++) {
            $templates[$page] = $out->importPage($page);
        }

        $notes = null;

        if (\in_array(null, $order, true)) {
            $blank = new \Mpdf\Mpdf($config);
            $blank->WriteHTML($notesHtml);
            $out->setSourceFile(StreamReader::createByString($blank->Output('', \Mpdf\Output\Destination::STRING_RETURN)));
            $notes = $out->importPage(1);
        }

        $template = static fn(?int $page): mixed => $page === null ? $notes : $templates[$page];
        [$width, $height] = $config['format'];

        if ($sheet === null) {
            foreach ($order as $page) {
                $out->AddPage();
                $out->useTemplate($template($page), 0, 0, $width, $height);
            }
        } else {
            foreach (self::sides(\count($order)) as [$left, $right]) {
                $out->AddPage();
                $out->useTemplate($template($order[$left - 1]), 0, 0, $sheet[0] / 2, $sheet[1]);
                $out->useTemplate($template($order[$right - 1]), $sheet[0] / 2, 0, $sheet[0] / 2, $sheet[1]);
            }
        }

        return $out->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    }

    /**
     * A Notes page: the heading, then ruled lines down to the foot.
     *
     * @param   string                     $heading  The page's heading, as text.
     * @param   string                     $accent   The accent colour, `#rrggbb`.
     * @param   array{0: float, 1: float}  $page     The page (width, height) in mm.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function notesHtml(string $heading, string $accent, array $page): string
    {
        $margins = DirectoryPdfDocument::MARGINS;
        $lines   = max(6, (int) floor(($page[1] - $margins['top'] - $margins['bottom'] - 20) / 9));

        return '<div style="font-family: DejaVu Sans, sans-serif; font-size: 1.6em; font-weight: bold; color: #1a1a1a; border-bottom: 1pt solid '
            . $accent . '; padding-bottom: 1mm; margin-bottom: 2mm;">' . htmlspecialchars($heading, \ENT_QUOTES, 'UTF-8') . '</div>'
            . str_repeat('<div style="height: 9mm; border-bottom: 0.5pt solid #b8bdc4;"></div>', $lines);
    }
}
