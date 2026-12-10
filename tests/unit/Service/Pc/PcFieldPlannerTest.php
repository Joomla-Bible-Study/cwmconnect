<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\PcFieldPlanner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The picker suggests the Joomla field whose name matches a Planning Center
 * field's once case, spaces and punctuation are set aside, and nothing looser.
 * It never suggests a field that is mapped already, or one field twice, and it
 * suggests nothing for a field the Options already use.
 */
#[CoversClass(PcFieldPlanner::class)]
final class PcFieldPlannerTest extends TestCase
{
    #[Test]
    public function namesMatchWhateverTheirCaseSpacesAndPunctuation(): void
    {
        self::assertSame('spiritualgifts', PcFieldPlanner::normalise('Spiritual Gifts:'));
        self::assertSame('spiritualgifts', PcFieldPlanner::normalise('spiritual-gifts'));
        self::assertSame('spiritualgifts', PcFieldPlanner::normalise('spiritual_gifts'));
        self::assertSame('caféhours', PcFieldPlanner::normalise('Café hours'));
    }

    #[Test]
    public function eachPlanningCenterFieldIsLinedUpWithItsJoomlaField(): void
    {
        $rows = PcFieldPlanner::plan(
            [
                self::pc(1, 'spiritual_gifts', 'Spiritual gifts', 'checkboxes'),
                self::pc(2, 'church_board_member', 'Board', 'boolean'),
                self::pc(3, 'notes', 'Notes', 'text'),
                self::pc(4, 'photo', 'Photo', 'file'),
                self::pc(5, 'shirt_size', 'Shirt size', 'select'),
                self::pc(6, 'medical', 'Allergies', 'string'),
            ],
            [
                self::field(20, 'Spiritual Gifts', 'gifts'),
                self::field(21, 'Something else', 'allergies'),
                self::field(30, 'Notes field', 'notes-field'),
                self::field(31, 'Board', 'board'),
            ],
            [3 => 30],
            ['church_board_member' => 'Church Board'],
        );

        self::assertSame([1, 2, 3, 5, 6], array_map(static fn(array $row): int => $row['definition']['id'], $rows), 'A file holds no member data.');
        self::assertSame(['text', 'radio', 'textarea', 'text', 'text'], array_column($rows, 'joomlaType'));
        self::assertSame([20, null, null, null, 21], array_column($rows, 'suggestion'));
        self::assertSame([null, null, 30, null, null], array_column($rows, 'mappedTo'));
        self::assertSame([null, 'Church Board', null, null, null], array_column($rows, 'reservedFor'));
    }

    #[Test]
    public function aJoomlaFieldIsSuggestedOnce(): void
    {
        $rows = PcFieldPlanner::plan(
            [self::pc(1, 'gifts', 'Gifts', 'string'), self::pc(2, 'gifts_2', 'Gifts', 'string')],
            [self::field(20, 'Gifts', 'gifts')],
            [],
            [],
        );

        self::assertSame([20, null], array_column($rows, 'suggestion'));
    }

    #[Test]
    public function aMappedJoomlaFieldIsNeverSuggested(): void
    {
        $rows = PcFieldPlanner::plan(
            [self::pc(1, 'notes', 'Notes', 'text'), self::pc(2, 'notes_again', 'Notes', 'text')],
            [self::field(30, 'Notes', 'notes')],
            [1 => 30],
            [],
        );

        self::assertSame([null, null], array_column($rows, 'suggestion'));
    }

    #[Test]
    public function onlyUnmappedJoomlaFieldsAreFree(): void
    {
        $free = PcFieldPlanner::freeFields([self::field(20, 'A', 'a'), self::field(30, 'B', 'b')], [3 => 30]);

        self::assertSame([20], array_column($free, 'id'));
    }

    /**
     * @return array{id: int, slug: string, name: string, data_type: string, tab: string}
     */
    private static function pc(int $id, string $slug, string $name, string $type): array
    {
        return ['id' => $id, 'slug' => $slug, 'name' => $name, 'data_type' => $type, 'tab' => 'Tab'];
    }

    /**
     * @return array{id: int, title: string, name: string, type: string}
     */
    private static function field(int $id, string $title, string $name): array
    {
        return ['id' => $id, 'title' => $title, 'name' => $name, 'type' => 'text'];
    }
}
