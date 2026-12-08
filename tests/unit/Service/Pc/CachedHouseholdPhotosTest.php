<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\CachedHouseholdPhotos;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\CachedPhotos;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoFileNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Forgetting a household deletes its family photo, the photo's web copies
 * and the printed directory's thumbnails of it, and leaves the member with
 * the same number, other households, and the thumbnails of a photo by
 * another name.
 */
#[CoversClass(CachedHouseholdPhotos::class)]
#[CoversClass(CachedPhotos::class)]
final class CachedHouseholdPhotosTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/cwm-household-photos-' . bin2hex(random_bytes(4));

        foreach (['thumb', 'web', 'households/web', 'households/thumb'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o777, true);
        }

        foreach ([
            'households/55.jpg', 'households/web/55-thumb.webp', 'households/web/55-medium.jpg', 'households/thumb/55.jpg',
            'thumb/hh-55.jpg', 'thumb/hhn-55.jpg',
            'households/550.jpg', 'households/web/550-thumb.jpg', 'thumb/hhn-550.jpg',
            '55.jpg', 'thumb/55.jpg', 'web/55-thumb.jpg',
            'thumb/hhn-' . sha1('images/families/smith.jpg') . '.jpg',
        ] as $file) {
            touch($this->root . '/' . $file);
        }
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($this->root);
    }

    #[Test]
    public function forgettingAHouseholdDeletesOnlyItsFiles(): void
    {
        self::assertSame(6, new CachedHouseholdPhotos($this->root, $this->names())->forget(55, '55.jpg'));

        self::assertSame([
            '55.jpg',
            'households/550.jpg',
            'households/web/550-thumb.jpg',
            'thumb/55.jpg',
            'thumb/hhn-550.jpg',
            'thumb/hhn-' . sha1('images/families/smith.jpg') . '.jpg',
            'web/55-thumb.jpg',
        ], $this->remaining());
    }

    #[Test]
    public function aPhotoPickedByPathHasItsPrintThumbnailsFoundByThatPath(): void
    {
        self::assertSame(1, new CachedHouseholdPhotos($this->root, $this->names())->forget(0, 'images/families/smith.jpg'));
        self::assertNotContains('thumb/hhn-' . sha1('images/families/smith.jpg') . '.jpg', $this->remaining());
        self::assertCount(12, $this->remaining());
    }

    #[Test]
    public function aHouseholdWithoutAPhotoLeavesTheThumbnailsAlone(): void
    {
        self::assertSame(4, new CachedHouseholdPhotos($this->root, $this->names())->forget(55, ''));
        self::assertContains('thumb/hhn-55.jpg', $this->remaining());
    }

    #[Test]
    public function forgettingAHouseholdDeletesItsKeyedFiles(): void
    {
        $stem = $this->names()->stem(55);

        foreach ([
            'households/' . $stem . '.jpg', 'households/web/' . $stem . '-thumb.webp', 'households/thumb/' . $stem . '.jpg',
            'thumb/hh-' . $stem . '.jpg', 'thumb/hhn-' . $stem . '.jpg',
        ] as $file) {
            touch($this->root . '/' . $file);
        }

        // The five keyed files, and the four cached files still named by the
        // id. Print thumbnails follow the `image` value, so those named by the
        // id are left to the update's sweep (LegacyPhotoNames).
        self::assertSame(9, new CachedHouseholdPhotos($this->root, $this->names())->forget(55, $stem . '.jpg'));
        self::assertSame([], array_values(array_filter($this->remaining(), static fn(string $file): bool => str_contains($file, $stem))));
        self::assertContains('households/550.jpg', $this->remaining());
    }

    private function names(): PhotoFileNames
    {
        return new PhotoFileNames('unit-test-secret', PhotoFileNames::HOUSEHOLD);
    }

    /**
     * @return list<string>  Every file left, relative to the root, sorted.
     */
    private function remaining(): array
    {
        $files = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = substr($file->getPathname(), \strlen($this->root) + 1);
        }

        sort($files);

        return $files;
    }
}
