<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Service;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoThumbnailer;
use CWM\Component\Cwmconnect\Site\Helper\PhotoAccess;
use Joomla\CMS\Language\Text;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * K.5: shared view-model for the directory PDF.
 *
 * Holds the data + presentation logic that the `members/default_pdf` template
 * binds to, so the front-end self-service PDF (`PdfView`) and the admin
 * "Print Directory" report (`ReportbuildHelper`) render identically — same
 * layouts, same normalized 3:4 photos, same cover/staff handling — instead of
 * each maintaining its own HTML builder.
 *
 * No Joomla base class, so it is unit-testable directly. The caller populates
 * the public properties, then calls {@see renderHtml()}.
 *
 * @since  2.0.0
 */
final class DirectoryPdfPresenter
{
    /**
     * The most adults' photos a household's picture is made of, as on the
     * website's household cards.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    public const MOSAIC = 4;

    /**
     * @var    list<object>
     * @since  2.0.0
     */
    public array $items = [];

    /**
     * Family-unit rows keyed by id, each carrying `name` + `image`. Supplied by
     * the view so the `family` layout can attach a household photo / name.
     *
     * @var    array<int, object>
     * @since  2.0.0
     */
    public array $families = [];

    /**
     * Memoised household grouping built from {@see self::households()}.
     *
     * @var    list<array<string, mixed>>|null
     * @since  2.0.0
     */
    private ?array $householdsCache = null;

    /**
     * Members holding a position (`con_position`), for the staff section.
     *
     * @var    list<object>
     * @since  2.0.0
     */
    public array $staff = [];

    /**
     * Officers (a PC position or an officer-type ministry team), for the
     * Officers section.
     *
     * @var    list<object>
     * @since  2.0.0
     */
    public array $officers = [];

    /**
     * Church-board members (PC `church_board_member`), for the Board section.
     *
     * @var    list<object>
     * @since  2.0.0
     */
    public array $board = [];

    /**
     * Cover-page content. Keys: `enabled`, `image` (absolute path or null),
     * `name`, `address`, `phone`, `email`, `website`.
     *
     * @var    array<string, mixed>
     * @since  2.0.0
     */
    public array $cover = ['enabled' => false];

    /**
     * Welcome-letter body (trusted admin rich text), shown on its own page after
     * the cover. Null/empty suppresses the page.
     *
     * @var    string|null
     * @since  2.0.0
     */
    public ?string $welcome = null;

    /**
     * Whether to render alphabetical (A, B, C…) surname dividers.
     *
     * @var    bool
     * @since  2.0.0
     */
    public bool $showSectionHeaders = true;

    /**
     * Appearance options. Key: `fontBasePt` (float — base body size).
     *
     * @var    array<string, mixed>
     * @since  2.0.0
     */
    public array $appearance = ['fontBasePt' => 10.0];

    /**
     * Member-entry layout: `photo_detail`, `photo_grid`, or `roster`.
     *
     * @var    string
     * @since  2.0.0
     */
    public string $pdfLayout = 'photo_detail';

    /**
     * Whether to append a text roster after the photo pages.
     *
     * @var    bool
     * @since  2.0.0
     */
    public bool $appendRoster = false;

    /**
     * Whether to flag rows with `display_in_directory = 0` (admin "include
     * hidden members" override, spec §17). Off for the member-facing PDF.
     *
     * @var    bool
     * @since  2.0.0
     */
    public bool $showHiddenBadges = false;

    /**
     * Whether to render the body title block (`<h1>` + "Generated …" meta).
     * On for the member-facing PDF; off for the admin print, which already
     * carries the title/date in its mpdf running header and footer.
     *
     * @var    bool
     * @since  2.0.0
     */
    public bool $showTitleBlock = true;

    /**
     * Households per page in the family layout: 8 (small picture beside the
     * details, two columns), 4 (picture above, two columns) or 2 (large
     * picture beside, one column).
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    public int $familiesPerPage = 8;

    /**
     * Whether the family layout opens with a photo grid of every household
     * before the entries.
     *
     * @var    bool
     * @since  __DEPLOY_VERSION__
     */
    public bool $showFamilyGrid = false;

