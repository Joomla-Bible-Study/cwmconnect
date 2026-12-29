<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseCustomFieldWriter;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Synced Planning Center values are made safe for their field type before they
 * are stored: textarea and editor values get the safe-HTML filter, a `url`
 * field keeps only safe schemes, other types keep their text exactly, and a
 * stored value that is not clean is rewritten.
 *
 * The test double of the filter only imitates the safe-HTML default; the real
 * rules are checked by build/e2e/profile_fields_e2e.py.
 */
#[CoversClass(DatabaseCustomFieldWriter::class)]
final class DatabaseCustomFieldWriterTest extends TestCase
{
    #[Test]
    public function aScriptElementIsRemovedBeforeTheValueIsStored(): void
    {
        $db = $this->db([]);

        new DatabaseCustomFieldWriter($db)->writeValues(7, [5 => ['<p>Hi</p><script>alert(1)</script>']]);

        self::assertSame(['<p>Hi</p>'], $db->inserted);
    }

    #[Test]
    public function anEventAttributeIsRemovedBeforeTheValueIsStored(): void
    {
        $db = $this->db([]);

        new DatabaseCustomFieldWriter($db)->writeValues(7, [5 => ['<img src=x onerror=alert(1)>']]);

        self::assertCount(1, $db->inserted);
        self::assertStringContainsString('<img src=x', $db->inserted[0]);
        self::assertStringNotContainsString('onerror', $db->inserted[0]);
    }

    #[Test]
    public function plainTextWithAmpersandsAndLineBreaksIsStoredAsItIs(): void
    {
        $db    = $this->db([]);
        $value = "Tom & Jerry\nsecond line";

        new DatabaseCustomFieldWriter($db)->writeValues(7, [5 => [$value]]);

        self::assertSame([$value], $db->inserted);
    }

    #[Test]
    public function aStoredValueThatDiffersOnceFilteredIsRewritten(): void
    {
        $db = $this->db([(object) ['field_id' => 5, 'value' => 'Hi<script>alert(1)</script>']]);

        $written = new DatabaseCustomFieldWriter($db)->writeValues(7, [5 => ['Hi<script>alert(1)</script>']]);

        self::assertSame(1, $written);
        self::assertSame(['Hi'], $db->inserted);
    }

    #[Test]
    public function anAlreadyCleanStoredValueIsLeftAlone(): void
    {
        $db = $this->db([(object) ['field_id' => 5, 'value' => '<p>Hi</p>']]);

        $written = new DatabaseCustomFieldWriter($db)->writeValues(7, [5 => ['<p>Hi</p>']]);

        self::assertSame(0, $written);
        self::assertSame([], $db->inserted);
        self::assertSame(0, $db->executed);
    }

    #[Test]
    public function aTextFieldKeepsALessThanSign(): void
    {
        $db = $this->db([], 'text');

        new DatabaseCustomFieldWriter($db)->writeValues(7, [5 => ['a < b and c > d']]);

        self::assertSame(['a < b and c > d'], $db->inserted);
    }

    #[Test]
    public function aTextFieldIsNotRunThroughTheHtmlFilter(): void
    {
        $db = $this->db([], 'text');

        new DatabaseCustomFieldWriter($db)->writeValues(7, [5 => ['x<script>y</script>']]);

        // Core escapes a text field when it shows it.
        self::assertSame(['x<script>y</script>'], $db->inserted);
    }

    #[Test]
    public function anEditorFieldIsFiltered(): void
    {
        $db = $this->db([], 'editor');

        new DatabaseCustomFieldWriter($db)->writeValues(7, [5 => ['<p>Hi</p><script>alert(1)</script>']]);

        self::assertSame(['<p>Hi</p>'], $db->inserted);
    }

    #[Test]
    public function aTypeNotKnownToEscapeIsFiltered(): void
    {
        $db = $this->db([], 'someplugin');

        new DatabaseCustomFieldWriter($db)->writeValues(7, [5 => ['Hi<script>alert(1)</script>']]);

        self::assertSame(['Hi'], $db->inserted);
    }

