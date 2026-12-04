<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-review lrc-page-header--sub" aria-labelledby="lrc-page-title">
	<section class="lrc-card lrc-review-picker" aria-labelledby="lrc-review-picker-title">
		<div class="lrc-card__body">
			<h2 id="lrc-review-picker-title" class="lrc-card__title"><?php p($l->t('Choose a course')); ?></h2>
			<p class="lrc-card__subtitle"><?php p($l->t('Review free-text answers and learner problem reports for one course at a time.')); ?></p>
			<div class="lrc-field lrc-field--compact">
				<label for="lrc-review-course" class="lrc-label"><?php p($l->t('Course')); ?></label>
				<select id="lrc-review-course" class="lrc-select" name="course"></select>
			</div>
		</div>
	</section>

	<div id="lrc-review-error" class="lrc-empty-state lrc-empty-state--error" hidden>
		<h2 class="lrc-empty-state__title"><?php p($l->t('Review queue could not be loaded')); ?></h2>
		<p class="lrc-empty-state__text"><?php p($l->t('Check your connection and try again.')); ?></p>
		<button id="lrc-review-retry" class="lrc-btn lrc-btn--primary" type="button"><?php p($l->t('Try again')); ?></button>
	</div>

	<div id="lrc-review-no-courses" class="lrc-empty-state" hidden>
		<h2 class="lrc-empty-state__title"><?php p($l->t('No editable courses yet')); ?></h2>
		<p class="lrc-empty-state__text"><?php p($l->t('Create or open a course in authoring before reviewing learner answers.')); ?></p>
		<a class="lrc-btn lrc-btn--primary" href="author"><?php p($l->t('Open authoring')); ?></a>
	</div>

	<div id="lrc-review-summary" class="lrc-review-summary" hidden></div>

	<section class="lrc-review-section" aria-labelledby="lrc-review-answers-title">
		<div class="lrc-section-head">
			<h2 id="lrc-review-answers-title" class="lrc-section-title"><?php p($l->t('Answers needing your decision')); ?></h2>
			<p id="lrc-review-count" class="lrc-section-meta"></p>
		</div>
		<div id="lrc-review-list" class="lrc-review-list" aria-live="polite"></div>
	</section>

	<section class="lrc-review-section" aria-labelledby="lrc-review-flags-title">
		<div class="lrc-section-head">
			<h2 id="lrc-review-flags-title" class="lrc-section-title"><?php p($l->t('Question reports')); ?></h2>
			<p id="lrc-flag-count" class="lrc-section-meta"></p>
		</div>
		<div id="lrc-flag-list" class="lrc-review-list" aria-live="polite"></div>
	</section>
</section>
