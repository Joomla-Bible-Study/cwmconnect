<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Package;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Holds the photo folder's IIS web.config to rules IIS applies by default.
 *
 * The first version put ASP.NET's <authorization><deny users="*"/> directly
 * under <system.webServer>, where IIS defines no such section. Request
 * Filtering is installed with every IIS 7+ and a folder may set it, so an
 * empty allow-list with allowUnlisted="false" refuses every file there.
 */
#[CoversNothing]
final class PhotosWebConfigTest extends TestCase
{
    private \SimpleXMLElement $config;

    protected function setUp(): void
    {
        $path   = \dirname(__DIR__, 3) . '/media/com_cwmconnect/photos/web.config';
        $config = simplexml_load_file($path);
        self::assertInstanceOf(\SimpleXMLElement::class, $config, 'photos/web.config is not well-formed XML');
        $this->config = $config;
    }

    #[Test]
    public function everyFileIsRefusedByRequestFiltering(): void
    {
        $extensions = $this->config->xpath('/configuration/system.webServer/security/requestFiltering/fileExtensions');

        self::assertCount(1, $extensions);
        self::assertSame('false', (string) $extensions[0]['allowUnlisted']);
        self::assertCount(1, $extensions[0]->clear, 'the inherited allow-list must be cleared');
        self::assertCount(0, $extensions[0]->add, 'no extension may be allowed in the photo folder');
    }

    #[Test]
    public function noSectionIisDoesNotDefine(): void
    {
        self::assertSame([], $this->config->xpath('/configuration/system.webServer/authorization'));
    }
}
