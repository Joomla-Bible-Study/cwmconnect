<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Package;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Installed sites look for updates at the stream the package manifest names,
 * and releases are published to the stream the build config names. They must
 * be the same stream, on the same ARS site, or a release never reaches anyone.
 */
#[CoversNothing]
final class UpdateServerTest extends TestCase
{
    #[Test]
    public function releasesHaveACategoryAndAStreamToGoTo(): void
    {
        $ars = self::config()['ars'];

        self::assertGreaterThan(0, (int) $ars['categoryId'], 'ars.categoryId is unset.');
        self::assertGreaterThan(0, (int) $ars['updateStreamId'], 'ars.updateStreamId is unset.');
    }

    #[Test]
    public function thePackageLooksForUpdatesInTheStreamReleasesGoTo(): void
    {
        $ars     = self::config()['ars'];
        $servers = self::manifest()->updateservers->server;

        self::assertCount(1, $servers, 'The package names one update server.');
        self::assertSame('extension', (string) $servers[0]['type']);

        $url = (string) $servers[0];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        self::assertSame(parse_url((string) $ars['endpoint'], PHP_URL_HOST), parse_url($url, PHP_URL_HOST), 'The update server is not the ARS site releases go to.');
        self::assertSame(['com_ars', 'update', 'stream', 'xml'], [$query['option'] ?? null, $query['view'] ?? null, $query['task'] ?? null, $query['format'] ?? null]);
        self::assertSame((string) $ars['updateStreamId'], $query['id'] ?? null, 'The package looks for updates in another stream than releases go to.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(): array
    {
        return json_decode((string) file_get_contents(\dirname(__DIR__, 3) . '/cwm-build.config.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function manifest(): \SimpleXMLElement
    {
        $config = self::config();
        $xml    = simplexml_load_string((string) file_get_contents(\dirname(__DIR__, 3) . '/' . $config['package']['manifest']));

        self::assertNotFalse($xml, 'The package manifest is not well-formed XML.');

        return $xml;
    }
}