    /**
     * Running header and footer, drawn on every page after the cover and the
     * front pages. Keys: `header`, `footerCentre`, `footerRight` (text; the
     * footer's right side may hold `{PAGENO}`). Empty leaves the caller's own
     * mPDF header and footer in charge, as the administrator's print does.
     *
     * @var    array<string, string>
     * @since  __DEPLOY_VERSION__
     */
    public array $furniture = [];

    /**
     * Whether to add a contents page after the cover and inside cover.
     *
     * @var    bool
     * @since  __DEPLOY_VERSION__
     */
    public bool $showContents = false;

    /**
     * Service times for the inside cover, one per line. Plain text.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public string $serviceTimes = '';

    /**
     * Whether an A–Z index of names closes the book, each name with the pages
     * its entry is on.
     *
     * @var    bool
     * @since  __DEPLOY_VERSION__
     */
    public bool $showIndex = false;

    /**
     * Whether the back of the book lists birthdays month by month. Off until
     * a church turns it on; only the month and day are ever printed.
     *
     * @var    bool
     * @since  __DEPLOY_VERSION__
     */
    public bool $showBirthdays = false;

    /**
     * Whether the back of the book lists anniversaries month by month.
     *
     * @var    bool
     * @since  __DEPLOY_VERSION__
     */
    public bool $showAnniversaries = false;

    /**
     * Whether a back cover closes the book: the church's name, the verse, the
     * address, the service times and the date the copy was printed.
     *
     * @var    bool
     * @since  __DEPLOY_VERSION__
     */
    public bool $showBackCover = false;

    /**
     * How phone numbers are written; one of {@see DirectoryPdfDocument::PHONE_FORMATS}.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public string $phoneFormat = 'asis';

    /**
     * Whether the book ends with its back cover: asked for, with the running
     * furniture the members' copy has, and a church name to put on it.
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    public function hasBackCover(): bool
    {
        return $this->showBackCover && $this->furniture !== [] && trim((string) ($this->cover['name'] ?? '')) !== '';
    }

    /**
     * A phone number as the directory prints it, so they all look alike.
     *
     * Only a number that is plainly North American is rewritten: ten digits,
     * or eleven starting with 1, with valid area code and exchange, and an
     * extension kept. Anything else is printed as stored, since the
     * directory may be a church's anywhere. The stored value never changes.
     *
     * @param   string  $raw  The number as stored.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public function phone(string $raw): string
    {
        $raw = trim($raw);

        if ($raw === '' || $this->phoneFormat === 'asis') {
            return $raw;
        }

        $main = $raw;
        $ext  = '';

        if (preg_match('/^(.*?)\s*(?:x|ext\.?|extension)\s*(\d{1,6})$/i', $raw, $m) === 1) {
            [$main, $ext] = [$m[1], $m[2]];
        }

        // Letters, or a country code other than +1: not ours to rewrite.
        if (preg_match('/[^\d\s().+\-\/]/', $main) === 1
            || (str_starts_with($main, '+') && !str_starts_with((string) preg_replace('/\s+/', '', $main), '+1'))) {
            return $raw;
        }

        $digits = (string) preg_replace('/\D/', '', $main);

        if (\strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }

        if (\strlen($digits) !== 10 || $digits[0] < '2' || $digits[3] < '2') {
            return $raw;
        }

        [$area, $exchange, $line] = [substr($digits, 0, 3), substr($digits, 3, 3), substr($digits, 6)];

        $number = match ($this->phoneFormat) {
            'dashes' => $area . '-' . $exchange . '-' . $line,
            'dots'   => $area . '.' . $exchange . '.' . $line,
            default  => '(' . $area . ') ' . $exchange . '-' . $line,
        };

        return $ext !== '' ? $number . ' x' . $ext : $number;
    }

    /**
     * Accent colour (`#rrggbb`) for the cover band, headings and dividers.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public string $accent = '#1f4e79';

    /**
     * Page margins in millimetres, as {@see DirectoryPdfDocument::MARGINS}.
     * The template repeats them in its page rules.
     *
     * @var    array<string, int>
     * @since  __DEPLOY_VERSION__
     */
    public array $margins = DirectoryPdfDocument::MARGINS;

