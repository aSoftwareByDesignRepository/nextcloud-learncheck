<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-library" aria-labelledby="lrc-page-title">
	<div id="lrc-library-list" class="lrc-card-grid" aria-live="polite">
		<p class="lrc-loading" role="status"><?php p($l->t('Loading…')); ?></p>
	</div>
	<p id="lrc-library-empty" class="lrc-empty" hidden><?php p($l->t('No courses yet.')); ?></p>
</section>
