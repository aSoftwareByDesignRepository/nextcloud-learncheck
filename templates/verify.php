<?php
/** @var array $_ @var \OCP\IL10N $l */
$result = $_['result'] ?? null;
?>
<section class="lrc-verify" aria-labelledby="lrc-verify-title">
	<h1 id="lrc-verify-title" class="lrc-page-title"><?php p($l->t('Certificate verification')); ?></h1>
	<div class="lrc-card">
		<?php if ($result === null): ?>
			<p class="lrc-badge lrc-badge--danger"><?php p($l->t('Certificate not found or invalid.')); ?></p>
		<?php else: ?>
			<p class="lrc-badge <?php p($result['valid'] ? 'lrc-badge--success' : 'lrc-badge--danger'); ?>">
				<?php p($result['valid'] ? $l->t('Valid certificate') : $l->t('Expired certificate')); ?>
			</p>
			<dl class="lrc-verify__details">
				<dt><?php p($l->t('Certificate')); ?></dt><dd><?php p((string)$result['cert_id']); ?></dd>
				<dt><?php p($l->t('Course')); ?></dt><dd><?php p((string)($result['course_title'] ?? '')); ?></dd>
				<dt><?php p($l->t('Completed')); ?></dt><dd><?php p((string)$result['completed_at']); ?></dd>
				<?php if (!empty($result['expires_at'])): ?>
					<dt><?php p($l->t('Expires')); ?></dt><dd><?php p((string)$result['expires_at']); ?></dd>
				<?php endif; ?>
			</dl>
		<?php endif; ?>
	</div>
</section>
