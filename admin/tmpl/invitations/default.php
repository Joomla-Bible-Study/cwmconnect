<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;

/** @var \CWM\Component\Cwmconnect\Administrator\View\Invitations\HtmlView $this */

$listOrder = (string) $this->state->get('list.ordering');
$listDirn  = (string) $this->state->get('list.direction');
$now       = Factory::getDate()->toSql();
$date      = static fn (string $sql): string => HTMLHelper::_('date', $sql, Text::_('DATE_FORMAT_LC4'));
?>
<form action="<?php echo Route::_('index.php?option=com_cwmconnect&view=invitations'); ?>"
      method="post" name="adminForm" id="adminForm">
    <p class="text-muted"><?php echo Text::_('COM_CWMCONNECT_INVITATIONS_INTRO'); ?></p>

    <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>

    <?php if ($this->items === []) : ?>
        <div class="alert alert-info">
            <?php echo Text::_('COM_CWMCONNECT_INVITATIONS_EMPTY'); ?>
        </div>
    <?php else : ?>
        <table class="table table-striped" id="invitationList">
            <caption class="visually-hidden"><?php echo Text::_('COM_CWMCONNECT_MANAGER_INVITATIONS'); ?></caption>
            <thead>
                <tr>
                    <td class="w-1 text-center">
                        <?php echo HTMLHelper::_('grid.checkall'); ?>
                    </td>
                    <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_CWMCONNECT_INVITATION_HEADING_MEMBER', 'd.name', $listDirn, $listOrder); ?></th>
                    <th scope="col"><?php echo Text::_('COM_CWMCONNECT_INVITATION_HEADING_EMAIL'); ?></th>
                    <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_CWMCONNECT_INVITATION_HEADING_STATUS', 'i.created', $listDirn, $listOrder); ?></th>
                    <th scope="col" class="w-1"><?php echo Text::_('JGLOBAL_FIELD_ID_LABEL'); ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($this->items as $i => $item) : ?>
                <tr>
                    <td class="text-center">
                        <?php echo HTMLHelper::_('grid.id', $i, (int) $item->id); ?>
                    </td>
                    <th scope="row">
                        <a href="<?php echo Route::_('index.php?option=com_cwmconnect&task=member.edit&id=' . (int) $item->id); ?>">
                            <?php echo $this->escape($item->name); ?>
                        </a>
                    </th>
                    <td>
                        <?php echo $this->escape($item->email_to); ?>
                        <?php if ((int) $item->has_account > 0) : ?>
                            <span class="badge bg-info text-dark"><?php echo Text::_('COM_CWMCONNECT_INVITATION_HAS_ACCOUNT'); ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="small">
                        <?php if ($item->sent === null) : ?>
                            <span class="text-muted"><?php echo Text::_('COM_CWMCONNECT_INVITATION_STATUS_NONE'); ?></span>
                        <?php elseif ((string) $item->expires > $now) : ?>
                            <?php echo Text::sprintf('COM_CWMCONNECT_INVITATION_SENT_UNTIL', $date($item->sent), $date($item->expires)); ?>
                        <?php else : ?>
                            <span class="text-danger"><?php echo Text::sprintf('COM_CWMCONNECT_INVITATION_SENT_EXPIRED', $date($item->sent), $date($item->expires)); ?></span>
                        <?php endif; ?>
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
