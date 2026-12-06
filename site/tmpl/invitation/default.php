<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \CWM\Component\Cwmconnect\Site\View\Invitation\HtmlView $this */

$entry = $this->invitation !== null ? $this->escape((string) $this->invitation->name) : '';
$email = $this->invitation !== null ? $this->escape((string) $this->invitation->email) : '';
?>
<div class="com-cwmconnect-invitation">
    <h1><?php echo Text::_('COM_CWMCONNECT_INVITATION_TITLE'); ?></h1>

    <?php if ($this->mode === 'refused') : ?>
        <div class="alert alert-warning"><?php echo Text::_('COM_CWMCONNECT_INVITATION_REFUSED'); ?></div>
    <?php elseif ($this->mode === 'has-entry') : ?>
        <div class="alert alert-warning"><?php echo Text::_('COM_CWMCONNECT_INVITATION_HAS_ENTRY'); ?></div>
    <?php elseif ($this->mode === 'signin') : ?>
        <p><?php echo Text::sprintf('COM_CWMCONNECT_INVITATION_SIGNIN_INTRO', $email, $entry); ?></p>
        <p>
            <a class="btn btn-primary" href="<?php echo $this->loginUrl; ?>"><?php echo Text::_('COM_CWMCONNECT_INVITATION_SIGNIN'); ?></a>
            <a class="btn btn-link" href="<?php echo $this->resetUrl; ?>"><?php echo Text::_('COM_CWMCONNECT_INVITATION_RESET'); ?></a>
        </p>
    <?php else : ?>
        <form action="<?php echo Route::_('index.php?option=com_cwmconnect&task=invitation.accept'); ?>"
              method="post" class="form-validate" id="invitation-form">
            <?php if ($this->mode === 'link') : ?>
                <p><?php echo Text::sprintf('COM_CWMCONNECT_INVITATION_LINK_INTRO', $this->escape($this->account), $entry); ?></p>
                <button type="submit" class="btn btn-primary"><?php echo Text::_('COM_CWMCONNECT_INVITATION_LINK_SUBMIT'); ?></button>
            <?php else : ?>
                <p><?php echo Text::sprintf('COM_CWMCONNECT_INVITATION_CREATE_INTRO', $entry, $email); ?></p>
                <?php echo $this->form?->renderFieldset('account'); ?>
                <button type="submit" class="btn btn-primary validate"><?php echo Text::_('COM_CWMCONNECT_INVITATION_CREATE_SUBMIT'); ?></button>
            <?php endif; ?>
            <input type="hidden" name="token" value="<?php echo $this->escape($this->token); ?>">
            <?php echo HTMLHelper::_('form.token'); ?>
        </form>
    <?php endif; ?>
</div>
