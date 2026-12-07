<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Package;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The package states one license everywhere: the GNU GPL, version 2 or
 * later, with the version 2 text in LICENSE.txt, which the package ships.
 * The bundled mPDF is version 2 only, and its manifest says so.
 */
#[CoversNothing]
final class LicenseTest extends TestCase
{
    /**
     * The manifest of the bundled mPDF, whose license is mPDF's own.
     *
     * @var string
     */
    private const string MPDF = 'libraries/mpdf/mpdf.xml';

    #[Test]
    public function licenseTxtIsTheGplVersion2Text(): void
    {
        self::assertMatchesRegularExpression(
            '/\A\s*GNU GENERAL PUBLIC LICENSE\s+Version 2, June 1991\b/',
            (string) file_get_contents(self::root() . '/LICENSE.txt'),
        );
    }

    #[Test]
    public function theCopyrightNoticeGrantsVersion2OrLater(): void
    {
        self::assertStringContainsString(
            'either version 2 of the License, or (at your option) any later version',
            (string) preg_replace('/\s+/', ' ', (string) file_get_contents(self::root() . '/copyright.txt')),
        );
    }

    #[Test]
    public function composerAndNpmSayVersion2OrLater(): void
    {
        foreach (['composer.json', 'package.json'] as $file) {
            self::assertSame('GPL-2.0-or-later', self::json($file)['license'] ?? null, $file);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function manifests(): iterable
    {
        $config = self::json('cwm-build.config.json');

        yield $config['build']['manifest'] => [$config['build']['manifest']];
        yield $config['package']['manifest'] => [$config['package']['manifest']];

        foreach ($config['package']['includes'] as $include) {
            if (isset($include['config']['manifest'])) {
                yield $include['config']['manifest'] => [$include['config']['manifest']];
            }
        }
    }

    #[Test]
    #[DataProvider('manifests')]
    public function everyManifestStatesTheLicenseOfWhatItInstalls(string $manifest): void
    {
        $xml = simplexml_load_string((string) file_get_contents(self::root() . '/' . $manifest));

        self::assertNotFalse($xml, $manifest . ' is not well-formed XML.');

        $license = trim((string) $xml->license);

        if ($manifest === self::MPDF) {
            self::assertSame('GPL-2.0-only', $license, 'mPDF is licensed under version 2 only.');

            return;
        }

        self::assertStringContainsString('version 2 or later', $license);
    }

    #[Test]
    public function thePackageShipsTheLicenseAndTheNotice(): void
    {
        $package = self::json('cwm-build.config.json')['package'];
        $shipped = array_column($package['extraFiles'] ?? [], 'to', 'from');

        foreach (['LICENSE.txt', 'copyright.txt'] as $file) {
            self::assertSame($file, $shipped[$file] ?? null, $file . ' is not at the top of the package.');
            self::assertContains($file, $package['verify']['expectedEntries'] ?? [], $file . ' is not checked by the build.');
        }
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 3);
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string $file): array
    {
        return json_decode((string) file_get_contents(self::root() . '/' . $file), true, 512, JSON_THROW_ON_ERROR);
    }
}
