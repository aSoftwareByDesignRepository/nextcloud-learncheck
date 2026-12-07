<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-course lrc-page-header--sub" aria-labelledby="lrc-page-title" data-course-id="<?php p((string)($_['boot']['courseId'] ?? '')); ?>">
	<div id="lrc-course-error" class="lrc-empty-state lrc-empty-state--error" hidden>
		<h2 class="lrc-empty-state__title"><?php p($l->t('Course could not be loaded')); ?></h2>
		<p class="lrc-empty-state__text"><?php p($l->t('Check your connection and try again.')); ?></p>
		<button id="lrc-course-retry" class="lrc-btn lrc-btn--primary" type="button"><?php p($l->t('Try again')); ?></button>
	</div>
	<div id="lrc-course-summary" class="lrc-card"></div>
	<div id="lrc-study-team" class="lrc-card" hidden></div>
	<h2 class="lrc-section-title"><?php p($l->t('Modules')); ?></h2>
	<ol id="lrc-module-list" class="lrc-module-list" aria-live="polite">
		<li class="lrc-loading" role="status"><?php p($l->t('Loading…')); ?></li>
	</ol>
	<div id="lrc-course-readiness" class="lrc-card" hidden></div>
<div id="lrc-objective-mastery" class="lrc-card" hidden></div>

</section>
