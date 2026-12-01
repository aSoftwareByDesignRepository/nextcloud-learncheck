<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\CsvFormulaSanitizer;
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

	/** R6 — GDPR export of everything stored about me (JSON). */
	#[NoAdminRequired]
	public function gdprExport(): DataDownloadResponse
	{
		$this->access->assertAccess($this->uid());
		$data = $this->reports->gdprExport($this->uid());
		return new DataDownloadResponse(
			json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
			'learncheck-gdpr-export.json',
			'application/json'
		);
	}

	/** R1 — my transcript as CSV (attempts + certificates). */
	#[NoAdminRequired]
	public function transcriptCsv(): DataDownloadResponse
	{
		$this->access->assertAccess($this->uid());
		$t = $this->reports->transcript($this->uid());
		$lines = ['kind,course,module_or_pool,state_or_status,score,at'];
		foreach ($t['attempts'] as $a) {
			$lines[] = $this->csvRow([
				'attempt', '', 'pool:' . $a['pool_id'], $a['state'],
				$a['score'] ?? '', $a['submitted_at'] ?? $a['started_at'],
			]);
		}
		foreach ($t['certificates'] as $c) {
			$lines[] = $this->csvRow([
				'certificate', $c['course_title'] ?? '', $c['cert_id'] ?? '',
				'issued', $c['score'] ?? '', $c['issued_at'],
			]);
		}
		return new DataDownloadResponse(
			implode("\r\n", $lines) . "\r\n",
			'learncheck-transcript.csv',
			'text/csv'
		);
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

	/** R5 — admin usage report. */
	#[NoAdminRequired]
	public function usage(): JSONResponse
	{
		return new JSONResponse($this->reports->usage($this->uid()));
	}

	private function csvRow(array $cells): string
	{
		return implode(',', array_map(
			static fn ($v) => '"' . str_replace('"', '""', CsvFormulaSanitizer::sanitize($v)) . '"',
			$cells
		));
	}
}
