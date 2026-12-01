<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\ReportingService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Reporting API (§10.9c, R1–R7). Every payload is uid-scoped or
 * role-gated; CSV downloads are formula-injection-safe.
 */
class ReportApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly ReportingService $reports,
	) {
		parent::__construct($request, $userSession, $access);
	}

	/** R1 — my transcript + certificate wallet. */
	#[NoAdminRequired]
	public function transcript(): JSONResponse
	{
		$this->access->assertAccess($this->uid());
		return new JSONResponse($this->reports->transcript($this->uid()));
	}

	/** Legacy JSON view of the GDPR export (kept for existing clients). */
	#[NoAdminRequired]
	public function gdprExport(): DataDownloadResponse
	{
		$this->access->assertAccess($this->uid());
		$data = $this->reports->gdprExport($this->uid());
		return new DataDownloadResponse(
			json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			'learncheck-gdpr-export.json',
			'application/json'
		);
	}

	/** R1b — GDPR export of everything stored about me (JSON + CSV ZIP). */
	#[NoAdminRequired]
	public function gdprExportZip(): DataDownloadResponse
	{
		$this->access->assertAccess($this->uid());
		$export = $this->reports->gdprExportZip($this->uid());
		return new DataDownloadResponse($export['zip'], $export['filename'], 'application/zip');
	}

	/** R2 — author pool-health report. */
	#[NoAdminRequired]
	public function poolHealth(int $poolId): JSONResponse
	{
		return new JSONResponse($this->reports->poolHealth($this->uid(), $poolId));
	}

	/** R7 — cohort report (per-user course progress). */
	#[NoAdminRequired]
	public function cohort(int $courseId): JSONResponse
	{
		return new JSONResponse($this->reports->cohort($this->uid(), $courseId));
	}

	/** R4 — point-in-time compliance snapshot (?as_of=YYYY-MM-DD). */
	#[NoAdminRequired]
	public function snapshot(int $assignmentId): JSONResponse
	{
		$asOf = $this->strParam('as_of', (new \DateTime())->format('Y-m-d'));
		return new JSONResponse($this->reports->complianceSnapshot($this->uid(), $assignmentId, $asOf));
	}

	/** R3 — assignment-scoped cohort report (the only named-learner report). */
	#[NoAdminRequired]
	public function assignmentReport(int $assignmentId): JSONResponse
	{
		return new JSONResponse($this->reports->assignmentReport($this->uid(), $assignmentId));
	}

	/** R4 — manager compliance dashboard. */
	#[NoAdminRequired]
	public function complianceDashboard(): JSONResponse
	{
		return new JSONResponse($this->reports->complianceDashboard($this->uid()));
	}

	/** R6 — certificate registry. */
	#[NoAdminRequired]
	public function certificateRegistry(): JSONResponse
	{
		return new JSONResponse($this->reports->certificateRegistry($this->uid()));
	}

	/** R5 — admin usage report. */
	#[NoAdminRequired]
	public function usage(): JSONResponse
	{
		return new JSONResponse($this->reports->usage($this->uid()));
	}

}