    /**
     * Page size in millimetres (width, height), for the full-bleed cover.
     *
     * @var    array{0: float, 1: float}
     * @since  __DEPLOY_VERSION__
     */
    public array $pageSize = DirectoryPdfDocument::PAGE_SIZES['letter'];

    /**
     * The folder the render may write throwaway pictures to (mPDF's working
     * folder). Empty: the system temp folder.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public string $workDir = '';

    /**
     * Pictures built from members' photos for this render only, by what
     * they were built from. {@see self::discardTemporaryPictures()} deletes
     * them, so no copy of a photo outlives the PDF: a member's photo that is
     * later cleared, hidden or erased leaves nothing behind.
     *
     * @var    array<string, string>
     * @since  __DEPLOY_VERSION__
     */
    private array $temporaryPictures = [];

    /**
     * Delete the throwaway pictures, if the render didn't already.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __destruct()
    {
        $this->discardTemporaryPictures();
    }

    /**
     * Delete every picture this render built from members' photos. Call it
     * once the PDF is written.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function discardTemporaryPictures(): void
    {
        foreach ($this->temporaryPictures as $path) {
            if (is_file($path) && !is_link($path)) {
                @unlink($path);
            }
        }

        $this->temporaryPictures = [];
    }

    /**
     * Escape a value for HTML output.
     *
     * @param   mixed  $value
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public function escape($value): string
    {
        return htmlspecialchars((string) $value, \ENT_QUOTES, 'UTF-8');
    }

    /**
     * Render the shared template to HTML, bound to this presenter.
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public function renderHtml(): string
    {
        $template = \dirname(__DIR__, 2) . '/tmpl/members/default_pdf.php';

        $render = \Closure::bind(function (string $tpl): string {
            ob_start();

            try {
                include $tpl;
            } catch (\Throwable $e) {
                // Don't leave the half-rendered HTML buffered, where it would
                // go out ahead of the error reply.
                ob_end_clean();

                throw $e;
            }

            return (string) ob_get_clean();
        }, $this, self::class);

        return $render($template);
    }

    /**
     * Whether a row should be flagged as hidden in the rendered output.
     *
     * @param   object  $item
     *
     * @return  bool
     *
     * @since   2.0.0
     */
    public function isHidden(object $item): bool
    {
        return $this->showHiddenBadges && (int) ($item->display_in_directory ?? 1) === 0;
    }

