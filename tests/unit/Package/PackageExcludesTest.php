<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Package;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\MediaPhotoCache;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Holds the build's exclude lists to what a package must leave out.
 *
 * cwm-package matches `excludePaths` with fnmatch against the path relative to
 * each source root, so a rule written against the path inside the zip matches
 * nothing and fails without a sound. These tests apply the configured rules the
 * way the builder does, to the paths that matter.
 */
#[CoversNothing]
final class PackageExcludesTest extends TestCase
{
    /**
     * Upstream scripts that run if requested directly: no _JEXEC guard, they
     * read $_REQUEST and write or delete files. Paths are relative to
     * libraries/mpdf/vendor.
     */
    private const array MPDF_SCRIPTS = [
        'mpdf/mpdf/data/out.php',
        'paragonie/random_compat/other/build_phar.php',
        'paragonie/random_compat/build-phar.sh',
    ];

    /** Upstream development files and metadata that no site needs. */
    private const array MPDF_DEV_FILES = [
        'mpdf/mpdf/phpunit.xml',
        'mpdf/mpdf/phpstan.neon',
        'mpdf/mpdf/phpstan-baseline.neon',
        'mpdf/mpdf/AGENTS.md',
        'composer/installed.json',
        'paragonie/random_compat/dist/random_compat.phar.pubkey',
        'paragonie/random_compat/dist/random_compat.phar.pubkey.asc',
        'mpdf/mpdf/tmp/.gitignore',
        'mpdf/psr-log-aware-trait/.gitignore',
    ];

    /** What mPDF needs at run time, which no rule may catch. */
    private const array MPDF_RUNTIME_FILES = [
        'autoload.php',
        'composer/autoload_real.php',
        'composer/autoload_static.php',
        'composer/installed.php',
        'composer/InstalledVersions.php',
        'mpdf/mpdf/src/Mpdf.php',
        'mpdf/mpdf/data/mpdf.css',
        'mpdf/mpdf/data/CJKdata.php',
        'mpdf/mpdf/ttfonts/DejaVuSans.ttf',
        'paragonie/random_compat/lib/random.php',
        'setasign/fpdi/src/FpdfTpl.php',
    ];

    /** The two tracked files that keep the photo cache private. */
    private const array PHOTO_CACHE_GUARDS = [
        'photos/.htaccess',
        'photos/web.config',
    ];

    /** Folders under photos/ that hold derived copies. */
    private const array PHOTO_FOLDERS = ['', 'thumb/', 'web/', 'households/'];

    #[Test]
    public function mpdfLibraryLeavesOutScriptsThatRunWhenRequestedDirectly(): void
    {
        $globs = $this->mpdfExcludePaths();

        foreach (self::MPDF_SCRIPTS as $path) {
            self::assertTrue(self::excluded($globs, $path), "{$path} would ship in lib_mpdf, where a request for it runs it.");
        }
    }

    #[Test]
    public function mpdfLibraryLeavesOutDevelopmentFilesAndMetadata(): void
    {
        $globs = $this->mpdfExcludePaths();

        foreach (self::MPDF_DEV_FILES as $path) {
            self::assertTrue(self::excluded($globs, $path), "{$path} would ship in lib_mpdf.");
        }
    }

    #[Test]
    public function mpdfLibraryKeepsWhatItNeedsAtRunTime(): void
    {
        $globs = $this->mpdfExcludePaths();

        foreach (self::MPDF_RUNTIME_FILES as $path) {
            self::assertFalse(self::excluded($globs, $path), "{$path} is needed at run time and must ship.");
        }
    }

    #[Test]
    public function mpdfExcludesAreSourceRelative(): void
    {
        foreach ($this->mpdfExcludePaths() as $glob) {
            self::assertStringStartsNotWith('libraries/', $glob, "{$glob}: excludePaths match the path inside libraries/mpdf/vendor, not the path in the zip.");
        }
    }

    #[Test]
    public function componentLeavesOutEveryFileThePhotoCacheCanWrite(): void
    {
        $globs = $this->componentExcludePaths();

        foreach (self::cacheExtensions() as $extension) {
            foreach (self::PHOTO_FOLDERS as $folder) {
                $path = "photos/{$folder}0123456789abcdef.{$extension}";

                self::assertTrue(self::excluded($globs, $path), "{$path} would ship in the component: a member's photo.");
            }
        }
    }

    #[Test]
    public function componentLeavesOutTheTemporaryFileASyncCutShortLeavesBehind(): void
    {
        $globs = $this->componentExcludePaths();

        foreach (self::cacheExtensions() as $extension) {
            foreach (self::PHOTO_FOLDERS as $folder) {
                $path = "photos/{$folder}0123456789abcdef.{$extension}.tmp";

                self::assertTrue(self::excluded($globs, $path), "{$path} would ship in the component: a member's photo.");
            }
        }
    }

    #[Test]
    public function componentKeepsTheFilesThatProtectThePhotoCache(): void
    {
        $globs = $this->componentExcludePaths();

        foreach (self::PHOTO_CACHE_GUARDS as $path) {
            self::assertFalse(self::excluded($globs, $path), "{$path} must ship: it is what keeps the photo cache private.");
        }
    }

    /**
     * Every extension MediaPhotoCache can write a photo with.
     *
     * @return list<string>
     */
    private static function cacheExtensions(): array
    {
        $extensions = new \ReflectionClassConstant(MediaPhotoCache::class, 'SAFE_EXTENSIONS')->getValue();

        self::assertIsArray($extensions);
        self::assertNotSame([], $extensions);

        // The thumbnailer writes WebP and JPEG copies beside the originals.
        return array_values(array_unique([...$extensions, 'webp', 'jpg']));
    }

    /**
     * @return list<string>
     */
    private function mpdfExcludePaths(): array
    {
        foreach ($this->config()['package']['includes'] ?? [] as $include) {
            if (($include['outputName'] ?? '') === 'lib_mpdf.zip') {
                $paths = $include['config']['excludePaths'] ?? null;

                self::assertIsArray($paths, 'The lib_mpdf build has no excludePaths.');

                return array_values($paths);
            }
        }

        self::fail('cwm-build.config.json builds no lib_mpdf.zip.');
    }

    /**
     * @return list<string>
     */
    private function componentExcludePaths(): array
    {
        $paths = $this->config()['build']['excludePaths'] ?? null;

        self::assertIsArray($paths, 'The component build has no excludePaths.');

        return array_values($paths);
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        $json = file_get_contents(\dirname(__DIR__, 3) . '/cwm-build.config.json');

        self::assertIsString($json);

        $config = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

        self::assertIsArray($config);

        return $config;
    }

    /**
     * Applies the globs as PackageBuilder does: fnmatch, no flags.
     *
     * @param list<string> $globs
     */
    private static function excluded(array $globs, string $relativePath): bool
    {
        foreach ($globs as $glob) {
            if ($glob !== '' && fnmatch($glob, $relativePath)) {
                return true;
            }
        }

        return false;
    }
}
