<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-assignments lrc-surface" aria-labelledby="lrc-page-title">
	<div class="lrc-filter-panel" role="region" aria-label="<?php p($l->t('Assignment filters')); ?>">
		<div class="lrc-filter-panel__head">
			<h2><?php p($l->t('Filters')); ?></h2>
			<p class="lrc-filter-panel__intro"><?php p($l->t('Find assignments by course, title, or audience.')); ?></p>
		</div>
		<div class="lrc-filter-panel__body">
			<form id="lrc-asg-filter-form" class="lrc-filter-panel__form" action="#" method="get">
				<div class="lrc-filter-grid">
					<div class="lrc-filter-field">
						<label for="lrc-asg-filter-q" class="lrc-filter-field__label"><?php p($l->t('Search')); ?></label>
						<div class="lrc-filter-field__control">
							<input type="search" id="lrc-asg-filter-q" name="q" class="lrc-input" placeholder="<?php p($l->t('Search assignments…')); ?>" autocomplete="off">
						</div>
					</div>
					<div class="lrc-filter-field">
						<label for="lrc-asg-filter-course" class="lrc-filter-field__label"><?php p($l->t('Course')); ?></label>
						<div class="lrc-filter-field__control">
							<select id="lrc-asg-filter-course" name="course_id" class="lrc-select">
								<option value=""><?php p($l->t('All')); ?></option>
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
		<h2 class="lrc-list-head__title"><?php p($l->t('Assignments')); ?></h2>
		<span id="lrc-asg-count" class="lrc-list-head__count" aria-live="polite"></span>
	</div>
	<div id="lrc-asg-list" class="lrc-card-grid lrc-assignment-grid" aria-live="polite"></div>
	<div id="lrc-asg-empty" class="lrc-empty-state" hidden>
		<h2 class="lrc-empty-state__title"><?php p($l->t('No assignments match your filters')); ?></h2>
		<p class="lrc-empty-state__text"><?php p($l->t('Try different filters or create a new assignment below.')); ?></p>
	</div>

	<details class="lrc-card lrc-create-panel">
		<summary class="lrc-create-panel__summary"><?php p($l->t('New assignment')); ?></summary>
		<p class="lrc-form-help"><?php p($l->t('Choose the course, audience, and deadline. People, groups, guests, and Circles are selected from the directory; no IDs need to be typed.')); ?></p>
		<div class="lrc-form">
			<div class="lrc-form-row">
				<div class="lrc-field">
					<label class="lrc-label" for="lrc-asg-course"><?php p($l->t('Course')); ?></label>
					<select id="lrc-asg-course" class="lrc-select"></select>
				</div>
				<div class="lrc-field">
					<label class="lrc-label" for="lrc-asg-target-type"><?php p($l->t('Audience')); ?></label>
					<select id="lrc-asg-target-type" class="lrc-select">
						<option value="all"><?php p($l->t('Everyone with access')); ?></option>
						<option value="users"><?php p($l->t('Selected people')); ?></option>
						<option value="groups"><?php p($l->t('Selected groups')); ?></option>
						<option value="circles"><?php p($l->t('Selected Circles')); ?></option>
						<option value="guests"><?php p($l->t('Selected guest users')); ?></option>
					</select>
				</div>
			</div>
			<div id="lrc-asg-targets-wrap" class="lrc-field" hidden>
				<label class="lrc-label" for="lrc-asg-target-search" id="lrc-asg-target-label"><?php p($l->t('Choose people or groups')); ?></label>
				<input type="search" id="lrc-asg-target-search" class="lrc-input" role="combobox" aria-expanded="false" aria-autocomplete="list" aria-controls="lrc-asg-target-results" placeholder="<?php p($l->t('Search by name…')); ?>" autocomplete="off">
				<ul id="lrc-asg-target-results" class="lrc-picker__results" role="listbox" hidden></ul>
				<div id="lrc-asg-target-chips" class="lrc-picker__chips" role="list"></div>
				<p class="lrc-form-help" id="lrc-asg-target-help"><?php p($l->t('Select entries from the directory. This prevents typing mistakes and exposes only valid users, groups, guests, or Circles.')); ?></p>
			</div>
			<div class="lrc-form-row">
				<div class="lrc-field">
					<label class="lrc-label" for="lrc-asg-due"><?php p($l->t('Due date')); ?></label>
					<input type="date" id="lrc-asg-due" class="lrc-input">
				</div>
				<div class="lrc-field">
					<label class="lrc-label" for="lrc-asg-recur"><?php p($l->t('Renew every (months)')); ?></label>
					<input type="number" id="lrc-asg-recur" class="lrc-input" value="0" min="0" max="120">
					<p class="lrc-form-help"><?php p($l->t('Use 0 for a one-time assignment.')); ?></p>
				</div>
			</div>
			<div class="lrc-btn-row">
				<button type="button" id="lrc-asg-create" class="lrc-btn lrc-btn--primary"><?php p($l->t('Create assignment')); ?></button>
			</div>
		</div>
	</details>
	<div id="lrc-asg-matrix" class="lrc-card" hidden></div>
</section>
