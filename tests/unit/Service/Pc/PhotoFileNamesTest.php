<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoFileNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A photo's file name is a keyed hash of its Planning Center id: the same for
 * the same id, different for every other id, key and domain, and impossible
 * to make without a key.
 */
#[CoversClass(PhotoFileNames::class)]
final class PhotoFileNamesTest extends TestCase
{
    #[Test]
    public function aNameIs32HexCharactersAndNotTheId(): void
    {
        $stem = new PhotoFileNames('site-secret', PhotoFileNames::PERSON)->stem(100812555);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $stem);
        self::assertStringNotContainsString('100812555', $stem);
    }

    #[Test]
    public function theSameIdAlwaysGetsTheSameName(): void
    {
        $names = new PhotoFileNames('site-secret', PhotoFileNames::PERSON);

        self::assertSame($names->stem(12), $names->stem(12));
        self::assertSame($names->stem(12), new PhotoFileNames('site-secret', PhotoFileNames::PERSON)->stem(12));
    }

    #[Test]
    public function anotherIdKeyOrDomainGetsAnotherName(): void
    {
        $stem = new PhotoFileNames('site-secret', PhotoFileNames::PERSON)->stem(12);

        self::assertNotSame($stem, new PhotoFileNames('site-secret', PhotoFileNames::PERSON)->stem(13));
        self::assertNotSame($stem, new PhotoFileNames('another-secret', PhotoFileNames::PERSON)->stem(12));
        self::assertNotSame($stem, new PhotoFileNames('site-secret', PhotoFileNames::HOUSEHOLD)->stem(12));
    }

    #[Test]
    public function anEmptyKeyIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PhotoFileNames('', PhotoFileNames::PERSON);
    }

    #[Test]
    public function anUnknownDomainIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PhotoFileNames('site-secret', 'pets');
    }
}
