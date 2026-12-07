<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-author-course" aria-labelledby="lrc-page-title" data-course-id="<?php p((string)($_['boot']['courseId'] ?? '')); ?>">
	<div id="lrc-ac-course" class="lrc-card"></div>
	<div class="lrc-split">
		<div class="lrc-split__col">
			<h2 class="lrc-section-title"><?php p($l->t('Modules')); ?></h2>
			<ol id="lrc-ac-modules" class="lrc-module-list"></ol>
			<div class="lrc-card">
				<h3><?php p($l->t('Add module')); ?></h3>
				<div class="lrc-field"><label class="lrc-label" for="lrc-ac-mod-title"><?php p($l->t('Title')); ?></label><input id="lrc-ac-mod-title" class="lrc-input" type="text" /></div>
				<div class="lrc-field"><label class="lrc-label" for="lrc-ac-mod-kind"><?php p($l->t('Kind')); ?></label>
					<select id="lrc-ac-mod-kind" class="lrc-select">
						<option value="lesson"><?php p($l->t('Lesson')); ?></option>
						<option value="quiz"><?php p($l->t('Quiz')); ?></option>
						<option value="exam"><?php p($l->t('Exam')); ?></option>
						<option value="ack"><?php p($l->t('Acknowledgement')); ?></option>
					</select></div>
			<div class="lrc-field" id="lrc-ac-mod-pool-row" hidden><label class="lrc-label" for="lrc-ac-mod-pool"><?php p($l->t('Question pool')); ?></label>
				<select id="lrc-ac-mod-pool" class="lrc-select"></select></div>
			<div class="lrc-field" id="lrc-ac-mod-pass-row" hidden><label class="lrc-label" for="lrc-ac-mod-pass"><?php p($l->t('Pass percent')); ?></label>
				<input id="lrc-ac-mod-pass" class="lrc-input" type="number" min="0" max="100" step="1" value="60" /></div>
			<div class="lrc-field" id="lrc-ac-mod-pretest-row" hidden>
				<span class="lrc-qe-rule"><input id="lrc-ac-mod-pretest" type="checkbox" /><label class="lrc-label--inline" for="lrc-ac-mod-pretest"><?php p($l->t('Diagnostic pretest')); ?></label></span>
				<p class="lrc-field-hint"><?php p($l->t('Measures prior knowledge without blocking progress or counting toward completion.')); ?></p>
			</div>
			<div class="lrc-field" id="lrc-ac-mod-exam-row" hidden><label class="lrc-label" for="lrc-ac-mod-duration"><?php p($l->t('Duration (minutes)')); ?></label>
				<input id="lrc-ac-mod-duration" class="lrc-input" type="number" min="1" step="1" value="30" /></div>
			<div class="lrc-field" id="lrc-ac-mod-ack-row" hidden><label class="lrc-label" for="lrc-ac-mod-statement"><?php p($l->t('Acknowledgement statement')); ?></label>
				<textarea id="lrc-ac-mod-statement" class="lrc-input" rows="3" maxlength="4000"></textarea></div>
				<button id="lrc-ac-mod-add" class="lrc-btn lrc-btn--secondary" type="button"><?php p($l->t('Add')); ?></button>
			</div>
		</div>
		<div class="lrc-split__col">
			<h2 class="lrc-section-title"><?php p($l->t('Pools & questions')); ?></h2>
			<div id="lrc-ac-pools"></div>
			<div class="lrc-card">
				<h3><?php p($l->t('New pool')); ?></h3>
				<div class="lrc-field"><label class="lrc-label" for="lrc-ac-pool-title"><?php p($l->t('Title')); ?></label><input id="lrc-ac-pool-title" class="lrc-input" type="text" maxlength="200" /></div>
				<button id="lrc-ac-pool-add" class="lrc-btn lrc-btn--secondary" type="button"><?php p($l->t('Add')); ?></button>
			</div>
		</div>
	</div>
	<div class="lrc-card" id="lrc-ac-objectives-card">
		<div class="lrc-pool__head">
			<h2 class="lrc-section-title"><?php p($l->t('Learning objectives')); ?></h2>
			<button id="lrc-ac-objective-add" class="lrc-btn lrc-btn--primary lrc-btn--small" type="button"><?php p($l->t('New objective')); ?></button>
		</div>
		<p class="lrc-field-hint"><?php p($l->t('Objectives connect lessons, practice, and exams to the skills learners should master.')); ?></p>
		<div id="lrc-ac-objectives"></div>
	</div>
	<div class="lrc-card" id="lrc-ac-misconceptions-card">
		<div class="lrc-pool__head">
			<h2 class="lrc-section-title"><?php p($l->t('Misconceptions')); ?></h2>
			<button id="lrc-ac-misconception-add" class="lrc-btn lrc-btn--primary lrc-btn--small" type="button"><?php p($l->t('New misconception')); ?></button>
		</div>
		<p class="lrc-field-hint"><?php p($l->t('Misconceptions name recurring wrong ideas so feedback can point learners to the right remediation.')); ?></p>
		<div id="lrc-ac-misconceptions"></div>
	</div>
	<div class="lrc-card" id="lrc-ac-blueprint-card" aria-labelledby="lrc-ac-blueprint-title">
		<div class="lrc-pool__head">
			<h2 id="lrc-ac-blueprint-title" class="lrc-section-title"><?php p($l->t('Blueprint validation')); ?></h2>
			<button id="lrc-ac-blueprint-refresh" class="lrc-btn lrc-btn--secondary lrc-btn--small" type="button"><?php p($l->t('Refresh')); ?></button>
		</div>
		<p class="lrc-field-hint"><?php p($l->t('Coverage shows what lessons, practice, and exams actually measure before you publish.')); ?></p>
		<div id="lrc-ac-blueprint" aria-live="polite"></div>
	</div>
</section>
