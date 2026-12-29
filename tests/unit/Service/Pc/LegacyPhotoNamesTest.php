<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\LegacyPhotoNames;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\MediaPhotoCache;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoFileNames;
use Joomla\CMS\Http\Http;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The update renames caches named by Planning Center id to the keyed names
 * the sync now writes, leaves anything else alone, and sweeps the id-named
 * files no row names.
 */
#[CoversClass(LegacyPhotoNames::class)]
final class LegacyPhotoNamesTest extends TestCase
{
    private string $root;

    private PhotoFileNames $people;

    private PhotoFileNames $households;

    protected function setUp(): void
    {
        $this->root       = sys_get_temp_dir() . '/cwm-legacy-photos-' . bin2hex(random_bytes(4));
        $this->people     = new PhotoFileNames('unit-test-secret', PhotoFileNames::PERSON);
        $this->households = new PhotoFileNames('unit-test-secret', PhotoFileNames::HOUSEHOLD);

        foreach (['web', 'thumb/ph', 'households/web', 'households/thumb'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o777, true);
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
    public function aPersonsFilesTakeTheKeyedName(): void
    {
        $this->touch('12.png', 'web/12-thumb.webp', 'web/12-thumb.jpg', 'web/12-medium.webp', 'web/12-medium.jpg', 'thumb/12.jpg');
        $stem = $this->people->stem(12);

        self::assertSame(['image' => $stem . '.png', 'files' => 6], $this->service()->renamePerson(12, '12.png'));
        self::assertSame(
            $this->sorted([
                $stem . '.png', 'web/' . $stem . '-thumb.webp', 'web/' . $stem . '-thumb.jpg',
                'web/' . $stem . '-medium.webp', 'web/' . $stem . '-medium.jpg', 'thumb/' . $stem . '.jpg',
            ]),
            $this->files(),
        );
    }

    #[Test]
    public function theNewNameIsTheOneTheSyncWrites(): void
    {
        $this->touch('12.jpg');
        $renamed = $this->service()->renamePerson(12, '12.jpg');

        $http = new class extends Http {
            public function __construct() {}

            public function get(string $url, array $headers = [], ?int $timeout = null): mixed
            {
                return (object) ['code' => 200, 'body' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==')];
            }
        };

        $cached = new MediaPhotoCache($http, $this->root . '/fresh', $this->people)
            ->cache(12, 'https://avatars.planningcenteronline.com/uploads/abc.jpg', null);

        self::assertNotNull($renamed);
        self::assertNotNull($cached);
        self::assertSame($cached->relativePath, $renamed['image']);
    }

    #[Test]
    public function aHouseholdsFilesAndPrintThumbnailsTakeTheKeyedName(): void
    {
        $this->touch('households/55.jpg', 'households/web/55-thumb.webp', 'households/thumb/55.jpg', 'thumb/hh-55.jpg', 'thumb/hhn-55.jpg', 'thumb/55.jpg');
        $stem = $this->households->stem(55);

        self::assertSame(['image' => $stem . '.jpg', 'files' => 5], $this->service()->renameHousehold(55, '55.jpg'));
        self::assertSame(
            $this->sorted([
                'households/' . $stem . '.jpg', 'households/web/' . $stem . '-thumb.webp', 'households/thumb/' . $stem . '.jpg',
                'thumb/hh-' . $stem . '.jpg', 'thumb/hhn-' . $stem . '.jpg',
                // Person 55's thumbnail is not the household's.
                'thumb/55.jpg',
            ]),
            $this->files(),
        );
    }

    #[Test]
    public function anImageThatIsNotTheRowsOwnIdIsLeftAlone(): void
    {
        $this->touch('13.jpg', 'thumb/12.jpg');

        self::assertNull($this->service()->renamePerson(12, '13.jpg'));
        self::assertNull($this->service()->renamePerson(12, 'images/members/12.jpg'));
        self::assertNull($this->service()->renamePerson(0, '0.jpg'));
        self::assertSame(['13.jpg', 'thumb/12.jpg'], $this->files());
    }

    #[Test]
    public function aMissingOriginalLeavesTheRowAsItIs(): void
    {
        $this->touch('web/12-thumb.jpg');

        self::assertNull($this->service()->renamePerson(12, '12.jpg'));
        self::assertSame(['web/12-thumb.jpg'], $this->files());
    }

    #[Test]
    public function runningAgainChangesNothing(): void
    {
        $this->touch('12.jpg', 'web/12-thumb.jpg');
        $first = $this->service()->renamePerson(12, '12.jpg');

        self::assertNotNull($first);
        self::assertSame(['image' => $first['image'], 'files' => 0], $this->service()->renamePerson(12, '12.jpg'));
        self::assertCount(2, $this->files());
    }

    #[Test]
    public function anExistingKeyedFileWinsOverTheOldOne(): void
    {
        $stem = $this->people->stem(12);
        file_put_contents($this->root . '/12.jpg', 'old');
        file_put_contents($this->root . '/' . $stem . '.jpg', 'new');

        self::assertSame(['image' => $stem . '.jpg', 'files' => 0], $this->service()->renamePerson(12, '12.jpg'));
        self::assertSame([$stem . '.jpg'], $this->files());
        self::assertSame('new', file_get_contents($this->root . '/' . $stem . '.jpg'));
    }

    #[Test]
    public function theSweepDeletesOnlyIdNamedFilesNoRowNames(): void
    {
        $keyed = $this->people->stem(12) . '.jpg';
        $sha   = sha1('images/members/smith.jpg') . '.jpg';

        $this->touch(
            // Nobody's any more: these go.
            '99.jpg',
            '99.jpg.tmp',
            'web/99-thumb.webp',
            'thumb/99.jpg',
            'thumb/hhn-77.jpg',
            'households/77.png',
            'households/web/77-medium.jpg',
            'households/thumb/77.jpg',
            // Named by a row, keyed, or not the cache's: these stay.
            '120.jpg',
            'web/120-thumb.jpg',
            $keyed,
            'thumb/' . $sha,
            'thumb/ph/AB.jpg',
            '.htaccess',
            'web.config',
            'notes.txt',
        );

        self::assertSame(8, $this->service()->removeLeftovers(['120' => true]));
        self::assertSame(
            $this->sorted(['.htaccess', '120.jpg', $keyed, 'notes.txt', 'thumb/' . $sha, 'thumb/ph/AB.jpg', 'web.config', 'web/120-thumb.jpg']),
            $this->files(),
        );
    }

    private function service(): LegacyPhotoNames
    {
        return new LegacyPhotoNames($this->createStub(DatabaseInterface::class), $this->root, $this->people, $this->households);
    }

    private function touch(string ...$files): void
    {
        foreach ($files as $file) {
            touch($this->root . '/' . $file);
        }
    }

    /**
     * @param   list<string>  $files
     *
     * @return  list<string>
     */
    private function sorted(array $files): array
    {
        sort($files);

        return $files;
    }

    /**
     * @return list<string>  Every file under the root, relative to it, sorted.
     */
    private function files(): array
    {
        $files = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[] = substr($file->getPathname(), \strlen($this->root) + 1);
            }
        }

        return $this->sorted($files);
    }
}
