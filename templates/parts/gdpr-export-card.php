<?php
/** @var array $_ @var \OCP\IL10N $l */
// Learner-facing GDPR export card (FM-05). Mounted on the privacy
// settings section for every signed-in user — keep register informal.
?>
<div class="lrc-card" id="lrc-privacy-export-card">
	<h2 class="lrc-section-title"><?php p($l->t('Your data')); ?></h2>
	<p class="lrc-muted"><?php p($l->t('Download your answers or a full export of everything LearnCheck stores about you.')); ?></p>
	<div class="lrc-btn-row" id="lrc-privacy-export-actions">
		<button type="button" class="lrc-btn lrc-btn--secondary" id="lrc-privacy-transcript-csv">
			<?php p($l->t('Download your answers (CSV)')); ?>
		</button>
		<button type="button" class="lrc-btn lrc-btn--secondary" id="lrc-privacy-gdpr-export">
			<?php p($l->t('Download personal data export (JSON)')); ?>
		</button>
	</div>
</div>
