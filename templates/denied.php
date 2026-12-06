<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-denied" aria-labelledby="lrc-page-title">
	<div class="lrc-empty-state lrc-empty-state--error lrc-denied__card" role="alert">
		<h2 class="lrc-empty-state__title"><?php p($l->t('This area is not available for your account')); ?></h2>
		<p class="lrc-empty-state__text"><?php p($l->t('Your role or license does not include this page. Contact your administrator if you believe this is a mistake.')); ?></p>
		<a class="lrc-btn lrc-btn--primary" href="dashboard"><?php p($l->t('Back to start')); ?></a>
	</div>
</section>
