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
 * mPDF for the printed directory: the same, but its index of names is the
 * directory's own ({@see DirectoryIndex}), whose letter headings never end a
 * column alone.
 *
 * mPDF's autoloader has to be loaded before this class is first used.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DirectoryMpdf extends \Mpdf\Mpdf
{
    /**
     * Write the index where the `<indexinsert>` tag is, from the entries the
     * `<indexentry>` tags gathered, numbered as the page footers are.
     *
     * The collation arguments are mPDF's; the directory sorts names itself.
     *
     * @param   mixed  $usedivletters         Whether each letter gets a heading.
     * @param   mixed  $useLinking            Unused: the printed index has no links.
     * @param   mixed  $indexCollationLocale  Unused.
     * @param   mixed  $indexCollationGroup   Unused.
     *
     * @return  mixed  False when there is nothing to index.
     *
     * @since   __DEPLOY_VERSION__
     */
    #[\Override]
    public function InsertIndex($usedivletters = 1, $useLinking = false, $indexCollationLocale = '', $indexCollationGroup = '')
    {
        $html = DirectoryIndex::html((array) $this->Reference, fn(int $page): string => (string) $this->docPageNum($page), (bool) $usedivletters);

        if ($html === '') {
            return false;
        }

        // As mPDF's own index does: keep fixed-position blocks, and let the columns balance after it.
        $saved = $this->fixedPosBlockSave;
        $this->WriteHTML($html);
        $this->fixedPosBlockSave = $saved;

        $this->breakpoints[$this->CurrCol][] = $this->y;

        return null;
    }
}
