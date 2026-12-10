<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Pc;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The Joomla custom field the picker makes for a Planning Center field.
 *
 * Each Planning Center type gets a field that always shows what the sync
 * writes into it:
 * - Dates are text. Joomla's calendar field converts through the viewer's
 *   time zone, so a Planning Center date would show as the day before on any
 *   site west of UTC.
 * - Single and multiple choices are text. A list or checkboxes field shows
 *   only the options it was made with, so a choice added in Planning Center
 *   later would not show. The sync joins several choices into one value:
 *   "Choir, Ushers".
 * - Yes/no is a radio holding Planning Center's own "true" and "false".
 *
 * Headers and files hold no member data, so they are left out. A type this
 * class doesn't know becomes text.
 *
 * @since  __DEPLOY_VERSION__
 */
final class PcFieldTypes
{
    /**
     * The context the component's custom fields live in.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public const string CONTEXT = 'com_cwmconnect.member';

    /**
     * The Joomla field type for each Planning Center data type.
     *
     * @var    array<string, string>
     * @since  __DEPLOY_VERSION__
     */
    private const array JOOMLA_TYPES = [
        'string'     => 'text',
        'number'     => 'text',
        'date'       => 'text',
        'select'     => 'text',
        'checkboxes' => 'text',
        'text'       => 'textarea',
        'boolean'    => 'radio',
    ];

    /**
     * Planning Center data types that hold no member data.
     *
     * @var    list<string>
     * @since  __DEPLOY_VERSION__
     */
    private const array LEFT_OUT = ['header', 'file'];

    /**
     * A yes/no radio's options. The values are what Planning Center stores, and
     * the radio shows each option's name through the site's language.
     *
     * @var    array<string, array<string, array<string, string>>>
     * @since  __DEPLOY_VERSION__
     */
    private const array YES_NO = [
        'options' => [
            'options0' => ['name' => 'JYES', 'value' => 'true'],
            'options1' => ['name' => 'JNO', 'value' => 'false'],
        ],
    ];

    /**
     * The Joomla field type for a Planning Center data type, or null for one
     * that holds no member data.
     *
     * @param   string  $pcType  Planning Center's `data_type`.
     *
     * @return  string|null
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function joomlaType(string $pcType): ?string
    {
        if (\in_array($pcType, self::LEFT_OUT, true)) {
            return null;
        }

        return self::JOOMLA_TYPES[$pcType] ?? 'text';
    }

    /**
     * What com_fields' Field model saves to make the Joomla field for a
     * Planning Center field.
     *
     * @param   array{id: int, slug: string, name: string, data_type: string, tab: string}  $definition  The Planning Center field.
     * @param   int                                                                         $access      The view level that sees the field.
     *
     * @return  array<string, mixed>
     *
     * @throws  \InvalidArgumentException  For a Planning Center type that holds no member data.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function fieldData(array $definition, int $access): array
    {
        $type = self::joomlaType($definition['data_type'])
            ?? throw new \InvalidArgumentException('Planning Center ' . $definition['data_type'] . ' fields hold no member data.');
        $title = trim($definition['name']) !== '' ? trim($definition['name']) : $definition['slug'];

        return [
            'id'               => 0,
            'context'          => self::CONTEXT,
            'group_id'         => 0,
            'assigned_cat_ids' => [],
            'title'            => $title,
            'label'            => $title,
            'name'             => self::fieldName($definition),
            'type'             => $type,
            'description'      => '',
            'note'             => '',
            'state'            => 1,
            'required'         => 0,
            'default_value'    => '',
            'access'           => $access,
            'language'         => '*',
            'params'           => [],
            'fieldparams'      => $type === 'radio' ? self::YES_NO : [],
        ];
    }

    /**
     * The new field's name: `pc-` and the Planning Center slug, or its id when
     * it has no slug. It says where the field came from, and a site's own
     * fields are unlikely to be named that way.
     *
     * @param   array{id: int, slug: string}  $definition  The Planning Center field.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function fieldName(array $definition): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($definition['slug'])), '-');

        return 'pc-' . ($slug !== '' ? $slug : (string) $definition['id']);
    }
}
