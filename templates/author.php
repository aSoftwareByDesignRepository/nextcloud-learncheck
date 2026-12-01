<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-author" aria-labelledby="lrc-page-title">
	<div class="lrc-card">
		<h2 class="lrc-section-title"><?php p($l->t('New course')); ?></h2>
		<div class="lrc-field"><label class="lrc-label" for="lrc-new-title"><?php p($l->t('Title')); ?></label><input id="lrc-new-title" class="lrc-input" type="text" maxlength="200" /></div>
		<button id="lrc-new-course" class="lrc-btn lrc-btn--primary" type="button"><?php p($l->t('Create course')); ?></button>
	</div>
	<div id="lrc-author-list" class="lrc-card-grid" aria-live="polite"></div>
</section>
