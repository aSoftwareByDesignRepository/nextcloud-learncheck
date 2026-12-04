<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-settings" aria-labelledby="lrc-page-title" data-section="transfer">
	<div class="lrc-settings-header">
		<h1 id="lrc-page-title" class="lrc-page-title"><?php p($l->t('LearnCheck')); ?></h1>
		<p class="lrc-settings-desc"><?php p($l->t('Transfer data and licenses between instances. Export/import license keys and configuration.')); ?></p>
	</div>
	<div class="lrc-settings-content">
		<?php include __DIR__ . '/parts/settings/transfer.php'; ?>
	</div>
</section>
