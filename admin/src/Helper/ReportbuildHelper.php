<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoThumbnailer;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryPrivacy;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryViewer;
use CWM\Component\Cwmconnect\Site\Helper\PhotoAccess;
use CWM\Component\Cwmconnect\Site\Service\DirectoryMpdf;
use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfBooklet;
use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfDocument;
use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfPresenter;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

/**
 * Report builder — streams CSV / KML / missing-photos reports straight to
 * the response body and exits.
 *
 * @since  2.0.0
 */
class ReportbuildHelper
{
    /**
     * @var \Joomla\Database\DatabaseInterface
     * @since 2.0.0
     */
    private \Joomla\Database\DatabaseInterface $db;

    /**
     * Constructor.
     *
     * @throws \Exception
     * @since  2.0.0
     */
    public function __construct()
    {
        $this->db = Factory::getContainer()->get(DatabaseInterface::class);
    }

    /**
     * The member columns a CSV export carries, in order: the CSV header for each,
     * and the row property it reads. Nothing else is ever written: the row
     * also holds the whole component configuration (Planning Center token,
     * access code, geocoder key), which must never leave the site.
     *
     * @var    array<string, string>
     * @since  2.2.1
     */
    public const array CSV_COLUMNS = [
        'id'               => 'id',
        'name'             => 'name',
        'lname'            => 'lname',
        'sortname1'        => 'sortname1',
        'sortname2'        => 'sortname2',
        'sortname3'        => 'sortname3',
        'gender'           => 'gender',
        'is_child'         => 'is_child',
        'con_position'     => 'con_position',
        'spouse'           => 'spouse',
        'children'         => 'children',
        'address'          => 'address',
        'suburb'           => 'suburb',
        'state'            => 'state',
        'postcode'         => 'postcode',
        'country'          => 'country',
        'telephone'        => 'telephone',
        'mobile'           => 'mobile',
        'fax'              => 'fax',
        'email_to'         => 'email_to',
        'webpage'          => 'webpage',
        'birthdate'        => 'birthdate',
        'anniversary'      => 'anniversary',
        'funitid'          => 'funitid',
        'funit_name'       => 'funit_name',
        'category_title'   => 'category_title',
        'pc_membership'    => 'pc_membership',
        'published'        => 'published',
        'display_in_directory' => 'display_in_directory',
        'lat'              => 'lat',
        'lng'              => 'lng',
        'image'            => 'image',
        'created'          => 'created',
        'modified'         => 'modified',
    ];

    /**
     * The columns an export may sort on.
     *
     * @var    array<int, string>
     * @since  2.2.1
     */
    public const array SORT_COLUMNS = [
        'a.id', 'a.name', 'a.lname', 'a.ordering',
        'a.sortname1', 'a.sortname2', 'a.sortname3', 'c.title',
    ];

    /**
     * Reduce a requested sort column to one on the allow-list, a.id otherwise.
     * A bare name such as "ordering" (how the options store it) means the
     * member column of that name.
     *
     * @param   string  $column  The requested column.
     *
     * @return  string
     *
     * @since   2.2.1
     */
    public static function sortColumn(string $column): string
    {
        $column = strtolower(trim($column));

        if ($column !== '' && !str_contains($column, '.')) {
            $column = 'a.' . $column;
        }

        return \in_array($column, self::SORT_COLUMNS, true) ? $column : 'a.id';
    }

    /**
     * Make one value safe to write into a CSV cell. A text starting with
     * = + - @ tab or CR is run as a formula by spreadsheet programs, and
     * members write their own names and addresses, so it gets a leading
     * apostrophe. Numbers pass through, as does text that is only a number
     * (a longitude of -86.78 stays a number); any other text starting with - is
     * prefixed, so numbers should be passed as int or float. Arrays and objects become JSON.
     *
     * @param   mixed  $value  The value.
     *
     * @return  string
     *
     * @since   2.2.1
     */
    public static function csvCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (\is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (\is_int($value) || \is_float($value)) {
            return (string) $value;
        }

        if (\is_array($value) || \is_object($value)) {
            $value = json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';
        }

        $text = (string) $value;

        if ($text === '' || preg_match('/^-?\d+(\.\d+)?$/', $text) === 1) {
            return $text;
        }

        // A trigger after a separator or line break starts a formula too: a
        // program with ';' as its list separator splits "x;=1+1" there, and
        // quotes or spaces between the two don't hide it once the CSV is parsed.
        $text = (string) preg_replace('/([;,\t\r\n][\s"\']*)(?=[=+\-@])/', "$1'", $text);

        if (strpbrk($text[0], "=+-@\t\r\n") !== false) {
            return "'" . $text;
        }

        return $text;
    }

