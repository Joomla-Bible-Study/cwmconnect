<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Install;

use CWM\Component\Cwmconnect\Administrator\Service\Install\ObsoleteFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An update deletes what earlier builds installed and this one no longer
 * ships, and never reaches through a link out of the site.
 */
#[CoversClass(ObsoleteFiles::class)]
final class ObsoleteFilesTest extends TestCase
{
    private string $base;

    private string $root;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/cwmconnect-obsolete-' . bin2hex(random_bytes(6));
        $this->root = $this->base . '/site';
        mkdir($this->root, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->clear($this->base);
    }

    #[Test]
    public function theListedFilesThatArePresentAreDeleted(): void
    {
        $this->write('/a/b/old.php');
        $this->write('/a/b/kept.php');

        $result = new ObsoleteFiles($this->root, ['/a/b/old.php', '/a/b/never-there.php'], [])->remove();

        self::assertSame(['removed' => ['/a/b/old.php'], 'failed' => [], 'skipped' => []], $result);
        self::assertFileDoesNotExist($this->root . '/a/b/old.php');
        self::assertFileExists($this->root . '/a/b/kept.php', 'Only listed files go.');
    }

    #[Test]
    public function aListedFolderIsDeletedWithEverythingInIt(): void
    {
        $this->write('/x/old/one.php');
        $this->write('/x/old/deeper/two.php');
        $this->write('/x/kept.php');

        $result = new ObsoleteFiles($this->root, [], ['/x/old'])->remove();

        self::assertSame(['/x/old'], $result['removed']);
        self::assertDirectoryDoesNotExist($this->root . '/x/old');
        self::assertFileExists($this->root . '/x/kept.php');
    }

    #[Test]
    public function nothingIsDeletedThroughALinkThatLeadsOutOfTheSite(): void
    {
        // A linked development site: the component folder is a link into the
        // source tree, and a deletion there would reach the repository.
        $source = $this->base . '/repository/admin';
        mkdir($source . '/src', 0o777, true);
        file_put_contents($source . '/src/old.php', '<?php');
        mkdir($this->root . '/administrator/components', 0o777, true);
        symlink($source, $this->root . '/administrator/components/com_cwmconnect');

        $result = new ObsoleteFiles($this->root, ['/administrator/components/com_cwmconnect/src/old.php'], ['/administrator/components/com_cwmconnect/src'])->remove();

        self::assertSame(['/administrator/components/com_cwmconnect/src/old.php', '/administrator/components/com_cwmconnect/src'], $result['skipped']);
        self::assertSame([], $result['removed']);
        self::assertFileExists($source . '/src/old.php');
    }

    #[Test]
    public function aLinkInsideAListedFolderIsDeletedAndNotFollowed(): void
    {
        $elsewhere = $this->base . '/elsewhere';
        mkdir($elsewhere, 0o777, true);
        file_put_contents($elsewhere . '/precious.txt', 'keep me');
        $this->write('/x/old/one.php');
        symlink($elsewhere, $this->root . '/x/old/link');

        $result = new ObsoleteFiles($this->root, [], ['/x/old'])->remove();

        self::assertSame(['/x/old'], $result['removed']);
        self::assertFileExists($elsewhere . '/precious.txt');
    }

    #[Test]
    public function aMissingSiteRootChangesNothing(): void
    {
        $result = new ObsoleteFiles($this->base . '/no-such-site', ['/a.php'], ['/b'])->remove();

        self::assertSame(['removed' => [], 'failed' => [], 'skipped' => []], $result);
    }

    private function write(string $path): void
    {
        $full = $this->root . $path;

        if (!is_dir(\dirname($full))) {
            mkdir(\dirname($full), 0o777, true);
        }

        file_put_contents($full, '<?php');
    }

    private function clear(string $folder): void
    {
        if (!is_dir($folder) || is_link($folder)) {
            return;
        }

        foreach (scandir($folder) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $path = $folder . '/' . $name;

            if (is_link($path) || !is_dir($path)) {
                unlink($path);
            } else {
                $this->clear($path);
            }
        }

        rmdir($folder);
    }
}