    #[Test]
    public function aSubformIsNeverWritten(): void
    {
        $db = $this->db([], 'subform');

        $written = new DatabaseCustomFieldWriter($db)->writeValues(7, [5 => ['{"row0":{"field1":"\\u003cscript\\u003e"}}']]);

        self::assertSame(0, $written);
        self::assertSame([], $db->inserted);
        self::assertSame(0, $db->executed);
    }

    /**
     * @return  iterable<string, array{string, string}>
     */
    public static function urls(): iterable
    {
        yield 'https'               => ['https://example.org/a?b=1#c', 'https://example.org/a?b=1#c'];
        yield 'http upper case'     => ['HTTP://example.org', 'HTTP://example.org'];
        yield 'mailto'              => ['mailto:ann@example.org', 'mailto:ann@example.org'];
        yield 'tel'                 => ['tel:+15551234567', 'tel:+15551234567'];
        yield 'relative path'       => ['/members/ann', '/members/ann'];
        yield 'protocol relative'   => ['//example.org/x', '//example.org/x'];
        yield 'colon after a slash' => ['/a:b', '/a:b'];
        yield 'javascript'          => ['javascript:alert(1)', ''];
        yield 'javascript mixed'    => ['JaVaScRiPt:alert(1)', ''];
        yield 'javascript with tab' => ["java	script:alert(1)", ''];
        yield 'leading space'       => [' javascript:alert(1)', ''];
        yield 'data'                => ['data:text/html,<script>alert(1)</script>', ''];
        yield 'vbscript'            => ['vbscript:msgbox(1)', ''];
    }

    #[Test]
    #[DataProvider('urls')]
    public function aUrlFieldKeepsOnlySafeSchemes(string $value, string $expected): void
    {
        $db = $this->db([], 'url');

        new DatabaseCustomFieldWriter($db)->writeValues(7, [5 => [$value]]);

        self::assertSame([$expected], $db->inserted);
    }

    /**
     * @param   list<object>  $stored  Rows already in #__fields_values.
     * @param   string        $type    Field 5's type.
     */
    private function db(array $stored, string $type = 'textarea'): object
    {
        return new class ($stored, $type) implements DatabaseInterface {
            /** @var list<string> */
            public array $inserted = [];

            public int $executed = 0;

            /** @var list<list<object>> */
            private array $reads;

            /** @param list<object> $stored */
            public function __construct(array $stored, string $type)
            {
                $this->reads = [[(object) ['id' => 5, 'type' => $type, 'fieldparams' => '{}']], $stored];
            }

            public function createQuery(): QueryInterface
            {
                return new class implements QueryInterface {
                    public function select(string|array $columns): static
                    {
                        return $this;
                    }

                    public function from(string $table): static
                    {
                        return $this;
                    }

                    public function where(string|array $conditions, string $glue = 'AND'): static
                    {
                        return $this;
                    }

                    public function whereIn(string $keyName, array $keyValues, ParameterType $dataType = ParameterType::INTEGER): static
                    {
                        return $this;
                    }

                    public function update(string $table): static
                    {
                        return $this;
                    }

                    public function set(string|array $conditions, string $glue = ','): static
                    {
                        return $this;
                    }

                    public function bind(string|array $key, mixed &$value, ParameterType $dataType = ParameterType::STRING, int $length = 0): static
                    {
                        return $this;
                    }

                    public function delete(string $table): static
                    {
                        return $this;
                    }
                };
            }

            public function setQuery(QueryInterface $query, int $offset = 0, int $limit = 0): static
            {
                return $this;
            }

            public function loadResult(): mixed
            {
                return null;
            }

            public function loadObject(): ?object
            {
                return null;
            }

            public function loadObjectList(): array
            {
                return array_shift($this->reads) ?? [];
            }

            public function loadColumn(int $offset = 0): array
            {
                return [];
            }

            public function insertObject(string $table, object &$object, ?string $key = null): bool
            {
                $this->inserted[] = $object->value;

                return true;
            }

            public function getAffectedRows(): int
            {
                return 0;
            }

            public function execute(): bool
            {
                ++$this->executed;

                return true;
            }

            public function quoteName(string|array $name, string|array|null $as = null): string|array
            {
                return $name;
            }

            public function quote(string $text, bool $escape = true): string
            {
                return $text;
            }

            public function getNullDate(): string
            {
                return '';
            }

            public function getPrefix(): string
            {
                return '';
            }
        };
    }
}