    /**
     * Resolve a member's photo to an absolute filesystem path mpdf can read,
     * preferring the normalized 3:4 thumbnail (built at sync / on demand), or
     * null when there is no usable local image. The `image` column is either a
     * root-relative legacy path or a bare PC-avatar filename under
     * `media/com_cwmconnect/photos/`. Remote URLs are skipped.
     *
     * @param   object  $item
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    public function memberPhotoPath(object $item): ?string
    {
        return $this->resolveImageThumb((string) ($item->image ?? ''));
    }

    /**
     * Resolve any stored image reference (member `image` or a family-unit
     * `image`) to an absolute 3:4-thumbnail path mpdf can read, building the
     * thumbnail on demand. Null when there is no usable local image.
     *
     * @param   string  $image
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    private function resolveImageThumb(string $image): ?string
    {
        $image  = trim($image);
        $source = $image !== '' ? PhotoAccess::resolvePath($image) : null;

        if ($source === null) {
            return null;
        }

        $thumb = JPATH_ROOT . '/media/com_cwmconnect/photos/thumb/' . PhotoThumbnailer::thumbFilename($image);

        if (is_file($thumb)) {
            return $thumb;
        }

        if (new PhotoThumbnailer()->generate($source, $thumb)) {
            return $thumb;
        }

        return $source;
    }

    /**
     * The image src for a member cell: real thumbnail, else a generated 3:4
     * initials placeholder so every cell is the same size; null only when even
     * the placeholder can't be produced.
     *
     * @param   object  $item
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    public function memberPhotoSrc(object $item): ?string
    {
        return $this->memberPhotoPath($item) ?? $this->placeholderSrc($this->memberInitials($item));
    }

    /**
     * Generate (or reuse) a 3:4 initials placeholder card and return its path.
     *
     * @param   string  $initials
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    private function placeholderSrc(string $initials): ?string
    {
        $safe = preg_replace('/[^A-Z0-9]/', '', strtoupper($initials)) ?: substr(sha1($initials), 0, 8);
        $file = JPATH_ROOT . '/media/com_cwmconnect/photos/thumb/ph/' . $safe . '.jpg';

        if (is_file($file)) {
            return $file;
        }

        $font = JPATH_LIBRARIES . '/mpdf/vendor/mpdf/mpdf/ttfonts/DejaVuSans.ttf';

        return new PhotoThumbnailer()->placeholder($initials, $file, is_file($font) ? $font : null)
            ? $file
            : null;
    }

    /**
     * Directory display name: "Surname, First [and Spouse]".
     *
     * @param   object  $item
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public function memberName(object $item): string
    {
        $surname = trim((string) ($item->surname ?? '')) ?: trim((string) ($item->lname ?? ''));
        $spouse  = trim((string) ($item->spouse ?? ''));
        $given   = $this->memberGiven($item);

        $label = $given;

        if ($spouse !== '') {
            $label = $given !== ''
                ? Text::sprintf('COM_CWMCONNECT_PDF_NAME_COUPLE', $given, $spouse)
                : $spouse;
        }

        if ($surname !== '' && $label !== '') {
            return $surname . ', ' . $label;
        }

        return $surname !== '' ? $surname : $label;
    }

    /**
     * The given-name portion for the inverted "Surname, Given" directory label.
     *
     * Prefers the structured `fname` (+ `nickname`) the PC sync now stores
     * like-for-like. Falls back — for manual rows or any not yet re-synced — to
     * stripping the surname out of the full display `name` so the inverted label
     * doesn't repeat it ("Ababio, Gifty B." not "Ababio, Gifty B. Ababio").
     *
     * @param   object  $item
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public function memberGiven(object $item): string
    {
        $first = trim((string) ($item->fname ?? ''));

        if ($first !== '') {
            $nick = trim((string) ($item->nickname ?? ''));

            return ($nick !== '' && strcasecmp($nick, $first) !== 0)
                ? $first . ' (' . $nick . ')'
                : $first;
        }

        $given   = trim((string) ($item->name ?? ''));
        $surname = trim((string) ($item->surname ?? '')) ?: trim((string) ($item->lname ?? ''));

        if ($surname === '' || $given === '') {
            return $given;
        }

        $stripped = preg_replace('/\b' . preg_quote($surname, '/') . '\b/u', '', $given);
        $stripped = trim((string) preg_replace('/\s+,/', ',', (string) $stripped));
        $stripped = trim(preg_replace('/\s{2,}/', ' ', $stripped) ?? '', " ,");

        return $stripped !== '' ? $stripped : $given;
    }

    /**
     * Up-to-two-letter initials for the no-photo placeholder.
     *
     * @param   object  $item
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public function memberInitials(object $item): string
    {
        $given   = trim((string) ($item->fname ?? '')) ?: trim((string) ($item->name ?? ''));
        $surname = trim((string) ($item->surname ?? '')) ?: trim((string) ($item->lname ?? ''));

        $initials = mb_substr($given, 0, 1) . mb_substr($surname, 0, 1);

        return mb_strtoupper($initials !== '' ? $initials : '?');
    }

    /**
     * Anniversary formatted as "June 12", or null when unset / zero-date.
     *
     * @param   object  $item
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    public function memberAnniversary(object $item): ?string
    {
        $raw = trim((string) ($item->anniversary ?? ''));

        if ($raw === '' || str_starts_with($raw, '0000')) {
            return null;
        }

        $timestamp = strtotime($raw);

        return $timestamp !== false ? date('F j', $timestamp) : null;
    }

    /**
     * The month and day of a stored date, never the year. Null when the date
     * is unset, a zero date, or not a date at all.
     *
     * @param   mixed  $raw  A `Y-m-d` or `Y-m-d H:i:s` value, or null.
     *
     * @return  array{0: int, 1: int}|null  Month (1–12) and day (1–31).
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function monthDay(mixed $raw): ?array
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim((string) $raw), $m)) {
            return null;
        }

        [$month, $day] = [(int) $m[2], (int) $m[3]];

        if ((int) $m[1] === 0 || !checkdate($month, $day, 2000)) {
            return null;
        }

        return [$month, $day];
    }

    /**
     * Birthdays of the people in this PDF, month by month: each with the day
     * and the person's name in natural order. The year is never returned.
     *
     * Only the rows the PDF already holds are read, and they have been through
     * members' choices for this viewer, so a hidden birthday is already blank
     * and a child appears only for a viewer allowed to see them.
     *
     * @return  array<int, list<array{day: int, name: string}>>  Keyed by month, in calendar order.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function birthdaysByMonth(): array
    {
        $months = [];

        foreach ($this->items as $item) {
            $date = self::monthDay($item->birthdate ?? null);

            if ($date === null) {
                continue;
            }

            $months[$date[0]][] = ['day' => $date[1], 'name' => $this->naturalName($item)];
        }

        return self::sortMonths($months);
    }

    /**
     * Anniversaries of the people in this PDF, month by month. A couple in one
     * household with the same date is one line ("Calvin & Dorothy Abernathy").
     * The year is never returned.
     *
     * @return  array<int, list<array{day: int, name: string}>>  Keyed by month, in calendar order.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function anniversariesByMonth(): array
    {
        $couples = [];

        foreach ($this->items as $item) {
            $date = self::monthDay($item->anniversary ?? null);

            if ($date === null || (int) ($item->is_child ?? 0) === 1) {
                continue;
            }

            $household = (int) ($item->funitid ?? 0);
            $key       = ($household > 0 ? 'f' . $household : 'p' . (int) ($item->id ?? 0)) . '-' . $date[0] . '-' . $date[1];

            $couples[$key]['date']    = $date;
            $couples[$key]['people'][] = $item;
        }

        $months = [];

        foreach ($couples as $couple) {
            $surnames = array_values(array_unique(array_map(fn(object $item): string => $this->surnameOf($item), $couple['people'])));

            // One surname: "Calvin & Dorothy Abernathy"; otherwise each name in full.
            $name = \count($surnames) === 1
                ? trim(implode(' & ', array_map(fn(object $item): string => $this->memberGiven($item), $couple['people'])) . ' ' . $surnames[0])
                : implode(' & ', array_map(fn(object $item): string => $this->naturalName($item), $couple['people']));

            $months[$couple['date'][0]][] = ['day' => $couple['date'][1], 'name' => $name];
        }

        return self::sortMonths($months);
    }

    /**
     * A member's name as the index lists it: "Surname, Given". A colon would
     * start a sub-entry in the index, so it is left out.
     *
     * @param   object  $item
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public function indexName(object $item): string
    {
        $surname = $this->surnameOf($item);
        $given   = $this->memberGiven($item);
        $name    = $surname !== '' && $given !== '' ? $surname . ', ' . $given : $surname . $given;

        return trim(str_replace(':', ' ', $name));
    }

    /**
     * The index entry for a member, to place beside their listing; empty when
     * the book has no index.
     *
     * mPDF decodes the attribute and then writes the text into the index as
     * HTML, so the name is escaped twice: once for the attribute, once for
     * the index.
     *
     * @param   object  $item
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public function indexEntry(object $item): string
    {
        $name = $this->indexName($item);

        if (!$this->showIndex || $name === '') {
            return '';
        }

        return '<indexentry content="' . $this->escape($this->escape($name)) . '" />';
    }

    /**
     * "Given Surname", for the month lists.
     *
     * @param   object  $item
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private function naturalName(object $item): string
    {
        return trim($this->memberGiven($item) . ' ' . $this->surnameOf($item));
    }

    /**
     * A member's surname, falling back to the last name.
     *
     * @param   object  $item
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private function surnameOf(object $item): string
    {
        return trim((string) ($item->surname ?? '')) ?: trim((string) ($item->lname ?? ''));
    }

    /**
     * Months in calendar order, each month's lines by day and then name.
     *
     * @param   array<int, list<array{day: int, name: string}>>  $months
     *
     * @return  array<int, list<array{day: int, name: string}>>
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function sortMonths(array $months): array
    {
        ksort($months);

        foreach ($months as &$lines) {
            usort($lines, static fn(array $a, array $b): int => [$a['day'], strtolower($a['name'])] <=> [$b['day'], strtolower($b['name'])]);
        }

        unset($lines);

        return $months;
    }

    /**
     * City/State ZIP line assembled from the address parts, skipping blanks.
     *
     * @param   object  $item
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public function memberLocality(object $item): string
    {
        $city  = trim((string) ($item->suburb ?? ''));
        $state = trim((string) ($item->state ?? ''));
        $zip   = trim((string) ($item->postcode ?? ''));

        $cityState = $city !== '' && $state !== '' ? $city . ', ' . $state : $city . $state;

        return trim($cityState . ' ' . $zip);
    }

    /**
     * Whether a member belongs in the Officers section — i.e. they were tagged
     * with a church office from a PC office list (see OfficeListSync).
     *
     * @param   object  $item
     *
     * @return  bool
     *
     * @since   2.0.0
     */
    public function isOfficer(object $item): bool
    {
        return trim((string) ($item->pc_office_role ?? '')) !== '';
    }