    /**
     * Build one CSV row from a member item: only the allow-listed columns,
     * in {@see CSV_COLUMNS} order.
     *
     * @param   object  $item           The member row.
     * @param   string  $positionNames  The member's positions, as names.
     * @param   string  $imageRoot      Site root URL to put before a photo path.
     *
     * @return  array<int, mixed>
     *
     * @since   2.2.1
     */
    public static function csvRecord(object $item, string $positionNames, string $imageRoot): array
    {
        $row = [];

        foreach (self::CSV_COLUMNS as $property) {
            $value = $item->{$property} ?? '';

            if ($property === 'con_position') {
                $value = $positionNames;
            } elseif ($property === 'image') {
                $value = !empty($value) ? $imageRoot . $value : '';
            }

            $row[] = $value;
        }

        return $row;
    }

    /**
     * Escape text for a KML CDATA section: a closing "]]>" would end it early.
     *
     * @param   string  $text  The text.
     *
     * @return  string
     *
     * @since   2.2.1
     */
    public static function cdata(string $text): string
    {
        return str_replace(']]>', ']]]]><![CDATA[>', $text);
    }

    /**
     * Escape member-written text as HTML inside a KML CDATA section.
     *
     * @param   mixed  $text  The text.
     *
     * @return  string
     *
     * @since   2.2.1
     */
    private static function cdataHtml(mixed $text): string
    {
        return self::cdata(htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /**
     * Stream a CSV report and exit.
     *
     * @param   array<int, object>  $items   Member rows to render.
     * @param   string              $report  File-name stem.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    public function getCsv(array $items, string $report): void
    {
        $date = new Date('now');

        Factory::getApplication()->clearHeaders();
        @ob_end_clean();
        @ob_start();

        $stem = preg_replace('/[^A-Za-z0-9._-]/', '_', $report);

        header('Content-type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename=report_' . $stem . '_' . $date->format('Y-m-d-His') . '.csv');
        header('Pragma: no-cache');
        header('Expires: 0');

        $csv       = fopen('php://output', 'w');
        $imageRoot = Uri::root();

        fputcsv($csv, array_map([self::class, 'csvCell'], array_keys(self::CSV_COLUMNS)), ',', '"', '');

        foreach ($items as $line) {
            $row = self::csvRecord($line, $this->renderPositionNames((string) ($line->con_position ?? '')), $imageRoot);
            fputcsv($csv, array_map([self::class, 'csvCell'], $row), ',', '"', '');
        }

        @ob_flush();
        @flush();

        fclose($csv);
        Factory::getApplication()->close();
    }

    /**
     * Stream a KML document and exit.
     *
     * @param   array<int, object>  $items   Member rows to render.
     * @param   string|null         $report  Optional file-name stem.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    public function getKml(array $items, ?string $report = null): void
    {
        $dbHelper = new DbHelper();
        $kmlInfo  = $dbHelper->getKmlSettings();

        if ($kmlInfo === null) {
            // No published KML settings row. Streaming a half-built document
            // would be worse, but closing without a word leaves the admin
            // clicking Export and getting a blank tab with nothing to act on —
            // say what is missing and send them back.
            $app = Factory::getApplication();
            $app->enqueueMessage(Text::_('COM_CWMCONNECT_KML_NO_SETTINGS'), 'warning');
            $app->redirect(Route::_('index.php?option=com_cwmconnect&view=kmls', false));

            return;
        }

        Factory::getApplication()->clearHeaders();
        @ob_end_flush();

        /** @var Registry $kmlParams */
        $kmlParams = $kmlInfo->params;

        $kml   = ['<?xml version="1.0" encoding="UTF-8"?>'];
        $kml[] = '<kml xmlns="http://www.opengis.net/kml/2.2" xmlns:gx="http://www.google.com/kml/ext/2.2"'
            . ' xmlns:atom="http://www.w3.org/2005/Atom">';
        $kml[] = '<Document>';
        $kml[] = '<name>' . htmlspecialchars((string) $kmlInfo->name, ENT_XML1) . '</name>';
        $kml[] = '<open>' . (int) $kmlParams->get('open', 0) . '</open>';
        $kml[] = '<description><![CDATA[' . self::cdata((string) $kmlInfo->description) . ']]></description>';
        $kml[] = '<LookAt>';
        $kml[] = '<longitude>' . (string) $kmlInfo->lng . '</longitude>';
        $kml[] = '<latitude>' . (string) $kmlInfo->lat . '</latitude>';
        $kml[] = '<altitude>' . (string) $kmlParams->get('altitude', 0) . '</altitude>';
        $kml[] = '<range>' . (string) $kmlParams->get('range', 0) . '</range>';
        $kml[] = '<tilt>' . (string) $kmlParams->get('tilt', 0) . '</tilt>';
        $kml[] = '<heading>' . (string) $kmlParams->get('heading', 0) . '</heading>';
        $kml[] = '<gx:altitudeMode>' . (string) $kmlParams->get('gxaltitudeMode', 'absolute') . '</gx:altitudeMode>';
        $kml[] = '</LookAt>';
        $kml[] = (string) $kmlInfo->style;
        $kml   = array_merge($kml, $this->buildKmlCategories());

        $byCat   = $this->groupBy($items, 'category_title');
        $grouped = [];

        foreach ($byCat as $catName => $rows) {
            $grouped[$catName] = $this->groupBy($rows, 'suburb');
        }

        // entry-name => absolute source path, bundled into the KMZ so Google
        // Earth resolves photos from inside the archive (the live photo dir is
        // blocked from direct web access).
        $photoFiles = [];
        $counter    = 0;

        foreach ($grouped as $catName => $bySuburb) {
            $kml[] = '<Folder id="' . $counter . '">';
            $kml[] = '<name>' . htmlspecialchars((string) $catName, ENT_XML1) . '</name>';
            $kml[] = '<open>' . (int) $kmlParams->get('mcropen', 0) . '</open>';

            $firstSuburbKey = key($bySuburb);

            if (
                $firstSuburbKey !== null
                && isset($bySuburb[$firstSuburbKey][0]->category_description)
            ) {
                $kml[] = '<description><![CDATA[' . self::cdata((string) $bySuburb[$firstSuburbKey][0]->category_description) . ']]></description>';
            }

            $counter++;

            foreach ($bySuburb as $suburb => $rows) {
                $counter++;
                $kml[] = '<Folder id="' . $counter . '">';
                $kml[] = '<name>' . htmlspecialchars((string) $suburb, ENT_XML1) . '</name>';
                $kml[] = '<open>' . (int) $kmlParams->get('msropen', 0) . '</open>';

                foreach ($rows as $row) {
                    $counter++;
                    $rowParams = $row->settings instanceof Registry ? $row->settings : new Registry();

                    $kml[] = '<Placemark id="placemark' . $counter . '">';
                    $kml[] = '<name>' . htmlspecialchars((string) $row->name, ENT_XML1) . '</name>';
                    $kml[] = '<styleUrl>#stylemap' . (int) $row->catid . '</styleUrl>';
                    $kml[] = '<visibility>' . (int) $rowParams->get('visibility', 0) . '</visibility>';
                    $kml[] = '<open>' . (int) $rowParams->get('open', 0) . '</open>';
                    $kml[] = '<gx:balloonVisibility>' . (int) $rowParams->get('gxballoonvisibility', 0) . '</gx:balloonVisibility>';
                    $kml[] = '<address><![CDATA[';

                    if (!empty($row->address)) {
                        $kml[] = self::cdata((string) $row->address) . ',<br />';
                    }

                    $kml[] = self::cdata(($row->suburb ?? '') . ', ' . ($row->state ?? '') . ' ' . ($row->postcode ?? ''));
                    $kml[] = ']]></address>';
                    $kml[] = '<phoneNumber>' . htmlspecialchars((string) ($row->telephone ?? ''), ENT_XML1) . '</phoneNumber>';
                    $kml[] = '<Snippet maxLines="' . (int) $kmlParams->get('rmaxlines', 2) . '">…</Snippet>';
                    $kml[] = '<description><![CDATA[<div style="padding: 10px;">';

                    $photoPath = $this->kmzPhotoPath($row);

                    if ($photoPath !== null) {
                        $entry = 'files/' . (int) $row->id . '.' . strtolower(pathinfo($photoPath, \PATHINFO_EXTENSION));
                    } else {
                        $entry       = 'files/_placeholder.jpg';
                        $placeholder = PhotoAccess::placeholderPath();
                        $photoPath   = $placeholder;
                    }

                    if ($photoPath !== null) {
                        $photoFiles[$entry] = $photoPath;
                        $kml[]              = '<img src="' . htmlspecialchars($entry, ENT_XML1) . '" alt="Photo" width="100" height="100" /><br />';
                    }

                    if (!empty($row->con_position)) {
                        $kml[] = '<b>Position:</b> ' . self::cdataHtml($this->renderPositionNames((string) $row->con_position)) . '<br />';
                    }

                    if (!empty($row->spouse)) {
                        $kml[] = 'Spouse: ' . self::cdataHtml($row->spouse) . '<br />';
                    }

                    if (!empty($row->children)) {
                        $kml[] = 'Children: ' . self::cdataHtml($row->children) . '<br />';
                    }

                    if (!empty($row->misc)) {
                        $kml[] = self::cdata((string) $row->misc);
                    }

                    if (!empty($row->telephone)) {
                        $kml[] = '<br />PH: ' . self::cdataHtml($row->telephone);
                    }

                    if (!empty($row->fax)) {
                        $kml[] = '<br />Fax: ' . self::cdataHtml($row->fax);
                    }

                    if (!empty($row->mobile)) {
                        $kml[] = '<br />Cell: ' . self::cdataHtml($row->mobile);
                    }

                    if (!empty($row->email_to)) {
                        $kml[] = '<br />Email: <a href="mailto:' . self::cdataHtml($row->email_to) . '">' . self::cdataHtml($row->email_to) . '</a>';
                    }

                    $kml[] = '</div>]]></description>';
                    $kml[] = '<Point>';
                    $kml[] = '<coordinates>' . (float) ($row->lng ?? 0) . ',' . (float) ($row->lat ?? 0) . ',0</coordinates>';
                    $kml[] = '</Point>';
                    $kml[] = '</Placemark>';
                }

                $kml[] = '</Folder>';
            }

            $kml[] = '</Folder>';
        }

        $kml[] = '</Document>';
        $kml[] = '</kml>';

        $filename = $report ?: (string) $kmlInfo->alias;
        $stem     = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'directory';

        // Bundle the KML + photos into a self-contained KMZ so Google Earth can
        // render photos offline without reaching the (blocked) live photo dir.
        $tmpKmz = tempnam(sys_get_temp_dir(), 'cwmkmz');
        $zip    = new \ZipArchive();

        if ($tmpKmz === false || $zip->open($tmpKmz, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not create the KMZ archive.');
        }

        $zip->addFromString('doc.kml', implode("\n", $kml));

        foreach ($photoFiles as $entry => $source) {
            $zip->addFile($source, $entry);
        }

        $zip->close();

        header('Content-Type: application/vnd.google-earth.kmz');
        header('Content-Disposition: attachment; filename="' . $stem . '.kmz"');
        header('Content-Length: ' . (string) (filesize($tmpKmz) ?: 0));

        readfile($tmpKmz);
        @unlink($tmpKmz);

        Factory::getApplication()->close();
    }

    /**
     * Resolve a member's photo to an absolute path to bundle into the KMZ,
     * preferring the small 3:4 thumbnail (generated on demand to keep the
     * archive small), or null when there is no usable image.
     *
     * @param   object  $row  Member row.
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    private function kmzPhotoPath(object $row): ?string
    {
        $image = trim((string) ($row->image ?? ''));

        if ($image === '') {
            return null;
        }

        $thumb = JPATH_ROOT . '/media/com_cwmconnect/photos/thumb/' . PhotoThumbnailer::thumbFilename($image);

        if (is_file($thumb)) {
            return $thumb;
        }

        $full = PhotoAccess::resolvePath($image);

        if ($full === null) {
            return null;
        }

        return new PhotoThumbnailer()->generate($full, $thumb) ? $thumb : $full;
    }

    /**
     * Generate a print directory PDF via mpdf, in memory. It holds every
     * member's details, so it is never saved as a file: the caller sends it
     * straight to the admin who asked for it.
     *
     * @param   array<int, object>  $items          Member rows.
     * @param   string|null         $report         Optional file-name stem.
     * @param   bool                $includeHidden  Include display_in_directory=0 rows (admin override, spec §17).
     *
     * @return  array{content: string, name: string}  The PDF, and the file
     *                                                name to send it under.
     *
     * @throws  \RuntimeException
     * @since   2.0.0
     */
    public function getPdf(array $items = [], ?string $report = null, bool $includeHidden = false): array
    {
        // A full-directory PDF (hundreds of members + embedded photos) is
        // memory- and time-hungry in mpdf. Raise the ceilings for this request
        // so a large render can't die mid-build with an uncatchable fatal
        // (which leaves no file and no feedback). Never lower an unlimited cap.
        @set_time_limit(0);

        if ((string) @ini_get('memory_limit') !== '-1') {
            @ini_set('memory_limit', '1024M');
        }

        $autoload = JPATH_LIBRARIES . '/mpdf/vendor/autoload.php';

        if (!is_file($autoload)) {
            throw new \RuntimeException(Text::_('COM_CWMCONNECT_PDF_ERROR_LIB_MISSING'));
        }

        require_once $autoload;

        $app    = Factory::getApplication();
        $params = ComponentHelper::getParams('com_cwmconnect');

        // The shared template uses COM_CWMCONNECT_PDF_* strings; they're mirrored
        // into the admin language file (see com_cwmconnect.ini) because this runs
        // in the administrator app, which doesn't load the site language file.

        // Same shared view-model + template as the front-end self-service PDF,
        // so the admin print uses the configured layout and normalized photos.
        // Admin print is a working document: no cover/staff section, and it can
        // flag hidden rows (spec §17 override).
        $presenter                     = new DirectoryPdfPresenter();
        $presenter->items              = array_values($items);
        $presenter->showSectionHeaders = (bool) $params->get('pdf_section_headers', 1);
        $presenter->pdfLayout          = (string) $params->get('pdf_layout', 'family');
        $presenter->appendRoster       = (bool) $params->get('pdf_append_roster', 0);
        $presenter->familiesPerPage    = DirectoryPdfDocument::familiesPerPage($params);
        $presenter->showFamilyGrid     = (bool) $params->get('pdf_family_grid', 0);
        $presenter->showHiddenBadges   = $includeHidden;

        if ($presenter->pdfLayout === 'family') {
            $famQuery = $this->db->createQuery()
                ->select($this->db->quoteName(['id', 'name', 'image']))
                ->from($this->db->quoteName('#__cwmconnect_familyunit'));
            $this->db->setQuery($famQuery);

            $families = [];

            foreach ($this->db->loadObjectList() ?: [] as $family) {
                $families[(int) $family->id] = $family;
            }

            $presenter->families = $families;
        }

        // The copy for members shows what the general membership sees of each
        // member: their own and their household's choices are applied, and a
        // household photo goes when anyone in it hides their own, as in a
        // member's PDF. The staff copy shows everything.
        if (!$includeHidden) {
            $privacy = new DirectoryPrivacy($this->db);
            $privacy->apply($presenter->items, new DirectoryViewer());

            foreach ($privacy->hiddenHouseholdPhotos(array_keys($presenter->families), new DirectoryViewer()) as $household) {
                $presenter->families[$household]->image = '';
            }
        }

        // Admin print carries the title/date in the running header + footer
        // (SetHeader/SetFooter below), so suppress the duplicate body title.
        $presenter->showTitleBlock     = false;
        $presenter->appearance         = [
            'fontBasePt' => match ((string) $params->get('pdf_font_size', 'normal')) {
                'large'  => 12.0,
                'xlarge' => 14.0,
                default  => 10.0,
            },
        ];

        $presenter->accent      = DirectoryPdfDocument::accent($params);
        $presenter->phoneFormat = DirectoryPdfDocument::phoneFormat($params);
        $presenter->pageSize = DirectoryPdfDocument::pageSize($params);

        $config = DirectoryPdfDocument::config($params, (string) $app->get('tmp_path', sys_get_temp_dir()));

        try {
            $mpdf = new DirectoryMpdf($config);

            $title = Text::_('COM_CWMCONNECT_PDF_TITLE');
            $mpdf->SetTitle($title);
            $mpdf->SetAuthor('CWM Connect');
            $mpdf->SetHeader(
                $title . '|' . ($includeHidden ? Text::_('COM_CWMCONNECT_PDF_STAFF_COPY_SHORT') : '')
                . '|' . Text::sprintf('COM_CWMCONNECT_PDF_PAGE', '{PAGENO}'),
            );
            // Who the copy is for, beside when it was printed: the copy for
            // members goes to the membership, the staff copy to nobody else.
            $mpdf->SetFooter(
                Text::sprintf('COM_CWMCONNECT_PDF_PRINTED', HTMLHelper::date('now', Text::_('DATE_FORMAT_LC3')))
                . '|' . Text::_($includeHidden ? 'COM_CWMCONNECT_PDF_STAFF_ONLY' : 'COM_CWMCONNECT_PDF_MEMBERS_ONLY')
                . '|' . Text::plural('COM_CWMCONNECT_PDF_MEMBERS_N', \count($items)),
            );

            $mpdf->WriteHTML($presenter->renderHtml());
            $content = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

            // A booklet is padded to a multiple of four pages, and laid out to fold when asked.
            if (DirectoryPdfDocument::isBooklet($params)) {
                $content = DirectoryPdfBooklet::finish(
                    $content,
                    $config,
                    DirectoryPdfDocument::foldedSheet($params),
                    DirectoryPdfBooklet::notesHtml(Text::_('COM_CWMCONNECT_PDF_NOTES_HEADING'), $presenter->accent, $presenter->pageSize),
                    $presenter->hasBackCover(),
                );
            }
        } catch (\Exception $e) {
            // mPDF's and the PDF reader's errors alike.
            throw new \RuntimeException(Text::sprintf('COM_CWMCONNECT_PDF_ERROR_RENDER', $e->getMessage()));
        } finally {
            $presenter->discardTemporaryPictures();
        }

        $stem = preg_replace('/[^A-Za-z0-9._-]/', '_', $report ?: 'directory') ?: 'directory';

        return [
            'content' => $content,
            'name'    => $stem . '-' . date('Y-m-d-His') . '.pdf',
        ];
    }

    /**
     * Stream a CSV listing every member or family-unit with a missing photo,
     * then exit.
     *
     * @param   array<int, object>  $items   Member rows.
     * @param   string|null         $report  Optional file-name stem.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    public function getMissingPhotos(array $items, ?string $report = null): void
    {
        $date = new Date('now');

        Factory::getApplication()->clearHeaders();
        @ob_end_clean();
        @ob_start();

        $stem = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($report ?? 'missing'));

        header('Content-type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename=report_' . $stem . '_' . $date->format('Y-m-d-His') . '.csv');
        header('Pragma: no-cache');
        header('Expires: 0');

        $csv = fopen('php://output', 'w');

        $put = static function ($csv, array $cells): void {
            fputcsv($csv, array_map([self::class, 'csvCell'], $cells), ',', '"', '');
        };

        $put($csv, ['Missing Images - ' . Factory::getApplication()->get('sitename')]);
        $put($csv, [' ']);
        $put($csv, ['ID', 'Name']);

        foreach ($items as $member) {
            if (empty($member->image)) {
                $put($csv, [(int) $member->id, (string) $member->name]);
            }
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'name', 'image']))
            ->from($this->db->quoteName('#__cwmconnect_familyunit'));
        $this->db->setQuery($query);
        $families = $this->db->loadObjectList() ?: [];

        $put($csv, ['', '']);
        $put($csv, ['ID', 'Family Name']);

        foreach ($families as $family) {
            if (empty($family->image)) {
                $put($csv, [(int) $family->id, (string) $family->name]);
            }
        }

        @ob_flush();
        @flush();

        fclose($csv);
        Factory::getApplication()->close();
    }

    /**
     * Build the KML <Style>/<StyleMap> blocks for every Cwmconnect
     * category that has an icon configured.
     *
     * @return  array<int, string>
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    private function buildKmlCategories(): array
    {
        $string = [];

        $query = $this->db->createQuery()
            ->select('*')
            ->from($this->db->quoteName('#__categories'))
            ->where($this->db->quoteName('extension') . ' = ' . $this->db->quote('com_cwmconnect'));
        $this->db->setQuery($query);
        $cats = $this->db->loadObjectList() ?: [];

        foreach ($cats as $cat) {
            $params = new Registry();
            $params->loadString((string) ($cat->params ?? ''));

            if (!$params->get('image')) {
                continue;
            }

            $string[] = '<Style id="style' . (int) $cat->id . '">';
            $string[] = '<IconStyle>';
            $string[] = '<Icon><href>' . Uri::base() . $params->get('image') . '</href></Icon>';
            $string[] = '<hotSpot x="0.5" y="0.5" xunits="fraction" yunits="fraction"/>';
            $string[] = '</IconStyle>';
            $string[] = '<ListStyle></ListStyle>';
            $string[] = '</Style>';

            $string[] = '<StyleMap id="stylemap' . (int) $cat->id . '">';
            $string[] = '<Pair><key>normal</key><styleUrl>#style' . (int) $cat->id . '</styleUrl></Pair>';
            $string[] = '<Pair><key>highlight</key><styleUrl>#style' . (int) $cat->id . '</styleUrl></Pair>';
            $string[] = '</StyleMap>';
        }

        return $string;
    }

    /**
     * Render a comma-separated list of position names from a stored
     * `con_position` value (a CSV of position ids).
     *
     * @param   string  $value  The raw value.
     *
     * @return  string
     *
     * @throws  \Exception
     * @since   2.0.0
     */
    private function renderPositionNames(string $value): string
    {
        if ($value === '' || $value === '0') {
            return '';
        }

        $ids = array_filter(array_map('intval', explode(',', $value)));

        if ($ids === []) {
            return '';
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName('name'))
            ->from($this->db->quoteName('#__cwmconnect_position'))
            ->whereIn($this->db->quoteName('id'), $ids);
        $this->db->setQuery($query);

        $names = $this->db->loadColumn() ?: [];

        return implode(',', $names);
    }

    /**
     * Group a list of objects by a single field. Mirrors the legacy
     * `ChurchDirectoryRenderHelper::groupit` behaviour.
     *
     * @param   array<int, object>  $items  The items to group.
     * @param   string              $field  The field on each item to group by.
     *
     * @return  array<string, array<int, object>>
     *
     * @since   2.0.0
     */
    private function groupBy(array $items, string $field): array
    {
        $result = [];

        foreach ($items as $item) {
            $key = !empty($item->{$field}) ? (string) $item->{$field} : 'nomatch';
            $result[$key][] = $item;
        }

        ksort($result);

        return $result;
    }
}
