<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-library lrc-surface" aria-labelledby="lrc-page-title">
	<div class="lrc-filter-panel" role="region" aria-label="<?php p($l->t('Course filters')); ?>">
		<div class="lrc-filter-panel__head">
			<h2><?php p($l->t('Filters')); ?></h2>
			<p class="lrc-filter-panel__intro"><?php p($l->t('Find a course quickly. Filters apply as you type and can be shared as a link.')); ?></p>
		</div>
		<div class="lrc-filter-panel__body">
			<form id="lrc-library-filter-form" class="lrc-filter-panel__form" action="#" method="get">
				<div class="lrc-filter-grid">
					<div class="lrc-filter-field">
						<label for="lrc-library-search" class="lrc-filter-field__label"><?php p($l->t('Search')); ?></label>
						<div class="lrc-filter-field__control">
							<input type="search" id="lrc-library-search" name="q" class="lrc-input" placeholder="<?php p($l->t('Search courses…')); ?>" autocomplete="off">
						</div>
					</div>
					<div class="lrc-filter-field">
						<label for="lrc-library-status" class="lrc-filter-field__label"><?php p($l->t('Status')); ?></label>
						<div class="lrc-filter-field__control">
							<select id="lrc-library-status" name="published" class="lrc-select">
								<option value=""><?php p($l->t('All')); ?></option>
								<option value="published"><?php p($l->t('Published')); ?></option>
								<option value="draft"><?php p($l->t('Draft')); ?></option>
							</select>
						</div>
					</div>
					<div class="lrc-filter-field">
						<label for="lrc-library-enrollment" class="lrc-filter-field__label"><?php p($l->t('Enrollment')); ?></label>
						<div class="lrc-filter-field__control">
							<select id="lrc-library-enrollment" name="enrollment" class="lrc-select">
								<option value=""><?php p($l->t('Enrolled')); ?></option>
								<option value="all"><?php p($l->t('All')); ?></option>
								<option value="hidden"><?php p($l->t('Hidden')); ?></option>
							</select>
						</div>
					</div>
					<div class="lrc-filter-field">
						<label for="lrc-library-visibility" class="lrc-filter-field__label"><?php p($l->t('Visibility')); ?></label>
						<div class="lrc-filter-field__control">
							<select id="lrc-library-visibility" name="visibility" class="lrc-select">
								<option value=""><?php p($l->t('All')); ?></option>
								<option value="private"><?php p($l->t('Private')); ?></option>
								<option value="instance"><?php p($l->t('Instance')); ?></option>
							</select>
						</div>
					</div>
					<div class="lrc-filter-actions">
						<button type="submit" class="lrc-btn lrc-btn--primary"><?php p($l->t('Apply')); ?></button>
						<button type="button" class="lrc-btn lrc-btn--secondary" data-filter-clear><?php p($l->t('Clear')); ?></button>
					</div>
				</div>
				<div class="lrc-filter-summary" data-filter-summary hidden></div>
			</form>
		</div>
	</div>

	<div class="lrc-list-head">
		<h2 class="lrc-list-head__title"><?php p($l->t('Your courses')); ?></h2>
		<span id="lrc-library-count" class="lrc-list-head__count" aria-live="polite"></span>
	</div>
	<div id="lrc-library-list" class="lrc-card-grid" aria-live="polite">
		<p class="lrc-loading" role="status"><?php p($l->t('Loading…')); ?></p>
	</div>
	<div id="lrc-library-empty" class="lrc-empty-state" hidden>
		<h2 class="lrc-empty-state__title"><?php p($l->t('No courses match your filters')); ?></h2>
		<p class="lrc-empty-state__text"><?php p($l->t('Try different filters or clear them to see more courses.')); ?></p>
		<button type="button" id="lrc-library-clear-empty" class="lrc-btn lrc-btn--secondary"><?php p($l->t('Clear filters')); ?></button>
	</div>
	<div id="lrc-library-error" class="lrc-empty-state lrc-empty-state--error" hidden>
		<h2 class="lrc-empty-state__title"><?php p($l->t('Courses could not be loaded')); ?></h2>
		<p class="lrc-empty-state__text"><?php p($l->t('Check your connection and try again.')); ?></p>
		<button type="button" id="lrc-library-retry" class="lrc-btn lrc-btn--primary"><?php p($l->t('Try again')); ?></button>
	</div>
</section>
