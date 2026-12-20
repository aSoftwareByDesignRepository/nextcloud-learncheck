<?php
/**
 * Settings sub-page: Transfer configuration (test → production).
 * Two cards — Export (passphrase → .nctransfer download) and Import
 * (mode → file → passphrase → mandatory dry-run → confirm) — plus the
 * "Last transfer" receipt line. The report dialog is a native <dialog>.
 *
 * Synced from apps/_shared/config-transfer — do not edit app-side.
 *
 * @var array $_
 * @var \OCP\IL10N $l
 */
$isSystemAdmin = !empty($_['isSystemAdmin']);
$lastReceipt = is_array($_['transferLastReceipt'] ?? null) ? $_['transferLastReceipt'] : null;
?>
<div class="lrc-page-stack">
<section class="lrc-card lrc-section" aria-labelledby="lrc-xfer-export-h" id="lrc-transfer-export-card">
	<header class="lrc-section__header">
		<div>
			<h2 id="lrc-xfer-export-h"><?php p($l->t('Export configuration')); ?></h2>
			<p class="lrc-section__sub"><?php p(!empty($_['transferExportBlurb']) ? (string)$_['transferExportBlurb'] : $l->t('Download all settings, catalogues and business data as one encrypted file — then import it on your production instance.')); ?></p>
		</div>
	</header>
	<div class="lrc-callout lrc-callout--info" role="note">
		<p><strong><?php p($l->t('Secrets are never included.')); ?></strong>
		<?php p($l->t('Passwords, tokens and salts stay on this instance — the file is encrypted and still does not carry them. It does contain user and group names: handle it like personal data.')); ?></p>
	</div>
	<form id="lrc-transfer-export-form" class="lrc-form" novalidate>
		<div class="lrc-form-row">
			<label for="lrc-transfer-passphrase"><?php p($l->t('Encryption passphrase')); ?></label>
			<div class="lrc-input-group">
				<input type="password" id="lrc-transfer-passphrase" name="passphrase" autocomplete="new-password" required minlength="12" aria-describedby="lrc-transfer-passphrase-hint lrc-transfer-passphrase-strength">
				<button type="button" class="lrc-btn lrc-btn--ghost" id="lrc-transfer-passphrase-toggle" aria-pressed="false"><?php p($l->t('Show')); ?></button>
				<button type="button" class="lrc-btn lrc-btn--secondary" id="lrc-transfer-passphrase-generate"><?php p($l->t('Generate')); ?></button>
			</div>
			<p class="lrc-form-row__hint" id="lrc-transfer-passphrase-hint"><?php p($l->t('At least 12 characters. Without this passphrase the file cannot be restored — store it safely.')); ?></p>
			<p class="lrc-form-row__hint lrc-transfer-strength" id="lrc-transfer-passphrase-strength" role="status" aria-live="polite"></p>
		</div>
		<div class="lrc-actions">
			<button type="submit" class="lrc-btn lrc-btn--primary" id="lrc-transfer-export-btn">
				<?php p($l->t('Download encrypted transfer file')); ?>
			</button>
		</div>
	</form>
</section>

