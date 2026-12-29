<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Site\Helper;

use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryViewer;
use CWM\Component\Cwmconnect\Site\Helper\PhotoAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

if (!\defined('JPATH_ROOT')) {
    \define('JPATH_ROOT', sys_get_temp_dir() . '/cwm_photoaccess_root');
}

/**
 * Coverage for the photo-proxy gatekeeper decision + path logic.
 */
#[CoversClass(PhotoAccess::class)]
final class PhotoAccessTest extends TestCase
{
    private static function member(array $overrides): object
    {
        return (object) array_merge([
            'published' => 1, 'display_in_directory' => 1, 'directory_scope' => 'public', 'funitid' => 0,
        ], $overrides);
    }

    #[Test]
    public function managerSeesEveryPhotoIncludingHidden(): void
    {
        $hidden = self::member(['display_in_directory' => 0, 'directory_scope' => 'hidden']);
        self::assertTrue(PhotoAccess::canView(true, $hidden, null));
    }

    #[Test]
    public function missingMemberIsDenied(): void
    {
        self::assertFalse(PhotoAccess::canView(true, null, null));
        self::assertFalse(PhotoAccess::canView(false, null, 5));
    }

    #[Test]
    public function publicMemberIsVisibleToAnyMember(): void
    {
        self::assertTrue(PhotoAccess::canView(false, self::member([]), null));
    }

    #[Test]
    public function unpublishedOrHiddenMemberIsDeniedToMembers(): void
    {
        self::assertFalse(PhotoAccess::canView(false, self::member(['published' => 0]), 1));
        self::assertFalse(PhotoAccess::canView(false, self::member(['display_in_directory' => 0]), 1));
        self::assertFalse(PhotoAccess::canView(false, self::member(['directory_scope' => 'hidden']), 1));
    }

    #[Test]
    public function householdScopeRequiresSameHousehold(): void
    {
        $member = self::member(['directory_scope' => 'household', 'funitid' => 42]);

        self::assertTrue(PhotoAccess::canView(false, $member, 42), 'same household sees photo');
        self::assertFalse(PhotoAccess::canView(false, $member, 7), 'other household does not');
        self::assertFalse(PhotoAccess::canView(false, $member, null), 'no household does not');
    }

    #[Test]
    public function aPhotoAMemberHidesIsHeldBackFromTheGeneralMembership(): void
    {
        $member = self::member(['id' => 7, 'funitid' => 3, 'hidden_fields' => 'email,photo']);

        self::assertFalse(PhotoAccess::canView(false, $member, 4, new DirectoryViewer(memberIds: [10], householdIds: [4])), 'another member');
        self::assertFalse(PhotoAccess::canView(false, $member, null), 'with nobody named, the choice still holds');
        self::assertTrue(PhotoAccess::canView(false, $member, 3, new DirectoryViewer(memberIds: [7], householdIds: [3])), 'the member');
        self::assertTrue(PhotoAccess::canView(false, $member, 3, new DirectoryViewer(memberIds: [8], householdIds: [3])), 'their household');
        self::assertTrue(PhotoAccess::canView(false, $member, null, new DirectoryViewer(seesAll: true)), 'church leadership');
    }

    #[Test]
    public function aChildsPhotoIsSeenOnlyByTheirHouseholdAndLeadership(): void
    {
        $child = self::member(['id' => 9, 'funitid' => 3, 'is_child' => 1]);

        self::assertFalse(PhotoAccess::canView(false, $child, 4, new DirectoryViewer(memberIds: [10], householdIds: [4])), 'another household');
        self::assertFalse(PhotoAccess::canView(false, $child, null), 'with nobody named, as a map feed asks');
        self::assertFalse(PhotoAccess::canView(false, self::member(['is_child' => 1, 'directory_scope' => 'household', 'funitid' => 3]), 4), 'household scope elsewhere');
        self::assertTrue(PhotoAccess::canView(false, $child, 3, new DirectoryViewer(memberIds: [8], householdIds: [3])), 'their household');
        self::assertTrue(PhotoAccess::canView(false, $child, null, new DirectoryViewer(seesAll: true)), 'church leadership');
        self::assertTrue(PhotoAccess::canView(true, $child, null), 'a manager');
    }

