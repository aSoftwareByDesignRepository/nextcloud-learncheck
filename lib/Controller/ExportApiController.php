<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AuditPackService;
use OCA\LearnCheck\Service\QuizPrintService;
use OCA\LearnCheck\Service\ReportingService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Proof-export surface: audit-pack ZIP (NH-13) and quiz print PDF (NH-14).
 * Both endpoints are author/manager-gated inside their services — nothing
 * here is learner-reachable.
 */
class ExportApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly AuditPackService $auditPacks,
		private readonly QuizPrintService $quizPrint,
		private readonly ReportingService $reports,
	) {
		parent::__construct($request, $userSession, $access);
	}

	/**
	 * Audit pack: compliance matrix CSV/ODS + certificate PDFs + course
	 * content snapshot as one ZIP. Manager-only, per-assignment.
	 */
	#[NoAdminRequired]
	public function auditPack(int $assignmentId): DataDownloadResponse
	{
		$pack = $this->auditPacks->build($this->uid(), $assignmentId);
		return new DataDownloadResponse($pack['zip'], $pack['filename'], 'application/zip');
	}

	/** R1 — streamed formula-safe CSV transcript, own data only. */
	#[NoAdminRequired]
	public function transcriptCsv(): Response
	{
		$this->access->assertAccess($this->uid());
		$t = $this->reports->transcript($this->uid());
		$rows = [];
		foreach ($t['courses'] as $c) {
			$rows[] = ['course', $c['course_title'] ?? '', '', 'progress', $c['progress_pct'] ?? '', 'readiness:' . ($c['readiness_band'] ?? 'insufficient_data') . ';diagnostic:' . ($c['baseline_final_status'] ?? 'pending_baseline') . ';delta:' . ($c['baseline_final_delta'] ?? '')];
		}
		foreach ($t['attempts'] as $a) {
			$rows[] = [
				'attempt', '', 'pool:' . $a['pool_id'], $a['state'],
				$a['score'] ?? '', $a['submitted_at'] ?? $a['started_at'],
			];
		}
		foreach ($t['certificates'] as $c) {
			$rows[] = [
				'certificate', $c['course_title'] ?? '', $c['cert_id'] ?? '',
				'issued', $c['score'] ?? '', $c['issued_at'],
			];
		}
		$calibration = $t['calibration'] ?? [];
		if ($calibration !== []) {
			$rows[] = [
				'calibration', '', 'confidence_answers', 'evidence',
				$calibration['confidence_answers'] ?? 0,
				'required:' . ($calibration['required_confidence_answers'] ?? 30),
			];
			if (($calibration['sufficient_data'] ?? false)) {
				foreach (($calibration['buckets'] ?? []) as $bucket) {
					$rows[] = [
						'calibration', '', 'confidence:' . ($bucket['label'] ?? $bucket['confidence']), 'bucket',
						$bucket['accuracy'] === null ? '' : round($bucket['accuracy'] * 100, 1),
						'answers:' . $bucket['answers'],
					];
				}
			}
			foreach (($calibration['overconfident_tags'] ?? []) as $tag) {
				$rows[] = [
					'calibration', '', 'tag:' . $tag['tag'], 'overconfident',
					round($tag['high_confidence_accuracy'] * 100, 1),
					'confident_wrong:' . $tag['confident_wrong'] . '/' . $tag['high_confidence_answers'],
				];
			}
		}
		return $this->csvStream(
			'learncheck-transcript.csv',
			['kind', 'course', 'module_or_pool', 'state_or_status', 'score', 'at'],
			$rows,
			['generated_at' => $t['generated_at'], 'scope' => 'self', 'report' => 'R1 learning transcript']
		);
	}

	/** R1 — PDF learning transcript, own data only. */
	#[NoAdminRequired]
	public function transcriptPdf(): Response
	{
		$this->access->assertAccess($this->uid());
		return $this->binaryStream(
			$this->reports->transcriptPdf($this->uid()),
			'learncheck-transcript.pdf',
			'application/pdf'
		);
	}

	/** R2 — pool health CSV, formula-safe and streamed. */
	#[NoAdminRequired]
	public function poolHealthCsv(int $poolId): Response
	{
		$r = $this->reports->poolHealth($this->uid(), $poolId);
		return $this->csvStream(
			'learncheck-pool-health-' . $poolId . '.csv',
			['question_id', 'type', 'stem', 'active', 'n', 'pct_correct', 'sufficient_data', 'needs_review', 'flags', 'flag_users', 'anon_n', 'anon_pct_correct', 'health_flags', 'option_picks'],
			array_map(static function (array $q): array {
				$q['active'] = $q['active'] ? 1 : 0;
				$q['sufficient_data'] = $q['sufficient_data'] ? 1 : 0;
				$q['health_flags'] = implode('|', $q['health_flags'] ?? []);
				$q['option_picks'] = is_array($q['option_picks'] ?? null) ? json_encode($q['option_picks']) : '';
				return $q;
			}, $r['questions']),
			['scope' => 'pool:' . $poolId, 'report' => 'R2 pool health', 'generated_at' => $r['generated_at']]
		);
	}

	/** R3 — assignment-scoped cohort CSV. */
	#[NoAdminRequired]
	public function assignmentReportCsv(int $assignmentId): Response
	{
		$r = $this->reports->assignmentReport($this->uid(), $assignmentId);
		return $this->csvStream(
			'learncheck-assignment-report-' . $assignmentId . '.csv',
			['obligation_id', 'user_id', 'status', 'window_start', 'window_due', 'completed_at', 'cycle', 'completion_id', 'score', 'cert_id', 'issued_at', 'valid_until'],
			$r['rows'],
			['scope' => 'assignment:' . $assignmentId, 'report' => 'R3 cohort report', 'generated_at' => $r['generated_at']]
		);
	}

	/** R3 — assignment-scoped cohort ODS. */
	#[NoAdminRequired]
	public function assignmentReportOds(int $assignmentId): Response
	{
		$r = $this->reports->assignmentReport($this->uid(), $assignmentId);
		$ods = $this->reports->odsDocument(
			'Assignment report',
			['obligation_id', 'user_id', 'status', 'window_start', 'window_due', 'completed_at', 'cycle', 'completion_id', 'score', 'cert_id', 'issued_at', 'valid_until'],
			$r['rows'],
			['scope' => 'assignment:' . $assignmentId, 'report' => 'R3 cohort report', 'generated_at' => $r['generated_at']]
		);
		return $this->binaryStream($ods, 'learncheck-assignment-report-' . $assignmentId . '.ods', 'application/vnd.oasis.opendocument.spreadsheet');
	}

	/** R5 — point-in-time compliance CSV. */
	#[NoAdminRequired]
	public function snapshotCsv(int $assignmentId): Response
	{
		$asOf = $this->strParam('as_of', (new \DateTime())->format('Y-m-d'));
		$r = $this->reports->complianceSnapshot($this->uid(), $assignmentId, $asOf);
		return $this->csvStream(
			'learncheck-compliance-' . $assignmentId . '-' . $r['as_of'] . '.csv',
			['user_id', 'status_as_of', 'due_at', 'completed_at'],
			$r['rows'],
			['scope' => $r['scope'], 'report' => 'R5 point-in-time compliance', 'generated_at' => $r['generated_at']]
		);
	}

	/** R5 — point-in-time compliance ODS. */
	#[NoAdminRequired]
	public function snapshotOds(int $assignmentId): Response
	{
		$asOf = $this->strParam('as_of', (new \DateTime())->format('Y-m-d'));
		$r = $this->reports->complianceSnapshot($this->uid(), $assignmentId, $asOf);
		$ods = $this->reports->odsDocument(
			'Point-in-time compliance',
			['user_id', 'status_as_of', 'due_at', 'completed_at'],
			$r['rows'],
			['scope' => $r['scope'], 'report' => 'R5 point-in-time compliance', 'generated_at' => $r['generated_at']]
		);
		return $this->binaryStream($ods, 'learncheck-compliance-' . $assignmentId . '-' . $r['as_of'] . '.ods', 'application/vnd.oasis.opendocument.spreadsheet');
	}

	/** R4 — compliance dashboard CSV (one row per assignment). */
	#[NoAdminRequired]
	public function complianceCsv(): Response
	{
		$r = $this->reports->complianceDashboard($this->uid());
		$rows = array_map(static function (array $a): array {
			return [
				'assignment_id' => $a['assignment_id'],
				'course_id' => $a['course_id'],
				'title' => $a['title'],
				'course_title' => $a['course_title'],
				'active' => $a['active'] ? 1 : 0,
				'due_at' => $a['due_at'] ?? '',
				'red' => $a['rag']['red'],
				'amber' => $a['rag']['amber'],
				'green' => $a['rag']['green'],
				'status_counts' => json_encode($a['status_counts'], JSON_UNESCAPED_SLASHES),
				'overdue_by_team' => json_encode($a['overdue_by_team'], JSON_UNESCAPED_SLASHES),
			];
		}, $r['assignments']);
		return $this->csvStream(
			'learncheck-compliance-dashboard.csv',
			['assignment_id', 'course_id', 'title', 'course_title', 'active', 'due_at', 'red', 'amber', 'green', 'status_counts', 'overdue_by_team'],
			$rows,
			['scope' => 'manager-compliance-dashboard', 'report' => 'R4 compliance dashboard', 'generated_at' => $r['generated_at']]
		);
	}

	/** R4 — compliance dashboard ODS. */
	#[NoAdminRequired]
	public function complianceOds(): Response
	{
		$r = $this->reports->complianceDashboard($this->uid());
		// Keep ODS rows rectangular without weakening the CSV contract.
		$rows = [];
		foreach ($r['assignments'] as $a) {
			$rows[] = [
				$a['assignment_id'], $a['course_id'], $a['title'], $a['course_title'], $a['active'] ? 1 : 0,
				$a['due_at'] ?? '', $a['rag']['red'], $a['rag']['amber'], $a['rag']['green'],
				json_encode($a['status_counts'], JSON_UNESCAPED_SLASHES), json_encode($a['overdue_by_team'], JSON_UNESCAPED_SLASHES),
			];
		}
		$ods = $this->reports->odsDocument(
			'Compliance dashboard',
			['assignment_id', 'course_id', 'title', 'course_title', 'active', 'due_at', 'red', 'amber', 'green', 'status_counts', 'overdue_by_team'],
			$rows,
			['scope' => 'manager-compliance-dashboard', 'report' => 'R4 compliance dashboard', 'generated_at' => $r['generated_at']]
		);
		return $this->binaryStream($ods, 'learncheck-compliance-dashboard.ods', 'application/vnd.oasis.opendocument.spreadsheet');
	}

	/** R6 — certificate registry CSV. */
	#[NoAdminRequired]
	public function certificateRegistryCsv(): Response
	{
		$r = $this->reports->certificateRegistry($this->uid());
		return $this->csvStream(
			'learncheck-certificate-registry.csv',
			['id', 'user_id', 'assignment_id', 'course_id', 'course_title', 'score', 'cert_id', 'issued_at', 'valid_until', 'acknowledged_at', 'verify_url'],
			$r['rows'],
			['scope' => 'certificate-registry', 'report' => 'R6 certificate registry', 'generated_at' => $r['generated_at']]
		);
	}

	/**
	 * Stream CSV rows directly in the HTTP callback. Rows are yielded one at
	 * a time instead of concatenating the export into one large PHP string.
	 *
	 * @param list<string> $columns
	 * @param iterable<array<string,mixed>|list<mixed>> $rows
	 * @param array<string,mixed> $metadata
	 */
	private function csvStream(string $filename, array $columns, iterable $rows, array $metadata): Response
	{
		$lines = (static function () use ($columns, $rows, $metadata): \Generator {
			foreach (ReportingService::iterCsvLines($columns, $rows, $metadata) as $line) {
				yield $line . "\r\n";
			}
		})();
		$response = new class($lines) extends Response implements ICallbackResponse {
			public function __construct(private readonly \Traversable $lines)
			{
				parent::__construct();
			}

			public function callback(IOutput $output): void
			{
				foreach ($this->lines as $line) {
					$output->setOutput($line);
				}
			}
		};
		$this->downloadHeaders($response, $filename, 'text/csv; charset=utf-8');
		return $response;
	}

	private function binaryStream(string $content, string $filename, string $mime): Response
	{
		$stream = fopen('php://temp/maxmemory:1048576', 'w+');
		if ($stream === false) {
			throw new \RuntimeException('Could not create export stream.');
		}
		fwrite($stream, $content);
		rewind($stream);
		return $this->resourceStream($stream, $filename, $mime);
	}

	/** @param resource $stream */
	private function resourceStream($stream, string $filename, string $mime): Response
	{
		$response = new StreamResponse($stream);
		$this->downloadHeaders($response, $filename, $mime);
		return $response;
	}

	private function downloadHeaders(Response $response, string $filename, string $mime): void
	{
		$response->addHeader('Content-Type', $mime);
		$response->addHeader('Content-Disposition', 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"');
		$response->addHeader('X-Accel-Buffering', 'no');
	}

	/**
	 * Quiz print: two-part PDF (question sheets + detachable answer key).
	 * ?count=N (1..200, default all active) &order=position|random &seed=…
	 */
	#[NoAdminRequired]
	public function quizPrintPdf(int $poolId): DataDownloadResponse
	{
		$count = $this->intParam('count');
		$order = $this->strParam('order', 'position');
		$seedRaw = $this->strParam('seed', '');
		$result = $this->quizPrint->build($this->uid(), $poolId, $count, $order, $seedRaw !== '' ? $seedRaw : null);
		$filename = 'learncheck-quiz-print-' . $poolId
			. ($result['seed'] !== null ? '-' . $result['seed'] : '')
			. '.pdf';
		return new DataDownloadResponse($result['pdf'], $filename, 'application/pdf');
	}
}
