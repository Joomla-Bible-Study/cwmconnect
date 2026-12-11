<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Image;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoThumbnailer;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Generate browser-optimized web variants of a directory photo: two sizes
 * (thumb / medium) each in WebP and a JPEG fallback, so cards load a small
 * modern image instead of the full-size original. Shared by member and
 * household photos. Pure GD via {@see PhotoThumbnailer}; never throws.
 *
 * @since  2.0.0
 */
final class ImageVariants
{
    /**
     * Variant sizes as name => [width, height] (3:4 portrait, matching the
     * directory card + PDF aspect).
     *
     * @var    array<string, array{0: int, 1: int}>
     * @since  2.0.0
     */
    public const SIZES = [
        'thumb'  => [300, 400],
        'medium' => [600, 800],
    ];

    /**
     * Output formats, best-first. WebP is served to browsers that accept it;
     * JPEG is the universal fallback.
     *
     * @var    list<string>
     * @since  2.0.0
     */
    public const FORMATS = ['webp', 'jpg'];

    /**
     * Sizes for a whole photo as name => [width, height]: the box a family
     * photo is scaled to fit, 4:3 landscape like most group photos. Nothing is
     * cropped, so a photo of another shape comes out smaller than the box.
     *
     * @var    array<string, array{0: int, 1: int}>
     * @since  __DEPLOY_VERSION__
     */
    public const WHOLE_SIZES = [
        'thumb'  => [400, 300],
        'medium' => [800, 600],
    ];

    /**
     * @param   int   $quality  Encoder quality (0–100) for both formats.
     * @param   bool  $whole    Keep the whole photo, for family photos: scaled into
     *                          {@see self::WHOLE_SIZES} and named `-whole`, where the
     *                          default centre-crops headshots to 3:4. Since __DEPLOY_VERSION__.
     *
     * @since   2.0.0
     */
    public function __construct(private readonly int $quality = 82, private readonly bool $whole = false) {}

    /**
     * Build every size×format variant of a source image into $destDir, named
     * `{stem}-{size}.{format}`. Best-effort: a format the GD build can't write
     * is skipped. Returns the relative filenames actually written.
     *
     * @param   string  $sourcePath  Absolute path to the source image.
     * @param   string  $destDir     Absolute directory to write variants into.
     * @param   string  $stem        Filename stem (e.g. the PC id).
     *
     * @return  list<string>
     *
     * @since   2.0.0
     */
    public function generate(string $sourcePath, string $destDir, string $stem): array
    {
        $destDir = rtrim($destDir, '/');
        $written = [];

        foreach ($this->whole ? self::WHOLE_SIZES : self::SIZES as $size => [$width, $height]) {
            $thumbnailer = new PhotoThumbnailer($width, $height, $this->quality);

            foreach (self::FORMATS as $format) {
                $file = self::variantFilename($stem, $size, $format, $this->whole);

                if ($thumbnailer->generate($sourcePath, $destDir . '/' . $file, $format, $this->whole ? 'contain' : 'crop', false)) {
                    $written[] = $file;
                }
            }
        }

        return $written;
    }

    /**
     * Deterministic variant filename, shared by the writer (sync) and the
     * reader (serve proxy).
     *
     * @param   string  $stem    Filename stem.
     * @param   string  $size    One of self::SIZES keys.
     * @param   string  $format  One of self::FORMATS.
     * @param   bool    $whole   A whole photo's variant, named apart from the
     *                           cropped one so older crops are never served for
     *                           it. Since __DEPLOY_VERSION__.
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public static function variantFilename(string $stem, string $size, string $format, bool $whole = false): string
    {
        return $stem . '-' . $size . ($whole ? '-whole' : '') . '.' . $format;
    }
}
