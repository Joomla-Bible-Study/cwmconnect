<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Service;

use CWM\Component\Cwmconnect\Site\Service\Router;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A profile URL carries the member's id and never the alias, which holds the
 * member's name and Planning Center id. With the SEF plugin's Strict Routing
 * on, Joomla redirects a guest's `?view=profile&id=N` to its SEF form before
 * the login wall runs, so a name there would reach people who can't see the
 * directory. Links made before the change end in the alias and still resolve.
 */
#[CoversClass(Router::class)]
final class RouterTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        // The segment methods need nothing the constructor sets up, and the
        // constructor needs the whole site application.
        $this->router = new \ReflectionClass(Router::class)->newInstanceWithoutConstructor();
    }

    /**
     * @return array<string, array{int|string}>
     */
    public static function memberIds(): array
    {
        return [
            'an id'             => [42],
            'an id as a string' => ['42'],
            'an id:alias slug'  => ['42:ann-vizier-pc-990881'],
        ];
    }

    #[Test]
    #[DataProvider('memberIds')]
    public function aProfileSegmentIsTheIdAlone(int|string $id): void
    {
        self::assertSame([42 => '42'], $this->router->getProfileSegment($id, []));
    }

    #[Test]
    public function aSegmentResolvesToItsMember(): void
    {
        self::assertSame(42, $this->router->getProfileId('42', []));
    }

    #[Test]
    public function aLinkMadeBeforeTheChangeStillResolves(): void
    {
        self::assertSame(42, $this->router->getProfileId('42-ann-vizier-pc-990881', []));
    }

    #[Test]
    public function aHouseholdSegmentIsTheIdAloneAndResolvesBack(): void
    {
        self::assertSame([7 => '7'], $this->router->getHouseholdSegment('7:smith-household-pchh-123', []));
        self::assertSame(7, $this->router->getHouseholdId('7', []));
        self::assertSame(7, $this->router->getHouseholdId('7-smith-household-pchh-123', []));
    }
}
