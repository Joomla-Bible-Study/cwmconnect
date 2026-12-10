<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\Pc\Exception\AuthenticationException;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\Exception\ConfigurationException;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PcFieldPlanner;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PcFieldTypes;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\SyncRunner;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;

/**
 * The Planning Center field picker. It lines up Planning Center's fields with
 * the component's Joomla fields, and saves what the administrator chose:
 * a new Joomla field made for a Planning Center field, or an existing one,
 * mapped so the sync fills it in.
 *
 * @since  __DEPLOY_VERSION__
 */
class PcfieldsModel extends BaseDatabaseModel
{
    /**
     * What the Options use each Planning Center field for, by the Option's name,
     * with the label the Options screen gives it.
     *
     * @var    array<string, string>
     * @since  __DEPLOY_VERSION__
     */
    private const array RESERVED = [
        'pc_field_board'          => 'COM_CWMCONNECT_FIELD_PC_FIELD_BOARD_LABEL',
        'pc_field_positions'      => 'COM_CWMCONNECT_FIELD_PC_FIELD_POSITIONS_LABEL',
        'pc_field_ministry_teams' => 'COM_CWMCONNECT_FIELD_PC_FIELD_MINISTRY_TEAMS_LABEL',
        'pc_field_leader'         => 'COM_CWMCONNECT_FIELD_PC_FIELD_LEADER_LABEL',
    ];

    /**
     * Planning Center's fields, fetched once per request.
     *
     * @var    list<array{id: int, slug: string, name: string, data_type: string, tab: string}>|null
     * @since  __DEPLOY_VERSION__
     */
    private ?array $definitions = null;

    /**
     * Why Planning Center's fields couldn't be read, when they couldn't.
     *
     * @var    string|null
     * @since  __DEPLOY_VERSION__
     */
    private ?string $fetchError = null;

