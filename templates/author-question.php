<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-author-question" aria-labelledby="lrc-page-title" data-question-id="<?php p((string)($_['boot']['questionId'] ?? '')); ?>">
	<div id="lrc-aq-editor" class="lrc-card" aria-live="polite">
		<p class="lrc-field-hint" role="status"><?php p($l->t('Loading question…')); ?></p>
	</div>
</section>
