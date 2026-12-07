<?php
/** @var array $_ @var \OCP\IL10N $l */
?>
<section class="lrc-dashboard" aria-labelledby="lrc-dashboard-heading">
	<h2 id="lrc-dashboard-heading" class="lrc-sr-only"><?php p($l->t('Dashboard')); ?></h2>

	<div id="lrc-dashboard-hero" class="lrc-dashboard__hero-zone" aria-live="polite">
		<div class="lrc-hero lrc-home-hero lrc-home-hero--loading">
			<div class="lrc-hero__main">
				<p class="lrc-home-hero__eyebrow"><?php p($l->t('Start')); ?></p>
				<h2 class="lrc-home-hero__title"><?php p($l->t('Loading your next step…')); ?></h2>
				<p class="lrc-home-hero__meta"><?php p($l->t('Your courses and progress are being prepared.')); ?></p>
			</div>
		</div>
	</div>

	<ul id="lrc-dashboard-stats" class="lrc-progress-strip" aria-label="<?php p($l->t('Your learning progress')); ?>" hidden></ul>
	<template id="lrc-shield-icon-template"><?php print_unescaped(\OCA\LearnCheck\Service\IconCatalog::render('shield')); ?></template>

	<div class="lrc-dashboard__grid">
		<section id="lrc-dashboard-due" class="lrc-card lrc-home-card" aria-label="<?php p($l->t('Due work')); ?>"></section>
		<section id="lrc-dashboard-courses" class="lrc-card lrc-home-card" aria-label="<?php p($l->t('Your courses')); ?>"></section>
	</div>

	<details id="lrc-daily-challenge" class="lrc-card lrc-daily-details" hidden>
		<summary class="lrc-daily-details__summary">
			<span class="lrc-daily-details__summary-text"><?php p($l->t('Daily challenge')); ?></span>
			<span class="lrc-daily-details__summary-hint"><?php p($l->t('Optional quick practice')); ?></span>
		</summary>
		<div id="lrc-daily-challenge-body" class="lrc-daily-details__body"></div>
	</details>

	<div class="lrc-card" id="lrc-dashboard-status-card" hidden>
		<p class="lrc-loading" role="status" id="lrc-dashboard-loading"><?php p($l->t('Loading…')); ?></p>
	</div>
</section>
