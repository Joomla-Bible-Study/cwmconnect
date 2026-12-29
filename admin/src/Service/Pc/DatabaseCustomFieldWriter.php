<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Pc;

use Joomla\CMS\Filter\InputFilter;
use Joomla\Component\Fields\Administrator\Helper\FieldsHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Production {@see CustomFieldWriterInterface}: writes `#__fields_values`
 * directly, the way com_fields stores them.
 *
 * Not through com_fields' `FieldModel::setFieldValue()`, which checks
 * `core.edit.value` against the session user. A scheduled sync runs without
 * one (from the CLI, or the lazy scheduler in a visitor's request), so it
 * refused every value. The sync writes a member's mapped fields as it writes
 * their other columns: the mapping an administrator set up is the authority.
 *
 * @since  2.0.0
 */
final class DatabaseCustomFieldWriter implements CustomFieldWriterInterface
{
    /**
     * The member custom fields, by id: whether each holds several values, a
     * row per value, or one. Loaded on first use.
     *
     * @var    array<int, bool>|null
     * @since  2.0.0
     */
    private ?array $fields = null;

    /**
     * The member custom fields' types, by id. Loaded with {@see self::$fields}.
     *
     * @var    array<int, string>
     * @since  __DEPLOY_VERSION__
     */
    private array $types = [];

    /**
     * The core field types that escape their value when they show it, so a
     * value is stored exactly as Planning Center sent it. Every other type,
     * textarea, editor and any third-party type among them, gets the safe-HTML
     * filter: a type that isn't known to escape is treated as one that doesn't.
     *
     * @var    list<string>
     * @since  __DEPLOY_VERSION__
     */
    private const array ESCAPED_TYPES = [
        'calendar', 'checkboxes', 'color', 'imagelist', 'integer', 'list',
        'radio', 'sql', 'text', 'user', 'usergrouplist',
    ];

    /**
     * The field types the sync never writes. A subform holds JSON for nested
     * fields; filtering the string can't make the values inside it safe.
     *
     * @var    list<string>
     * @since  __DEPLOY_VERSION__
     */
    private const array REFUSED_TYPES = ['subform'];

    /**
     * The link schemes a `url` field may hold. Any other, `javascript:` among
     * them, is stored empty. A link with no scheme is relative and is kept.
     *
     * @var    list<string>
     * @since  __DEPLOY_VERSION__
     */
    private const array URL_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /**
     * The filter a form save applies to a `safehtml` field, so a synced value
     * is held to the same rules. Built on first use.
     *
     * @var    InputFilter|null
     * @since  __DEPLOY_VERSION__
     */
    private ?InputFilter $filter = null;

    /**
     * @param   DatabaseInterface  $db  Database driver.
     *
     * @since   2.0.0
     */
    public function __construct(private readonly DatabaseInterface $db) {}

    /** @inheritDoc @since 2.0.0 */
    public function writeValues(int $memberId, array $values): int
    {
        // A mapping can outlive the field it points at.
        $values = array_intersect_key($values, $this->fields());

        foreach (array_keys($values) as $fieldId) {
            if (\in_array($this->types[$fieldId] ?? '', self::REFUSED_TYPES, true)) {
                unset($values[$fieldId]);
            }
        }

        if ($memberId <= 0 || $values === []) {
            return 0;
        }

        $itemId = (string) $memberId;
        $query  = $this->db->createQuery()
            ->select($this->db->quoteName(['field_id', 'value']))
            ->from($this->db->quoteName('#__fields_values'))
            ->whereIn($this->db->quoteName('field_id'), array_keys($values))
            ->where($this->db->quoteName('item_id') . ' = :itemId')
            ->bind(':itemId', $itemId);

        $stored = [];

        foreach ($this->db->setQuery($query)->loadObjectList() as $row) {
            $stored[(int) $row->field_id][] = (string) $row->value;
        }

        $written = 0;

        foreach ($values as $fieldId => $list) {
            $rows = $this->rows($fieldId, $list);

            if (self::sameRows($stored[$fieldId] ?? [], $rows)) {
                continue;
            }

            $this->replace($fieldId, $itemId, $rows);
            $written++;
        }

        // As com_fields does after a write, so a later read in this request
        // doesn't get the old values.
        if ($written > 0) {
            FieldsHelper::clearFieldsCache();
        }

        return $written;
    }

    /**
     * The rows a field keeps its values in. A field that holds several gets a
     * row per value, as com_fields stores them; any other gets them joined in
     * one, since its form input can't take a list.
     *
     * @param   int           $fieldId  #__fields.id.
     * @param   list<string>  $values   The values to hold.
     *
     * @return  list<string>
     *
     * @since   2.0.0
     */
    private function rows(int $fieldId, array $values): array
    {
        // The sync writes past the filters com_fields applies on a form save.
        // writeValues() has loaded the fields, and their types with them.
        $type   = $this->types[$fieldId] ?? '';
        $values = array_values(array_map(fn($value): string => $this->clean($type, (string) $value), $values));

        if ($values === [] || $this->fields()[$fieldId]) {
            return $values;
        }

        // Sorted, so the same options in another order are the same value.
        sort($values);

        return [implode(', ', $values)];
    }

    /**
     * A value made safe for how its field type is shown on the site.
     *
     * - The types in {@see self::ESCAPED_TYPES} are escaped by core when shown,
     *   so their value is kept exactly, `a < b` included.
     * - A `url` field is shown as a link, so a scheme other than
     *   {@see self::URL_SCHEMES} (`javascript:`, `data:`) leaves it empty.
     * - Every other type, textarea and editor among them, gets the safe-HTML
     *   filter a form save applies: script tags, event attributes and the like
     *   go. It also drops text after a lone `<`, as a form save would.
     *
     * @param   string  $type   The field's type.
     * @param   string  $value  A value from Planning Center.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private function clean(string $type, string $value): string
    {
        if ($type === 'url') {
            return self::safeUrl($value);
        }

        if (\in_array($type, self::ESCAPED_TYPES, true)) {
            return $value;
        }

        $this->filter ??= InputFilter::getInstance(
            [],
            [],
            InputFilter::ONLY_BLOCK_DEFINED_TAGS,
            InputFilter::ONLY_BLOCK_DEFINED_ATTRIBUTES,
        );

        return (string) $this->filter->clean($value, 'html');
    }

    /**
     * A link, or '' when its scheme isn't one a `url` field may hold. Browsers
     * ignore control characters and spaces in a scheme (`java\tscript:`), so
     * they are left out before the scheme is read.
     *
     * @param   string  $value  The link.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function safeUrl(string $value): string
    {
        $bare = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $value);

        // A scheme is what comes before the first ':', if no '/', '?' or '#'
        // comes first; otherwise the link is relative.
        if (!preg_match('/^([^:\/?#]*):/', $bare, $match)) {
            return $value;
        }

        return \in_array(strtolower($match[1]), self::URL_SCHEMES, true) ? $value : '';
    }

    /**
     * Whether two sets of rows hold the same values, in any order: Planning
     * Center reordering a field's options isn't a change.
     *
     * @param   list<string>  $a  Rows.
     * @param   list<string>  $b  Rows.
     *
     * @return  bool
     *
     * @since   2.0.0
     */
    private static function sameRows(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a === $b;
    }

    /**
     * Replace whatever a field holds for a member with these rows.
     *
     * @param   int           $fieldId  #__fields.id.
     * @param   string        $itemId   Member row id, as com_fields keys it.
     * @param   list<string>  $rows     Values, one per row. None leaves it empty.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function replace(int $fieldId, string $itemId, array $rows): void
    {
        $query = $this->db->createQuery()
            ->delete($this->db->quoteName('#__fields_values'))
            ->where($this->db->quoteName('field_id') . ' = :fieldId')
            ->where($this->db->quoteName('item_id') . ' = :itemId')
            ->bind(':fieldId', $fieldId, ParameterType::INTEGER)
            ->bind(':itemId', $itemId);

        $this->db->setQuery($query)->execute();

        foreach ($rows as $value) {
            $row = (object) ['field_id' => $fieldId, 'item_id' => $itemId, 'value' => $value];
            $this->db->insertObject('#__fields_values', $row);
        }
    }

    /**
     * The member custom fields, and whether each holds several values:
     * checkboxes always do, the types with a `multiple` option when it's set.
     *
     * @return  array<int, bool>
     *
     * @since   2.0.0
     */
    private function fields(): array
    {
        if ($this->fields !== null) {
            return $this->fields;
        }

        $context = 'com_cwmconnect.member';
        $query   = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'type', 'fieldparams']))
            ->from($this->db->quoteName('#__fields'))
            ->where($this->db->quoteName('context') . ' = :context')
            ->bind(':context', $context);

        $this->fields = [];
        $this->types  = [];

        foreach ($this->db->setQuery($query)->loadObjectList() as $field) {
            $this->types[(int) $field->id]  = (string) $field->type;
            $this->fields[(int) $field->id] = $field->type === 'checkboxes'
                || new Registry($field->fieldparams)->get('multiple', false);
        }

        return $this->fields;
    }
}
