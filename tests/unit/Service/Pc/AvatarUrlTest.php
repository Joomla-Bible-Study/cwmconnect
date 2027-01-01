<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\AvatarUrl;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AvatarUrl::class)]
final class AvatarUrlTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function urls(): iterable
    {
        yield 'uploaded person photo' => ['https://avatars.planningcenteronline.com/uploads/person/103135257-1643211438/avatar.1.jpg', false];
        yield 'uploaded household photo' => ['https://avatars.planningcenteronline.com/uploads/household/17133339-1679236978/avatar.1.jpg', false];
        yield 'generated initials' => ['https://avatars.planningcenteronline.com/uploads/initials/SA.png', true];
        yield 'household square' => ['https://dio0bc3q0omo2.cloudfront.net/455-square.png', true];
        yield 'static demographic' => ['https://avatars.planningcenteronline.com/static/demographic_avatar_blue.png', true];
        yield 'no path' => ['https://avatars.planningcenteronline.com', false];
    }

    #[Test]
    #[DataProvider('urls')]
    public function tellsGeneratedStandInsFromPhotos(string $url, bool $placeholder): void
    {
        self::assertSame($placeholder, AvatarUrl::isPlaceholder($url));
    }
}
