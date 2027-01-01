<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Service;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The printed directory's index of names, as HTML for mPDF to write.
 *
 * mPDF's own index puts each letter heading in a block of its own, so in the
 * index's columns a letter can end a column while its names start the next.
 * Here every name is a one-row table, which mPDF never splits across a column
 * or a page, and a letter heading shares its first name's table.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DirectoryIndex
{
    /**
     * Build the index.
     *
     * @param   array<int, array{t?: string, p?: list<int>}>  $references  mPDF's index entries: `t` is the
     *                                                                     name as HTML, `p` the pages it is on.
     * @param   callable(int): string                          $pageLabel   The number a page prints in its footer.
     * @param   bool                                            $letters     Whether each letter gets a heading.
     *
     * @return  string  The HTML, or '' when there are no entries.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function html(array $references, callable $pageLabel, bool $letters = true): string
    {
        $entries = [];

        foreach ($references as $reference) {
            $text = (string) ($reference['t'] ?? '');
            $name = html_entity_decode(strip_tags($text), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

            if (trim($name) === '') {
                continue;
            }

            $entries[] = ['html' => $text, 'name' => $name, 'pages' => (array) ($reference['p'] ?? [])];
        }

        if ($entries === []) {
            return '';
        }

        $collator = class_exists(\Collator::class) ? new \Collator('en_US') : null;

        usort($entries, static fn(array $a, array $b): int => $collator !== null
            ? (int) $collator->compare($a['name'], $b['name'])
            : strnatcasecmp($a['name'], $b['name']));

        $html    = '<div class="mpdf_index_main">';
        $current = null;

        foreach ($entries as $entry) {
            $letter = self::letter($entry['name']);
            $html  .= '<table class="idx">';

            if ($letters && $letter !== $current) {
                $html .= '<tr><td class="idx-letter">' . htmlspecialchars($letter, \ENT_QUOTES, 'UTF-8') . '</td></tr>';
            }

            $current = $letter;
            $pages   = self::pages($entry['pages'], $pageLabel);
            $html   .= '<tr><td class="idx-entry">' . $entry['html'] . ($pages !== '' ? "\u{00A0}\u{00A0}" . $pages : '') . '</td></tr></table>';
        }

        return $html . '</div>';
    }

    /**
     * The letter a name files under: its first letter without accents, in
     * capitals; '#' for anything that isn't a letter.
     *
     * @param   string  $name
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function letter(string $name): string
    {
        $first = mb_substr(trim($name), 0, 1);

        if (class_exists(\Normalizer::class)) {
            $first = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($first, \Normalizer::FORM_D));
        }

        $first = mb_strtoupper($first);

        return preg_match('/^\p{L}$/u', $first) === 1 ? $first : '#';
    }

    /**
     * A name's pages as the index prints them: in order, each once, and three
     * or more in a row as a range ("3, 7–9").
     *
     * @param   list<int>               $pages      The pages the name is on.
     * @param   callable(int): string   $pageLabel  The number a page prints in its footer.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function pages(array $pages, callable $pageLabel): string
    {
        $pages = array_values(array_unique(array_map('intval', $pages)));
        sort($pages);

        $runs = [];

        foreach ($pages as $page) {
            $last = \count($runs) - 1;

            if ($last >= 0 && $runs[$last][1] === $page - 1) {
                $runs[$last][1] = $page;
            } else {
                $runs[] = [$page, $page];
            }
        }

        $parts = [];

        foreach ($runs as [$from, $to]) {
            if ($to - $from >= 2) {
                $parts[] = $pageLabel($from) . "\u{2013}" . $pageLabel($to);
            } else {
                for ($page = $from; $page <= $to; $page++) {
                    $parts[] = $pageLabel($page);
                }
            }
        }

        return implode(', ', $parts);
    }
}
