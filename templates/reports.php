<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-reports" aria-labelledby="lrc-page-title">
	<section class="lrc-card lrc-reports-intro" aria-labelledby="lrc-reports-intro-title">
		<div class="lrc-card__body">
			<h2 id="lrc-reports-intro-title" class="lrc-card__title"><?php p($l->t('Choose the report you need')); ?></h2>
			<p class="lrc-card__subtitle"><?php p($l->t('Start with your learning record, then open course or instance reports only when you need deeper evidence. Exports are available inside each report.')); ?></p>
		</div>
	</section>
	<div class="lrc-card" id="lrc-report-transcript" aria-labelledby="lrc-report-transcript-title">
		<h2 class="lrc-section-title" id="lrc-report-transcript-title"><?php p($l->t('My learning record')); ?></h2>
		<p class="lrc-loading" role="status"><?php p($l->t('Loading…')); ?></p>
	</div>
	<div class="lrc-card" id="lrc-report-cohort" aria-labelledby="lrc-report-cohort-title" hidden>
		<h2 class="lrc-section-title" id="lrc-report-cohort-title"><?php p($l->t('Cohort report')); ?></h2>
		<div class="lrc-report-cohort__body"></div>
	</div>
	<div class="lrc-card" id="lrc-report-poolhealth" aria-labelledby="lrc-report-poolhealth-title" hidden>
		<h2 class="lrc-section-title" id="lrc-report-poolhealth-title"><?php p($l->t('Pool health')); ?></h2>
		<div class="lrc-report-poolhealth__body"></div>
	</div>
	<div class="lrc-card" id="lrc-report-usage" aria-labelledby="lrc-report-usage-title" hidden>
		<h2 class="lrc-section-title" id="lrc-report-usage-title"><?php p($l->t('Instance usage')); ?></h2>
		<div class="lrc-report-usage__body"></div>
	</div>
</section>