    #[Test]
    public function leadershipSeesAMemberWhoHidThemselvesButNotOneWhoLeft(): void
    {
        $leader = new DirectoryViewer(seesAll: true);

        self::assertTrue(PhotoAccess::canView(false, self::member(['display_in_directory' => 0]), null, $leader));
        self::assertFalse(PhotoAccess::canView(false, self::member(['published' => 0]), null, $leader));
    }

    #[Test]
    public function aRowsOwnAccessLevelHoldsPhotosBackFromViewersWithoutIt(): void
    {
        $member = self::member(['id' => 7, 'funitid' => 3, 'access' => 5]);
        $other  = new DirectoryViewer(memberIds: [10], householdIds: [4]);

        self::assertFalse(PhotoAccess::canView(false, $member, 4, $other, [1, 2]), 'level missing');
        self::assertTrue(PhotoAccess::canView(false, $member, 4, $other, [1, 2, 5]), 'level held');
        self::assertFalse(PhotoAccess::canView(false, $member, null, new DirectoryViewer(seesAll: true), [1, 2]), 'leadership is held to it too');
        self::assertTrue(PhotoAccess::canView(false, $member, 3, new DirectoryViewer(memberIds: [7], householdIds: [3]), [1, 2]), 'the member');
        self::assertTrue(PhotoAccess::canView(false, $member, 3, new DirectoryViewer(memberIds: [8], householdIds: [3]), [1, 2]), 'their household');
        self::assertTrue(PhotoAccess::canView(true, $member, null, null, [1]), 'a manager');
        self::assertTrue(PhotoAccess::canView(false, self::member(['access' => 0]), 4, $other, [1, 2]), 'unset access leaves the member wall to decide');
    }

    #[Test]
    public function aHouseholdPhotoNeedsAListedAdultOutsideTheHousehold(): void
    {
        $household = (object) ['id' => 3, 'published' => 1, 'access' => 0];
        $other     = new DirectoryViewer(memberIds: [10], householdIds: [4]);

        self::assertFalse(PhotoAccess::canViewHousehold(false, $household, $other, [1, 2], false), 'every adult opted out');
        self::assertTrue(PhotoAccess::canViewHousehold(false, $household, $other, [1, 2], true));
        self::assertTrue(PhotoAccess::canViewHousehold(false, $household, new DirectoryViewer(memberIds: [8], householdIds: [3]), [1, 2], false), 'a household member');
        self::assertTrue(PhotoAccess::canViewHousehold(false, $household, new DirectoryViewer(seesAll: true), [1, 2], false), 'leadership');
        self::assertTrue(PhotoAccess::canViewHousehold(true, $household, $other, [1], false), 'a manager');
        self::assertFalse(PhotoAccess::canViewHousehold(false, (object) ['id' => 3, 'published' => 0], $other, [1, 2], true), 'unpublished');
        self::assertFalse(PhotoAccess::canViewHousehold(false, null, $other, [1, 2], true), 'missing');
        self::assertFalse(PhotoAccess::canViewHousehold(false, (object) ['id' => 3, 'published' => 1, 'access' => 5], $other, [1, 2], true), 'raised household access');
    }

