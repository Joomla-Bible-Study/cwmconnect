<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Package;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The oldest Joomla and PHP the package runs on are written down in several
 * places: the package's install script, which checks them before anything
 * installs; the component's, which checks them again; and the manifests. The
 * package supports Joomla 6 only, so all of them must agree on Joomla 6.
 */
#[CoversNothing]
final class SupportedVersionsTest extends TestCase
{
    private const array MANIFESTS = [
        'cwmconnect.xml',
        'modules/site/mod_birthdayanniversary/mod_birthdayanniversary.xml',
        'plugins/content/cwmconnect/cwmconnect.xml',
        'plugins/finder/cwmconnect/cwmconnect.xml',
        'plugins/task/cwmconnect/cwmconnect.xml',
        'plugins/user/cwmconnect/cwmconnect.xml',
    ];

    #[Test]
    public function bothInstallScriptsCheckTheSameVersions(): void
    {
        self::assertSame(self::package('MINIMUM_JOOMLA'), self::component('minimumJoomla'));
        self::assertSame(self::package('MINIMUM_PHP'), self::component('minimumPhp'));
    }

    #[Test]
    public function theFloorIsJoomla6(): void
    {
        self::assertSame('6.0.0', self::package('MINIMUM_JOOMLA'), 'The package supports Joomla 6 only; Joomla 5 sites stay on 2.0.1.');
    }

    #[Test]
    public function theManifestsClaimNoOlderJoomla(): void
    {
        foreach (self::MANIFESTS as $manifest) {
            $platforms = array_map(
                static fn(\SimpleXMLElement $platform): string => (string) $platform['version'],
                self::xml($manifest)->xpath('compatibility/cms/targetplatform') ?: [],
            );

            self::assertNotSame([], $platforms, $manifest);

            // Joomla reads a target platform as a pattern anchored at the start of its version.
            $claims = static fn(string $version): bool => array_any($platforms, static fn(string $pattern): bool => preg_match('#^' . $pattern . '#', $version) === 1);

            self::assertTrue($claims('6.0.0'), "{$manifest} doesn't claim Joomla 6.0.");
            self::assertTrue($claims('6.2.0'), "{$manifest} doesn't claim Joomla 6.2.");
            self::assertFalse($claims('5.4.10'), "{$manifest} still claims Joomla 5.4.");
            self::assertFalse($claims('5.0.0'), "{$manifest} still claims Joomla 5.0.");
        }
    }

    #[Test]
    public function theComponentManifestNamesTheSamePhp(): void
    {
        self::assertSame(self::package('MINIMUM_PHP'), (string) self::xml('cwmconnect.xml')->compatibility->php['minimum']);
    }

    private static function package(string $constant): string
    {
        $source = (string) file_get_contents(self::repo('build/script.install.php'));
        self::assertMatchesRegularExpression("#const string {$constant} = '([^']+)';#", $source);
        preg_match("#const string {$constant} = '([^']+)';#", $source, $match);

        return $match[1];
    }

    private static function component(string $property): string
    {
        $source = (string) file_get_contents(self::repo('script.php'));
        self::assertMatchesRegularExpression("#protected string \\\${$property} = '([^']+)';#", $source);
        preg_match("#protected string \\\${$property} = '([^']+)';#", $source, $match);

        return $match[1];
    }

    private static function xml(string $relative): \SimpleXMLElement
    {
        $xml = simplexml_load_file(self::repo($relative));
        self::assertInstanceOf(\SimpleXMLElement::class, $xml, $relative);

        return $xml;
    }

    private static function repo(string $relative): string
    {
        return \dirname(__DIR__, 3) . '/' . $relative;
    }
}
