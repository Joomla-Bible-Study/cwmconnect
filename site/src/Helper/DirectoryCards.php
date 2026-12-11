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
 * Turns the directory's members into its cards: one card per household, then
 * one card per person in no household.
 *
 * A household card names the adults listed in it, the head of the household
 * first, and opens the household page. The rows come from the members list
 * after its privacy rules ran, so a card names only the people the viewer may
 * see, and lists the photos of only those whose photo the viewer may see: a
 * household with no family photo shows those instead. Children are never on
 * that list.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DirectoryCards
{
    /**
     * The most adults' photos a household card shows in place of a family photo.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    public const MOSAIC = 4;

    /**
     * The cards, households in the order given, then the people in no household.
     *
     * A household card's `photos` are up to {@see self::MOSAIC} of its adults
     * who have a photo, in the order they are named, as member id => name.
     *
     * @param   iterable<object>  $members  Rows sorted households first, with `household_id`,
     *                                      `household_name`, `household_image` and
     *                                      `household_primary_contact_id`.
     *
     * @return  list<array{type: 'household', id: int, name: string, image: string, names: list<string>, photos: array<int, string>}|array{type: 'member', member: object}>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function build(iterable $members): array
    {
        $households = [];
        $people     = [];

        foreach (HouseholdGroups::group($members) as $group) {
            if ($group['id'] === 0) {
                foreach ($group['members'] as $member) {
                    $people[] = ['type' => 'member', 'member' => $member];
                }

                continue;
            }

            $first   = $group['members'][0];
            $primary = (int) ($first->household_primary_contact_id ?? 0);
            $adults  = HouseholdOrder::sort($group['members'], $primary > 0 ? $primary : null);

            $photos = [];

            foreach ($adults as $adult) {
                if (\count($photos) < self::MOSAIC && trim((string) ($adult->image ?? '')) !== '' && (int) ($adult->id ?? 0) > 0) {
                    $photos[(int) $adult->id] = self::name($adult);
                }
            }

            $households[] = [
                'type'   => 'household',
                'id'     => $group['id'],
                'name'   => $group['name'],
                'image'  => trim((string) ($first->household_image ?? '')),
                'names'  => array_values(array_filter(array_map(self::name(...), $adults), static fn(string $name): bool => $name !== '')),
                'photos' => $photos,
            ];
        }

        return [...$households, ...$people];
    }

    /**
     * The name a card shows for a member.
     *
     * @param   object  $member  A directory row.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function name(object $member): string
    {
        return trim((string) (($member->name ?? '') ?: ($member->lname ?? '')));
    }
}
