<?php

declare(strict_types=1);

/**
 * LearnCheck license host wrapper. The shared family license page owns the
 * markup; this file only adapts LearnCheck's LRC2 state and derived seat
 * meter. Seats are not manually assigned here: org-tier seats are distinct
 * users with active obligations (spec §13.4), so the management table is
 * deliberately hidden and the meter is read-only.
 *
 * @var array $_
 */

$state = is_array($_['licenseState'] ?? null) ? $_['licenseState'] : null;
$meter = is_array($_['seatMeter'] ?? null) ? $_['seatMeter'] : [];
$cap = $meter['cap'] ?? null;

$_['license'] = $state === null ? null : [
	'active' => !empty($state['valid']),
	'cryptographicallyValid' => true,
	'dateValid' => (string)($state['validUntil'] ?? '') !== '',
	'validUntil' => (string)($state['validUntil'] ?? ''),
	'customerId' => (string)($state['customerId'] ?? ''),
];
$_['productCode'] = 'LRC2';
$_['companionText'] = 'the LearnCheck mobile companion';
$_['seatAppName'] = 'the LearnCheck mobile companion';
$_['mobileSeatsUsed'] = (int)($meter['used'] ?? 0);
$_['mobileSeatsLimit'] = $cap === null ? 0 : (int)$cap;
$_['mobileSeatsUnlimited'] = $cap === null && !empty($meter['licensed']);
$_['mobileSeats'] = [];
$_['showMobileSeats'] = true;
$_['mobileSeatsReadonly'] = true;
$_['showTerminal'] = false;
$_['instanceBound'] = false;
$_['apiLicenseUrl'] = (string)($_['apiLicenseUrl'] ?? '');
$_['apiClearLicenseUrl'] = (string)($_['apiClearLicenseUrl'] ?? '');
$_['apiSeatsUrl'] = '';
$_['apiSeatsBatchUrl'] = '';
$_['apiRemoveSeatUrl'] = '';
$_['apiSearchUsersUrl'] = '';
$_['licenseRenewMailto'] = 'mailto:info@software-by-design.de?subject=' . rawurlencode('LearnCheck companion license');
$_['productsUrl'] = 'https://nextcloud.software-by-design.de/';

$seatsOver = !empty($meter['over']) && !empty($meter['licensed']);
$seatCap = $cap === null ? 0 : (int)$cap;
$seatUsed = (int)($meter['used'] ?? 0);

include __DIR__ . '/common/license-page.php';
?>
<?php if ($seatsOver): ?>
<aside class="lrc-license-callout lrc-license-callout--warning lrc-license-section" role="alert" aria-labelledby="lrc-seat-over-title">
	<div class="lrc-license-callout__body">
		<h2 id="lrc-seat-over-title" class="lrc-license-callout__title"><?php p($l->t('Seat count exceeded')); ?></h2>
		<p class="lrc-license-callout__text"><?php p($l->t('%1$d people currently hold active obligations but the license covers %2$d seats. Learners are never locked out mid-obligation — please renew with a higher seat count to stay within the license terms.', [$seatUsed, $seatCap])); ?></p>
		<div class="lrc-license-callout__actions">
			<a href="<?php p($_['licenseRenewMailto']); ?>" class="lrc-license-btn lrc-license-btn--secondary lrc-license-btn--sm"><?php p($l->t('Purchase or renew license')); ?></a>
		</div>
	</div>
</aside>
<?php endif; ?>
<section class="lrc-card lrc-license-section" aria-labelledby="lrc-seat-model-heading">
	<h2 id="lrc-seat-model-heading"><?php p($l->t('How seats are counted')); ?></h2>
	<p><?php p($l->t('One seat is a distinct user with at least one active assignment obligation. Free web learners without assignments do not consume seats. Education licenses are unlimited; org licenses show a warning when the meter exceeds the licensed count, but learners are never locked out mid-obligation.')); ?></p>
</section>
