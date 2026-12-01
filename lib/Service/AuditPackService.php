<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Completion;
use OCA\LearnCheck\Db\CompletionMapper;
use OCA\LearnCheck\Db\Obligation;
use OCP\IURLGenerator;

/**
 * Audit-pack ZIP export (NH-13 / §US-091 AC-3): one archive per assignment
 * giving an auditor proof of instruction, not just proof of a score.
 *
 * Contents:
 *   manifest.json            generator, timestamps, per-file sha256, counts
 *   compliance-matrix.csv    obligation rows + cert proof columns (formula-safe)
 *   compliance-matrix.ods    same rows, spreadsheet-native
 *   content-snapshot.json    current course content + recomputed content_hash
 *   certificates/LRC-*.pdf   one signed certificate PDF per cert completion
 *
 * Tamper-evidence contract: the matrix carries the content_hash frozen into
 * each completion; the snapshot carries the hash recomputed through the
 * exact same algorithm (CompletionService::courseContentHash). A mismatch
 * means the course was edited after issuance — the pack surfaces that as
 * `content_hash_matches_snapshot` per row instead of hiding it. Historical
 * content is not reconstructible (no versioning), and the manifest says so.
 */
class AuditPackService
{
	public function __construct(
		private readonly AccessControlService $access,
		private readonly AssignmentService $assignments,
		private readonly ObligationService $obligations,
		private readonly CompletionMapper $completions,
		private readonly CompletionService $completionService,
		private readonly CourseService $courses,
		private readonly ModuleService $moduleService,
		private readonly CertificatePdfService $certPdfs,
		private readonly OdsBuilder $ods,
		private readonly IURLGenerator $urls,
	) {
	}

	/**
	 * @return array{zip:string,filename:string,certificate_count:int,row_count:int}
	 */
	public function build(string $uid, int $assignmentId): array
	{
		$this->access->assertManager($uid);
		$assignment = $this->assignments->requireEditable($uid, $assignmentId);
		$courseId = (int)$assignment->getCourseId();
		$course = $this->courses->get($courseId);
		if ($course === null) {
			throw new \OCA\LearnCheck\Exception\NotFoundException();
		}

		// ── Snapshot: same hash input the certificates were issued against
		$modules = $this->moduleService->listFor($course->getOwnerUid(), $courseId);
		$currentHash = $this->completionService->courseContentHash($course);
		$snapshotModules = [];
		foreach ($modules as $m) {
			$snapshotModules[] = [
				'id' => (int)$m->getId(),
				'kind' => $m->getKind(),
				'title' => $m->getTitle(),
				'position' => (int)$m->getPosition(),
				'payload_md5' => md5((string)$m->getPayloadJson()),
				'payload_json' => (string)$m->getPayloadJson(),
			];
		}
		$snapshot = [
			'course_id' => $courseId,
			'course_title' => $course->getTitle(),
			'content_hash' => $currentHash,
			'hash_algorithm' => 'sha256(course_id|course_title|module_id:kind:md5(payload_json)|…) — identical to the hash frozen into completion records',
			'modules' => $snapshotModules,
		];

		// ── Matrix rows: obligations + per-user cert proof columns
		$byUser = [];
		foreach ($this->completions->findByCourse($courseId) as $c) {
			$byUser[$c->getUserId()] = $c; // ASC order → latest wins
		}
		$columns = ['user_id', 'status', 'due_at', 'completed_at', 'cycle', 'cert_id', 'score', 'acknowledged_at', 'content_hash', 'content_hash_matches_snapshot'];
		// Fetch once: matrix rows and certificate collection must describe
		// the same point in time.
		$obligationRows = $this->obligations->byAssignment($assignmentId);
		$matrixRows = [];
		foreach ($obligationRows as $o) {
			$matrixRows[] = $this->matrixRow($o, $byUser[$o->getUserId()] ?? null, $currentHash);
		}

		$csvLines = [implode(',', $columns)];
		foreach ($matrixRows as $row) {
			$csvLines[] = implode(',', array_map(
				static fn ($v) => '"' . str_replace('"', '""', CsvFormulaSanitizer::sanitize($v)) . '"',
				$row
			));
		}
		$csv = implode("\r\n", $csvLines) . "\r\n";
		$ods = $this->ods->build([['name' => 'Compliance matrix', 'columns' => $columns, 'rows' => $matrixRows]]);

		// ── Certificate PDFs for cert-tracked completions of obligated users
		$files = [
			'compliance-matrix.csv' => $csv,
			'compliance-matrix.ods' => $ods,
			'content-snapshot.json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n",
		];
		$certCount = 0;
		$seenCerts = [];
		foreach ($obligationRows as $o) {
			$c = $byUser[$o->getUserId()] ?? null;
			if ($c === null) {
				continue;
			}
			$certId = (string)($c->getCertId() ?? '');
			if ($certId === '' || isset($seenCerts[$certId])) {
				continue;
			}
			$seenCerts[$certId] = true;
			$verifyUrl = $this->urls->linkToRouteAbsolute('learncheck.verify.page', ['certId' => $certId]);
			// Filenames derive from the cert id charset [LRC-0-9A-F] only —
			// no user input can ever smuggle a path segment into the ZIP.
			$files['certificates/' . $certId . '.pdf'] = $this->certPdfs->build($c, $verifyUrl);
			$certCount++;
		}

		// ── Manifest last: hashes every other file in the pack
		$fileHashes = [];
		foreach ($files as $path => $content) {
			$fileHashes[] = ['path' => $path, 'sha256' => hash('sha256', $content), 'bytes' => strlen($content)];
		}
		$manifest = [
			'generator' => 'LearnCheck audit pack (NH-13)',
			'format_version' => 1,
			'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'generated_by' => $uid,
			'assignment_id' => $assignmentId,
			'course_id' => $courseId,
			'course_title' => $course->getTitle(),
			'row_count' => count($matrixRows),
			'certificate_count' => $certCount,
			'content_hash_snapshot' => $currentHash,
			'note' => 'content_hash values in the matrix were frozen at issuance. The snapshot reflects course content at export time; a mismatch per row means the course was edited after that completion was issued.',
			'files' => $fileHashes,
		];
		$files['manifest.json'] = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

		return [
			'zip' => self::zip($files),
			'filename' => 'learncheck-audit-pack-' . $assignmentId . '-' . gmdate('Ymd') . '.zip',
			'certificate_count' => $certCount,
			'row_count' => count($matrixRows),
		];
	}

