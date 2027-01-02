<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Helper;

use Joomla\CMS\Component\ComponentHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Phase F: which fields on the admin Member edit form should render
 * read-only because they're owned by Planning Center.
 *
 * Pure helper — no DB, no Joomla state. Caller passes an `stdClass`
 * (or anything `\stdClass`-shaped) representing the loaded member row;
 * we return the local-column names to lock.
 *
 * **Local columns only.** Locking PC-mapped *custom* fields lives in the
 * model where the Joomla `#__fields` table is already in scope — see
 * {@see \CWM\Component\Cwmconnect\Administrator\Service\Pc\FieldMapRepositoryInterface::lockedJoomlaFieldNames()}.
 *
 * Lock policy:
 *  - Identity / contact / address / dates / gender → locked when
 *    `pc_person_id` is set (PC owns the data).
 *  - `funitid` (household) → locked when linked: the household comes from PC.
 *  - `pc_membership` → locked when linked: the membership is PC's. A member
 *    entered by hand has theirs typed in.
 *  - `image` → locked when `pc_person_id` is set (Phase E owns the avatar
 *    cache; a future photo override would bypass this lock through a
 *    different column).
 *  - Visibility (`published` / `display_in_directory`) → NOT locked: the
 *    full-directory sync doesn't drive visibility, so the admin stays free to
 *    hide an individual, and that hide survives re-sync.
 *
 * `alias`, `con_position`, `featured`, and Joomla metadata (`catid`,
 * `ordering`, `language`, ...) stay editable so admins keep control over
 * directory-local concerns.
 *
 * @since  2.0.0
 */
final class PcLockedFields
{
    /**
     * Always-locked local columns when the row is PC-linked.
     *
     * @var    list<string>
     * @since  2.0.0
     */
    private const BASE_LOCKED = [
        'name',
        'surname',
        'lname',
        'email_to',
        'telephone',
        'mobile',
        'address',
        'suburb',
        'state',
        'postcode',
        'country',
        'birthdate',
        'anniversary',
        'gender',
        'funitid',
        'image',
        'pc_membership',
    ];

    /**
     * The columns a Planning Center-linked member can't change themselves,
     * because the sync writes them. Their hide choices too, while the church
     * follows what each member shares in Church Center
     * ({@see self::sharingEnabled()}).
     *
     * @param   object|null  $item     The member row.
     * @param   bool|null    $sharing  Whether Church Center sharing is followed; null reads the options.
     *
     * @return  list<string>
     *
     * @since   2.0.0
     */
    public static function forItem(?object $item, ?bool $sharing = null): array
    {
        if ($item === null) {
            return [];
        }

        $pcPersonId = (int) ($item->pc_person_id ?? 0);

        if ($pcPersonId <= 0) {
            return [];
        }

        // Visibility (published / display_in_directory) is deliberately NOT
        // locked: under the full-directory policy the sync no longer drives a
        // member's visibility, so an admin must stay free to hide an
        // individual — and that manual hide now survives re-sync (see
        // DatabaseMemberRepository::update()).
        return ($sharing ?? self::sharingEnabled()) ? [...self::BASE_LOCKED, 'hidden_fields'] : self::BASE_LOCKED;
    }

    /**
     * Whether members' hide choices follow what they share in Church Center:
     * Planning Center is on and the church chose to follow it.
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function sharingEnabled(): bool
    {
        try {
            $params = ComponentHelper::getParams('com_cwmconnect');

            return (bool) $params->get('pc_enabled', 0) && (bool) $params->get('pc_directory_sharing', 0);
        } catch (\Throwable) {
            return false;
        }
    }
}
