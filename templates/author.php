<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-author lrc-surface" aria-labelledby="lrc-page-title">
	<section class="lrc-author-hero" aria-labelledby="lrc-author-create-title">
		<div class="lrc-author-hero__copy">
			<h2 id="lrc-author-create-title" class="lrc-author-hero__title"><?php p($l->t('Start a course')); ?></h2>
			<p class="lrc-author-hero__text"><?php p($l->t('A clear title is enough. You can add lessons, questions, and publishing details next.')); ?></p>
		</div>
		<form id="lrc-author-create-form" class="lrc-author-create" novalidate>
			<div class="lrc-author-create__main">
				<div class="lrc-field lrc-author-create__title-field">
					<label class="lrc-label" for="lrc-new-title"><?php p($l->t('Course title')); ?></label>
					<input id="lrc-new-title" name="title" class="lrc-input" type="text" maxlength="200" autocomplete="off" required aria-describedby="lrc-new-title-hint lrc-new-title-error" />
					<p id="lrc-new-title-hint" class="lrc-form-help"><?php p($l->t('Name the skill or obligation learners should master.')); ?></p>
					<p id="lrc-new-title-error" class="lrc-field-error" hidden></p>
				</div>
				<button id="lrc-new-course" class="lrc-btn lrc-btn--primary lrc-author-create__submit" type="submit"><?php p($l->t('Create course')); ?></button>
			</div>
			<details class="lrc-author-create__more">
				<summary><?php p($l->t('More options')); ?></summary>
				<div class="lrc-author-create__more-body">
					<div class="lrc-field">
						<label class="lrc-label" for="lrc-new-description"><?php p($l->t('Description')); ?> <span class="lrc-muted"><?php p($l->t('optional')); ?></span></label>
						<textarea id="lrc-new-description" name="description" class="lrc-input" rows="3" maxlength="4000" aria-describedby="lrc-new-description-hint"></textarea>
						<p id="lrc-new-description-hint" class="lrc-form-help"><?php p($l->t('One or two sentences shown to learners before they start.')); ?></p>
					</div>
					<div class="lrc-field">
						<label class="lrc-label" for="lrc-new-visibility"><?php p($l->t('Audience after publishing')); ?></label>
						<select id="lrc-new-visibility" name="visibility" class="lrc-select" aria-describedby="lrc-new-visibility-hint">
							<option value="private"><?php p($l->t('Only me for now')); ?></option>
							<option value="instance"><?php p($l->t('Everyone on this Nextcloud')); ?></option>
						</select>
						<p id="lrc-new-visibility-hint" class="lrc-form-help"><?php p($l->t('Keep it private while building. Publish only when the course is ready.')); ?></p>
					</div>
				</div>
			</details>
			<p id="lrc-author-create-status" class="lrc-author-create__status" role="status" aria-live="polite"></p>
		</form>
	</section>

	<section class="lrc-filter-panel" role="region" aria-label="<?php p($l->t('Authoring filters')); ?>">
		<div class="lrc-filter-panel__head">
			<h2><?php p($l->t('Find a course')); ?></h2>
			<p class="lrc-filter-panel__intro"><?php p($l->t('Search your editable courses. Filters apply as you type and can be shared as a link.')); ?></p>
		</div>
		<div class="lrc-filter-panel__body">
			<form id="lrc-author-filter-form" class="lrc-filter-panel__form" action="#" method="get">
				<div class="lrc-filter-grid">
					<div class="lrc-filter-field">
						<label for="lrc-author-search" class="lrc-filter-field__label"><?php p($l->t('Search')); ?></label>
						<div class="lrc-filter-field__control">
							<input type="search" id="lrc-author-search" name="q" class="lrc-input" placeholder="<?php p($l->t('Search courses…')); ?>" autocomplete="off">
						</div>
					</div>
					<div class="lrc-filter-field">
						<label for="lrc-author-status" class="lrc-filter-field__label"><?php p($l->t('Status')); ?></label>
						<div class="lrc-filter-field__control">
							<select id="lrc-author-status" name="published" class="lrc-select">
								<option value=""><?php p($l->t('All')); ?></option>
								<option value="draft"><?php p($l->t('Draft')); ?></option>
								<option value="published"><?php p($l->t('Published')); ?></option>
							</select>
						</div>
					</div>
					<div class="lrc-filter-field">
						<label for="lrc-author-visibility" class="lrc-filter-field__label"><?php p($l->t('Visibility')); ?></label>
						<div class="lrc-filter-field__control">
							<select id="lrc-author-visibility" name="visibility" class="lrc-select">
								<option value=""><?php p($l->t('All')); ?></option>
								<option value="private"><?php p($l->t('Private')); ?></option>
								<option value="instance"><?php p($l->t('Instance')); ?></option>
								<option value="shared"><?php p($l->t('Shared')); ?></option>
							</select>
						</div>
					</div>
					<div class="lrc-filter-actions">
						<button type="submit" class="lrc-btn lrc-btn--secondary"><?php p($l->t('Apply')); ?></button>
						<button type="button" class="lrc-btn lrc-btn--secondary" data-filter-clear><?php p($l->t('Clear')); ?></button>
					</div>
				</div>
				<div class="lrc-filter-summary" data-filter-summary hidden></div>
			</form>
		</div>
	</section>

	<div class="lrc-list-head">
		<h2 class="lrc-list-head__title"><?php p($l->t('Courses you can edit')); ?></h2>
		<span id="lrc-author-count" class="lrc-list-head__count" aria-live="polite"></span>
	</div>
	<div id="lrc-author-list" class="lrc-card-grid" aria-live="polite">
		<p class="lrc-loading" role="status"><?php p($l->t('Loading…')); ?></p>
	</div>
	<div id="lrc-author-empty" class="lrc-empty-state" hidden>
		<h2 class="lrc-empty-state__title"></h2>
		<p class="lrc-empty-state__text"></p>
		<button type="button" id="lrc-author-clear-empty" class="lrc-btn lrc-btn--secondary"><?php p($l->t('Clear filters')); ?></button>
	</div>
	<div id="lrc-author-error" class="lrc-empty-state lrc-empty-state--error" hidden>
		<h2 class="lrc-empty-state__title"><?php p($l->t('Courses could not be loaded')); ?></h2>
		<p class="lrc-empty-state__text"><?php p($l->t('Check your connection and try again.')); ?></p>
		<button type="button" id="lrc-author-retry" class="lrc-btn lrc-btn--primary"><?php p($l->t('Try again')); ?></button>
	</div>
</section>