	/** @return list<string> cell values in the canonical column order */
	private function matrixRow(Obligation $o, ?Completion $c, string $currentHash): array
	{
		$certHash = (string)($c?->getContentHash() ?? '');
		return [
			$o->getUserId(),
			$o->getStatus(),
			$o->getWindowDue()?->format('Y-m-d') ?? '',
			$o->getCompletedAt()?->format('c') ?? '',
			(string)(int)$o->getCycle(),
			(string)($c?->getCertId() ?? ''),
			$c !== null && $c->getScore() !== null ? (string)$c->getScore() : '',
			$c?->getAcknowledgedAt()?->format('c') ?? '',
			$certHash,
			$certHash !== '' ? ($certHash === $currentHash ? 'yes' : 'no') : '',
		];
	}

	/**
	 * Assemble a ZIP archive binary. ZipArchive cannot write to memory, so
	 * a temp file is used and always unlinked (same family pattern as the
	 * ODS writer). Paths are caller-controlled and never user input.
	 *
	 * @param array<string,string> $files path => binary content
	 */
	public static function zip(array $files): string
	{
		$tmp = tempnam(sys_get_temp_dir(), 'lrc-pack-');
		if ($tmp === false) {
			throw new \RuntimeException('Could not create a temporary file for the audit pack.');
		}
		try {
			$zip = new \ZipArchive();
			if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
				throw new \RuntimeException('Could not build the audit pack archive.');
			}
			foreach ($files as $path => $content) {
				$zip->addFromString($path, $content);
			}
			$zip->close();
			$binary = file_get_contents($tmp);
			if ($binary === false) {
				throw new \RuntimeException('Could not read the audit pack archive.');
			}
			return $binary;
		} finally {
			@unlink($tmp);
		}
	}
}
