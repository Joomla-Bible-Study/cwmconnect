<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Splits a page of the directory into its households, for headings.
 *
 * The members model sorts households first, by name, and then everyone in no
 * household, so a household's members arrive together. A household that runs
 * on to the next page gets its heading again there.
 *
 * @since  __DEPLOY_VERSION__
 */
final class HouseholdGroups
{
    /**
     * Consecutive members of the same household, in the order given.
     *
     * A member counts as in a household when their row names one that exists,
     * that is when `household_id` is set. Everyone else is grouped under id 0.
     *
     * @param   iterable<object>  $members  Rows with `household_id` and `household_name`.
     *
     * @return  list<array{id: int, name: string, members: list<object>}>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function group(iterable $members): array
    {
        $groups = [];
        $last   = null;

        foreach ($members as $member) {
            $id = (int) ($member->household_id ?? 0);

            if ($last === null || $groups[$last]['id'] !== $id) {
                $groups[] = ['id' => $id, 'name' => $id > 0 ? trim((string) ($member->household_name ?? '')) : '', 'members' => []];
                $last     = array_key_last($groups);
            }

            $groups[$last]['members'][] = $member;
        }

        return $groups;
    }
}
