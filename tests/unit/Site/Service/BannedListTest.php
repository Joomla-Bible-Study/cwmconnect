<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Service;

use CWM\Component\Cwmconnect\Site\Service\BannedList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The banned lists look for their entries inside what was typed.
 */
#[CoversClass(BannedList::class)]
final class BannedListTest extends TestCase
{
    #[Test]
    public function aBannedDomainBlocksAnAddressAtIt(): void
    {
        $this->assertTrue(BannedList::matches('x@spam.com', 'spam.com'));
        $this->assertTrue(BannedList::matches('X@SPAM.COM', 'a@b.org; spam.com'));
    }

    #[Test]
    public function otherValuesPass(): void
    {
        $this->assertFalse(BannedList::matches('x@example.com', 'spam.com;evil.org'));
    }

    #[Test]
    public function anEmptyListOrEntryBlocksNothing(): void
    {
        $this->assertFalse(BannedList::matches('anything', ''));
        $this->assertFalse(BannedList::matches('anything', ';; ;'));
    }

    #[Test]
    public function aBannedWordBlocksAMessageContainingIt(): void
    {
        $this->assertTrue(BannedList::matches('Buy Viagra now', 'viagra'));
    }
}
