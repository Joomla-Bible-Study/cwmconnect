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
 * Lines up Planning Center's fields with the component's Joomla fields for
 * the picker. For each Planning Center field it gives what the field is
 * mapped to and, for one that isn't mapped, the Joomla field with the same
 * name, if there is one.
 *
 * Names match when they are equal once case, spaces and punctuation are set
 * aside: "Spiritual gifts" matches "Spiritual Gifts:" and the field named
 * "spiritual-gifts". Nothing looser, so a suggestion never surprises anyone.
 *
 * @since  __DEPLOY_VERSION__
 */
final class PcFieldPlanner
{
    /**
     * One row per Planning Center field that holds member data, in Planning
     * Center's order.
     *
     * A field the component's Options already use (the board, positions,
     * ministry teams and leaders) gets no suggestion, so nobody maps it by
     * accident. A Joomla field is suggested for one Planning Center field at
     * most.
     *
     * @param   list<array{id: int, slug: string, name: string, data_type: string, tab: string}>  $definitions  Planning Center's fields.
     * @param   list<array{id: int, title: string, name: string, type: string}>                   $fields       The component's Joomla fields that aren't trashed.
     * @param   array<int, int>                                                                   $mapped       Joomla field id by Planning Center field id, for each mapping.
     * @param   array<string, string>                                                             $reserved     What the Options use a Planning Center field for, by its slug.
     *
     * @return  list<array{definition: array{id: int, slug: string, name: string, data_type: string, tab: string}, joomlaType: string, mappedTo: int|null, suggestion: int|null, reservedFor: string|null}>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function plan(array $definitions, array $fields, array $mapped, array $reserved): array
    {
        $taken = array_fill_keys(array_values($mapped), true);
        $rows  = [];

        foreach ($definitions as $definition) {
            $joomlaType = PcFieldTypes::joomlaType($definition['data_type']);

            if ($joomlaType === null) {
                continue;
            }

            $mappedTo    = $mapped[$definition['id']] ?? null;
            $reservedFor = $definition['slug'] !== '' ? ($reserved[$definition['slug']] ?? null) : null;
            $suggestion  = null;

            if ($mappedTo === null && $reservedFor === null) {
                $suggestion = self::match($definition, $fields, $taken);

                if ($suggestion !== null) {
                    $taken[$suggestion] = true;
                }
            }

            $rows[] = [
                'definition'  => $definition,
                'joomlaType'  => $joomlaType,
                'mappedTo'    => $mappedTo,
                'suggestion'  => $suggestion,
                'reservedFor' => $reservedFor,
            ];
        }

        return $rows;
    }

    /**
     * The Joomla fields that aren't mapped to any Planning Center field.
     *
     * @param   list<array{id: int, title: string, name: string, type: string}>  $fields  The component's Joomla fields that aren't trashed.
     * @param   array<int, int>                                                  $mapped  Joomla field id by Planning Center field id.
     *
     * @return  list<array{id: int, title: string, name: string, type: string}>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function freeFields(array $fields, array $mapped): array
    {
        $taken = array_fill_keys(array_values($mapped), true);

        return array_values(array_filter($fields, static fn(array $field): bool => !isset($taken[$field['id']])));
    }

    /**
     * A name with case, spaces and punctuation set aside.
     *
     * @param   string  $name  A field's name, title or slug.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function normalise(string $name): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($name));
    }

    /**
     * The first free Joomla field whose title or name matches the Planning
     * Center field's name or slug.
     *
     * @param   array{id: int, slug: string, name: string, data_type: string, tab: string}  $definition  The Planning Center field.
     * @param   list<array{id: int, title: string, name: string, type: string}>             $fields      The Joomla fields.
     * @param   array<int, true>                                                            $taken       Joomla fields already mapped or suggested.
     *
     * @return  int|null
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function match(array $definition, array $fields, array $taken): ?int
    {
        $wanted = array_filter([self::normalise($definition['name']), self::normalise($definition['slug'])], static fn(string $key): bool => $key !== '');

        foreach ($fields as $field) {
            if (isset($taken[$field['id']])) {
                continue;
            }

            if (array_intersect($wanted, [self::normalise($field['title']), self::normalise($field['name'])]) !== []) {
                return $field['id'];
            }
        }

        return null;
    }
}
