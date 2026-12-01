<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-assignments" aria-labelledby="lrc-page-title">
	<div class="lrc-card lrc-assignment-create">
		<h2 class="lrc-section-title"><?php p($l->t('New assignment')); ?></h2>
		<div class="lrc-field"><label class="lrc-label" for="lrc-asg-course"><?php p($l->t('Course')); ?></label><select id="lrc-asg-course" class="lrc-select"></select></div>
		<div class="lrc-field"><label class="lrc-label" for="lrc-asg-target-type"><?php p($l->t('Assign to')); ?></label>
			<select id="lrc-asg-target-type" class="lrc-select">
				<option value="all"><?php p($l->t('Everyone')); ?></option>
				<option value="users"><?php p($l->t('Users')); ?></option>
				<option value="groups"><?php p($l->t('Groups')); ?></option>
			</select></div>
		<div class="lrc-field" id="lrc-asg-targets-wrap" hidden><label class="lrc-label" for="lrc-asg-targets"><?php p($l->t('Targets (comma separated)')); ?></label><input id="lrc-asg-targets" class="lrc-input" type="text" /></div>
		<div class="lrc-field"><label class="lrc-label" for="lrc-asg-due"><?php p($l->t('Due date')); ?></label><input id="lrc-asg-due" class="lrc-input" type="date" /></div>
		<div class="lrc-field"><label class="lrc-label" for="lrc-asg-recur"><?php p($l->t('Renew every (months, 0 = never)')); ?></label><input id="lrc-asg-recur" class="lrc-input" type="number" min="0" max="120" value="0" /></div>
		<button id="lrc-asg-create" class="lrc-btn lrc-btn--primary" type="button"><?php p($l->t('Create')); ?></button>
	</div>
	<div id="lrc-asg-list" class="lrc-asg-list" aria-live="polite"></div>
	<div id="lrc-asg-matrix" class="lrc-card" hidden></div>
</section>
