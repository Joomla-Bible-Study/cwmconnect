<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Service;

use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Page setup shared by the members' directory PDF and the administrator's
 * printed directory, so both come out on the same paper with the same margins.
 *
 * The template repeats the margins in its `@page` rules (a cover page has
 * none), so they live here once and reach the template through the presenter.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DirectoryPdfDocument
{
    /**
     * Page margins in millimetres: top, right, bottom, left, then the gap
     * above the running header and below the running footer.
     *
     * @var    array{top: int, right: int, bottom: int, left: int, header: int, footer: int}
     * @since  __DEPLOY_VERSION__
     */
    public const array MARGINS = ['top' => 18, 'right' => 15, 'bottom' => 18, 'left' => 15, 'header' => 7, 'footer' => 7];

    /**
     * Page sizes in millimetres (width, height), by the `pdf_page_size` option.
     *
     * @var    array<string, array{0: float, 1: float}>
     * @since  __DEPLOY_VERSION__
     */
    public const array PAGE_SIZES = [
        'letter'     => [215.9, 279.4],
        'a4'         => [210.0, 297.0],
        'booklet'    => [139.7, 215.9],
        'booklet_a5' => [148.0, 210.0],
    ];

    /**
     * The sheet a booklet's pages are printed two to a side on, landscape
     * (width, height) in millimetres: Letter for half-letter pages, A4 for A5.
     *
     * @var    array<string, array{0: float, 1: float}>
     * @since  __DEPLOY_VERSION__
     */
    public const array SHEETS = [
        'booklet'    => [279.4, 215.9],
        'booklet_a5' => [297.0, 210.0],
    ];

    /**
     * The accent colours offered by name, by the `pdf_accent_preset` option.
     * `custom` takes the colour picked in `pdf_accent` instead.
     *
     * @var    array<string, string>
     * @since  __DEPLOY_VERSION__
     */
    public const array ACCENTS = [
        'blue'     => '#1f4e79',
        'forest'   => '#2e5e4e',
        'burgundy' => '#7a2e3a',
        'slate'    => '#3d4852',
        'gold'     => '#8a6d1d',
    ];

    /**
     * How phone numbers are written, by the `pdf_phone_format` option.
     *
     * @var    list<string>
     * @since  __DEPLOY_VERSION__
     */
    public const array PHONE_FORMATS = ['parens', 'dashes', 'dots', 'asis'];

    /**
     * The page size the options ask for, in millimetres.
     *
     * @param   Registry  $params  Component options.
     *
     * @return  array{0: float, 1: float}
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function pageSize(Registry $params): array
    {
        return self::PAGE_SIZES[(string) $params->get('pdf_page_size', 'letter')] ?? self::PAGE_SIZES['letter'];
    }

    /**
     * The sheet a booklet is printed on two pages a side, in fold order; null
     * when the pages print one to a sheet: the page size is no booklet, or
     * the church prints them as single pages.
     *
     * @param   Registry  $params  Component options.
     *
     * @return  array{0: float, 1: float}|null  Landscape width and height in millimetres.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function foldedSheet(Registry $params): ?array
    {
        if (!self::isBooklet($params) || !(bool) $params->get('pdf_booklet_sheets', 1)) {
            return null;
        }

        return self::SHEETS[(string) $params->get('pdf_page_size')];
    }

    /**
     * Whether the pages are a booklet's, half a sheet each.
     *
     * @param   Registry  $params  Component options.
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function isBooklet(Registry $params): bool
    {
        return isset(self::SHEETS[(string) $params->get('pdf_page_size', 'letter')]);
    }

    /**
     * How phone numbers are written; one of {@see self::PHONE_FORMATS}.
     *
     * @param   Registry  $params  Component options.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function phoneFormat(Registry $params): string
    {
        $format = (string) $params->get('pdf_phone_format', 'parens');

        return \in_array($format, self::PHONE_FORMATS, true) ? $format : 'parens';
    }

    /**
     * The mPDF configuration for the directory, fonts included.
     *
     * @param   Registry  $params   Component options.
     * @param   string    $tempDir  A writable folder for mPDF's working files.
     *
     * @return  array<string, mixed>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function config(Registry $params, string $tempDir): array
    {
        $config = [
            'mode'          => 'utf-8',
            'format'        => self::pageSize($params),
            'margin_top'    => self::MARGINS['top'],
            'margin_right'  => self::MARGINS['right'],
            'margin_bottom' => self::MARGINS['bottom'],
            'margin_left'   => self::MARGINS['left'],
            'margin_header' => self::MARGINS['header'],
            'margin_footer' => self::MARGINS['footer'],
            'tempDir'       => $tempDir,
            // Local files only: no http(s) fetch for an image or stylesheet named in the
            // rendered HTML, such as an <img src="http..."> in the welcome text.
            'whitelistStreamWrappers' => ['file'],
            // A block that may not split moves to the next page whole, rather
            // than being shrunk until it fits.
            'shrink_tables_to_fit' => 1,
        ];

        // Black & white: restrict the output colour space to grayscale (1).
        if ($params->get('pdf_color', 'color') === 'bw') {
            $config['restrictColorSpace'] = 1;
        }

        return DirectoryPdfFonts::config($config);
    }

    /**
     * Households per page in the family layout: 8, 4 or 2; anything else is 8.
     *
     * @param   Registry  $params  Component options.
     *
     * @return  int
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function familiesPerPage(Registry $params): int
    {
        $value = (int) $params->get('pdf_families_per_page', 8);

        return \in_array($value, [2, 4, 8], true) ? $value : 8;
    }

    /**
     * The accent colour for headings and the cover, as `#rrggbb`: a named
     * one, or the church's own when `pdf_accent_preset` is `custom`.
     *
     * A custom value that isn't a six-digit hex colour falls back to the
     * default, since the value goes into the template's CSS.
     *
     * @param   Registry  $params  Component options.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function accent(Registry $params): string
    {
        $preset = (string) $params->get('pdf_accent_preset', 'blue');

        if ($preset !== 'custom') {
            return self::ACCENTS[$preset] ?? self::ACCENTS['blue'];
        }

        $colour = strtolower(trim((string) $params->get('pdf_accent', '')));

        return preg_match('/^#[0-9a-f]{6}$/', $colour) === 1 ? $colour : self::ACCENTS['blue'];
    }
}