    #[Test]
    public function resolvePathServesOnlyThePhotoCacheAndTheImagesFolder(): void
    {
        $photos = JPATH_ROOT . '/media/com_cwmconnect/photos';
        $images = JPATH_ROOT . '/images';
        $other  = JPATH_ROOT . '/templates/x';
        @mkdir($photos, 0o755, true);
        @mkdir($images, 0o755, true);
        @mkdir($other, 0o755, true);
        file_put_contents($photos . '/a.png', 'x');
        file_put_contents($images . '/b.png', 'x');
        file_put_contents($other . '/c.png', 'x');

        try {
            self::assertSame(realpath($photos . '/a.png'), PhotoAccess::resolvePath('media/com_cwmconnect/photos/a.png'));
            self::assertSame(realpath($images . '/b.png'), PhotoAccess::resolvePath('images/b.png'));
            self::assertNull(PhotoAccess::resolvePath('templates/x/c.png'), 'an image elsewhere under the web root');
        } finally {
            @unlink($photos . '/a.png');
            @unlink($images . '/b.png');
            @unlink($other . '/c.png');
        }
    }

    #[Test]
    public function resolvePathRejectsBlankRemoteTraversalAndNonImages(): void
    {
        self::assertNull(PhotoAccess::resolvePath(''));
        self::assertNull(PhotoAccess::resolvePath('https://evil.example/x.jpg'));
        self::assertNull(PhotoAccess::resolvePath('../../configuration.php'));
        self::assertNull(PhotoAccess::resolvePath('does-not-exist.jpg'));
        // Extension allowlist: never serve non-image files even if they exist.
        self::assertNull(PhotoAccess::resolvePath('configuration.php'));
        self::assertNull(PhotoAccess::resolvePath('administrator/logs/error.php'));
        self::assertNull(PhotoAccess::resolvePath('photos/secret.txt'));
    }

    #[Test]
    public function resolvePathReturnsAbsolutePathForExistingFile(): void
    {
        $dir = JPATH_ROOT . '/media/com_cwmconnect/photos';
        @mkdir($dir, 0o755, true);
        $file = $dir . '/999.jpg';
        file_put_contents($file, 'x');

        // resolvePath returns the canonical (realpath) form after containment.
        self::assertSame(realpath($file), PhotoAccess::resolvePath('999.jpg'));

        @unlink($file);
    }

    #[Test]
    public function aFamilyPhotoIsServedWholeEvenWhereOnlyAnOldCropIsCached(): void
    {
        if (!\function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('GD extension not available.');
        }

        $dir = JPATH_ROOT . '/media/com_cwmconnect/photos/households';
        @mkdir($dir . '/web', 0o755, true);
        $image = imagecreatetruecolor(1000, 750);
        imagejpeg($image, $dir . '/fam.jpg');
        // What an older version cached: the photo cropped to a 3:4 portrait.
        file_put_contents($dir . '/web/fam-thumb.jpg', 'cropped');

        try {
            $thumb = PhotoAccess::resolveHouseholdImage('fam.jpg', 'thumb', false);

            self::assertSame(realpath($dir . '/web/fam-thumb-whole.jpg'), $thumb);
            self::assertSame([400, 300], \array_slice(getimagesize((string) $thumb), 0, 2));
            self::assertSame(realpath($dir . '/fam.jpg'), PhotoAccess::resolveHouseholdImage('fam.jpg', '', false));
            self::assertNull(PhotoAccess::resolveHouseholdImage('../other.jpg', '', false));
            self::assertNull(PhotoAccess::resolveHouseholdImage('gone.jpg', 'thumb', false));
        } finally {
            array_map('unlink', glob($dir . '/web/fam-*') ?: []);
            @unlink($dir . '/fam.jpg');
        }
    }

    #[Test]
    public function contentTypeMapsByExtension(): void
    {
        self::assertSame('image/png', PhotoAccess::contentType('/a/b.png'));
        self::assertSame('image/gif', PhotoAccess::contentType('/a/b.GIF'));
        self::assertSame('image/webp', PhotoAccess::contentType('/a/b.webp'));
        self::assertSame('image/jpeg', PhotoAccess::contentType('/a/b.jpg'));
        self::assertSame('image/jpeg', PhotoAccess::contentType('/a/b.unknown'));
    }
}
