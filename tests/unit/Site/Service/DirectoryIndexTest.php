<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Service;

use CWM\Component\Cwmconnect\Site\Service\DirectoryIndex;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The index of names: sorted, filed under letters that never stand alone,
 * with each name's pages as its footers number them.
 */
#[CoversClass(DirectoryIndex::class)]
final class DirectoryIndexTest extends TestCase
{
    /** Two no-break spaces, between a name and its pages. */
    private const string GAP = "\u{00A0}\u{00A0}";

    #[Test]
    public function eachLetterSharesATableWithItsFirstName(): void
    {
        $html = DirectoryIndex::html([
            ['t' => 'Osgood, Clara', 'p' => [5]],
            ['t' => 'Abel, Silas', 'p' => [2, 3]],
            ['t' => 'Önder, Ece', 'p' => [6]],
            ['t' => 'Ashcombe, Rhea', 'p' => [2]],
        ], static fn(int $page): string => (string) ($page - 1));

        self::assertSame(
            '<div class="mpdf_index_main">'
            . '<table class="idx"><tr><td class="idx-letter">A</td></tr><tr><td class="idx-entry">Abel, Silas' . self::GAP . '1, 2</td></tr></table>'
            . '<table class="idx"><tr><td class="idx-entry">Ashcombe, Rhea' . self::GAP . '1</td></tr></table>'
            . '<table class="idx"><tr><td class="idx-letter">O</td></tr><tr><td class="idx-entry">Önder, Ece' . self::GAP . '5</td></tr></table>'
            . '<table class="idx"><tr><td class="idx-entry">Osgood, Clara' . self::GAP . '4</td></tr></table>'
            . '</div>',
            $html,
            'sorted as people read them, "Ö" filed under O, pages numbered as the footers are',
        );
    }

    #[Test]
    public function namesStayEscapedAndEmptyEntriesAreDropped(): void
    {
        $html = DirectoryIndex::html([['t' => 'O&lt;b&gt;Brien &amp; Co, Tess', 'p' => [1]], ['t' => '', 'p' => [2]]], 'strval', false);

        self::assertStringContainsString('O&lt;b&gt;Brien &amp; Co, Tess', $html);
        self::assertStringNotContainsString('idx-letter', $html, 'letters off');
        self::assertSame('', DirectoryIndex::html([], 'strval'));
    }

    #[Test]
    public function threePagesInARowAreARange(): void
    {
        self::assertSame("3, 7\u{2013}9, 12, 13", DirectoryIndex::pages([13, 7, 8, 9, 3, 12, 8], 'strval'));
        self::assertSame('#', DirectoryIndex::letter('2nd Street'));
        self::assertSame('E', DirectoryIndex::letter('élodie'));
    }
}
