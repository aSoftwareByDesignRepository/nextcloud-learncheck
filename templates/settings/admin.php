<?php
/**
 * NC admin-settings pointer — real configuration lives inside the app.
 *
 * @var array $_
 * @var \OCP\IL10N $l
 */
?>
<div id="lrc-admin-settings" class="section lrc-nc-admin-settings">
	<h2><?php p($l->t('LearnCheck')); ?></h2>
	<p class="settings-hint">
		<?php p($l->t('LearnCheck is configured inside the app — access, AI, privacy, integrations and license each have their own settings page.')); ?>
	</p>
	<p>
		<a class="lrc-btn lrc-btn--primary" href="<?php p((string)$_['settingsUrl']); ?>">
			<?php p($l->t('Open LearnCheck settings')); ?>
		</a>
	</p>
</div>
