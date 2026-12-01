<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-dashboard" aria-labelledby="lrc-dashboard-heading">
	<h2 id="lrc-dashboard-heading" class="lrc-sr-only"><?php p($l->t('Dashboard')); ?></h2>
	<div class="lrc-card-grid lrc-card-grid--stats" id="lrc-dashboard-stats"></div>
	<div id="lrc-dashboard-next" class="lrc-card-grid"></div>
	<div id="lrc-dashboard-focus" class="lrc-card-grid"></div>
	<div id="lrc-daily-challenge" class="lrc-card" hidden></div>
	<div class="lrc-card" id="lrc-dashboard-status-card">
		<p class="lrc-loading" role="status" id="lrc-dashboard-loading"><?php p($l->t('Loading…')); ?></p>
	</div>
</section>
