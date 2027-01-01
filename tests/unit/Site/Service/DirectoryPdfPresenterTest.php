<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Service;

use CWM\Component\Cwmconnect\Site\Service\DirectoryMpdf;
use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfFonts;
use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfPresenter;
use Joomla\CMS\Language\Text;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// JPATH_ROOT is needed by the render tests for the photo/thumbnail cache.
if (!\defined('JPATH_ROOT')) {
    \define('JPATH_ROOT', sys_get_temp_dir() . '/cwm_presenter_root');
}

/**
 * Coverage for the shared directory-PDF view-model: the presentation helpers
 * and an end-to-end render of the real template through the bundled mpdf,
 * across every layout. This is the logic the front-end self-service PDF and
 * the admin print report both rely on.
 */
#[CoversClass(DirectoryPdfPresenter::class)]
final class DirectoryPdfPresenterTest extends TestCase
{
    private DirectoryPdfPresenter $presenter;

    protected function setUp(): void
    {
        $this->presenter = new DirectoryPdfPresenter();
    }

    protected function tearDown(): void
    {
        $root = JPATH_ROOT . '/media/com_cwmconnect/photos/thumb';

        foreach (['/ph', ''] as $sub) {
            foreach (glob($root . $sub . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($root . $sub);
        }
    }

    private static function member(array $overrides): object
    {
        return (object) array_merge([
            'name'        => '', 'surname' => '', 'lname' => '', 'spouse' => '',
            'fname'       => '', 'nickname' => '', 'funitid' => 0, 'is_child' => 0,
            'is_board'    => 0, 'pc_positions' => '', 'pc_ministry_teams' => '', 'pc_office_role' => '',
            'con_position' => '', 'address' => '', 'suburb' => '', 'state' => '',
            'postcode'    => '', 'anniversary' => '', 'telephone' => '', 'mobile' => '',
            'email_to'    => '', 'image' => '', 'display_in_directory' => 1,
        ], $overrides);
    }

    #[Test]
    public function memberNameHandlesSinglesCouplesAndBlanks(): void
    {
        self::assertSame('Adair, Judy', $this->presenter->memberName(self::member(['surname' => 'Adair', 'name' => 'Judy'])));
        self::assertSame('Allen, James', $this->presenter->memberName(self::member(['lname' => 'Allen', 'name' => 'James'])));

        $coupleLabel = Text::sprintf('COM_CWMCONNECT_PDF_NAME_COUPLE', 'Marie', 'Tony');
        self::assertSame('Abbott, ' . $coupleLabel, $this->presenter->memberName(self::member(['surname' => 'Abbott', 'name' => 'Marie', 'spouse' => 'Tony'])));

        self::assertSame('Brennan', $this->presenter->memberName(self::member(['surname' => 'Brennan'])));
        self::assertSame('', $this->presenter->memberName(self::member([])));
    }

    #[Test]
    public function memberNameUsesStructuredFirstNameAndNickname(): void
    {
        // Primary path: the PC sync stores fname / nickname like-for-like, so the
        // given name needs no parsing of the computed full name.
        self::assertSame('Ababio, Gifty', $this->presenter->memberName(self::member(['surname' => 'Ababio', 'fname' => 'Gifty'])));
        self::assertSame('Adalla, Antony (Tony)', $this->presenter->memberName(self::member(['surname' => 'Adalla', 'fname' => 'Antony', 'nickname' => 'Tony'])));
        // A nickname echoing the first name is dropped.
        self::assertSame('Allen, James', $this->presenter->memberName(self::member(['surname' => 'Allen', 'fname' => 'James', 'nickname' => 'James'])));
    }

    #[Test]
    public function memberNameFallsBackToStrippingSurnameWhenNoFirstName(): void
    {
        // Fallback path (manual rows / not yet re-synced): no fname, so strip the
        // surname out of the full display name rather than repeat it.
        self::assertSame('Ababio, Gifty B.', $this->presenter->memberName(self::member(['surname' => 'Ababio', 'lname' => 'Ababio', 'name' => 'Gifty B. Ababio'])));
        self::assertSame('Adalla, Antony John (Tony)', $this->presenter->memberName(self::member(['surname' => 'Adalla', 'name' => 'Antony John Adalla (Tony)'])));
        self::assertSame('Addison-Amponsah, Kwabena A', $this->presenter->memberName(self::member(['surname' => 'Addison-Amponsah', 'name' => 'Kwabena A Addison-Amponsah'])));
        self::assertSame('Cox, Sherman, III', $this->presenter->memberName(self::member(['surname' => 'Cox', 'name' => 'Sherman Cox, III'])));
    }

    #[Test]
    public function memberInitialsUsesGivenAndSurname(): void
    {
        self::assertSame('MA', $this->presenter->memberInitials(self::member(['name' => 'Marie', 'surname' => 'Abbott'])));
        self::assertSame('J', $this->presenter->memberInitials(self::member(['name' => 'Judy'])));
        self::assertSame('?', $this->presenter->memberInitials(self::member([])));
    }

    #[Test]
    public function memberAnniversaryFormatsOrSuppresses(): void
    {
        self::assertSame('June 12', $this->presenter->memberAnniversary(self::member(['anniversary' => '1998-06-12 00:00:00'])));
        self::assertNull($this->presenter->memberAnniversary(self::member(['anniversary' => '0000-00-00 00:00:00'])));
        self::assertNull($this->presenter->memberAnniversary(self::member(['anniversary' => ''])));
        self::assertNull($this->presenter->memberAnniversary(self::member(['anniversary' => 'not-a-date'])));
    }

    #[Test]
    public function memberLocalityAssemblesAddressParts(): void
    {
        self::assertSame('Springfield, SC 12345', $this->presenter->memberLocality(self::member(['suburb' => 'Springfield', 'state' => 'SC', 'postcode' => '12345'])));
        self::assertSame('Springfield', $this->presenter->memberLocality(self::member(['suburb' => 'Springfield'])));
        self::assertSame('SC 12345', $this->presenter->memberLocality(self::member(['state' => 'SC', 'postcode' => '12345'])));
        self::assertSame('', $this->presenter->memberLocality(self::member([])));
    }

    #[Test]
    public function isHiddenOnlyWhenBadgesEnabledAndRowHidden(): void
    {
        $hidden = self::member(['display_in_directory' => 0]);

        self::assertFalse($this->presenter->isHidden($hidden), 'off by default');

        $this->presenter->showHiddenBadges = true;
        self::assertTrue($this->presenter->isHidden($hidden));
        self::assertFalse($this->presenter->isHidden(self::member(['display_in_directory' => 1])));
    }

    #[Test]
    public function householdsGroupMembersByFamilyUnitWithSinglesSeparate(): void
    {
        $this->presenter->items = [
            self::member(['surname' => 'Cordis', 'fname' => 'Brent', 'funitid' => 3]),
            self::member(['surname' => 'Cordis', 'fname' => 'Amy', 'funitid' => 3]),
            self::member(['surname' => 'Cordis', 'fname' => 'Savannah', 'funitid' => 3, 'is_child' => 1]),
            self::member(['surname' => 'Ababio', 'fname' => 'Gifty', 'funitid' => 0]),
            self::member(['surname' => 'Allen', 'fname' => 'Lee', 'funitid' => 0]),
        ];

        $households = $this->presenter->households();

        // 1 family (Cordis ×3) + 2 singletons, sorted by surname.
        self::assertCount(3, $households);
        self::assertSame(['Ababio', 'Allen', 'Cordis'], array_column($households, 'surname'));
        self::assertCount(3, $households[2]['members']);
        // Adults sort before the child within the household.
        self::assertSame(0, (int) $households[2]['members'][0]->is_child);
        self::assertSame(1, (int) $households[2]['members'][2]->is_child);
    }

    #[Test]
    public function isOfficerAndMemberRoleComeFromPcOfficeRole(): void
    {
        // The office role is tagged from PC office lists (OfficeListSync).
        $officer = self::member(['pc_office_role' => 'Deacon']);
        self::assertTrue($this->presenter->isOfficer($officer));
        self::assertSame('Deacon', $this->presenter->memberRole($officer));

        $multi = self::member(['pc_office_role' => 'Deacon, Treasurer']);
        self::assertSame('Deacon, Treasurer', $this->presenter->memberRole($multi));

        // Not in any office list → not an officer, even with "Deacons" in the
        // free-text positions (team membership, not an office).
        $teamMember = self::member(['pc_positions' => 'Audio, Video, Deacons']);
        self::assertFalse($this->presenter->isOfficer($teamMember));
    }

    #[Test]
    public function frontMatterSectionsRenderWhenPopulated(): void
    {
        @mkdir(JPATH_ROOT . '/media/com_cwmconnect/photos/thumb', 0o755, true);

        $this->presenter->pdfLayout = 'roster';
        $this->presenter->board     = [self::member(['surname' => 'Smith', 'fname' => 'John', 'is_board' => 1])];
        $this->presenter->officers  = [self::member(['surname' => 'Doe', 'fname' => 'Jane', 'pc_positions' => 'Treasurer'])];

        $html = $this->presenter->renderHtml();

        self::assertStringContainsString('COM_CWMCONNECT_PDF_BOARD_HEADING', $html);
        self::assertStringContainsString('COM_CWMCONNECT_PDF_OFFICERS_HEADING', $html);
        self::assertStringContainsString('Treasurer', $html, 'officer role line rendered');
    }

    #[Test]
    public function welcomeLetterRendersOnItsOwnPageWhenSet(): void
    {
        $this->presenter->items    = [self::member(['surname' => 'Test', 'fname' => 'Ada'])];
        $this->presenter->pdfLayout = 'roster';
        $this->presenter->cover    = ['enabled' => true, 'name' => 'Grace Church', 'image' => null, 'address' => '1 Main St', 'phone' => '', 'email' => '', 'website' => ''];
        $this->presenter->welcome  = '<p>Dear Church Family</p>';

        $html = $this->presenter->renderHtml();

        self::assertStringContainsString('welcome-body', $html);
        self::assertStringContainsString('Dear Church Family', $html);
        self::assertStringContainsString('welcome-church', $html, 'letterhead uses the cover name');
    }

    #[Test]
    public function coverCarriesTitleTaglineEditionAndAddress(): void
    {
        $this->presenter->items     = [self::member(['surname' => 'Test', 'fname' => 'Ada'])];
        $this->presenter->pdfLayout = 'roster';
        $this->presenter->cover     = [
            'enabled' => true, 'image' => null, 'name' => 'Grace Church', 'title' => 'Church Directory',
            'tagline' => 'Our church family', 'edition' => '2027 Edition',
            'address' => "1 Main St\nTown, ST 00000", 'phone' => '555-0100', 'email' => '', 'website' => 'grace.example',
        ];

        $html = $this->presenter->renderHtml();

        self::assertStringContainsString('class="cover"', $html);
        self::assertStringContainsString('Church Directory', $html);
        self::assertStringContainsString('Our church family', $html);
        self::assertStringContainsString('2027 Edition', $html);
        self::assertStringContainsString('1 Main St · Town, ST 00000', $html, 'address on one line');
        self::assertStringContainsString('555-0100 · grace.example', $html);
    }

    #[Test]
    public function welcomePageShowsVerseServiceTimesAndWhereToFindUs(): void
    {
        $this->presenter->items        = [self::member(['surname' => 'Test', 'fname' => 'Ada'])];
        $this->presenter->pdfLayout    = 'roster';
        $this->presenter->cover        = [
            'enabled' => false, 'image' => null, 'name' => 'Grace Church', 'address' => '1 Main St',
            'phone' => '', 'email' => 'office@grace.example', 'website' => '', 'verse' => 'Behold, how good', 'verseRef' => 'Psalm 133:1',
        ];
        $this->presenter->serviceTimes = "Sabbath School — 9:30 a.m.\n\nWorship — 11:00 a.m.";

        $html = $this->presenter->renderHtml();

        self::assertStringNotContainsString('class="cover"', $html, 'cover off: no cover page');
        self::assertStringContainsString('COM_CWMCONNECT_PDF_WELCOME_HEADING', $html);
        self::assertStringContainsString('Behold, how good', $html);
        self::assertStringContainsString('Psalm 133:1', $html);
        self::assertStringContainsString('COM_CWMCONNECT_PDF_WHEN_WE_GATHER', $html);
        self::assertSame(2, substr_count($html, 'class="gather-line">Sabbath School') + substr_count($html, 'class="gather-line">Worship'), 'one line per service, blank lines dropped');
        self::assertStringContainsString('office@grace.example', $html);
    }

    #[Test]
    public function contentsPageAndRunningFurnitureStartAfterTheFrontPages(): void
    {
        $this->presenter->items        = [self::member(['surname' => 'Test', 'fname' => 'Ada'])];
        $this->presenter->pdfLayout    = 'roster';
        $this->presenter->cover        = ['enabled' => true, 'image' => null, 'name' => 'Grace Church', 'title' => 'Church Directory', 'address' => '', 'phone' => '', 'email' => '', 'website' => ''];
        $this->presenter->board        = [self::member(['surname' => 'Smith', 'fname' => 'John', 'is_board' => 1])];
        $this->presenter->showContents = true;
        $this->presenter->furniture    = ['header' => 'STAFF COPY', 'footerCentre' => 'For members only'];

        $html = $this->presenter->renderHtml();

        self::assertStringContainsString('<htmlpageheader name="cwmHeader">', $html);
        self::assertStringContainsString('STAFF COPY', $html);
        self::assertStringContainsString('{PAGENO}', $html);
        self::assertStringContainsString('page: front;', $html, 'the cover is a front page, without header or footer');
        self::assertStringContainsString('<tocpagebreak', $html);
        self::assertStringContainsString('<tocentry content="COM_CWMCONNECT_PDF_BOARD_HEADING" />', $html);
        self::assertLessThan(strpos($html, '<tocentry'), strpos($html, '<tocpagebreak'), 'contents come before the sections they list');
    }

    #[Test]
    public function withoutFurnitureTheCallersHeaderAndFooterStay(): void
    {
        $this->presenter->items        = [self::member(['surname' => 'Test', 'fname' => 'Ada'])];
        $this->presenter->pdfLayout    = 'roster';
        $this->presenter->showContents = true;

        $html = $this->presenter->renderHtml();

        self::assertStringNotContainsString('htmlpageheader', $html);
        self::assertStringNotContainsString('<tocpagebreak', $html, 'no contents page without the page rules that place it');
        self::assertStringNotContainsString('@page main', $html);
    }

    #[Test]
    public function frontPagesRenderThroughMpdfWithoutFurnitureOnTheCover(): void
    {
        if (!is_file(JPATH_LIBRARIES . '/mpdf/vendor/autoload.php')) {
            self::markTestSkipped('mpdf library not present.');
        }

        require_once JPATH_LIBRARIES . '/mpdf/vendor/autoload.php';
        @mkdir(JPATH_ROOT . '/media/com_cwmconnect/photos/thumb', 0o755, true);

        $this->presenter->items        = [self::member(['surname' => 'Abbott', 'name' => 'Marie'])];
        $this->presenter->pdfLayout    = 'roster';
        $this->presenter->cover        = [
            'enabled' => true, 'image' => null, 'name' => 'Grace Church', 'title' => 'Church Directory', 'edition' => '2027 Edition',
            'address' => '1 Main St', 'phone' => '', 'email' => '', 'website' => '', 'verse' => 'Behold', 'verseRef' => 'Psalm 133:1',
        ];
        $this->presenter->board        = [self::member(['surname' => 'Smith', 'fname' => 'John', 'is_board' => 1])];
        $this->presenter->showContents = true;
        $this->presenter->furniture    = ['header' => '', 'footerCentre' => 'For members only'];

        $mpdf = new \Mpdf\Mpdf(DirectoryPdfFonts::config(['mode' => 'utf-8', 'format' => 'Letter', 'tempDir' => sys_get_temp_dir(),
            'margin_top' => 18, 'margin_bottom' => 18, 'margin_header' => 7, 'margin_footer' => 7]));
        $mpdf->WriteHTML($this->presenter->renderHtml());
        $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

        self::assertStringStartsWith('%PDF-', $pdf);
        // Cover, welcome, contents, board, listing: at least five pages.
        self::assertGreaterThanOrEqual(5, $mpdf->page);
    }

    /**
     * Write a small JPEG into the test site's photo cache and return its name.
     */
    private static function photo(string $name): string
    {
        $dir = JPATH_ROOT . '/media/com_cwmconnect/photos';
        @mkdir($dir . '/thumb', 0o755, true);
        $image = imagecreatetruecolor(60, 80);
        imagefill($image, 0, 0, imagecolorallocate($image, 120, 150, 200));
        imagejpeg($image, $dir . '/' . $name);

        return $name;
    }

    #[Test]
    public function householdPictureFallsBackToAdultsPhotosButNeverAChilds(): void
    {
        $single = ['surname' => 'Lone', 'image' => '', 'members' => [self::member(['surname' => 'Lone', 'image' => self::photo('cwm-test-lone.jpg')])]];
        self::assertNotNull($this->presenter->householdPhotoSrc($single), "someone on their own shows their own photo");

        $couple = ['surname' => 'Pair', 'image' => '', 'members' => [
            self::member(['surname' => 'Pair', 'image' => self::photo('cwm-test-a.jpg')]),
            self::member(['surname' => 'Pair', 'image' => self::photo('cwm-test-b.jpg')]),
        ]];
        $mosaic = (string) $this->presenter->householdPhotoSrc($couple);
        self::assertStringContainsString('cwmconnect-mosaic-', $mosaic, 'two adults: one picture made of both');
        self::assertStringNotContainsString('/media/', $mosaic, 'the combined picture is never kept in the photo cache');
        self::assertFileExists($mosaic);
        self::assertSame($mosaic, $this->presenter->householdPhotoSrc($couple), 'built once per render');
        $this->presenter->discardTemporaryPictures();
        self::assertFileDoesNotExist($mosaic, 'deleted once the PDF is written');

        $withChild = ['surname' => 'Kid', 'image' => '', 'members' => [
            self::member(['surname' => 'Kid', 'image' => '']),
            self::member(['surname' => 'Kid', 'image' => self::photo('cwm-test-kid.jpg'), 'is_child' => 1]),
        ]];
        self::assertNull($this->presenter->householdPhotoSrc($withChild), "a child's photo is never used");

        $none = ['surname' => 'None', 'image' => '', 'members' => [self::member(['surname' => 'None'])]];
        self::assertNull($this->presenter->householdPhotoSrc($none), 'no photo: no blank tile');
        self::assertNotNull($this->presenter->householdTileSrc($none), 'the photo grid still gets an initials tile');

        foreach (glob(JPATH_ROOT . '/media/com_cwmconnect/photos/cwm-test-*') ?: [] as $file) {
            @unlink($file);
        }
    }

    #[Test]
    public function familyEntriesFollowTheFamiliesPerPageChoice(): void
    {
        @mkdir(JPATH_ROOT . '/media/com_cwmconnect/photos/thumb', 0o755, true);

        $this->presenter->pdfLayout = 'family';
        $this->presenter->items     = [
            self::member(['surname' => 'Abbott', 'fname' => 'Marie']),
            self::member(['surname' => 'Brennan', 'fname' => 'Sam']),
        ];

        $compact = $this->presenter->renderHtml();
        self::assertStringNotContainsString('<img', explode('class="letter"', $compact, 2)[1] ?? '', 'compact style: no picture, no tile');
        self::assertStringNotContainsString('class="grid"', $compact, 'no photo grid unless asked for');

        $presenter                  = new DirectoryPdfPresenter();
        $presenter->pdfLayout       = 'family';
        $presenter->items           = $this->presenter->items;
        $presenter->familiesPerPage = 2;
        $presenter->showFamilyGrid  = true;
        $large                      = $presenter->renderHtml();

        self::assertStringContainsString('fam-two', $large);
        self::assertStringContainsString('/thumb/ph/card-', $large, 'large style: a soft card keeps the column even');
        self::assertStringContainsString('class="grid"', $large, 'the photo grid when asked for');
    }

    #[Test]
    public function aLetterHeadingSharesItsBlockWithTheFirstFamilies(): void
    {
        $this->presenter->pdfLayout = 'family';
        $this->presenter->items     = [self::member(['surname' => 'Abbott', 'fname' => 'Marie'])];

        $html = $this->presenter->renderHtml();

        self::assertMatchesRegularExpression('~<table class="entry-grid" style="page-break-inside: avoid;"><tbody><tr><td colspan="2" class="letter-cell"><div class="letter">A</div>~', $html);
    }

    #[Test]
    public function householdDisplayNameListsEveryMemberIncludingChildren(): void
    {
        $family = ['surname' => 'Cordis', 'members' => [
            self::member(['fname' => 'Brent']),
            self::member(['fname' => 'Amy']),
            self::member(['fname' => 'Savannah', 'is_child' => 1]),
        ]];
        self::assertSame('CORDIS, Brent, Amy and Savannah', $this->presenter->householdDisplayName($family));

        $couple = ['surname' => 'Abbott', 'members' => [
            self::member(['fname' => 'Boris']),
            self::member(['fname' => 'Stella']),
        ]];
        self::assertSame('ABBOTT, Boris and Stella', $this->presenter->householdDisplayName($couple));

        $single = ['surname' => 'Ababio', 'members' => [self::member(['fname' => 'Gifty'])]];
        self::assertSame('ABABIO, Gifty', $this->presenter->householdDisplayName($single));
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    #[Test]
    public function monthDayNeverGivesTheYearAndSkipsEmptyDates(): void
    {
        self::assertSame([6, 12], DirectoryPdfPresenter::monthDay('1984-06-12'));
        self::assertSame([2, 29], DirectoryPdfPresenter::monthDay('1988-02-29 00:00:00'));
        self::assertNull(DirectoryPdfPresenter::monthDay('0000-00-00 00:00:00'), 'the zero date is no date');
        self::assertNull(DirectoryPdfPresenter::monthDay(null), 'a hidden date is blanked to null');
        self::assertNull(DirectoryPdfPresenter::monthDay(''));
        self::assertNull(DirectoryPdfPresenter::monthDay('1990-13-40'));
    }

    #[Test]
    public function birthdaysComeMonthByMonthWithoutTheYear(): void
    {
        $this->presenter->items = [
            self::member(['surname' => 'Fenwick', 'fname' => 'Grace', 'birthdate' => '1971-03-21 00:00:00']),
            self::member(['surname' => 'Abel', 'fname' => 'Silas', 'birthdate' => '1965-03-04']),
            self::member(['surname' => 'Osgood', 'fname' => 'Clara', 'birthdate' => '1990-11-09']),
            self::member(['surname' => 'Hidden', 'fname' => 'Kept', 'birthdate' => null]),
            self::member(['surname' => 'Zero', 'fname' => 'Date', 'birthdate' => '0000-00-00 00:00:00']),
        ];

        $months = $this->presenter->birthdaysByMonth();

        self::assertSame([3, 11], array_keys($months), 'calendar order, empty months left out');
        self::assertSame([['day' => 4, 'name' => 'Silas Abel'], ['day' => 21, 'name' => 'Grace Fenwick']], $months[3]);
        self::assertStringNotContainsString('19', json_encode($months), 'no year anywhere');
    }

    #[Test]
    public function anAnniversaryIsOneLinePerCouple(): void
    {
        $this->presenter->items = [
            self::member(['id' => 1, 'surname' => 'Kingsley', 'fname' => 'Walter', 'funitid' => 7, 'anniversary' => '1998-08-15']),
            self::member(['id' => 2, 'surname' => 'Kingsley', 'fname' => 'Esther', 'funitid' => 7, 'anniversary' => '1998-08-15 00:00:00']),
            self::member(['id' => 3, 'surname' => 'Kingsley', 'fname' => 'Micah', 'funitid' => 7, 'is_child' => 1, 'anniversary' => '1998-08-15']),
            self::member(['id' => 4, 'surname' => 'Larkspur', 'fname' => 'Naomi', 'funitid' => 8, 'anniversary' => '2010-08-02']),
            self::member(['id' => 5, 'surname' => 'Quill', 'fname' => 'Oscar', 'funitid' => 8, 'anniversary' => '2010-08-02']),
            self::member(['id' => 6, 'surname' => 'Montague', 'fname' => 'Felix', 'anniversary' => '2010-08-02']),
        ];

        self::assertSame([8 => [
            ['day' => 2, 'name' => 'Felix Montague'],
            ['day' => 2, 'name' => 'Naomi Larkspur & Oscar Quill'],
            ['day' => 15, 'name' => 'Walter & Esther Kingsley'],
        ]], $this->presenter->anniversariesByMonth(), 'a child is never part of an anniversary; different surnames are each named in full');
    }

    #[Test]
    public function indexEntriesAreEscapedTwiceAndOnlyWhenAsked(): void
    {
        $member = self::member(['surname' => 'O<b>Brien & Co', 'fname' => 'Tess: A']);

        self::assertSame('', $this->presenter->indexEntry($member), 'no index, no entries');

        $this->presenter->showIndex = true;

        self::assertSame('O<b>Brien & Co, Tess  A', $this->presenter->indexName($member), 'a colon would start a sub-entry');
        self::assertSame('<indexentry content="O&amp;lt;b&amp;gt;Brien &amp;amp; Co, Tess  A" />', $this->presenter->indexEntry($member));
    }

    #[Test]
    public function theBackOfTheBookFollowsItsOptions(): void
    {
        $this->presenter->items = [
            self::member(['surname' => 'Fenwick', 'fname' => 'Grace', 'birthdate' => '1971-03-21', 'anniversary' => '1995-05-05']),
        ];
        $this->presenter->pdfLayout = 'roster';
        $this->presenter->cover     = ['enabled' => false, 'name' => 'Grace Church', 'address' => "1 Main St\nCedarbrook", 'phone' => '', 'email' => '', 'website' => '', 'verse' => 'Behold', 'verseRef' => 'Psalm 133:1'];
        $this->presenter->furniture = ['header' => '', 'footerCentre' => 'For members only'];

        $html = $this->presenter->renderHtml();

        foreach (['COM_CWMCONNECT_PDF_BIRTHDAYS_HEADING', 'COM_CWMCONNECT_PDF_ANNIVERSARIES_HEADING', '<indexinsert', 'class="back"'] as $part) {
            self::assertStringNotContainsString($part, $html, 'nothing at the back until it is turned on');
        }

        $this->presenter->showBirthdays     = true;
        $this->presenter->showAnniversaries = true;
        $this->presenter->showIndex         = true;
        $this->presenter->showBackCover     = true;
        $this->presenter->showContents      = true;

        $html  = $this->presenter->renderHtml();
        $order = array_map(static fn(string $part): int|false => strpos($html, $part), [
            '<tocentry content="COM_CWMCONNECT_PDF_BIRTHDAYS_HEADING" />',
            '<tocentry content="COM_CWMCONNECT_PDF_ANNIVERSARIES_HEADING" />',
            '<tocentry content="COM_CWMCONNECT_PDF_INDEX_HEADING" />',
            '<indexinsert',
            '<pagebreak page-selector="front" />',
            'class="back"',
        ]);

        self::assertNotContains(false, $order, 'every back section is there, and on the contents page');
        $sorted = $order;
        sort($sorted);

        self::assertSame($order, array_values(array_unique($order)));
        self::assertSame($sorted, $order, 'birthdays, anniversaries, index, then the back cover');
        self::assertStringNotContainsString('1971', $html, 'never a birth year');
        self::assertStringNotContainsString('1995', $html, 'never an anniversary year');
        self::assertStringContainsString('<indexentry content="Fenwick, Grace" />', $html, 'the roster, as the main listing, fills the index');
        self::assertStringContainsString('resetpagenum="1"', $html, 'the directory pages number from 1, as the index does');
        self::assertStringContainsString('Psalm 133:1', substr($html, (int) strpos($html, 'class="back"')), 'the back cover carries the verse');
    }

    #[Test]
    public function aRepeatedRosterAtTheBackIsNotIndexedTwice(): void
    {
        $this->presenter->items        = [self::member(['surname' => 'Fenwick', 'fname' => 'Grace', 'funitid' => 0])];
        $this->presenter->pdfLayout    = 'family';
        $this->presenter->appendRoster = true;
        $this->presenter->showIndex    = true;

        self::assertSame(1, substr_count($this->presenter->renderHtml(), '<indexentry content="Fenwick, Grace" />'));
    }

    #[Test]
    public function theBackOfTheBookRendersThroughMpdfWithTheIndexNumberedLikeTheFooters(): void
    {
        if (!is_file(JPATH_LIBRARIES . '/mpdf/vendor/autoload.php')) {
            self::markTestSkipped('mpdf library not present.');
        }

        require_once JPATH_LIBRARIES . '/mpdf/vendor/autoload.php';
        @mkdir(JPATH_ROOT . '/media/com_cwmconnect/photos/thumb', 0o755, true);

        $items = [];

        foreach (['Abernathy', 'Bellweather', 'Castellanos', 'Delacroix', 'Eastwood', 'Fairbanks', 'Gallagher', 'Haverford'] as $n => $surname) {
            $items[] = self::member(['id' => $n + 1, 'surname' => $surname, 'fname' => 'Ada', 'funitid' => $n + 1,
                'birthdate' => '1970-0' . ($n + 1) . '-1' . $n, 'anniversary' => '1990-0' . ($n + 1) . '-0' . ($n + 1)]);
        }

        $this->presenter->items             = $items;
        $this->presenter->pdfLayout         = 'family';
        $this->presenter->familiesPerPage   = 2;
        $this->presenter->cover             = ['enabled' => true, 'image' => null, 'name' => 'Grace Church', 'title' => 'Church Directory', 'address' => '1 Main St', 'phone' => '', 'email' => '', 'website' => ''];
        $this->presenter->showContents      = true;
        $this->presenter->showIndex         = true;
        $this->presenter->showBirthdays     = true;
        $this->presenter->showAnniversaries = true;
        $this->presenter->showBackCover     = true;
        $this->presenter->furniture         = ['header' => '', 'footerCentre' => 'For members only'];

        $mpdf = new DirectoryMpdf(DirectoryPdfFonts::config(['mode' => 'utf-8', 'format' => 'Letter', 'tempDir' => sys_get_temp_dir(),
            'margin_top' => 18, 'margin_bottom' => 18, 'margin_header' => 7, 'margin_footer' => 7]));
        $mpdf->WriteHTML($this->presenter->renderHtml());
        $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertCount(8, $mpdf->Reference, 'everyone is in the index, at two families a page');

        // The index is written before mPDF moves the contents page in after
        // the cover: it counts the first directory page, page 2 then, as 1.
        // Once the contents page is in, that page is the 3rd, and its footer
        // has to print the same number.
        foreach ($mpdf->Reference as $entry) {
            self::assertSame((string) ($entry['p'][0] - 1), (string) $mpdf->docPageNum($entry['p'][0] + 1), $entry['t']);
        }
    }

    public static function phones(): iterable
    {
        yield 'ten digits' => ['parens', '6155550100', '(615) 555-0100'];
        yield 'dashes' => ['dashes', '(615) 555.0100', '615-555-0100'];
        yield 'dots' => ['dots', '615 555 0100', '615.555.0100'];
        yield 'leading 1' => ['parens', '1-615-555-0100', '(615) 555-0100'];
        yield '+1' => ['parens', '+1 615 555 0100', '(615) 555-0100'];
        yield 'extension' => ['parens', '615.555.0100 ext. 12', '(615) 555-0100 x12'];
        yield 'as stored' => ['asis', '615.555.0100', '615.555.0100'];
        yield 'a UK number' => ['parens', '+44 20 7946 0958', '+44 20 7946 0958'];
        yield 'seven digits' => ['parens', '555-0100', '555-0100'];
        yield 'not an area code' => ['parens', '0155550100', '0155550100'];
        yield 'letters' => ['parens', '615-JESUS-01', '615-JESUS-01'];
        yield 'blank' => ['parens', '   ', ''];
    }

    #[Test]
    #[DataProvider('phones')]
    public function phonesLookAlikeWhenTheyArePlainlyNorthAmerican(string $format, string $stored, string $printed): void
    {
        $this->presenter->phoneFormat = $format;

        self::assertSame($printed, $this->presenter->phone($stored));
    }

    #[Test]
    public function theListingPrintsPhonesInTheChosenFormat(): void
    {
        $this->presenter->items       = [self::member(['surname' => 'Fenwick', 'fname' => 'Grace', 'telephone' => '615.555.0100', 'mobile' => '6155550111'])];
        $this->presenter->pdfLayout   = 'roster';
        $this->presenter->phoneFormat = 'parens';
        $this->presenter->cover       = ['phone' => '615-555-0199'];
        $this->presenter->furniture   = ['header' => ''];
        $this->presenter->showBackCover = true;
        $this->presenter->cover['name'] = 'Grace Church';

        $html = $this->presenter->renderHtml();

        self::assertStringContainsString('(615) 555-0100 · (615) 555-0111', $html);
        self::assertStringContainsString('(615) 555-0199', $html, "the church's own number too");
        self::assertStringNotContainsString('615.555.0100', $html);
    }

    #[Test]
    public function theBackCoverNeedsAChurchNameAndTheMembersCopy(): void
    {
        $this->presenter->showBackCover = true;
        self::assertFalse($this->presenter->hasBackCover(), 'no furniture: the administrator\'s print');

        $this->presenter->furniture = ['header' => ''];
        self::assertFalse($this->presenter->hasBackCover(), 'no church name');

        $this->presenter->cover = ['name' => 'Grace Church'];
        self::assertTrue($this->presenter->hasBackCover());
    }

    #[Test]
    public function headingsShareAnUnbreakableBlockWithWhatFollowsThem(): void
    {
        $this->presenter->items        = [self::member(['surname' => 'Abel', 'fname' => 'Silas']), self::member(['surname' => 'Abel', 'fname' => 'Clara'])];
        $this->presenter->board        = [self::member(['surname' => 'Smith', 'fname' => 'John', 'is_board' => 1])];
        $this->presenter->pdfLayout    = 'photo_detail';
        $this->presenter->showContents = true;
        $this->presenter->furniture    = ['header' => ''];

        $html = $this->presenter->renderHtml();

        self::assertMatchesRegularExpression(
            '#<table class="entry">\s*<tr><td colspan="1" class="section-heading-cell"><tocentry content="COM_CWMCONNECT_PDF_BOARD_HEADING" />COM_CWMCONNECT_PDF_BOARD_HEADING</td></tr>#',
            $html,
            "a section's heading is the first row of its first entry, and still on the contents page"
        );
        self::assertStringNotContainsString('<h2 class="section-heading">COM_CWMCONNECT_PDF_BOARD_HEADING', $html);
        self::assertStringContainsString(
            '<table class="entry-grid" style="page-break-inside: avoid;"><tbody><tr><td colspan="2" class="letter-cell"><div class="letter">A</div>',
            $html,
            'a letter heading opens the block of its first row'
        );
    }

    #[Test]
    public function theIndexIsTheDirectorysOwnWithLettersInTables(): void
    {
        if (!is_file(JPATH_LIBRARIES . '/mpdf/vendor/autoload.php')) {
            self::markTestSkipped('mpdf library not present.');
        }

        require_once JPATH_LIBRARIES . '/mpdf/vendor/autoload.php';

        $mpdf = new DirectoryMpdf(DirectoryPdfFonts::config(['mode' => 'utf-8', 'format' => 'Letter', 'tempDir' => sys_get_temp_dir()]));
        $mpdf->WriteHTML('<p><indexentry content="Abel, Silas" />Abel</p><pagebreak /><p><indexentry content="Osgood, Clara" />Osgood</p>'
            . '<pagebreak /><columns column-count="2" /><indexinsert usedivletters="on" links="off" /><columns column-count="1" />');

        self::assertCount(2, $mpdf->Reference);
        self::assertStringStartsWith('%PDF-', $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN));
        self::assertSame(3, $mpdf->page, 'the index fits its own page');
    }

    public static function layoutProvider(): iterable
    {
        yield 'family'               => ['family', false, false];
        yield 'photo detail'         => ['photo_detail', false, false];
        yield 'photo grid'           => ['photo_grid', false, false];
        yield 'roster'               => ['roster', false, false];
        yield 'detail + roster back' => ['photo_detail', true, false];
        yield 'admin hidden badges'  => ['photo_detail', false, true];
    }

    #[Test]
    #[DataProvider('layoutProvider')]
    public function rendersEachLayoutToValidPdf(string $layout, bool $appendRoster, bool $hiddenBadges): void
    {
        if (!is_file(JPATH_LIBRARIES . '/mpdf/vendor/autoload.php')) {
            self::markTestSkipped('mpdf library not present.');
        }

        require_once JPATH_LIBRARIES . '/mpdf/vendor/autoload.php';
        @mkdir(JPATH_ROOT . '/media/com_cwmconnect/photos/thumb', 0o755, true);

        $this->presenter->items = [
            self::member(['surname' => 'Abbott', 'name' => 'Marie', 'spouse' => 'Tony', 'suburb' => 'Springfield', 'state' => 'SC', 'postcode' => '12345', 'telephone' => '(217) 555-6270', 'email_to' => 'a@example.com']),
            self::member(['surname' => 'Brennan', 'name' => 'Sam', 'address' => '88 River Rd', 'suburb' => 'Lakeside', 'state' => 'SC', 'postcode' => '12350', 'display_in_directory' => 0]),
        ];
        $this->presenter->cover = [
            'enabled' => true, 'image' => null, 'name' => 'Test Church',
            'address' => "1 Main St\nTown, ST 00000", 'phone' => '555-0100', 'email' => '', 'website' => '',
        ];
        $this->presenter->staff            = [self::member(['surname' => 'Allen', 'name' => 'James', 'con_position' => 'Pastor'])];
        $this->presenter->pdfLayout        = $layout;
        $this->presenter->appendRoster     = $appendRoster;
        $this->presenter->showHiddenBadges = $hiddenBadges;
        $this->presenter->appearance       = ['fontBasePt' => 10.0];

        $html = $this->presenter->renderHtml();
        self::assertStringContainsString('Test Church', $html);
        self::assertStringContainsString('COM_CWMCONNECT_PDF_STAFF_HEADING', $html);

        if ($layout === 'photo_detail') {
            self::assertStringContainsString('entry-grid', $html, 'photo_detail must use the two-column grid');
        }

        if ($hiddenBadges) {
            self::assertStringContainsString('hidden-badge', $html);
        }

        // The same font settings the component uses: CI installs lib_mpdf with its fonts pruned.
        $mpdf = new \Mpdf\Mpdf(DirectoryPdfFonts::config(['mode' => 'utf-8', 'format' => 'Letter', 'tempDir' => sys_get_temp_dir()]));
        $mpdf->WriteHTML($html);
        $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

        self::assertStringStartsWith('%PDF-', $pdf, "layout {$layout}");
        self::assertGreaterThanOrEqual(1, $mpdf->page);
    }

    #[Test]
    public function aTemplateThatThrowsLeavesNothingBuffered(): void
    {
        // Whatever the template fails on, here a name that can't be a string,
        // its half-rendered HTML must not stay buffered: it would go out ahead
        // of the error reply the admin's Build PDF button reads.
        $this->presenter->items = [self::member(['surname' => 'Abbott', 'name' => new \stdClass()])];
        $level                  = ob_get_level();

        try {
            $this->presenter->renderHtml();
            self::fail('The template should have thrown.');
        } catch (\Error) {
        }

        self::assertSame($level, ob_get_level());
    }
}