<section class="lrc-card lrc-section" aria-labelledby="lrc-xfer-import-h" id="lrc-transfer-import-card">
	<header class="lrc-section__header">
		<div>
			<h2 id="lrc-xfer-import-h"><?php p($l->t('Import configuration')); ?></h2>
			<p class="lrc-section__sub"><?php p($l->t('Pick a transfer file, enter its passphrase, review the preview — then confirm. Nothing is written before you confirm.')); ?></p>
		</div>
	</header>
	<?php if ($lastReceipt !== null): ?>
	<p class="lrc-transfer-last" id="lrc-transfer-last">
		<?php p($l->t('Last transfer')); ?>:
		<strong><?php p((string)($lastReceipt['at'] ?? '—')); ?></strong>
		· <?php
			$transferMode = (string)($lastReceipt['mode'] ?? '');
			if ($transferMode === 'merge') {
				p($l->t('Merge'));
			} elseif ($transferMode === 'replace') {
				p($l->t('Replace'));
			} else {
				p($transferMode !== '' ? $transferMode : '—');
			}
		?>
		· <?php p(($lastReceipt['result'] ?? '') === 'applied' ? $l->t('applied') : $l->t('failed')); ?>
		<?php if (($lastReceipt['snapshotId'] ?? null) !== null): ?>
			· <?php p($l->t('undo via snapshot')); ?> <code><?php p((string)$lastReceipt['snapshotId']); ?></code>
		<?php endif; ?>
	</p>
	<?php endif; ?>
	<form id="lrc-transfer-import-form" class="lrc-form" novalidate>
		<fieldset class="lrc-form-row lrc-fieldset" aria-describedby="lrc-transfer-replace-hint">
			<legend><?php p($l->t('Mode')); ?></legend>
			<div class="lrc-choice-cards">
				<label class="lrc-choice-card">
					<input type="radio" name="mode" value="merge" checked>
					<span class="lrc-choice-card__copy">
						<span class="lrc-choice-card__title"><?php p($l->t('Merge')); ?></span>
						<span class="lrc-choice-card__hint"><?php p($l->t('add and update; nothing is deleted')); ?></span>
					</span>
				</label>
				<label class="lrc-choice-card lrc-choice-card--danger">
					<input type="radio" name="mode" value="replace" <?php if (!$isSystemAdmin): ?>disabled<?php endif; ?>>
					<span class="lrc-choice-card__copy">
						<span class="lrc-choice-card__title"><?php p($l->t('Replace')); ?></span>
						<span class="lrc-choice-card__hint"><?php p($l->t('make identical to the file; prod-only rows are deleted')); ?></span>
					</span>
				</label>
			</div>
			<p class="lrc-form-row__hint" id="lrc-transfer-replace-hint">
				<?php if ($isSystemAdmin): ?>
					<?php p($l->t('Replace needs maintenance mode ON (occ maintenance:mode --on) — you will type REPLACE in the preview to confirm.')); ?>
				<?php else: ?>
					<?php p($l->t('Replace is available to Nextcloud system administrators only.')); ?>
				<?php endif; ?>
			</p>
		</fieldset>
		<div class="lrc-form-row">
			<label id="lrc-transfer-file-label" for="lrc-transfer-file"><?php p($l->t('Transfer file')); ?></label>
			<div class="lrc-transfer-dropzone" id="lrc-transfer-dropzone"
				role="button" tabindex="0"
				aria-labelledby="lrc-transfer-file-label"
				aria-describedby="lrc-transfer-file-name">
				<?php /* IconCatalog 'upload' is not synced into every consumer — inline the same Lucide stroke. */ ?>
				<svg class="lrc-transfer-dropzone__icon" aria-hidden="true" focusable="false" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" x2="12" y1="3" y2="15"/></svg>
				<span class="lrc-transfer-dropzone__title"><?php p($l->t('Transfer file')); ?></span>
				<span class="lrc-transfer-dropzone__subtitle" id="lrc-transfer-file-name" role="status" aria-live="polite"><?php p($l->t('Pick a transfer file, enter its passphrase, review the preview — then confirm. Nothing is written before you confirm.')); ?></span>
			</div>
			<input type="file" id="lrc-transfer-file" name="file" accept=".nctransfer,application/json" class="lrc-visually-hidden" tabindex="-1">
		</div>
		<div class="lrc-form-row">
			<label for="lrc-transfer-import-passphrase"><?php p($l->t('File passphrase')); ?></label>
			<div class="lrc-input-group">
				<input type="password" id="lrc-transfer-import-passphrase" name="import_passphrase" autocomplete="off">
				<button type="button" class="lrc-btn lrc-btn--ghost" id="lrc-transfer-import-passphrase-toggle" aria-pressed="false"><?php p($l->t('Show')); ?></button>
			</div>
		</div>
		<div id="lrc-transfer-import-status" class="lrc-form-row__hint" role="status" aria-live="polite"></div>
	</form>
</section>
</div>

<dialog id="lrc-transfer-report" class="lrc-dialog lrc-transfer-report" aria-labelledby="lrc-transfer-report-h">
	<div class="lrc-dialog__body">
		<h3 id="lrc-transfer-report-h"><?php p($l->t('Import preview')); ?></h3>
		<p id="lrc-transfer-report-verdict" class="lrc-transfer-report__verdict"></p>
		<p id="lrc-transfer-report-file" class="lrc-form-row__hint"></p>
		<div id="lrc-transfer-report-groups"></div>
	</div>
	<footer class="lrc-dialog__footer">
		<div id="lrc-transfer-replace-confirm" class="lrc-form-row" hidden>
			<label for="lrc-transfer-replace-token"><?php p($l->t('Type REPLACE to confirm')); ?></label>
			<input type="text" id="lrc-transfer-replace-token" autocomplete="off" spellcheck="false" placeholder="REPLACE">
		</div>
		<div class="lrc-actions">
			<button type="button" class="lrc-btn lrc-btn--secondary" id="lrc-transfer-cancel" value="cancel"><?php p($l->t('Cancel')); ?></button>
			<button type="button" class="lrc-btn lrc-btn--primary" id="lrc-transfer-confirm"><?php p($l->t('Apply import')); ?></button>
		</div>
	</footer>
</dialog>

<dialog id="lrc-transfer-progress" class="lrc-dialog" aria-labelledby="lrc-transfer-progress-h" aria-live="polite">
	<div class="lrc-dialog__body">
		<h3 id="lrc-transfer-progress-h"><?php p($l->t('Applying import')); ?></h3>
		<progress id="lrc-transfer-progress-bar" max="100" value="0"></progress>
		<p id="lrc-transfer-progress-text"><?php p($l->t('Starting…')); ?></p>
		<p class="lrc-form-row__hint"><?php p($l->t('You can close this — the result is saved and shown under “Last transfer”.')); ?></p>
	</div>
</dialog>

<div id="lrc-transfer-result-live" class="lrc-visually-hidden" role="status" aria-live="polite"></div>
