<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

\defined('_JEXEC') or die;

use CWM\Component\Cwmconnect\Administrator\Service\Requests\DirectoryRequests;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;

/** @var \CWM\Component\Cwmconnect\Administrator\View\Requests\HtmlView $this */

$listOrder = (string) $this->state->get('list.ordering');
$listDirn  = (string) $this->state->get('list.direction');
$badges    = [
    DirectoryRequests::PENDING  => 'bg-warning text-dark',
    DirectoryRequests::APPROVED => 'bg-success',
    DirectoryRequests::DECLINED => 'bg-secondary',
];
?>
<form action="<?php echo Route::_('index.php?option=com_cwmconnect&view=requests'); ?>"
      method="post" name="adminForm" id="adminForm">

    <p class="text-muted"><?php echo Text::_('COM_CWMCONNECT_REQUESTS_INTRO'); ?></p>

    <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>

    <?php if ($this->items === []) : ?>
        <div class="alert alert-info">
            <?php echo Text::_('COM_CWMCONNECT_REQUESTS_EMPTY'); ?>
        </div>
    <?php else : ?>
        <table class="table table-striped" id="requestList">
            <caption class="visually-hidden"><?php echo Text::_('COM_CWMCONNECT_MANAGER_REQUESTS'); ?></caption>
            <thead>
                <tr>
                    <td class="w-1 text-center">
                        <?php echo HTMLHelper::_('grid.checkall'); ?>
                    </td>
                    <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_CWMCONNECT_REQUEST_HEADING_ENTRY', 'm.name', $listDirn, $listOrder); ?></th>
                    <th scope="col"><?php echo Text::_('COM_CWMCONNECT_REQUEST_HEADING_REQUEST'); ?></th>
                    <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_CWMCONNECT_REQUEST_HEADING_REQUESTER', 'u.name', $listDirn, $listOrder); ?></th>
                    <th scope="col" class="d-none d-md-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'COM_CWMCONNECT_REQUEST_HEADING_CREATED', 'a.created', $listDirn, $listOrder); ?></th>
                    <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_CWMCONNECT_REQUEST_HEADING_STATUS', 'a.status', $listDirn, $listOrder); ?></th>
                    <th scope="col" class="w-1"><?php echo HTMLHelper::_('searchtools.sort', 'JGLOBAL_FIELD_ID_LABEL', 'a.id', $listDirn, $listOrder); ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($this->items as $i => $item) : ?>
                <tr>
                    <td class="text-center">
                        <?php echo HTMLHelper::_('grid.id', $i, (int) $item->id); ?>
                    </td>
                    <th scope="row">
                        <a href="<?php echo Route::_('index.php?option=com_cwmconnect&view=request&id=' . (int) $item->id); ?>">
                            <?php echo $this->escape($item->member_name ?? Text::_('COM_CWMCONNECT_REQUEST_ENTRY_GONE')); ?>
                        </a>
                    </th>
                    <td>
                        <?php echo $this->escape(DirectoryRequests::describe($item)); ?>
                    </td>
                    <td>
                        <?php if ($item->requester_name !== null) : ?>
                            <?php echo $this->escape($item->requester_name); ?>
                            <div class="small text-muted"><?php echo $this->escape($item->requester_email); ?></div>
                        <?php else : ?>
                            <span class="text-muted"><?php echo Text::_('COM_CWMCONNECT_REQUEST_ACCOUNT_GONE'); ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="d-none d-md-table-cell small">
                        <?php echo HTMLHelper::_('date', $item->created, Text::_('DATE_FORMAT_LC5')); ?>
                    </td>
                    <td>
                        <span class="badge <?php echo $badges[$item->status] ?? 'bg-secondary'; ?>">
                            <?php echo Text::_('COM_CWMCONNECT_REQUEST_STATUS_' . strtoupper((string) $item->status)); ?>
                        </span>
                    </td>
                    <td><?php echo (int) $item->id; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <?php echo $this->pagination->getListFooter(); ?>
    <?php endif; ?>

    <input type="hidden" name="task" value="">
    <input type="hidden" name="boxchecked" value="0">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
