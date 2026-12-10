<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\Client;
use Joomla\CMS\Http\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The picker lists Planning Center's fields through listFieldDefinitions(): each
 * field with its tab's name, taken from the tabs Planning Center includes, and
 * every page Planning Center links to.
 */
#[CoversClass(Client::class)]
final class ClientFieldDefinitionsTest extends TestCase
{
    #[Test]
    public function everyFieldOnEveryPageComesWithItsTab(): void
    {
        $http = $this->pages([
            [
                'data' => [
                    self::definition('11', 'spiritual_gifts', 'Spiritual gifts', 'checkboxes', '5'),
                    self::definition('12', '', 'Notes', 'text', null),
                ],
                'included' => [['type' => 'Tab', 'id' => '5', 'attributes' => ['name' => 'Ministry']]],
                'links'    => ['next' => 'https://api.planningcenteronline.com/people/v2/field_definitions?include=tab&offset=100&per_page=100'],
            ],
            [
                'data'     => [self::definition('13', 'board', 'Board', 'boolean', '6')],
                'included' => [['type' => 'Tab', 'id' => '6', 'attributes' => ['name' => 'Leadership']]],
                'links'    => [],
            ],
        ]);

        $rows = new Client($http, 'token')->listFieldDefinitions();

        self::assertSame([
            ['id' => 11, 'slug' => 'spiritual_gifts', 'name' => 'Spiritual gifts', 'data_type' => 'checkboxes', 'tab' => 'Ministry'],
            ['id' => 12, 'slug' => '', 'name' => 'Notes', 'data_type' => 'text', 'tab' => ''],
            ['id' => 13, 'slug' => 'board', 'name' => 'Board', 'data_type' => 'boolean', 'tab' => 'Leadership'],
        ], $rows);
        self::assertCount(2, $http->urls);
        self::assertStringContainsString('/people/v2/field_definitions?', $http->urls[0]);
        self::assertStringContainsString('include=tab', $http->urls[0]);
        self::assertStringContainsString('offset=100', $http->urls[1]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function definition(string $id, string $slug, string $name, string $type, ?string $tab): array
    {
        return [
            'type'          => 'FieldDefinition',
            'id'            => $id,
            'attributes'    => ['slug' => $slug, 'name' => $name, 'data_type' => $type],
            'relationships' => ['tab' => ['data' => $tab === null ? null : ['type' => 'Tab', 'id' => $tab]]],
        ];
    }

    /**
     * An Http that answers each request with the next page, and keeps the URLs asked for.
     *
     * @param   list<array<string, mixed>>  $pages
     */
    private function pages(array $pages): Http
    {
        return new class ($pages) extends Http {
            /** @var list<string> */
            public array $urls = [];

            /** @param list<array<string, mixed>> $pages */
            public function __construct(private array $pages) {}

            public function get(string $url, array $headers = [], ?int $timeout = null): object
            {
                $this->urls[] = $url;
                $body         = json_encode(array_shift($this->pages), JSON_THROW_ON_ERROR);

                return new class ($body) {
                    public readonly int $code;

                    public function __construct(public readonly string $body)
                    {
                        $this->code = 200;
                    }
                };
            }
        };
    }
}
