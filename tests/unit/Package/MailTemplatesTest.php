<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Package;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The component's mail templates. Core sends a template only if its row is in
 * `#__mail_templates`, lists it under System > Mail Templates only if its
 * `_TITLE` and `_DESC` strings exist, and leaves any `{TAG}` its row doesn't
 * declare as it is, braces and all.
 */
#[CoversNothing]
final class MailTemplatesTest extends TestCase
{
    /**
     * Every template the install SQL creates.
     *
     * @return iterable<string, array{string, string, string, list<string>}>
     */
    public static function templates(): iterable
    {
        foreach (self::rows(self::read('admin/sql/install.mysql.utf8.sql')) as $id => $row) {
            yield $id => [$id, $row['subject'], $row['body'], $row['tags']];
        }
    }

    /**
     * @param  list<string>  $tags
     */
    #[Test]
    #[DataProvider('templates')]
    public function aSiteThatUpdatesGetsItToo(string $id, string $subject, string $body, array $tags): void
    {
        $updates = [];

        foreach (glob(self::root() . '/admin/sql/updates/mysql/*.sql') ?: [] as $file) {
            $updates += self::rows((string) file_get_contents($file));
        }

        self::assertArrayHasKey($id, $updates, 'No update file creates ' . $id . '.');
        self::assertSame(['subject' => $subject, 'body' => $body, 'tags' => $tags], $updates[$id], $id . ' differs between install and update.');
    }

    /**
     * @param  list<string>  $tags
     */
    #[Test]
    #[DataProvider('templates')]
    public function itsWordsAreThereAndUseOnlyItsTags(string $id, string $subject, string $body, array $tags): void
    {
        $strings = parse_ini_file(self::root() . '/admin/language/en-GB/com_cwmconnect.ini') ?: [];
        $listing = 'COM_CWMCONNECT_MAIL_' . strtoupper(str_replace('.', '_', substr($id, \strlen('com_cwmconnect.'))));

        foreach ([$subject, $body, $listing . '_TITLE', $listing . '_DESC'] as $key) {
            self::assertArrayHasKey($key, $strings, $key . ' is missing from the administrator language file.');
        }

        preg_match_all('/\{([A-Z_]+)\}/', $strings[$subject] . $strings[$body], $used);

        self::assertSame([], array_values(array_diff(array_map('strtolower', $used[1]), $tags, ['sitename'])), $id . ' uses a tag its row does not declare.');
    }

    #[Test]
    public function uninstallingTakesThemAway(): void
    {
        self::assertStringContainsString(
            "DELETE FROM `#__mail_templates` WHERE `extension` = 'com_cwmconnect';",
            self::read('admin/sql/uninstall.mysql.utf8.sql'),
        );
    }

    /**
     * The `#__mail_templates` rows an SQL file inserts, by template id.
     *
     * @return array<string, array{subject: string, body: string, tags: list<string>}>
     */
    private static function rows(string $sql): array
    {
        preg_match_all(
            "/\\('(com_cwmconnect\\.[a-z_.]+)', 'com_cwmconnect', '', '([A-Z_]+)', '([A-Z_]+)', '', '', '(\\{[^']*\\})'\\)/",
            $sql,
            $matches,
            PREG_SET_ORDER,
        );

        $rows = [];

        foreach ($matches as [, $id, $subject, $body, $params]) {
            $rows[$id] = [
                'subject' => $subject,
                'body'    => $body,
                'tags'    => json_decode($params, true, 512, JSON_THROW_ON_ERROR)['tags'],
            ];
        }

        return $rows;
    }

    private static function read(string $path): string
    {
        return (string) file_get_contents(self::root() . '/' . $path);
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 3);
    }
}
