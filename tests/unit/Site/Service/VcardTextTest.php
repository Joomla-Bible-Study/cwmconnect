<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Service;

use CWM\Component\Cwmconnect\Site\Service\VcardText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A vCard value can't end its line and start a property of its own.
 */
#[CoversClass(VcardText::class)]
final class VcardTextTest extends TestCase
{
    #[Test]
    public function lineBreaksBecomeEscapedNewlines(): void
    {
        $out = VcardText::escape("x\r\nURL:http://evil");

        $this->assertSame('x\\nURL:http://evil', $out);
        $this->assertStringNotContainsString("\n", $out);
        $this->assertStringNotContainsString("\r", $out);
    }

    #[Test]
    public function specialCharactersAreEscaped(): void
    {
        $this->assertSame('a\\\\b\;c\\,d', VcardText::escape('a\\b;c,d'));
    }

    #[Test]
    public function ampersandsAreLeftAlone(): void
    {
        $this->assertSame('Ben & Jerry', VcardText::escape('Ben & Jerry'));
    }
}
