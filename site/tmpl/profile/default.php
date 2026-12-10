<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

\defined('_JEXEC') or die;

use CWM\Component\Cwmconnect\Administrator\Service\Requests\DirectoryRequests;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\MemberVisibility;
use CWM\Component\Cwmconnect\Site\Helper\Layout;
use CWM\Component\Cwmconnect\Site\Helper\SocialLinks;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \CWM\Component\Cwmconnect\Site\View\Profile\HtmlView $this */

$item        = $this->item;
$role        = trim((string) ($item->pc_office_role ?? '')) ?: trim((string) ($item->pc_positions ?? ''));
$social      = SocialLinks::fromJson($item->pc_social ?? null);
$showAddress = trim((string) ($item->address ?? '') . ($item->suburb ?? '') . ($item->state ?? '') . ($item->postcode ?? '')) !== '';
$listUrl     = Route::_('index.php?option=com_cwmconnect&view=members');
$profileLink = static fn(int $id): string => Route::_('index.php?option=com_cwmconnect&view=profile&id=' . $id);
$vcardUrl    = Route::_('index.php?option=com_cwmconnect&view=profile&format=vcf&id=' . (int) $item->id);

if ($this->enquiryForm !== null) {
    $this->getDocument()->getWebAssetManager()->useScript('form.validate');
}
?>
<div class="com-cwmconnect-profile container">
	<p class="mb-3">
		<a href="<?php echo $listUrl; ?>" class="link-secondary text-decoration-none">
			<span class="icon-arrow-left" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_PROFILE_BACK_TO_DIRECTORY'); ?>
		</a>
	</p>

	<div class="row g-4">
		<div class="col-md-4 col-lg-3">
			<?php echo Layout::render('photo', [
			    'id'       => (int) $item->id,
			    'hasPhoto' => (string) ($item->image ?? '') !== '',
			    'alt'      => (string) $item->name,
			    'class'    => 'img-fluid rounded shadow-sm w-100',
			    'sizes'    => '(max-width: 768px) 100vw, 300px',
			]); ?>
		</div>

		<div class="col-md-8 col-lg-9">
			<h1 class="h2 mb-1"><?php echo $this->escape((string) $item->name); ?></h1>
			<?php if ($role !== '') : ?>
				<p class="text-body-secondary fs-5 mb-2"><?php echo $this->escape($role); ?></p>
			<?php endif; ?>
			<?php if (trim((string) ($item->household_name ?? '')) !== '') : ?>
				<p class="mb-3"><span class="badge rounded-pill bg-body-secondary text-body-secondary"><?php echo $this->escape((string) $item->household_name); ?></span></p>
			<?php endif; ?>

			<?php // Contact?>
			<dl class="row mb-0">
				<?php if (!empty($item->email_to)) : ?>
					<dt class="col-sm-3"><?php echo Text::_('JGLOBAL_EMAIL'); ?></dt>
					<dd class="col-sm-9"><a href="mailto:<?php echo $this->escape((string) $item->email_to); ?>"><?php echo $this->escape((string) $item->email_to); ?></a></dd>
				<?php endif; ?>
				<?php if (!empty($item->telephone)) : ?>
					<dt class="col-sm-3"><?php echo Text::_('COM_CWMCONNECT_TELEPHONE'); ?></dt>
					<dd class="col-sm-9"><a href="tel:<?php echo $this->escape((string) $item->telephone); ?>"><?php echo $this->escape((string) $item->telephone); ?></a></dd>
				<?php endif; ?>
				<?php if (!empty($item->mobile)) : ?>
					<dt class="col-sm-3"><?php echo Text::_('COM_CWMCONNECT_MOBILE'); ?></dt>
					<dd class="col-sm-9"><a href="tel:<?php echo $this->escape((string) $item->mobile); ?>"><?php echo $this->escape((string) $item->mobile); ?></a></dd>
				<?php endif; ?>
				<?php if ($showAddress) : ?>
					<dt class="col-sm-3"><?php echo Text::_('COM_CWMCONNECT_ADDRESS'); ?></dt>
					<dd class="col-sm-9">
						<?php echo nl2br($this->escape(trim(implode("\n", array_filter([
						    trim((string) ($item->address ?? '')),
						    trim(implode(' ', array_filter([(string) ($item->suburb ?? ''), (string) ($item->state ?? ''), (string) ($item->postcode ?? '')]))),
						    trim((string) ($item->country ?? '')),
						]))))); ?>
					</dd>
				<?php endif; ?>
			</dl>

			<?php if ($this->extraFields !== []) : ?>
				<dl class="row mb-0 mt-3 com-cwmconnect-profile-fields">
					<?php foreach ($this->extraFields as $field) : ?>
						<dt class="col-sm-3"><?php echo $this->escape(Text::_((string) $field->label)); ?></dt>
						<dd class="col-sm-9"><?php echo $field->value; ?></dd>
					<?php endforeach; ?>
				</dl>
			<?php endif; ?>

			<?php if ($social !== []) : ?>
				<div class="mt-3">
					<h2 class="h6 text-body-secondary"><?php echo Text::_('COM_CWMCONNECT_PROFILE_SOCIAL'); ?></h2>
					<ul class="list-unstyled d-flex flex-wrap gap-2 mb-0">
						<?php foreach ($social as $link) : ?>
							<li>
								<a class="btn btn-outline-secondary btn-sm cwm-social cwm-social-<?php echo $this->escape($link['key']); ?>"
								   href="<?php echo $this->escape($link['url']); ?>" target="_blank" rel="noopener noreferrer nofollow">
									<?php echo $this->escape($link['label']); ?>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<?php if ($this->showVcard) : ?>
				<div class="mt-3">
					<a class="btn btn-outline-primary btn-sm" href="<?php echo $vcardUrl; ?>">
						<span class="icon-download" aria-hidden="true"></span> <?php echo Text::_('COM_CWMCONNECT_PROFILE_DOWNLOAD_VCARD'); ?>
					</a>
				</div>
			<?php endif; ?>
		</div>
	</div>

	<?php if ($this->enquiryForm !== null) : ?>
		<hr class="my-4">
		<div class="card">
			<div class="card-header"><h2 class="h5 mb-0"><?php echo Text::sprintf('COM_CWMCONNECT_PROFILE_CONTACT_HEADING', $this->escape((string) $item->name)); ?></h2></div>
			<div class="card-body">
				<form action="<?php echo Route::_('index.php?option=com_cwmconnect'); ?>" method="post" class="form-validate">
					<?php foreach ($this->enquiryForm->getFieldset() as $field) : ?>
						<div class="mb-3">
							<?php echo $field->renderField(); ?>
						</div>
					<?php endforeach; ?>
					<button type="submit" class="btn btn-primary validate">
						<?php echo Text::_('COM_CWMCONNECT_PROFILE_CONTACT_SEND'); ?>
					</button>
					<input type="hidden" name="option" value="com_cwmconnect">
					<input type="hidden" name="task" value="profile.submit">
					<input type="hidden" name="id" value="<?php echo (int) $item->id; ?>">
					<?php echo HTMLHelper::_('form.token'); ?>
				</form>
			</div>
		</div>
	<?php endif; ?>

	<?php if ($this->householdMembers !== [] || $this->hiddenHouseholdCount > 0) : ?>
		<hr class="my-4">
		<h2 class="h4 mb-3"><?php echo Text::_('COM_CWMCONNECT_PROFILE_HOUSEHOLD'); ?></h2>
		<div class="row row-cols-2 row-cols-sm-3 row-cols-md-4 row-cols-lg-6 g-3">
			<?php foreach ($this->householdMembers as $member) : ?>
				<div class="col">
					<?php echo Layout::render('membercard', [
					    'id'         => (int) $member->id,
					    'name'       => (string) $member->name,
					    'hasPhoto'   => (string) ($member->image ?? '') !== '',
					    'profileUrl' => $profileLink((int) $member->id),
					    'position'   => '',
					    'household'  => '',
					]); ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php if ($this->hiddenHouseholdCount > 0) : ?>
			<p class="text-body-secondary mt-2 mb-0">
				<?php echo Text::plural('COM_CWMCONNECT_PROFILE_HOUSEHOLD_OTHERS_N', $this->hiddenHouseholdCount); ?>
			</p>
		<?php endif; ?>
	<?php endif; ?>

	<?php if ($this->requestOffers !== []) : ?>
		<?php $requestUrl = Route::_('index.php?option=com_cwmconnect'); ?>
		<hr class="my-4">
		<details class="card com-cwmconnect-request">
			<summary class="card-header"><?php echo Text::_('COM_CWMCONNECT_REQUEST_HEADING'); ?></summary>
			<div class="card-body">
				<?php if (in_array(DirectoryRequests::TYPE_LINK, $this->requestOffers, true)) : ?>
					<h2 class="h6"><?php echo Text::_('COM_CWMCONNECT_REQUEST_LINK_HEADING'); ?></h2>
					<?php if (in_array(DirectoryRequests::TYPE_LINK, $this->pendingRequests, true)) : ?>
						<p class="text-muted"><?php echo Text::_('COM_CWMCONNECT_REQUEST_WAITING_LINK'); ?></p>
					<?php else : ?>
						<p><?php echo Text::_('COM_CWMCONNECT_REQUEST_LINK_INTRO'); ?></p>
						<form action="<?php echo $requestUrl; ?>" method="post" class="mb-4">
							<div class="mb-3">
								<label class="form-label" for="cwm-request-link-message"><?php echo Text::_('COM_CWMCONNECT_REQUEST_MESSAGE_LABEL'); ?></label>
								<textarea class="form-control" id="cwm-request-link-message" name="message" rows="2" maxlength="<?php echo DirectoryRequests::TEXT_LENGTH; ?>"
									placeholder="<?php echo $this->escape(Text::_('COM_CWMCONNECT_REQUEST_MESSAGE_HINT_LINK')); ?>"></textarea>
							</div>
							<button type="submit" class="btn btn-primary"><?php echo Text::_('COM_CWMCONNECT_REQUEST_LINK_BUTTON'); ?></button>
							<input type="hidden" name="task" value="request.submit">
							<input type="hidden" name="type" value="<?php echo DirectoryRequests::TYPE_LINK; ?>">
							<input type="hidden" name="id" value="<?php echo (int) $item->id; ?>">
							<?php echo HTMLHelper::_('form.token'); ?>
						</form>
					<?php endif; ?>
				<?php endif; ?>

				<h2 class="h6"><?php echo Text::_('COM_CWMCONNECT_REQUEST_HIDE_HEADING'); ?></h2>
				<?php if (in_array(DirectoryRequests::TYPE_HIDE, $this->pendingRequests, true)) : ?>
					<p class="text-muted mb-0"><?php echo Text::_('COM_CWMCONNECT_REQUEST_WAITING_HIDE'); ?></p>
				<?php else : ?>
					<p><?php echo Text::_('COM_CWMCONNECT_REQUEST_HIDE_INTRO'); ?></p>
					<form action="<?php echo $requestUrl; ?>" method="post">
						<fieldset class="mb-3">
							<legend class="form-label fs-6"><?php echo Text::_('COM_CWMCONNECT_REQUEST_HIDE_LEGEND'); ?></legend>
							<?php foreach (array_keys(MemberVisibility::DETAILS) as $detail) : ?>
								<div class="form-check">
									<input class="form-check-input" type="checkbox" name="details[]" value="<?php echo $detail; ?>" id="cwm-request-<?php echo $detail; ?>">
									<label class="form-check-label" for="cwm-request-<?php echo $detail; ?>"><?php echo Text::_('COM_CWMCONNECT_DETAIL_' . strtoupper($detail)); ?></label>
								</div>
							<?php endforeach; ?>
							<div class="form-check">
								<input class="form-check-input" type="checkbox" name="hide_entry" value="1" id="cwm-request-entry">
								<label class="form-check-label" for="cwm-request-entry"><?php echo Text::_('COM_CWMCONNECT_REQUEST_HIDE_ENTRY'); ?></label>
							</div>
						</fieldset>
						<div class="mb-3">
							<label class="form-label" for="cwm-request-hide-message"><?php echo Text::_('COM_CWMCONNECT_REQUEST_MESSAGE_LABEL'); ?></label>
							<textarea class="form-control" id="cwm-request-hide-message" name="message" rows="2" maxlength="<?php echo DirectoryRequests::TEXT_LENGTH; ?>"></textarea>
						</div>
						<button type="submit" class="btn btn-outline-primary"><?php echo Text::_('COM_CWMCONNECT_REQUEST_HIDE_BUTTON'); ?></button>
						<input type="hidden" name="task" value="request.submit">
						<input type="hidden" name="type" value="<?php echo DirectoryRequests::TYPE_HIDE; ?>">
						<input type="hidden" name="id" value="<?php echo (int) $item->id; ?>">
						<?php echo HTMLHelper::_('form.token'); ?>
					</form>
				<?php endif; ?>
			</div>
		</details>
	<?php endif; ?>
</div>
