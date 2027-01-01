<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Service;

use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfCopies;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The prepared copies' keys, page counts and folder. Reading and writing the
 * copies needs the database; build/e2e/pdf_cache_e2e.py checks that on a site.
 */
#[CoversClass(DirectoryPdfCopies::class)]
final class DirectoryPdfCopiesTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/cwm-copies-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp . '/cwmconnect-pdf/{,.}*', \GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        @rmdir($this->tmp . '/cwmconnect-pdf');
        @rmdir($this->tmp);
    }

    #[Test]
    public function aCopyIsKeptPerKindAndSetOfViewLevels(): void
    {
        self::assertSame(DirectoryPdfCopies::key('members', [10, 1, 2]), DirectoryPdfCopies::key('members', [2, 10, 1, 1]), 'order and repeats do not matter');
        self::assertNotSame(DirectoryPdfCopies::key('members', [1, 2, 10]), DirectoryPdfCopies::key('staff', [1, 2, 10]), 'the kinds are apart');
        self::assertNotSame(DirectoryPdfCopies::key('members', [1, 2]), DirectoryPdfCopies::key('members', [1, 2, 10]), 'a level more is another copy');
        self::assertMatchesRegularExpression('/^members-[0-9a-f]{24}$/', DirectoryPdfCopies::key('members', [1]));
        self::assertLessThanOrEqual(40, \strlen(DirectoryPdfCopies::key('members', [1])), 'fits the column');
    }

    #[Test]
    public function pagesAreCountedFromThePageTree(): void
    {
        self::assertSame(2, DirectoryPdfCopies::pageCount("1 0 obj << /Type /Pages /Count 2 >>\n2 0 obj << /Type /Page >>\n3 0 obj << /Type/Page >>"));
    }

    #[Test]
    public function theFolderKeepsServersOut(): void
    {
        $folder = new DirectoryPdfCopies($this->createStub(DatabaseInterface::class), $this->tmp)->folder();

        self::assertSame($this->tmp . '/cwmconnect-pdf', $folder);
        self::assertStringContainsString('Require all denied', (string) file_get_contents($folder . '/.htaccess'));
        self::assertStringContainsString('hiddenSegments', (string) file_get_contents($folder . '/web.config'));
        self::assertFileExists($folder . '/index.html');
    }
}