    /**
     * One row per Planning Center field that holds member data, with what it
     * is mapped to or the Joomla field suggested for it. Empty, with
     * getFetchError() saying why, when Planning Center can't be read.
     *
     * @return  list<array{definition: array{id: int, slug: string, name: string, data_type: string, tab: string}, joomlaType: string, mappedTo: int|null, suggestion: int|null, reservedFor: string|null}>
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getPlan(): array
    {
        try {
            $definitions = $this->definitions();
        } catch (\Throwable $e) {
            $this->fetchError = $this->describe($e);

            return [];
        }

        return PcFieldPlanner::plan($definitions, $this->joomlaFields(), $this->mapped(), $this->reserved());
    }

    /**
     * Why Planning Center's fields couldn't be read, or null.
     *
     * @return  string|null
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getFetchError(): ?string
    {
        return $this->fetchError;
    }

    /**
     * The Joomla fields that can still be mapped.
     *
     * @return  list<array{id: int, title: string, name: string, type: string}>
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getFreeFields(): array
    {
        return PcFieldPlanner::freeFields($this->joomlaFields(), $this->mapped());
    }

    /**
     * Every Joomla field's title by id, trashed ones included, to name what a
     * mapping points at.
     *
     * @return  array<int, string>
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getFieldTitles(): array
    {
        $db      = $this->getDatabase();
        $context = PcFieldTypes::CONTEXT;
        $query   = $db->createQuery()
            ->select($db->quoteName(['id', 'title']))
            ->from($db->quoteName('#__fields'))
            ->where($db->quoteName('context') . ' = :context')
            ->bind(':context', $context);

        $titles = [];

        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            $titles[(int) $row->id] = (string) $row->title;
        }

        return $titles;
    }

    /**
     * Make and map what the administrator chose.
     *
     * The whole choice is checked first, against Planning Center's fields read
     * again and the mappings as they are now, and nothing is written if any of
     * it fails. Then each Planning Center field gets its Joomla field, made
     * first if it is new, and its mapping. A new field whose mapping can't be
     * saved is removed again, so no field is left that nothing fills in.
     *
     * @param   array<int, string>  $choices  For each Planning Center field id: '' to leave it,
     *                                        'new' to make a field for it, or a Joomla field id.
     *
     * @return  array{created: int, mapped: int, errors: list<string>}
     *
     * @throws  \Throwable  When Planning Center can't be read.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function saveChoices(array $choices): array
    {
        $choices = array_filter($choices, static fn(string $choice): bool => $choice !== '');

        if ($choices === []) {
            return ['created' => 0, 'mapped' => 0, 'errors' => []];
        }

        $definitions = array_column($this->definitions(), null, 'id');
        $fields      = array_column($this->joomlaFields(), null, 'id');
        $mapped      = $this->mapped();
        $errors      = [];
        $chosen      = [];

        foreach ($choices as $pcId => $choice) {
            $definition = $definitions[$pcId] ?? null;

            if ($definition === null || PcFieldTypes::joomlaType($definition['data_type']) === null) {
                $errors[] = Text::sprintf('COM_CWMCONNECT_PCFIELDS_ERROR_UNKNOWN', $pcId);

                continue;
            }

            if (isset($mapped[$pcId])) {
                $errors[] = Text::sprintf('COM_CWMCONNECT_PCFIELDS_ERROR_MAPPED', $definition['name']);

                continue;
            }

            if ($choice === 'new') {
                continue;
            }

            $fieldId = (int) $choice;

            if (!isset($fields[$fieldId]) || \in_array($fieldId, $mapped, true)) {
                $errors[] = Text::sprintf('COM_CWMCONNECT_PCFIELDS_ERROR_FIELD', $definition['name']);

                continue;
            }

            if (isset($chosen[$fieldId])) {
                $errors[] = Text::sprintf('COM_CWMCONNECT_PCFIELDS_ERROR_TWICE', $fields[$fieldId]['title']);

                continue;
            }

            $chosen[$fieldId] = true;
        }

        if ($errors !== []) {
            $errors[] = Text::_('COM_CWMCONNECT_PCFIELDS_NOT_SAVED');

            return ['created' => 0, 'mapped' => 0, 'errors' => $errors];
        }

        $access  = (int) ComponentHelper::getParams('com_cwmconnect')->get('member_access', 2);
        $created = 0;
        $linked  = 0;

        foreach ($choices as $pcId => $choice) {
            $definition = $definitions[$pcId];
            $isNew      = $choice === 'new';

            try {
                $fieldId = $isNew ? $this->createField($definition, $access) : (int) $choice;
            } catch (\Throwable $e) {
                $errors[] = Text::sprintf('COM_CWMCONNECT_PCFIELDS_ERROR_CREATE', $definition['name'], $e->getMessage());

                continue;
            }

            try {
                $this->map($definition, $fieldId);
            } catch (\Throwable $e) {
                $errors[] = Text::sprintf('COM_CWMCONNECT_PCFIELDS_ERROR_MAP', $definition['name'], $e->getMessage());

                if ($isNew) {
                    $this->removeField($fieldId);
                }

                continue;
            }

            $linked++;
            $created += $isNew ? 1 : 0;
        }

        return ['created' => $created, 'mapped' => $linked, 'errors' => $errors];
    }

    /**
     * Planning Center's fields, read once per request.
     *
     * @return  list<array{id: int, slug: string, name: string, data_type: string, tab: string}>
     *
     * @throws  \Throwable  When Planning Center isn't set up or can't be read.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function definitions(): array
    {
        return $this->definitions ??= new SyncRunner($this->getDatabase(), ComponentHelper::getParams('com_cwmconnect'))
            ->buildClient()
            ->listFieldDefinitions();
    }

    /**
     * The component's Joomla fields that aren't trashed, by title.
     *
     * @return  list<array{id: int, title: string, name: string, type: string}>
     *
     * @since   __DEPLOY_VERSION__
     */
    private function joomlaFields(): array
    {
        $db      = $this->getDatabase();
        $context = PcFieldTypes::CONTEXT;
        $query   = $db->createQuery()
            ->select($db->quoteName(['id', 'title', 'name', 'type']))
            ->from($db->quoteName('#__fields'))
            ->where($db->quoteName('context') . ' = :context')
            ->where($db->quoteName('state') . ' <> -2')
            ->bind(':context', $context)
            ->order($db->quoteName('title') . ' ASC');

        return array_map(
            static fn(object $row): array => ['id' => (int) $row->id, 'title' => (string) $row->title, 'name' => (string) $row->name, 'type' => (string) $row->type],
            $db->setQuery($query)->loadObjectList(),
        );
    }