    /**
     * The role label shown under a member's name in a front-matter section.
     *
     * Officers (members in a mapped PC office list) show their curated office
     * role, e.g. "Deacon, Treasurer". Everyone else — chiefly the Church Leaders
     * section, driven by the PC Leader switch — has no office role, so their
     * ministry positions text is shown verbatim (e.g. "Audio Team Lead, Safety
     * Committee"). `con_position` is the legacy fallback for non-PC rows.
     *
     * @param   object  $item
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public function memberRole(object $item): string
    {
        $office = trim((string) ($item->pc_office_role ?? ''));

        if ($office !== '') {
            return $office;
        }

        // Leaders carry no office role — their positions text is the role.
        return trim((string) ($item->pc_positions ?? '')) ?: trim((string) ($item->con_position ?? ''));
    }

    /**
     * Group the members into households for the `family` layout: members sharing
     * a `funitid` form one household; each unlinked member (`funitid <= 0`) is its
     * own one-person household. Adults sort before children within a household;
     * households sort alphabetically by surname then head given name. Memoised.
     *
     * Each entry: { familyId:int, surname:string, image:string, members:list<object> }.
     *
     * @return  list<array<string, mixed>>
     *
     * @since   2.0.0
     */
    public function households(): array
    {
        if ($this->householdsCache !== null) {
            return $this->householdsCache;
        }

        $groups    = [];
        $singleton = 0;

        foreach ($this->items as $item) {
            $fid = (int) ($item->funitid ?? 0);
            $key = $fid > 0 ? 'f' . $fid : 's' . $singleton++;

            if (!isset($groups[$key])) {
                $family = $fid > 0 ? ($this->families[$fid] ?? null) : null;

                $groups[$key] = [
                    'familyId' => $fid,
                    'surname'  => trim((string) ($item->surname ?? '')) ?: trim((string) ($item->lname ?? '')),
                    'image'    => $family !== null ? trim((string) ($family->image ?? '')) : '',
                    'members'  => [],
                ];
            }

            $groups[$key]['members'][] = $item;
        }

        $households = array_values($groups);

        foreach ($households as &$household) {
            usort(
                $household['members'],
                static fn(object $a, object $b): int => ((int) ($a->is_child ?? 0)) <=> ((int) ($b->is_child ?? 0)),
            );
        }

        unset($household);

        usort($households, fn(array $a, array $b): int => [strtolower($a['surname']), strtolower($this->memberGiven($a['members'][0]))]
            <=> [strtolower($b['surname']), strtolower($this->memberGiven($b['members'][0]))]);

        $this->householdsCache = $households;

        return $households;
    }

