<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-settings lrc-settings--privacy" aria-labelledby="lrc-page-title" data-section="privacy">
	<?php include __DIR__ . '/parts/gdpr-export-card.php'; ?>
	<?php if (!empty($_['privacyAdmin'])): ?>
	<div id="lrc-settings-root" class="lrc-card">
		<p class="lrc-loading" role="status"><?php p($l->t('Loading…')); ?></p>
	</div>
	<?php endif; ?>
</section>
