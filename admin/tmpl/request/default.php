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
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\MemberVisibility;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \CWM\Component\Cwmconnect\Administrator\View\Request\HtmlView $this */

$item    = $this->item;
$request = $item->request;
$member  = $item->member;
$account = $item->account;
$isLink  = $request->type === DirectoryRequests::TYPE_LINK;
$pending = $request->status === DirectoryRequests::PENDING;
$answer  = static fn(bool $yes): string => '<span class="badge ' . ($yes ? 'bg-success' : 'bg-secondary') . '">' . Text::_($yes ? 'JYES' : 'JNO') . '</span>';
$date    = static fn(?string $value): string => $value ? HTMLHelper::_('date', $value, Text::_('DATE_FORMAT_LC2')) : Text::_('JNEVER');
$hidden  = $member !== null ? array_map(
    static fn(string $detail): string => Text::_('COM_CWMCONNECT_DETAIL_' . strtoupper($detail)),
    MemberVisibility::parse((string) $member->hidden_fields),
) : [];
?>
<div class="row">
    <div class="col-lg-7">
        <div class="card mb-3">
            <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_CWMCONNECT_REQUEST_CARD_REQUEST'); ?></h2></div>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-sm-4"><?php echo Text::_('COM_CWMCONNECT_REQUEST_HEADING_REQUEST'); ?></dt>
                    <dd class="col-sm-8"><?php echo $this->escape($item->describe); ?></dd>
                    <dt class="col-sm-4"><?php echo Text::_('COM_CWMCONNECT_REQUEST_FIELD_MESSAGE'); ?></dt>
                    <dd class="col-sm-8">
                        <?php echo $request->message !== '' ? nl2br($this->escape($request->message)) : '<span class="text-muted">' . Text::_('JNONE') . '</span>'; ?>
                    </dd>
                    <dt class="col-sm-4"><?php echo Text::_('COM_CWMCONNECT_REQUEST_HEADING_CREATED'); ?></dt>
                    <dd class="col-sm-8"><?php echo $date($request->created); ?></dd>
                    <dt class="col-sm-4"><?php echo Text::_('COM_CWMCONNECT_REQUEST_HEADING_STATUS'); ?></dt>
                    <dd class="col-sm-8">
                        <?php echo Text::_('COM_CWMCONNECT_REQUEST_STATUS_' . strtoupper((string) $request->status)); ?>
                        <?php if (!$pending) : ?>
                            <div class="small text-muted"><?php echo Text::sprintf('COM_CWMCONNECT_REQUEST_DECIDED_BY', $this->escape($item->reviewer), $date($request->reviewed_at)); ?></div>
                            <?php if ($request->review_note !== '') : ?>
                                <div class="small"><?php echo nl2br($this->escape($request->review_note)); ?></div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </dd>
                </dl>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_CWMCONNECT_REQUEST_CARD_ENTRY'); ?></h2></div>
            <div class="card-body">
                <?php if ($member === null) : ?>
                    <div class="alert alert-warning mb-0"><?php echo Text::_('COM_CWMCONNECT_REQUEST_BLOCK_NO_ENTRY'); ?></div>
                <?php else : ?>
                    <dl class="row mb-0">
                        <dt class="col-sm-4"><?php echo Text::_('JGLOBAL_TITLE'); ?></dt>
                        <dd class="col-sm-8">
                            <a href="<?php echo Route::_('index.php?option=com_cwmconnect&task=member.edit&id=' . (int) $member->id); ?>"><?php echo $this->escape($member->name); ?></a>
                        </dd>
                        <dt class="col-sm-4"><?php echo Text::_('COM_CWMCONNECT_REQUEST_FIELD_HOUSEHOLD'); ?></dt>
                        <dd class="col-sm-8"><?php echo $item->household !== '' ? $this->escape($item->household) : Text::_('JNONE'); ?></dd>
                        <dt class="col-sm-4"><?php echo Text::_('COM_CWMCONNECT_REQUEST_FIELD_ENTRY_EMAIL'); ?></dt>
                        <dd class="col-sm-8"><?php echo trim((string) $member->email_to) !== '' ? $this->escape($member->email_to) : Text::_('JNONE'); ?></dd>
                        <dt class="col-sm-4"><?php echo Text::_('COM_CWMCONNECT_REQUEST_FIELD_ENTRY_LINKED'); ?></dt>
                        <dd class="col-sm-8"><?php echo $answer((int) $member->user_id > 0); ?></dd>
                        <dt class="col-sm-4"><?php echo Text::_('COM_CWMCONNECT_REQUEST_FIELD_SHOWN'); ?></dt>
                        <dd class="col-sm-8"><?php echo $answer((int) $member->display_in_directory === 1); ?></dd>
                        <dt class="col-sm-4"><?php echo Text::_('COM_CWMCONNECT_REQUEST_FIELD_HIDDEN_NOW'); ?></dt>
                        <dd class="col-sm-8"><?php echo $hidden !== [] ? $this->escape(implode(', ', $hidden)) : Text::_('JNONE'); ?></dd>
                    </dl>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card mb-3">
            <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_CWMCONNECT_REQUEST_CARD_REQUESTER'); ?></h2></div>
            <div class="card-body">
                <?php if ($account === null) : ?>
                    <div class="alert alert-warning mb-0"><?php echo Text::_('COM_CWMCONNECT_REQUEST_ACCOUNT_GONE'); ?></div>
                <?php else : ?>
                    <dl class="row mb-0">
                        <dt class="col-sm-5"><?php echo Text::_('JGLOBAL_TITLE'); ?></dt>
                        <dd class="col-sm-7">
                            <a href="<?php echo Route::_('index.php?option=com_users&task=user.edit&id=' . (int) $account->id); ?>"><?php echo $this->escape($account->name); ?></a>
                            <div class="small text-muted"><?php echo $this->escape($account->username); ?></div>
                        </dd>
                        <dt class="col-sm-5"><?php echo Text::_('JGLOBAL_EMAIL'); ?></dt>
                        <dd class="col-sm-7"><?php echo $this->escape($account->email); ?></dd>
                        <dt class="col-sm-5"><?php echo Text::_('COM_CWMCONNECT_REQUEST_FIELD_REGISTERED'); ?></dt>
                        <dd class="col-sm-7"><?php echo $date($account->registerDate); ?></dd>
                        <dt class="col-sm-5"><?php echo Text::_('COM_CWMCONNECT_REQUEST_FIELD_LAST_VISIT'); ?></dt>
                        <dd class="col-sm-7"><?php echo $date($account->lastvisitDate); ?></dd>
                        <dt class="col-sm-5"><?php echo Text::_('COM_CWMCONNECT_REQUEST_FIELD_BLOCKED'); ?></dt>
                        <dd class="col-sm-7"><?php echo $answer((int) $account->block === 1); ?></dd>
                        <dt class="col-sm-5"><?php echo Text::_('COM_CWMCONNECT_REQUEST_FIELD_ACCOUNT_LINKED'); ?></dt>
                        <dd class="col-sm-7"><?php echo $item->linkedEntry !== null ? $this->escape($item->linkedEntry->name) : Text::_('JNO'); ?></dd>
                    </dl>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($isLink && $member !== null && $account !== null) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_CWMCONNECT_REQUEST_CARD_CHECKS'); ?></h2></div>
                <ul class="list-group list-group-flush">
                    <li class="list-group-item d-flex justify-content-between">
                        <?php echo Text::_('COM_CWMCONNECT_REQUEST_CHECK_EMAIL_MATCHES'); ?> <?php echo $answer($item->emailMatches); ?>
                    </li>
                    <li class="list-group-item">
                        <div class="d-flex justify-content-between">
                            <?php echo Text::_('COM_CWMCONNECT_REQUEST_CHECK_EMAIL_PROVEN'); ?> <?php echo $answer($item->emailProven); ?>
                        </div>
                        <?php if ($item->proven !== null) : ?>
                            <div class="small text-muted">
                                <?php echo Text::sprintf('COM_CWMCONNECT_REQUEST_CHECK_PROVEN_HOW', $this->escape($item->proven->email), $this->escape($item->proven->source), $date($item->proven->verified_at)); ?>
                            </div>
                        <?php endif; ?>
                    </li>
                    <li class="list-group-item d-flex justify-content-between">
                        <?php echo Text::_('COM_CWMCONNECT_REQUEST_CHECK_EMAIL_SHARED'); ?> <span class="badge bg-secondary"><?php echo (int) $item->sharedEmail; ?></span>
                    </li>
                </ul>
                <div class="card-body small text-muted"><?php echo Text::_('COM_CWMCONNECT_REQUEST_CHECKS_NOTE'); ?></div>
            </div>
        <?php endif; ?>

        <?php if ($pending && $this->canDecide) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_CWMCONNECT_REQUEST_CARD_DECIDE'); ?></h2></div>
                <div class="card-body">
                    <?php if ($item->blockers !== []) : ?>
                        <div class="alert alert-warning">
                            <?php foreach ($item->blockers as $blocker) : ?>
                                <div><?php echo Text::_($blocker); ?></div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <form action="<?php echo Route::_('index.php?option=com_cwmconnect'); ?>" method="post">
                        <div class="mb-3">
                            <label class="form-label" for="review_note"><?php echo Text::_('COM_CWMCONNECT_REQUEST_FIELD_NOTE'); ?></label>
                            <textarea class="form-control" id="review_note" name="review_note" rows="3" maxlength="<?php echo DirectoryRequests::TEXT_LENGTH; ?>"></textarea>
                            <div class="form-text"><?php echo Text::_('COM_CWMCONNECT_REQUEST_FIELD_NOTE_DESC'); ?></div>
                        </div>
                        <button type="submit" name="task" value="request.approve" class="btn btn-success"<?php echo $item->blockers !== [] ? ' disabled' : ''; ?>>
                            <?php echo Text::_('COM_CWMCONNECT_REQUEST_APPROVE'); ?>
                        </button>
                        <button type="submit" name="task" value="request.decline" class="btn btn-outline-danger">
                            <?php echo Text::_('COM_CWMCONNECT_REQUEST_DECLINE'); ?>
                        </button>
                        <input type="hidden" name="id" value="<?php echo (int) $request->id; ?>">
                        <?php echo HTMLHelper::_('form.token'); ?>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>
