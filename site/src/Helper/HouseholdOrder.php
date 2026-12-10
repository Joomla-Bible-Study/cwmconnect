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
 * The order a household's people are shown in: the head of the household,
 * then the other adults, then the children.
 *
 * The head is Planning Center's primary contact for the household, when they
 * are an adult among the people shown. Without one, the oldest adult leads.
 * Nothing says who is a spouse, so the other adults simply follow oldest
 * first, and so do the children. Anyone with no birthdate comes after those
 * with one, by name.
 *
 * @since  __DEPLOY_VERSION__
 */
final class HouseholdOrder
{
    /**
     * Sort a household's people.
     *
     * @param   list<object>  $members           Rows with `pc_person_id`, `is_child`, `birthdate` and `name`.
     * @param   int|null      $primaryContactId  The household's Planning Center primary contact, if any.
     *
     * @return  list<object>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function sort(array $members, ?int $primaryContactId): array
    {
        usort($members, static function (object $a, object $b) use ($primaryContactId): int {
            return [self::rank($a, $primaryContactId), self::birthKey($a), (string) ($a->name ?? '')]
                <=> [self::rank($b, $primaryContactId), self::birthKey($b), (string) ($b->name ?? '')];
        });

        return $members;
    }

    /**
     * 0 for the head, 1 for another adult, 2 for a child.
     *
     * @param   object    $member            A household member.
     * @param   int|null  $primaryContactId  The household's primary contact.
     *
     * @return  int
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function rank(object $member, ?int $primaryContactId): int
    {
        if ((int) ($member->is_child ?? 0) === 1) {
            return 2;
        }

        return $primaryContactId !== null && $primaryContactId > 0 && (int) ($member->pc_person_id ?? 0) === $primaryContactId ? 0 : 1;
    }

    /**
     * A key that puts earlier birthdates first and missing ones last.
     *
     * @param   object  $member  A household member.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function birthKey(object $member): string
    {
        $date = substr(trim((string) ($member->birthdate ?? '')), 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && $date !== '0000-00-00' ? $date : '9999-99-99';
    }
}
