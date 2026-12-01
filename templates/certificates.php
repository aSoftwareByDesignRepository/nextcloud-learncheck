<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-certificates" aria-labelledby="lrc-page-title">
	<div class="lrc-card" id="lrc-cert-export-card">
		<h2 class="lrc-section-title"><?php p($l->t('Your data')); ?></h2>
		<p class="lrc-muted"><?php p($l->t('Download your transcript or a full export of everything LearnCheck stores about you.')); ?></p>
		<div class="lrc-btn-row" id="lrc-cert-export-actions">
			<button type="button" class="lrc-btn lrc-btn--secondary" id="lrc-cert-transcript-csv">
				<?php p($l->t('Download transcript (CSV)')); ?>
			</button>
			<button type="button" class="lrc-btn lrc-btn--secondary" id="lrc-cert-gdpr-export">
				<?php p($l->t('Download personal data export (JSON)')); ?>
			</button>
		</div>
	</div>
	<div id="lrc-cert-wallet" aria-live="polite">
		<div class="lrc-card">
			<p class="lrc-loading" role="status" id="lrc-cert-loading"><?php p($l->t('Loading…')); ?></p>
		</div>
	</div>
</section>
