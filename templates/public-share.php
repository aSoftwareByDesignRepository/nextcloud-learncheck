<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-pubshare" aria-labelledby="lrc-pubshare-title" data-token="<?php p((string)($_['token'] ?? '')); ?>">
	<div class="lrc-card lrc-pubshare__intro">
		<h1 id="lrc-pubshare-title" class="lrc-page-title"><?php p($_['label'] !== null && $_['label'] !== '' ? (string)$_['label'] : $l->t('Practice questions')); ?></h1>
		<div id="lrc-ps-progress" class="lrc-fc-progress" role="status"></div>
	</div>
	<div id="lrc-ps-question" class="lrc-card lrc-question" aria-live="polite"></div>
	<div id="lrc-ps-result" class="lrc-card" hidden></div>
</section>
