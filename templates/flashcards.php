<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-flashcards" aria-labelledby="lrc-page-title" data-course-id="<?php p((string)($_['boot']['courseId'] ?? '')); ?>">
	<div id="lrc-fc-progress" class="lrc-fc-progress" role="status" aria-live="polite" aria-atomic="true"><?php p($l->t('Loading…')); ?></div>
	<div id="lrc-fc-error" class="lrc-empty-state lrc-empty-state--error" hidden>
		<h2 class="lrc-empty-state__title"><?php p($l->t('Cards could not be loaded')); ?></h2>
		<p class="lrc-empty-state__text"><?php p($l->t('Check your connection and try again.')); ?></p>
		<button id="lrc-fc-retry" class="lrc-btn lrc-btn--primary" type="button"><?php p($l->t('Try again')); ?></button>
	</div>
	<div id="lrc-fc-card" class="lrc-card lrc-flashcard" aria-live="polite"></div>
	<div id="lrc-fc-actions" class="lrc-fc-actions" aria-label="<?php p($l->t('Flashcard actions')); ?>"></div>
	<div id="lrc-fc-done" class="lrc-empty-state" hidden></div>
</section>