    /**
     * The household's head member (first adult, else first member).
     *
     * @param   array<string, mixed>  $household
     *
     * @return  object
     *
     * @since   2.0.0
     */
    public function householdHead(array $household): object
    {
        return $household['members'][0];
    }

    /**
     * Family headline name: "SURNAME, Given, Given and Given" listing every
     * household member (adults first, then children — they share the family
     * unit). Singleton → "SURNAME, Given".
     *
     * @param   array<string, mixed>  $household
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public function householdDisplayName(array $household): string
    {
        $givens = array_values(array_filter(array_map(
            fn(object $m): string => $this->memberGiven($m),
            $household['members'],
        )));

        $names = match (true) {
            $givens === []       => '',
            \count($givens) <= 2 => implode(' and ', $givens),
            default              => implode(', ', \array_slice($givens, 0, -1)) . ' and ' . end($givens),
        };

        $surname = mb_strtoupper(trim((string) $household['surname']));

        if ($surname === '') {
            return $names;
        }

        return $names !== '' ? $surname . ', ' . $names : $surname;
    }

    /**
     * The picture for a household's entry: its family photo; for someone on
     * their own, their photo; otherwise up to four of its adults' photos side
     * by side, as on the website's household cards. Null when there is none,
     * so the entry is printed without a picture rather than with a blank tile.
     *
     * Children's photos are never used, and a photo a member hid is already
     * gone from their row.
     *
     * @param   array<string, mixed>  $household  A group from {@see self::households()}.
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    public function householdPhotoSrc(array $household): ?string
    {
        $family = $this->resolveHouseholdThumb((string) ($household['image'] ?? ''));

        if ($family !== null) {
            return $family;
        }

        $photos = [];

        foreach ($household['members'] as $member) {
            if ((int) ($member->is_child ?? 0) === 1 || \count($photos) >= self::MOSAIC) {
                continue;
            }

            $path = $this->memberPhotoPath($member);

            if ($path !== null) {
                $photos[] = $path;
            }
        }

        return match (\count($photos)) {
            0       => null,
            1       => $photos[0],
            default => $this->mosaic($photos),
        };
    }

    /**
     * The picture for a household's tile on the photo grid pages: its photo as
     * {@see self::householdPhotoSrc()} picks it, else a surname-initials card,
     * so the grid stays even.
     *
     * @param   array<string, mixed>  $household  A group from {@see self::households()}.
     *
     * @return  string|null
     *
     * @since   __DEPLOY_VERSION__
     */
    public function householdTileSrc(array $household): ?string
    {
        return $this->householdPhotoSrc($household)
            ?? $this->placeholderSrc(mb_strtoupper(mb_substr(trim((string) $household['surname']), 0, 2)) ?: '?');
    }

