<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Package;

use CWM\Component\Cwmconnect\Administrator\Service\Install\ObsoleteFiles;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The update deletes every path in ObsoleteFiles, so the list must name only
 * what the package installed once and ships no longer. A path it still ships
 * would be installed and then deleted by the same update.
 */
#[CoversNothing]
final class ObsoleteFilesListTest extends TestCase
{
    /**
     * Where each part of the package installs, from the site root, and the
     * source folder it is built from.
     */
    private const array INSTALLED = [
        '/administrator/components/com_cwmconnect/' => 'admin/',
        '/components/com_cwmconnect/'               => 'site/',
        '/media/com_cwmconnect/'                    => 'media/com_cwmconnect/',
        '/modules/mod_birthdayanniversary/'         => 'modules/site/mod_birthdayanniversary/',
        '/plugins/content/cwmconnect/'              => 'plugins/content/cwmconnect/',
        '/plugins/finder/cwmconnect/'               => 'plugins/finder/cwmconnect/',
        '/plugins/privacy/cwmconnect/'              => 'plugins/privacy/cwmconnect/',
        '/plugins/task/cwmconnect/'                 => 'plugins/task/cwmconnect/',
        '/plugins/user/cwmconnect/'                 => 'plugins/user/cwmconnect/',
        '/libraries/mpdf/'                          => 'libraries/mpdf/',
    ];

    #[Test]
    public function everyPathIsASitePathOfOneOfThePackagesParts(): void
    {
        foreach (self::paths() as $path) {
            self::assertMatchesRegularExpression('#^/[^\\\\]+[^/]$#', $path, "{$path}: a path from the site root, without a trailing slash.");
            self::assertStringNotContainsString('..', $path, $path);
            self::assertStringNotContainsString('//', $path, $path);
            self::assertNotNull(self::source($path), "{$path} is not where any part of the package installs. Add the location to INSTALLED if it should be.");
        }
    }

    #[Test]
    public function nothingInThePhotoCacheIsListed(): void
    {
        foreach (self::paths() as $path) {
            self::assertFalse(
                $path === '/media/com_cwmconnect/photos' || str_starts_with($path, '/media/com_cwmconnect/photos/'),
                "{$path} is in the photo cache: its .htaccess and web.config keep members' photos private.",
            );
        }
    }

    #[Test]
    public function nothingListedIsStillShipped(): void
    {
        foreach (self::paths() as $path) {
            $source = self::source($path);

            self::assertNotNull($source, $path);
            self::assertFileDoesNotExist(self::repo($source), "{$path} is still shipped, as {$source}.");

            // The component's manifest and install script are kept at the top
            // of the repository, not in admin/.
            if (str_starts_with($path, '/administrator/components/com_cwmconnect/')) {
                $top = substr($path, \strlen('/administrator/components/com_cwmconnect/'));
                self::assertNotContains($top, ['cwmconnect.xml', 'script.php'], "{$path} is still shipped.");
            }

            // Scripts are built into media/ from build/media_source/.
            if (preg_match('#^/media/com_cwmconnect/js/([^/]+?)(\\.min)?\\.js(\\.gz)?$#', $path, $script) === 1) {
                self::assertFileDoesNotExist(self::repo('build/media_source/com_cwmconnect/js/' . $script[1] . '.es6.js'), "{$path} is still built.");
            }
        }
    }

    #[Test]
    public function noPathIsListedTwice(): void
    {
        self::assertSame(array_values(array_unique(self::paths())), self::paths());
    }

    /**
     * @return  list<string>
     */
    private static function paths(): array
    {
        return [...ObsoleteFiles::FILES, ...ObsoleteFiles::FOLDERS];
    }

    private static function source(string $path): ?string
    {
        foreach (self::INSTALLED as $installed => $source) {
            if (str_starts_with($path . '/', $installed)) {
                return $source . substr($path, \strlen($installed));
            }
        }

        return null;
    }

    private static function repo(string $relative): string
    {
        return \dirname(__DIR__, 3) . '/' . $relative;
    }
}
