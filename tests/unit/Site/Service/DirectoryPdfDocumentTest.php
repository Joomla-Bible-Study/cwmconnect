<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Service;

use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfDocument;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The printed directory's settings as the options give them: paper, accent,
 * phone format and whether a booklet is laid out to fold.
 */
#[CoversClass(DirectoryPdfDocument::class)]
final class DirectoryPdfDocumentTest extends TestCase
{
    #[Test]
    public function theAccentIsANamedColourUnlessTheChurchPicksItsOwn(): void
    {
        self::assertSame('#1f4e79', DirectoryPdfDocument::accent(new Registry([])), 'blue by default');
        self::assertSame(
            '#7a2e3a',
            DirectoryPdfDocument::accent(new Registry(['pdf_accent_preset' => 'burgundy', 'pdf_accent' => '#123456'])),
            'a named colour ignores the picker'
        );
        self::assertSame('#123456', DirectoryPdfDocument::accent(new Registry(['pdf_accent_preset' => 'custom', 'pdf_accent' => '#123456'])));
        self::assertSame(
            '#1f4e79',
            DirectoryPdfDocument::accent(new Registry(['pdf_accent_preset' => 'custom', 'pdf_accent' => 'red;}body{'])),
            'a custom value that is not a colour never reaches the CSS'
        );
        self::assertSame('#1f4e79', DirectoryPdfDocument::accent(new Registry(['pdf_accent_preset' => 'nope'])));
    }

    #[Test]
    public function paperSizesAndWhichOnesFold(): void
    {
        self::assertSame([210.0, 297.0], DirectoryPdfDocument::pageSize(new Registry(['pdf_page_size' => 'a4'])));
        self::assertSame([148.0, 210.0], DirectoryPdfDocument::pageSize(new Registry(['pdf_page_size' => 'booklet_a5'])));
        self::assertSame([215.9, 279.4], DirectoryPdfDocument::pageSize(new Registry(['pdf_page_size' => 'tabloid'])), 'unknown: Letter');

        self::assertNull(DirectoryPdfDocument::foldedSheet(new Registry(['pdf_page_size' => 'a4'])), 'full pages never fold');
        self::assertSame([279.4, 215.9], DirectoryPdfDocument::foldedSheet(new Registry(['pdf_page_size' => 'booklet'])), 'half-letter folds from Letter, by default');
        self::assertSame([297.0, 210.0], DirectoryPdfDocument::foldedSheet(new Registry(['pdf_page_size' => 'booklet_a5'])), 'A5 folds from A4');
        self::assertNull(
            DirectoryPdfDocument::foldedSheet(new Registry(['pdf_page_size' => 'booklet', 'pdf_booklet_sheets' => 0])),
            'single booklet pages, for a print shop'
        );
        self::assertTrue(DirectoryPdfDocument::isBooklet(new Registry(['pdf_page_size' => 'booklet', 'pdf_booklet_sheets' => 0])));
        self::assertFalse(DirectoryPdfDocument::isBooklet(new Registry([])));
    }

    #[Test]
    public function thePhoneFormatIsOneOfTheKnownOnes(): void
    {
        self::assertSame('parens', DirectoryPdfDocument::phoneFormat(new Registry([])));
        self::assertSame('dots', DirectoryPdfDocument::phoneFormat(new Registry(['pdf_phone_format' => 'dots'])));
        self::assertSame('parens', DirectoryPdfDocument::phoneFormat(new Registry(['pdf_phone_format' => '<b>'])));
    }
}