    /**
     * A soft stand-in card, the size of a family picture, for a household
     * without one in the larger entry styles: a pale panel with the surname's
     * initial in a ring of the accent colour, so the columns stay even.
     *
     * @param   array<string, mixed>  $household  A group from {@see self::households()}.
     *
     * @return  string|null
     *
     * @since   __DEPLOY_VERSION__
     */
    public function householdCardSrc(array $household): ?string
    {
        $initial = mb_strtoupper(mb_substr(trim((string) $household['surname']), 0, 1)) ?: '?';
        $accent  = sscanf($this->accent, '#%02x%02x%02x') ?: [31, 78, 121];
        $file    = JPATH_ROOT . '/media/com_cwmconnect/photos/thumb/ph/card-' . sha1($initial . $this->accent) . '.png';

        if (is_file($file)) {
            return $file;
        }

        $font = JPATH_LIBRARIES . '/mpdf/vendor/mpdf/mpdf/ttfonts/DejaVuSans.ttf';
        $card = @imagecreatetruecolor(400, 300);

        if ($card === false || !is_file($font)) {
            return null;
        }

        imagefill($card, 0, 0, imagecolorallocate($card, 243, 245, 248));
        $ring = imagecolorallocate($card, (int) $accent[0], (int) $accent[1], (int) $accent[2]);
        imagesetthickness($card, 3);
        imageellipse($card, 200, 150, 110, 110, $ring);
        $box = imagettfbbox(40, 0, $font, $initial) ?: [0, 0, 0, 0, 0, 0, 0, 0];
        imagettftext($card, 40, 0, (int) (200 - ($box[2] - $box[0]) / 2), (int) (150 + ($box[1] - $box[7]) / 2), $ring, $font, $initial);

        @mkdir(\dirname($file), 0o755, true);

        return imagepng($card, $file) ? $file : null;
    }

