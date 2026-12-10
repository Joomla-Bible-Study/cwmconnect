<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\PcFieldTypes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The Joomla field the picker makes for each Planning Center type always shows
 * what the sync writes: dates and choices as text, so no time zone shifts a
 * date and no choice added later disappears, and yes/no as a radio holding
 * Planning Center's own "true" and "false".
 */
#[CoversClass(PcFieldTypes::class)]
final class PcFieldTypesTest extends TestCase
{
    /**
     * @return array<string, array{string, string|null}>
     */
    public static function types(): array
    {
        return [
            'a single line'     => ['string', 'text'],
            'a number'          => ['number', 'text'],
            'a date'            => ['date', 'text'],
            'a single choice'   => ['select', 'text'],
            'several choices'   => ['checkboxes', 'text'],
            'a paragraph'       => ['text', 'textarea'],
            'yes or no'         => ['boolean', 'radio'],
            'a header'          => ['header', null],
            'a file'            => ['file', null],
            'a type not known'  => ['signature', 'text'],
        ];
    }

    #[Test]
    #[DataProvider('types')]
    public function eachPlanningCenterTypeGetsAFieldThatShowsItsValues(string $pcType, ?string $joomlaType): void
    {
        self::assertSame($joomlaType, PcFieldTypes::joomlaType($pcType));
    }

    #[Test]
    public function aYesNoFieldHoldsPlanningCentersOwnValues(): void
    {
        $data = PcFieldTypes::fieldData(['id' => 7, 'slug' => 'church_board_member', 'name' => 'Church board member', 'data_type' => 'boolean', 'tab' => 'Leadership'], 3);

        self::assertSame('radio', $data['type']);
        self::assertSame(
            ['options' => ['options0' => ['name' => 'JYES', 'value' => 'true'], 'options1' => ['name' => 'JNO', 'value' => 'false']]],
            $data['fieldparams'],
        );
    }

    #[Test]
    public function theFieldIsTheComponentsAndSeenByTheGivenLevel(): void
    {
        $data = PcFieldTypes::fieldData(['id' => 7, 'slug' => 'church_board_member', 'name' => ' Church board member ', 'data_type' => 'string', 'tab' => ''], 3);

        self::assertSame('com_cwmconnect.member', $data['context']);
        self::assertSame(3, $data['access']);
        self::assertSame(1, $data['state']);
        self::assertSame('*', $data['language']);
        self::assertSame('Church board member', $data['title']);
        self::assertSame('Church board member', $data['label']);
        self::assertSame('pc-church-board-member', $data['name']);
        self::assertSame([], $data['fieldparams']);
    }

    #[Test]
    public function aFieldWithNoNameIsTitledBySlug(): void
    {
        self::assertSame('allergies', PcFieldTypes::fieldData(['id' => 8, 'slug' => 'allergies', 'name' => '', 'data_type' => 'string', 'tab' => ''], 2)['title']);
    }

    #[Test]
    public function aFieldWithNoSlugIsNamedById(): void
    {
        self::assertSame('pc-4512', PcFieldTypes::fieldName(['id' => 4512, 'slug' => '']));
    }

    #[Test]
    public function aHeaderGetsNoField(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        PcFieldTypes::fieldData(['id' => 9, 'slug' => 'section', 'name' => 'Section', 'data_type' => 'header', 'tab' => ''], 2);
    }
}
