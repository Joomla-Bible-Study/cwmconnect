<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Service;

use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfBooklet;
use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfFonts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * A booklet padded to a multiple of four pages with its back cover kept last,
 * and laid two pages a side in the order that folds.
 */
#[CoversClass(DirectoryPdfBooklet::class)]
final class DirectoryPdfBookletTest extends TestCase
{
    #[Test]
    public function notesPagesGoBeforeTheBackCover(): void
    {
        self::assertSame([1, 2, 3, 4, null, null, null, 5], DirectoryPdfBooklet::padded(5, true));
        self::assertSame([1, 2, 3, 4, 5, null, null, null], DirectoryPdfBooklet::padded(5, false));
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], DirectoryPdfBooklet::padded(8, true), 'already a multiple of four');
    }

    public static function counts(): iterable
    {
        yield 'one sheet' => [4];
        yield 'two sheets' => [8];
        yield 'three sheets' => [12];
    }

    #[Test]
    #[DataProvider('counts')]
    public function everySideAddsUpAndEveryPageIsPrintedOnce(int $pages): void
    {
        $sides = DirectoryPdfBooklet::sides($pages);

        self::assertCount($pages / 2, $sides);

        foreach ($sides as [$left, $right]) {
            self::assertSame($pages + 1, $left + $right);
        }

        $all = array_merge(...$sides);
        sort($all);

        self::assertSame(range(1, $pages), $all);
        self::assertSame([$pages, 1], $sides[0], 'the outside: back cover left, front cover right');
        self::assertSame([2, $pages - 1], $sides[1]);
    }

    #[Test]
    public function aBookletNeedsAMultipleOfFour(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DirectoryPdfBooklet::sides(6);
    }

    #[Test]
    public function aFivePageBookFoldsFromTwoLandscapeSheets(): void
    {
        if (!is_file(JPATH_LIBRARIES . '/mpdf/vendor/autoload.php')) {
            self::markTestSkipped('mpdf library not present.');
        }

        require_once JPATH_LIBRARIES . '/mpdf/vendor/autoload.php';

        $config = DirectoryPdfFonts::config(['mode' => 'utf-8', 'format' => [139.7, 215.9], 'tempDir' => sys_get_temp_dir()]);
        $book   = new \Mpdf\Mpdf($config);
        $book->WriteHTML('<p>Cover</p>' . str_repeat('<pagebreak /><p>Page</p>', 4));
        $pdf = $book->Output('', \Mpdf\Output\Destination::STRING_RETURN);

        $notes  = DirectoryPdfBooklet::notesHtml('Notes', '#1f4e79', [139.7, 215.9]);
        $single = DirectoryPdfBooklet::finish($pdf, $config, null, $notes, true);
        $folded = DirectoryPdfBooklet::finish($pdf, $config, [279.4, 215.9], $notes, true);

        [$count, $size] = self::read($single);
        self::assertSame(8, $count, 'five pages padded to eight');
        self::assertEqualsWithDelta(139.7, $size['width'], 0.5);

        [$count, $size] = self::read($folded);
        self::assertSame(4, $count, 'two sheets, printed both sides');
        self::assertEqualsWithDelta(279.4, $size['width'], 0.5, 'landscape Letter');
        self::assertEqualsWithDelta(215.9, $size['height'], 0.5);

        $eight = new \Mpdf\Mpdf($config);
        $eight->WriteHTML('<p>1</p>' . str_repeat('<pagebreak /><p>n</p>', 7));
        $whole = $eight->Output('', \Mpdf\Output\Destination::STRING_RETURN);
        self::assertSame($whole, DirectoryPdfBooklet::finish($whole, $config, null, $notes, true), 'a whole book of single pages is left as it is');
    }

    /**
     * The page count of a PDF and its first page's size in mm.
     *
     * @return array{0: int, 1: array{width: float, height: float}}
     */
    private static function read(string $pdf): array
    {
        $reader = new \Mpdf\Mpdf(DirectoryPdfFonts::config(['mode' => 'utf-8', 'tempDir' => sys_get_temp_dir()]));
        $count  = $reader->setSourceFile(StreamReader::createByString($pdf));
        $size   = $reader->getTemplateSize($reader->importPage(1));

        return [$count, ['width' => (float) $size['width'], 'height' => (float) $size['height']]];
    }
}
