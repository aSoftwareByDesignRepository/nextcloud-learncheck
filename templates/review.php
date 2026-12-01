<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-review" aria-labelledby="lrc-page-title">
	<div class="lrc-field">
		<label for="lrc-review-course" class="lrc-label"><?php p($l->t('Course')); ?></label>
		<select id="lrc-review-course" class="lrc-select"></select>
	</div>
	<div id="lrc-review-list" class="lrc-review-list" aria-live="polite"></div>
	<h2 class="lrc-section-title"><?php p($l->t('Question reports')); ?></h2>
	<div id="lrc-flag-list" class="lrc-review-list" aria-live="polite"></div>
</section>
