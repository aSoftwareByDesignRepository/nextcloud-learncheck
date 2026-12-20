<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-certificates" aria-labelledby="lrc-page-title">
	<p class="lrc-muted" id="lrc-cert-export-hint">
		<a href="<?php p($_['privacySettingsUrl'] ?? '#'); ?>"><?php p($l->t('You can export your data under Settings → Privacy.')); ?></a>
	</p>
	<div id="lrc-cert-wallet" aria-live="polite">
		<div class="lrc-card">
			<p class="lrc-loading" role="status" id="lrc-cert-loading"><?php p($l->t('Loading…')); ?></p>
		</div>
	</div>
</section>
