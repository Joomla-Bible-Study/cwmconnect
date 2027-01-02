<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Visibility\MemberVisibility;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * What a member shares in Planning Center's Church Center directory, as the
 * directory's own hide choices ({@see MemberVisibility::DETAILS}).
 *
 * Planning Center gives each person a set of switches
 * (`directory_shared_info`): `shown_in_directory`, and one `shares_…` switch
 * per detail. A detail not plainly shared is hidden; a person not shown in
 * the directory, or with no switches at all, is listed by name only.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DirectorySharing
{
    /**
     * Each Church Center switch, and the hide choices it lifts when on.
     *
     * @var    array<string, list<string>>
     * @since  __DEPLOY_VERSION__
     */
    public const SWITCHES = [
        'shares_emails'        => ['email'],
        'shares_phone_numbers' => ['phone', 'mobile'],
        'shares_addresses'     => ['address'],
        'shares_birthday'      => ['birthdate'],
        'shares_anniversary'   => ['anniversary'],
        'shares_avatar'        => ['photo'],
    ];

    /**
     * The hide choices for what a member shares.
     *
     * `extras` (the member's custom fields) has no Church Center switch, so a
     * listed member keeps their own choice for it; a member listed by name
     * only has it hidden too.
     *
     * @param   mixed         $shared  The `directory_shared_info` object, or null when Planning Center sent none.
     * @param   list<string>  $own     The member's own choices.
     *
     * @return  list<string>  Hide keys, in {@see MemberVisibility::DETAILS} order.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function hiddenKeys(mixed $shared, array $own = []): array
    {
        if (!\is_array($shared) || ($shared['shown_in_directory'] ?? false) !== true) {
            return array_keys(MemberVisibility::DETAILS);
        }

        $hidden = \in_array('extras', $own, true) ? ['extras'] : [];

        foreach (self::SWITCHES as $switch => $keys) {
            if (($shared[$switch] ?? false) !== true) {
                array_push($hidden, ...$keys);
            }
        }

        return MemberVisibility::parse($hidden);
    }
}