    /**
     * Put two to four adults' photos together in one picture: two side by
     * side, three or four in two rows. The picture is built for this render
     * only, in the working folder, and deleted with the other throwaway
     * pictures: it is never kept beside the photo cache.
     *
     * @param   list<string>  $paths  Absolute paths of 3:4 member thumbnails.
     *
     * @return  string|null  The picture's path, or the first photo when it can't be built.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function mosaic(array $paths): ?string
    {
        $key = implode('|', $paths);

        if (isset($this->temporaryPictures[$key]) && is_file($this->temporaryPictures[$key])) {
            return $this->temporaryPictures[$key];
        }

        $dir  = rtrim($this->workDir !== '' ? $this->workDir : sys_get_temp_dir(), '/\\');
        $file = $dir . '/cwmconnect-mosaic-' . bin2hex(random_bytes(8)) . '.jpg';

        // Each tile is a 300 x 400 thumbnail, with a 12 px white gutter.
        $cols   = 2;
        $rows   = \count($paths) > 2 ? 2 : 1;
        $gutter = 12;
        $canvas = @imagecreatetruecolor($cols * 300 + $gutter, $rows * 400 + ($rows - 1) * $gutter);

        if ($canvas === false) {
            return $paths[0];
        }

        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));

        foreach ($paths as $n => $path) {
            $tile = @imagecreatefromstring((string) @file_get_contents($path));

            if ($tile === false) {
                continue;
            }

            // Three photos: the third sits centred on the second row.
            $x = \count($paths) === 3 && $n === 2 ? (int) (($cols * 300 + $gutter - 300) / 2) : ($n % $cols) * (300 + $gutter);
            $y = intdiv($n, $cols) * (400 + $gutter);
            imagecopyresampled($canvas, $tile, $x, $y, 0, 0, 300, 400, imagesx($tile), imagesy($tile));
        }

        @mkdir($dir, 0o755, true);

        if (!imagejpeg($canvas, $file, 85)) {
            return $paths[0];
        }

        return $this->temporaryPictures[$key] = $file;
    }

    /**
     * Resolve a family-unit image to an absolute 3:4-thumbnail path mpdf can
     * read. Family photos live under `photos/households/` (NOT the member dir),
     * so this resolves there via {@see PhotoAccess::resolveHouseholdImage()} and
     * thumbnails on demand (the thumb is `hh-`-prefixed to avoid colliding with a
     * member thumbnail of the same numeric name). Null when there is no photo.
     *
     * @param   string  $image
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    private function resolveHouseholdThumb(string $image): ?string
    {
        $image  = trim($image);
        $source = $image !== '' ? PhotoAccess::resolveHouseholdImage($image, '', false) : null;

        if ($source === null) {
            return null;
        }

        // 'hhn-' (household natural) cache: a household group photo is scaled to
        // fit at its own aspect (contain), never centre-cropped, so nobody is
        // sliced off and a wide photo fills the card width.
        $thumb = JPATH_ROOT . '/media/com_cwmconnect/photos/thumb/hhn-' . PhotoThumbnailer::thumbFilename($image);

        if (is_file($thumb)) {
            return $thumb;
        }

        if (new PhotoThumbnailer()->generate($source, $thumb, 'jpg', 'contain')) {
            return $thumb;
        }

        return $source;
    }

    /**
     * City/State ZIP for the household, taken from the head member (a PC
     * household shares one address).
     *
     * @param   array<string, mixed>  $household
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public function householdLocality(array $household): string
    {
        return $this->memberLocality($this->householdHead($household));
    }
}
