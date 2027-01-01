<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Service;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseCampusRepository;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoThumbnailer;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryPrivacy;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryViewer;
use CWM\Component\Cwmconnect\Site\Model\MembersModel;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Helper\MediaHelper;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Builds the printed directory: loads what goes in it for a viewer
 * ({@see self::prepare()}), then renders it through mPDF ({@see self::render()}).
 *
 * The members' PDF, its prepared copies and the administrator's copies all
 * come from here. A prepared copy is for nobody in particular, so its model is
 * given a fixed viewer and view levels ({@see self::model()}) instead of the
 * session's, and the list's search and filters never narrow it.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DirectoryPdfBuilder
{
    /**
     * @param   DatabaseInterface        $db      The database.
     * @param   Registry                 $params  The component's options.
     * @param   CMSApplicationInterface  $app     The application, for its tmp folder and site name.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Registry $params,
        private readonly CMSApplicationInterface $app,
    ) {}

    /**
     * A members list for a prepared copy: the whole directory, as church
     * leadership (`staff`) or the general membership (`members`) sees it,
     * limited to the given view levels. The request's search and filters
     * don't apply.
     *
     * @param   string     $kind    `staff` or `members`.
     * @param   list<int>  $levels  The view levels the copy is for.
     *
     * @return  MembersModel
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function model(string $kind, array $levels): MembersModel
    {
        /** @var MembersModel $model */
        $model = Factory::getApplication()->bootComponent('com_cwmconnect')->getMVCFactory()
            ->createModel('Members', 'Site', ['ignore_request' => true]);

        $model->setState('list.start', 0);
        $model->setState('list.limit', 0);
        $model->setState('list.ordering', 'a.surname');
        $model->setState('list.direction', 'asc');
        $model->setState('viewer.copy', ['seesAll' => $kind === DirectoryPdfCopies::STAFF, 'levels' => array_values($levels)]);

        return $model;
    }

    /**
     * Load everything the book holds for the model's viewer. Nothing is
     * rendered yet, so what it would hold can be compared with a prepared copy.
     *
     * @param   MembersModel  $model  The members, for the viewer the PDF is for.
     *
     * @return  DirectoryPdfPresenter
     *
     * @throws  \RuntimeException  When the directory is empty for that viewer.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function prepare(MembersModel $model): DirectoryPdfPresenter
    {
        $items = $model->getItems() ?: [];

        if ($items === []) {
            throw new \RuntimeException(Text::_('COM_CWMCONNECT_PDF_ERROR_NO_MEMBERS'), 404);
        }

        // The list already follows members' choices for this viewer; what is
        // loaded alongside it below has to as well.
        $viewer = $model->getViewer();
        $params = $this->params;
        $app    = $this->app;
        $presenter                     = new DirectoryPdfPresenter();
        $presenter->items              = $items;
        $presenter->showSectionHeaders = (bool) $params->get('pdf_section_headers', 1);
        $presenter->pdfLayout          = (string) $params->get('pdf_layout', 'family');
        $presenter->appendRoster       = (bool) $params->get('pdf_append_roster', 0);
        $presenter->familiesPerPage    = DirectoryPdfDocument::familiesPerPage($params);
        $presenter->showFamilyGrid     = (bool) $params->get('pdf_family_grid', 0);

        if ($presenter->pdfLayout === 'family') {
            // Children are kept out of the individual listing (MembersModel filters
            // is_child = 0), but their own household and church leadership see
            // them under their family, as on the household's profile pages.
            $items            = array_merge($items, $this->loadHouseholdChildren($items, $viewer, $model->getViewLevels()));
            $presenter->items = $items;

            $presenter->families = $this->loadFamilies($items, $viewer);

            // A member of a household that is unpublished counts as in
            // none, as on the website, so its name and photo never reach the PDF. A child has
            // no place outside a household.
            $items = array_values(array_filter(
                $items,
                static fn(object $item): bool => (int) ($item->funitid ?? 0) <= 0
                    || isset($presenter->families[(int) $item->funitid])
                    || (int) ($item->is_child ?? 0) === 0,
            ));

            foreach ($items as $item) {
                if ((int) ($item->funitid ?? 0) > 0 && !isset($presenter->families[(int) $item->funitid])) {
                    $item->funitid = 0;
                }
            }

            $presenter->items = $items;
        }

        // Church leadership's copy shows what members keep from the general
        // membership, so it says so on every page and badges the members who
        // hid themselves, like the administrator's staff copy.
        $presenter->showHiddenBadges = $viewer->seesAll;

        $presenter->appearance         = [
            'fontBasePt' => match ((string) $params->get('pdf_font_size', 'normal')) {
                'large'  => 12.0,
                'xlarge' => 14.0,
                default  => 10.0,
            },
        ];

        $tempDir = $this->tempDir();

        // Pictures built from members' photos go here and are deleted once the PDF is out.
        $presenter->workDir = $tempDir;

        // The church's details name the footer, the welcome page and the back of
        // the book, so they are resolved whether or not the cover is printed.
        $presenter->cover            = $this->resolveCover($params, $app, $tempDir);
        $presenter->cover['enabled'] = (bool) $params->get('pdf_cover', 1);
        $presenter->accent           = DirectoryPdfDocument::accent($params);
        $presenter->pageSize         = DirectoryPdfDocument::pageSize($params);
        $presenter->showContents     = (bool) $params->get('pdf_contents', 1);
        $presenter->serviceTimes     = trim((string) $params->get('pdf_service_times', ''));
        $presenter->phoneFormat      = DirectoryPdfDocument::phoneFormat($params);
        $presenter->showIndex         = (bool) $params->get('pdf_index', 1);
        $presenter->showBirthdays     = (bool) $params->get('pdf_birthdays', 0);
        $presenter->showAnniversaries = (bool) $params->get('pdf_anniversaries', 0);
        $presenter->showBackCover     = (bool) $params->get('pdf_back_cover', 1);

        if ((bool) $params->get('pdf_welcome', 0)) {
            $presenter->welcome = $this->sanitiseWelcome((string) $params->get('pdf_welcome_text', ''));
        }

        // Every directory page says who the copy is for, and the staff copy says
        // so at the top as well, as a printed directory does.
        $presenter->furniture = [
            'header'       => $viewer->seesAll ? Text::_('COM_CWMCONNECT_PDF_STAFF_COPY') : '',
            'footerCentre' => Text::_($viewer->seesAll ? 'COM_CWMCONNECT_PDF_STAFF_ONLY' : 'COM_CWMCONNECT_PDF_MEMBERS_ONLY'),
            'footerRight'  => Text::sprintf('COM_CWMCONNECT_PDF_PAGE', '{PAGENO}'),
        ];

        // Front-matter sections, most-senior first; each member appears in only
        // one (Board → Officers → Staff) so nobody is listed two or three times.
        $placed = [];

        if ((bool) $params->get('pdf_board', 1)) {
            $presenter->board = array_values(
                array_filter($items, static fn(object $item): bool => (int) ($item->is_board ?? 0) === 1),
            );

            foreach ($presenter->board as $member) {
                $placed[(int) $member->id] = true;
            }
        }

        if ((bool) $params->get('pdf_officers', 1)) {
            $presenter->officers = array_values(
                array_filter(
                    $items,
                    static fn(object $item): bool => !isset($placed[(int) $item->id]) && $presenter->isOfficer($item),
                ),
            );

            foreach ($presenter->officers as $member) {
                $placed[(int) $member->id] = true;
            }
        }

        if ((bool) $params->get('pdf_staff', 1)) {
            // The Church Leaders section is exactly the PC "leader" switch
            // (is_leader = yes) — nobody else, regardless of con_position.
            $presenter->staff = array_values(
                array_filter(
                    $items,
                    static fn(object $item): bool => !isset($placed[(int) $item->id])
                        && (int) ($item->is_leader ?? 0) === 1,
                ),
            );
        }

        return $presenter;
    }

    /**
     * Render the book through mPDF; a booklet is then padded to a multiple of
     * four pages, and laid out to fold when asked. The pictures made for it
     * are deleted afterwards.
     *
     * @param   DirectoryPdfPresenter  $presenter  What {@see self::prepare()} loaded.
     *
     * @return  string  The PDF.
     *
     * @throws  \RuntimeException  When it can't be built; the detail goes to the log.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function render(DirectoryPdfPresenter $presenter): string
    {
        // Rendering hundreds of members + photos in mpdf is memory- and
        // time-hungry; raise the ceilings so a large directory can't die
        // mid-build with an uncatchable fatal. Never lower an unlimited cap.
        @set_time_limit(0);

        if ((string) @ini_get('memory_limit') !== '-1') {
            @ini_set('memory_limit', '1024M');
        }

        try {
            $html = $presenter->renderHtml();

            $autoload = JPATH_LIBRARIES . '/mpdf/vendor/autoload.php';

            if (!is_file($autoload)) {
                throw new \RuntimeException(Text::_('COM_CWMCONNECT_PDF_ERROR_LIB_MISSING'), 500);
            }

            require_once $autoload;

            $config = DirectoryPdfDocument::config($this->params, $this->tempDir());

            try {
                // A client that refuses every request is a third layer: nothing is fetched over the network.
                $mpdf = new DirectoryMpdf(
                    $config,
                    new \Mpdf\Container\SimpleContainer(['httpClient' => new DirectoryPdfNoHttpClient()]),
                );

                $mpdf->SetTitle(Text::_('COM_CWMCONNECT_PDF_TITLE'));
                $mpdf->SetAuthor(Text::_('COM_CWMCONNECT'));

                $mpdf->WriteHTML($html);
                $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

                if (DirectoryPdfDocument::isBooklet($this->params)) {
                    $pdf = DirectoryPdfBooklet::finish(
                        $pdf,
                        $config,
                        DirectoryPdfDocument::foldedSheet($this->params),
                        DirectoryPdfBooklet::notesHtml(Text::_('COM_CWMCONNECT_PDF_NOTES_HEADING'), $presenter->accent, $presenter->pageSize),
                        $presenter->hasBackCover(),
                    );
                }
            } catch (\Exception $e) {
                // mPDF's and the PDF reader's errors alike. The detail can name a
                // query, a path or a library internals: it goes to the log, not to the member.
                Log::add($e->getMessage(), Log::ERROR, 'com_cwmconnect');

                throw new \RuntimeException(Text::_('COM_CWMCONNECT_PDF_ERROR_RENDER'), 500);
            }
        } finally {
            $presenter->discardTemporaryPictures();
        }

        return $pdf;
    }

    /**
     * The file name a copy is downloaded under.
     *
     * @param   bool  $staff  Whether it is the staff copy.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function filename(bool $staff): string
    {
        return 'church-directory-' . ($staff ? 'staff-copy-' : '') . date('Y-m-d') . '.pdf';
    }

    /**
     * mPDF's working folder: the site's tmp folder.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private function tempDir(): string
    {
        return (string) $this->app->get('tmp_path', sys_get_temp_dir());
    }

    /**
     * Load the children (excluded from the individual listing) that belong to a
     * household already represented in the adult `$items`, so the family layout
     * can list them under their family. Restricting to those households avoids
     * surfacing a child as a lone directory entry.
     *
     * A child is listed only for their own household and church leadership,
     * the viewers who see them on the website; for everyone else the family
     * shows its adults only.
     *
     * @param   list<object>     $adults
     * @param   DirectoryViewer  $viewer  Who the PDF is for.
     * @param   list<int>        $levels  Their view levels.
     *
     * @return  list<object>
     *
     * @since   2.0.0
     */
    private function loadHouseholdChildren(array $adults, DirectoryViewer $viewer, array $levels): array
    {
        $funitIds = [];

        foreach ($adults as $adult) {
            $fid = (int) ($adult->funitid ?? 0);

            if ($fid > 0) {
                $funitIds[$fid] = $fid;
            }
        }

        if ($funitIds === []) {
            return [];
        }

        $db     = $this->db;
        $levels = $levels === [] ? [0] : array_values($levels);
        $query  = $db->createQuery()
            ->select($db->quoteName('a') . '.*')
            ->from($db->quoteName('#__cwmconnect_details', 'a'))
            ->join('LEFT', $db->quoteName('#__categories', 'c') . ' ON c.id = a.catid')
            // A child of an unpublished household has no household to be listed under.
            ->join('INNER', $db->quoteName('#__cwmconnect_familyunit', 'fu') . ' ON fu.id = a.funitid AND fu.published = 1')
            ->where($db->quoteName('a.published') . ' = 1')
            ->where($db->quoteName('a.is_child') . ' = 1')
            ->whereIn($db->quoteName('a.funitid'), array_values($funitIds), ParameterType::INTEGER)
            // The viewer's own view levels, as on the website: the row's, and its category's when it has one.
            ->whereIn($db->quoteName('a.access'), $levels, ParameterType::INTEGER)
            ->extendWhere(
                'AND',
                [
                    $db->quoteName('a.catid') . ' = 0',
                    $db->quoteName('c.id') . ' IS NULL',
                    $db->quoteName('c.published') . ' = 1 AND ' . $db->quoteName('c.access')
                        . ' IN (' . implode(',', $levels) . ')',
                ],
                'OR',
            );

        $children = array_values(array_filter(
            $db->setQuery($query)->loadObjectList() ?: [],
            static fn(object $child): bool => $viewer->seesAllOf($child),
        ));

        new DirectoryPrivacy($db)->apply($children, $viewer);

        return $children;
    }

    /**
     * Make the welcome text safe to hand to mPDF, which fetches whatever an
     * image or stylesheet names, over the network when the address (or a path
     * it joins to its base address) says so.
     *
     * Every <img> keeps only a source that resolves, by the cover image's rule,
     * to a file under images/, rewritten to that file's absolute path; any other
     * is dropped. Every <style> element and style attribute goes, and so do the
     * elements that load a resource. This is a second layer beside mPDF's own refusal of
     * anything but local files.
     *
     * @param   string  $html
     *
     * @return  string
     *
     * @since   2.2.1
     */
    private function sanitiseWelcome(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $doc      = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);

        $doc->loadHTML('<?xml encoding="utf-8"?><div id="cwm-welcome">' . $html . '</div>', \LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('cwm-welcome');

        if ($root === null) {
            return '';
        }

        $drop = [];

        foreach (iterator_to_array($doc->getElementsByTagName('*')) as $element) {
            if ($element === $root) {
                continue;
            }

            $tag = strtolower($element->nodeName);

            if (\in_array($tag, ['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'base', 'link', 'meta', 'svg', 'image', 'video', 'audio', 'source', 'input', 'form'], true)) {
                $drop[] = $element;

                continue;
            }

            if ($tag === 'img') {
                $path = $this->resolvePdfImage((string) $element->getAttribute('src'));

                if ($path === null) {
                    $drop[] = $element;

                    continue;
                }

                $element->setAttribute('src', $path);
            }

            foreach (iterator_to_array($element->attributes) as $attribute) {
                $name = strtolower($attribute->nodeName);

                // CSS is dropped, not edited: a pattern can't tell every spelling of url( or @import
                // (entities, comments, escapes), and the text is rich text where inline styles are no loss.
                if ($name === 'style' || $name === 'background' || $name === 'poster' || $name === 'srcset' || $name === 'data' || ($name === 'src' && $tag !== 'img')) {
                    $element->removeAttribute($attribute->nodeName);
                }
            }
        }

        foreach ($drop as $element) {
            $element->parentNode?->removeChild($element);
        }

        $out = '';

        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return $out;
    }

    /**
     * Load the family-unit rows (id/name/image) referenced by the members'
     * `funitid`, keyed by id, for the family layout's household grouping.
     *
     * @param   list<object>     $items
     * @param   DirectoryViewer  $viewer  Who the PDF is for.
     *
     * @return  array<int, object>
     *
     * @since   2.0.0
     */
    private function loadFamilies(array $items, DirectoryViewer $viewer): array
    {
        $ids = [];

        foreach ($items as $item) {
            $fid = (int) ($item->funitid ?? 0);

            if ($fid > 0) {
                $ids[$fid] = $fid;
            }
        }

        if ($ids === []) {
            return [];
        }

        $db    = $this->db;
        $query = $db->createQuery()
            ->select([$db->quoteName('id'), $db->quoteName('name'), $db->quoteName('image')])
            ->from($db->quoteName('#__cwmconnect_familyunit'))
            ->whereIn($db->quoteName('id'), array_values($ids), ParameterType::INTEGER)
            // Only the published ones, as on the website: nothing on the household pages reads a household's
            // own access level (the column defaults to 0, a level nobody holds), so the PDF doesn't either.
            ->where($db->quoteName('published') . ' = 1');

        $db->setQuery($query);

        $families = [];

        foreach ($db->loadObjectList() ?: [] as $row) {
            $families[(int) $row->id] = $row;
        }

        // A household photo shows everyone in it, so it is left out when any
        // of them hides their own photo, as on the households page.
        foreach (new DirectoryPrivacy($db)->hiddenHouseholdPhotos(array_keys($families), $viewer) as $household) {
            $families[$household]->image = '';
        }

        return $families;
    }

    /**
     * Resolve the cover-page content from the component options, filling blank
     * fields from the synced Planning Center campus when "use PC data" is on
     * (K.6). A non-empty manual value overrides the PC value.
     *
     * @param   Registry                  $params
     * @param   CMSApplicationInterface   $app
     * @param   string                    $tempDir  mPDF's working folder, for the cropped cover photo.
     *
     * @return  array<string, mixed>
     *
     * @since   2.0.0
     */
    private function resolveCover(Registry $params, CMSApplicationInterface $app, string $tempDir): array
    {
        $usePc  = (bool) $params->get('pc_enabled', 0) && (bool) $params->get('pdf_cover_use_pc', 1);
        $campus = $usePc ? $this->getCoverCampus() : null;

        $pick = static fn(string $manual, ?string $pc): string => $manual !== ''
            ? $manual
            : trim((string) ($pc ?? ''));

        $manualAddress = trim((string) $params->get('pdf_church_address', ''));

        return [
            'enabled' => true,
            'image'   => $this->coverPhoto($this->resolvePdfImage((string) $params->get('pdf_cover_image', '')), $tempDir),
            'title'   => trim((string) $params->get('pdf_title', '')) ?: Text::_('COM_CWMCONNECT_PDF_COVER_TITLE_DEFAULT'),
            'tagline' => trim((string) $params->get('pdf_tagline', '')),
            'edition' => trim((string) $params->get('pdf_edition', ''))
                ?: Text::sprintf('COM_CWMCONNECT_PDF_EDITION_DEFAULT', HTMLHelper::date('now', 'F Y')),
            'verse'    => trim((string) $params->get('pdf_verse', '')),
            'verseRef' => trim((string) $params->get('pdf_verse_ref', '')),
            'name'    => $pick(trim((string) $params->get('pdf_church_name', '')), $campus->name ?? null)
                ?: (string) $app->get('sitename'),
            'address' => $manualAddress !== '' ? $manualAddress : $this->campusAddress($campus),
            'phone'   => $pick(trim((string) $params->get('pdf_church_phone', '')), $campus->pc_phone ?? null),
            'email'   => $pick(trim((string) $params->get('pdf_church_email', '')), $campus->pc_email ?? null),
            'website' => $pick(trim((string) $params->get('pdf_church_website', '')), $campus->pc_website ?? null),
        ];
    }

    /**
     * Crop the cover photo to the shape the cover frame shows, in mPDF's working
     * folder, so a tall or very wide picture fills the frame evenly.
     *
     * The original is used when the crop can't be made.
     *
     * @param   string|null  $source   Absolute path of the chosen image, or null.
     * @param   string       $tempDir  mPDF's working folder.
     *
     * @return  string|null
     *
     * @since   __DEPLOY_VERSION__
     */
    private function coverPhoto(?string $source, string $tempDir): ?string
    {
        if ($source === null) {
            return null;
        }

        $crop = rtrim($tempDir, '/\\') . '/cwmconnect-cover-' . sha1($source . '|' . (string) @filemtime($source)) . '.jpg';

        if (is_file($crop) || new PhotoThumbnailer(1500, 1300, 85)->generate($source, $crop)) {
            return $crop;
        }

        return $source;
    }

    /**
     * Resolve the cover image option to an absolute filesystem path mpdf can
     * read, or null when it is blank, remote, missing, not an image, or outside
     * the site's images folder.
     *
     * The media field stores `images/x.jpg#joomlaImage://local-images/x.jpg?width=…`;
     * the part from `#` is the field's own metadata, not a path.
     *
     * @param   string  $image
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    private function resolvePdfImage(string $image): ?string
    {
        $image = trim(MediaHelper::getCleanMediaFieldValue(trim($image)));

        if (
            $image === ''
            || preg_match('~^[a-z][a-z0-9+.-]*:~i', $image) === 1
            || str_starts_with($image, '//')
            || str_contains($image, '..')
            || str_contains($image, "\0")
            || str_contains($image, '\\')
            || !\in_array(strtolower(pathinfo($image, \PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)
        ) {
            return null;
        }

        $root = realpath(JPATH_ROOT . '/images');
        $real = realpath(JPATH_ROOT . '/' . ltrim($image, '/'));

        if ($root === false || $real === false || !is_file($real) || !str_starts_with($real, $root . \DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $real;
    }

    /**
     * The primary Planning Center campus row (K.6), or null when none is
     * synced or the lookup fails.
     *
     * @return  object|null
     *
     * @since   2.0.0
     */
    private function getCoverCampus(): ?object
    {
        try {
            return new DatabaseCampusRepository($this->db)->findPrimary();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Build a multi-line postal address from a synced campus row.
     *
     * @param   object|null  $campus
     *
     * @return  string
     *
     * @since   2.0.0
     */
    private function campusAddress(?object $campus): string
    {
        if ($campus === null) {
            return '';
        }

        $city    = trim((string) ($campus->pc_city ?? ''));
        $state   = trim((string) ($campus->pc_state ?? ''));
        $zip     = trim((string) ($campus->pc_zip ?? ''));
        $country = trim((string) ($campus->pc_country ?? ''));

        $cityState = $city !== '' && $state !== '' ? $city . ', ' . $state : $city . $state;
        $cityLine  = trim($cityState . ' ' . $zip);

        return implode("\n", array_filter([trim((string) ($campus->pc_street ?? '')), $cityLine, $country]));
    }
}
