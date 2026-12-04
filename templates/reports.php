<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-reports" aria-labelledby="lrc-page-title">
	<!-- Filter panel for reports -->
	<div class="lrc-filter-panel" role="region" aria-label="<?php p($l->t('Report filters')); ?>">
		<div class="lrc-filter-panel__head">
			<h2 class="lrc-filter-panel__head h2"><?php p($l->t('Filters')); ?></h2>
			<p class="lrc-filter-panel__intro"><?php p($l->t('Search and filter reports')); ?></p>
		</div>
		<div class="lrc-filter-panel__body">
			<div class="lrc-filter-grid">
				<div class="lrc-filter-field">
					<label for="lrc-report-search" class="lrc-filter-field__label"><?php p($l->t('Search')); ?></label>
					<div class="lrc-filter-field__control">
						<input type="search" id="lrc-report-search" class="lrc-input" placeholder="<?php p($l->t('Search reports…')); ?>" aria-label="<?php p($l->t('Search reports')); ?>" autocomplete="off">
					</div>
				</div>
			</div>
		</div>
	</div>
	<div class="lrc-card" id="lrc-report-transcript" aria-labelledby="lrc-report-transcript-title">
		<h2 class="lrc-section-title" id="lrc-report-transcript-title"><?php p($l->t('My transcript')); ?></h2>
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