    /**
     * The Joomla field each mapped Planning Center field fills in.
     *
     * @return  array<int, int>
     *
     * @since   __DEPLOY_VERSION__
     */
    private function mapped(): array
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName(['pc_field_id', 'joomla_field_id']))
            ->from($db->quoteName('#__cwmconnect_pc_field_map'));

        $mapped = [];

        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            $mapped[(int) $row->pc_field_id] = (int) $row->joomla_field_id;
        }

        return $mapped;
    }

    /**
     * What the Options use a Planning Center field for, by its slug.
     *
     * @return  array<string, string>
     *
     * @since   __DEPLOY_VERSION__
     */
    private function reserved(): array
    {
        $params   = ComponentHelper::getParams('com_cwmconnect');
        $reserved = [];

        foreach (self::RESERVED as $option => $label) {
            $slug = trim((string) $params->get($option, ''));

            if ($slug !== '') {
                $reserved[$slug] = Text::_($label);
            }
        }

        return $reserved;
    }

    /**
     * Make the Joomla field for a Planning Center field through com_fields, as
     * the Fields screen would.
     *
     * @param   array{id: int, slug: string, name: string, data_type: string, tab: string}  $definition  The Planning Center field.
     * @param   int                                                                         $access      The view level that sees the field.
     *
     * @return  int  The new field's id.
     *
     * @throws  \RuntimeException  When com_fields refuses the field.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function createField(array $definition, int $access): int
    {
        $model = $this->fieldModel();

        if (!$model->save(PcFieldTypes::fieldData($definition, $access))) {
            throw new \RuntimeException($this->reason($model));
        }

        $id = (int) $model->getState('field.id');

        if ($id <= 0) {
            throw new \RuntimeException('com_fields gave the new field no id.');
        }

        return $id;
    }

    /**
     * Map a Planning Center field to a Joomla field.
     *
     * @param   array{id: int, slug: string, name: string, data_type: string, tab: string}  $definition  The Planning Center field.
     * @param   int                                                                         $fieldId     The Joomla field.
     *
     * @return  void
     *
     * @throws  \RuntimeException  When the mapping can't be saved.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function map(array $definition, int $fieldId): void
    {
        $table = $this->getMVCFactory()->createTable('PcFieldMap', 'Administrator');
        $saved = $table->bind([
            'pc_field_id'     => $definition['id'],
            'pc_field_slug'   => $definition['slug'],
            'pc_field_name'   => $definition['name'],
            'joomla_field_id' => $fieldId,
        ]) && $table->check() && $table->store();

        if (!$saved) {
            throw new \RuntimeException($this->reason($table));
        }
    }

    /**
     * Remove a field this save made, when its mapping couldn't be saved.
     * com_fields deletes only a trashed field, so it is trashed first.
     *
     * @param   int  $fieldId  The field.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function removeField(int $fieldId): void
    {
        $pks   = [$fieldId];
        $model = $this->fieldModel();

        try {
            if ($model->publish($pks, -2)) {
                $model->delete($pks);
            }
        } catch (\Throwable) {
            // The error already reported names the field; an administrator can
            // delete it under Fields.
        }
    }

    /**
     * com_fields' Field model, as its own screens get it.
     *
     * @return  AdminModel
     *
     * @since   __DEPLOY_VERSION__
     */
    private function fieldModel(): AdminModel
    {
        $model = Factory::getApplication()->bootComponent('com_fields')->getMVCFactory()
            ->createModel('Field', 'Administrator', ['ignore_request' => true]);

        // Made without the request, the model knows no context unless told.
        $model->setState('field.context', PcFieldTypes::CONTEXT);

        return $model;
    }

    /**
     * Why a model or table refused to save.
     *
     * @param   object  $subject  The model or table.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private function reason(object $subject): string
    {
        // Joomla 7 removes getError() from models and tables; until then, core's
        // Field model and Table::check() report a refused save only through it.
        $error = method_exists($subject, 'getError') ? $subject->getError() : null;

        if ($error instanceof \Throwable) {
            return $error->getMessage();
        }

        return \is_string($error) && $error !== '' ? $error : Text::_('JERROR_AN_ERROR_HAS_OCCURRED');
    }

    /**
     * The message for a failure to read Planning Center's fields.
     *
     * @param   \Throwable  $e  The failure.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private function describe(\Throwable $e): string
    {
        return match (true) {
            $e instanceof ConfigurationException  => Text::_('COM_CWMCONNECT_PCFIELDS_NOT_CONFIGURED'),
            $e instanceof AuthenticationException => Text::_('COM_CWMCONNECT_PCFIELDS_REJECTED'),
            default                               => Text::sprintf('COM_CWMCONNECT_PCFIELDS_FETCH_FAILED', $e->getMessage()),
        };
    }
}
