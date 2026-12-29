<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Admin\Helper;

use CWM\Component\Cwmconnect\Administrator\Helper\ReportbuildHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The reports export writes only allow-listed member columns, neutralises
 * spreadsheet formulas, and sorts only on known columns.
 */
#[CoversClass(ReportbuildHelper::class)]
final class ReportExportSafetyTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function cells(): array
    {
        return [
            'equals'      => ['=HYPERLINK("http://x","y")', '\'=HYPERLINK("http://x","y")'],
            'plus'        => ['+1+1', "'+1+1"],
            'at'          => ['@SUM(A1)', "'@SUM(A1)"],
            'minus text'  => ['-cmd', "'-cmd"],
            'tab'         => ["\t=1", "'\t'=1"],
            'cr'          => ["\r=1", "'\r'=1"],
            'semicolon'   => ['x;=1+1', "x;'=1+1"],
            'comma plus'  => ['a,+b', "a,'+b"],
            'newline mid' => ["line1\n=cmd", "line1\n'=cmd"],
            'newline lead' => ["\n=1", "'\n'=1"],
            'comma space' => ['a, @b', "a, '@b"],
            'neg string'  => ['-5', '-5'],
            'plain'       => ['Smith', 'Smith'],
            'int'         => [-5, '-5'],
            'float'       => [-86.78, '-86.78'],
            'numeric str' => ['-86.780000', '-86.780000'],
            'null'        => [null, ''],
            'bool'        => [true, '1'],
            'array'       => [['a' => 1], '{"a":1}'],
            'object'      => [(object) ['k' => 'v'], '{"k":"v"}'],
        ];
    }

    #[Test]
    #[DataProvider('cells')]
    public function csvCellNeutralisesFormulas(mixed $value, string $expected): void
    {
        self::assertSame($expected, ReportbuildHelper::csvCell($value));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function tricky(): array
    {
        return [
            'quoted after semicolon' => ['x;"=1+1;"'],
            'space and quote'        => ["x; '=1"],
            'quoted plus'            => ['a,"+b"'],
            'newline'                => ["line1\n=cmd"],
            'leading'                => ['=1'],
            'apostrophe name'        => ["O'Neil"],
        ];
    }

    #[Test]
    #[DataProvider('tricky')]
    public function writtenCsvHasNoFormulaFieldForAnyDelimiter(string $value): void
    {
        $stream = fopen('php://memory', 'w+');
        fputcsv($stream, [ReportbuildHelper::csvCell($value), ReportbuildHelper::csvCell('tail')], ',', '"', '');
        rewind($stream);
        $line = (string) stream_get_contents($stream);
        fclose($stream);

        foreach ([',', ';'] as $delimiter) {
            foreach (str_getcsv($line, $delimiter, '"', '') as $field) {
                $field = ltrim((string) $field, ' "');

                self::assertNotSame(1, preg_match('/^[=+\-@\t\r]/', $field), "{$delimiter}: {$field}");
            }
        }
    }

    #[Test]
    public function anApostropheInANameStaysReadable(): void
    {
        self::assertSame("O'Neil", ReportbuildHelper::csvCell("O'Neil"));
    }

    #[Test]
    public function csvRecordNeverCarriesSettings(): void
    {
        $item = (object) [
            'id'           => 7,
            'name'         => 'Pat',
            'image'        => 'photos/a.jpg',
            'con_position' => '1,2',
            'params'       => '{"pc_personal_access_token":"SECRET-TOKEN","access_code":"SECRET-CODE"}',
            'settings'     => '{"geocode_api_key":"SECRET-KEY"}',
            'kml_params'   => '{"pc_application_id":"SECRET-APP"}',
            'metadata'     => '{"x":"y"}',
            'attribs'      => '{"a":"b"}',
        ];

        $row  = ReportbuildHelper::csvRecord($item, 'Elder', 'https://example.test/');
        $text = json_encode($row, \JSON_THROW_ON_ERROR);

        self::assertCount(\count(ReportbuildHelper::CSV_COLUMNS), $row);
        self::assertStringNotContainsString('SECRET', $text);
        self::assertNotContains('params', ReportbuildHelper::CSV_COLUMNS);
        self::assertContains('Elder', $row);
        self::assertContains('https://example.test/photos/a.jpg', $row);
    }

    #[Test]
    public function cdataSplitsTheClosingMarker(): void
    {
        $xml = '<d><![CDATA[' . ReportbuildHelper::cdata('a]]>b') . ']]></d>';

        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($xml));
        self::assertSame('a]]>b', $doc->documentElement->textContent);
    }

    #[Test]
    public function sortColumnAcceptsOnlyTheAllowList(): void
    {
        self::assertSame('a.name', ReportbuildHelper::sortColumn('a.name'));
        self::assertSame('a.ordering', ReportbuildHelper::sortColumn('ordering'));
        self::assertSame('c.title', ReportbuildHelper::sortColumn('c.title'));
        self::assertSame('a.id', ReportbuildHelper::sortColumn('a.id; DROP TABLE x'));
        self::assertSame('a.id', ReportbuildHelper::sortColumn('u.password'));
        self::assertSame('a.id', ReportbuildHelper::sortColumn(''));
    }
}
