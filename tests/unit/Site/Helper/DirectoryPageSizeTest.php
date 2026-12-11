<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Helper;

use CWM\Component\Cwmconnect\Site\Helper\DirectoryPageSize;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The directory shows a page size the visitor picked, else the one the
 * Options set, else 24, and only ever one of its choices.
 */
#[CoversClass(DirectoryPageSize::class)]
final class DirectoryPageSizeTest extends TestCase
{
    #[Test]
    #[DataProvider('sizes')]
    public function aPageSizeIsAlwaysOneOfTheChoices(mixed $requested, mixed $configured, int $expected): void
    {
        self::assertSame($expected, DirectoryPageSize::resolve($requested, $configured));
    }

    /**
     * @return  iterable<string, array{0: mixed, 1: mixed, 2: int}>
     */
    public static function sizes(): iterable
    {
        yield 'nothing picked or set' => ['', null, 24];
        yield 'the Options set one' => ['', '48', 48];
        yield 'the visitor picked one' => ['12', '48', 12];
        yield 'the visitor picked everyone' => ['0', '48', 0];
        yield 'the Options set everyone' => ['', 0, 0];
        yield 'a size that is not a choice' => ['5', '96', 96];
        yield 'not a number' => ['all', '96', 96];
        yield 'a negative number' => ['-12', null, 24];
        yield 'an Options value that is not a choice' => ['', '20', 24];
    }

    #[Test]
    public function theChoicesFillTheGridsRowsAndEndWithEveryone(): void
    {
        foreach (DirectoryPageSize::CHOICES as $size) {
            self::assertSame(0, $size % 12, (string) $size);
        }

        self::assertSame(0, DirectoryPageSize::CHOICES[array_key_last(DirectoryPageSize::CHOICES)]);
        self::assertContains(DirectoryPageSize::DEFAULT, DirectoryPageSize::CHOICES);
    }
}
