<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \CWM\Component\Cwmconnect\Administrator\View\Pcfields\HtmlView $this */

$typeLabel = static fn(string $type): string => Text::_('COM_CWMCONNECT_PCFIELDS_JTYPE_' . strtoupper($type));
?>
<form action="<?php echo Route::_('index.php?option=com_cwmconnect&view=pcfields'); ?>" method="post"
      name="adminForm" id="adminForm">
    <div class="row">
        <div class="col-md-12">
            <div id="j-main-container" class="j-main-container">
                <?php if ($this->fetchError !== null) : ?>
                    <div class="alert alert-warning">
                        <span class="icon-exclamation-triangle" aria-hidden="true"></span>
                        <?php echo $this->escape($this->fetchError); ?>
                    </div>
                <?php elseif ($this->rows === []) : ?>
                    <div class="alert alert-info">
                        <span class="icon-info-circle" aria-hidden="true"></span>
                        <?php echo Text::_('COM_CWMCONNECT_PCFIELDS_NONE'); ?>
                    </div>
                <?php else : ?>
                    <p><?php echo Text::_('COM_CWMCONNECT_PCFIELDS_INTRO'); ?></p>
                    <table class="table" id="pcfieldsList">
                        <caption class="visually-hidden"><?php echo Text::_('COM_CWMCONNECT_PCFIELDS_TABLE_CAPTION'); ?></caption>
                        <thead>
                            <tr>
                                <th scope="col"><?php echo Text::_('COM_CWMCONNECT_PCFIELDS_HEADING_PC_FIELD'); ?></th>
                                <th scope="col" class="d-none d-md-table-cell"><?php echo Text::_('COM_CWMCONNECT_PCFIELDS_HEADING_TYPE'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_CWMCONNECT_PCFIELDS_HEADING_JOOMLA_FIELD'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($this->rows as $row) :
                                $definition = $row['definition'];
                                $pcId       = (int) $definition['id'];
                                ?>
                                <tr>
                                    <th scope="row">
                                        <?php echo $this->escape($definition['name']); ?>
                                        <?php if ($definition['tab'] !== '') : ?>
                                            <div class="small text-muted"><?php echo $this->escape($definition['tab']); ?></div>
                                        <?php endif; ?>
                                    </th>
                                    <td class="d-none d-md-table-cell"><?php echo $this->escape($definition['data_type']); ?></td>
                                    <td>
                                        <?php if ($row['mappedTo'] !== null) : ?>
                                            <?php if (isset($this->fieldTitles[$row['mappedTo']])) : ?>
                                                <?php echo Text::sprintf('COM_CWMCONNECT_PCFIELDS_MAPPED_TO', $this->escape($this->fieldTitles[$row['mappedTo']])); ?>
                                            <?php else : ?>
                                                <?php echo Text::sprintf('COM_CWMCONNECT_PCMAPPINGS_MISSING_JOOMLA_FIELD', (int) $row['mappedTo']); ?>
                                            <?php endif; ?>
                                        <?php else : ?>
                                            <label class="visually-hidden" for="choice-<?php echo $pcId; ?>">
                                                <?php echo Text::sprintf('COM_CWMCONNECT_PCFIELDS_CHOICE_LABEL', $this->escape($definition['name'])); ?>
                                            </label>
                                            <select class="form-select" name="choice[<?php echo $pcId; ?>]" id="choice-<?php echo $pcId; ?>">
                                                <option value=""><?php echo Text::_('COM_CWMCONNECT_PCFIELDS_DONT_MAP'); ?></option>
                                                <option value="new"><?php echo Text::sprintf('COM_CWMCONNECT_PCFIELDS_NEW_FIELD', $this->escape($definition['name']), $typeLabel($row['joomlaType'])); ?></option>
                                                <?php foreach ($this->freeFields as $field) : ?>
                                                    <option value="<?php echo (int) $field['id']; ?>"<?php echo $row['suggestion'] === $field['id'] ? ' selected' : ''; ?>>
                                                        <?php echo $this->escape($field['title']); ?>
                                                        (<?php echo $this->escape($field['type']); ?>)
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <?php if ($row['reservedFor'] !== null) : ?>
                                                <div class="small text-muted">
                                                    <?php echo Text::sprintf('COM_CWMCONNECT_PCFIELDS_USED_BY_OPTIONS', $this->escape($row['reservedFor'])); ?>
                                                </div>
                                            <?php elseif ($row['suggestion'] !== null) : ?>
                                                <div class="small text-muted"><?php echo Text::_('COM_CWMCONNECT_PCFIELDS_SUGGESTED'); ?></div>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
                <input type="hidden" name="task" value=""/>
                <?php echo HTMLHelper::_('form.token'); ?>
            </div>
        </div>
    </div>
</form>
