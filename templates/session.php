<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-session" aria-labelledby="lrc-page-title" data-attempt-id="<?php p((string)($_['boot']['attemptId'] ?? '')); ?>">
	<div id="lrc-session-status" class="lrc-session-status" role="status" aria-live="polite" aria-atomic="true"></div>
	<div id="lrc-session-timer" class="lrc-session-timer" hidden aria-live="off" aria-atomic="true"></div>
	<div id="lrc-session-timer-announce" class="lrc-sr-only" aria-live="polite" aria-atomic="true"></div>
	<div id="lrc-session-timer-alert" class="lrc-sr-only" aria-live="assertive" aria-atomic="true"></div>
	<div id="lrc-session-error" class="lrc-empty-state lrc-empty-state--error" hidden>
		<h2 class="lrc-empty-state__title"><?php p($l->t('Session could not be loaded')); ?></h2>
		<p class="lrc-empty-state__text"><?php p($l->t('Check your connection and try again.')); ?></p>
		<button id="lrc-session-retry" class="lrc-btn lrc-btn--primary" type="button"><?php p($l->t('Try again')); ?></button>
	</div>
	<div id="lrc-session-question" class="lrc-card lrc-question" aria-live="polite"></div>
	<p id="lrc-validation-error" class="lrc-field-error" role="alert" hidden>
		<span class="lrc-empty-state__text"></span>
	</p>
	<div id="lrc-session-nav" class="lrc-session-nav" role="navigation" aria-label="<?php p($l->t('Question actions')); ?>"></div>
	<div id="lrc-session-result" class="lrc-page-stack" tabindex="-1" hidden></div>
</section>
