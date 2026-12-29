<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\Client;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\Exception\ApiException;
use Joomla\CMS\Http\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The client sends the access token only to the API base: same scheme, host
 * and port, and it never follows a redirect.
 */
#[CoversClass(Client::class)]
final class ClientOriginTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function refusedUrls(): array
    {
        return [
            'plain http'            => ['http://api.planningcenteronline.com/people/v2/people'],
            'another port'          => ['https://api.planningcenteronline.com:8080/people/v2/people'],
            'another scheme'        => ['gopher://api.planningcenteronline.com/people/v2/people'],
            'lookalike host'        => ['https://api.planningcenteronline.com.evil.example/people/v2/people'],
            'other host'            => ['https://evil.example/people/v2/people'],
            'credentials in the URL' => ['https://api.planningcenteronline.com@evil.example/people/v2/people'],
            'userinfo on the host'  => ['https://user:pw@api.planningcenteronline.com/people/v2/people'],
            'relative'              => ['/people/v2/people'],
        ];
    }

    #[Test]
    #[DataProvider('refusedUrls')]
    public function refusesAUrlOutsideTheBase(string $url): void
    {
        $http = $this->fakeHttp();

        try {
            new Client($http, 'secret')->getJsonAbsolute($url);
            self::fail('Expected ApiException');
        } catch (ApiException) {
            self::assertSame('', $http->capturedUrl, 'No request, and so no token, may leave.');
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function acceptedUrls(): array
    {
        return [
            'the base'                => ['https://api.planningcenteronline.com/people/v2/people?offset=25'],
            'explicit default port'   => ['https://api.planningcenteronline.com:443/people/v2/people'],
            'upper case host'         => ['HTTPS://API.PLANNINGCENTERONLINE.COM/people/v2/people'],
        ];
    }

    #[Test]
    #[DataProvider('acceptedUrls')]
    public function followsAUrlOnTheBase(string $url): void
    {
        $http = $this->fakeHttp();

        new Client($http, 'secret')->getJsonAbsolute($url);

        self::assertSame($url, $http->capturedUrl);
    }

    #[Test]
    public function aBaseOnAnotherPortAcceptsItsOwnPortOnly(): void
    {
        $http   = $this->fakeHttp();
        $client = new Client($http, 'secret', '', 'http://localhost:8080');

        $client->getJsonAbsolute('http://localhost:8080/people/v2/people');
        self::assertSame('http://localhost:8080/people/v2/people', $http->capturedUrl);

        $this->expectException(ApiException::class);
        $client->getJsonAbsolute('http://localhost/people/v2/people');
    }

    #[Test]
    public function aRedirectAnswerIsAnErrorNotAFollow(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('redirect');

        new Client($this->fakeHttp(302, ''), 'secret')->me();
    }

    #[Test]
    public function theClientIsBuiltWithoutRedirectFollowing(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/admin/src/Service/Pc/Client.php');

        self::assertStringContainsString("'follow_location' => false", $source);
    }

    private function fakeHttp(int $code = 200, string $body = '{"data":{}}'): Http
    {
        return new class ($code, $body) extends Http {
            public string $capturedUrl = '';

            public function __construct(private readonly int $code, private readonly string $body) {}

            public function get(string $url, array $headers = [], ?int $timeout = null): object
            {
                $this->capturedUrl = $url;
                $code              = $this->code;
                $body              = $this->body;

                return new class ($code, $body) {
                    public function __construct(public readonly int $code, public readonly string $body) {}
                };
            }
        };
    }
}
