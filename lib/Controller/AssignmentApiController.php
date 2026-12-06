<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\Obligation;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AssignmentService;
use OCA\LearnCheck\Service\ObligationService;
use OCA\LearnCheck\Service\CsvFormulaSanitizer;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * Manager surface: assignments, obligation matrix (R3), CSV export.
 */
class AssignmentApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly AssignmentService $assignments,
		private readonly ObligationService $obligations,
		private readonly IUserManager $userManager,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function index(): JSONResponse
	{
		$out = array_map(
			fn ($a) => $this->out($a),
			$this->assignments->listManageable($this->uid(), $this->boolParam('active', false)),
		);
		return $this->json(['assignments' => $out]);
	}

	#[NoAdminRequired]
	public function create(): JSONResponse
	{
		$this->access->assertManager($this->uid());
		$a = $this->assignments->create($this->uid(), $this->request->getParams());
		return $this->json(['assignment' => $this->out($a)], 201);
	}

	#[NoAdminRequired]
	public function archive(int $assignmentId): JSONResponse
	{
		$this->assignments->archive($this->uid(), $assignmentId);
		return $this->json(['ok' => true]);
	}

	#[NoAdminRequired]
	public function listForCourse(int $courseId): JSONResponse
	{
		$out = array_map(fn ($a) => $this->out($a), $this->assignments->listForCourse($this->uid(), $courseId));
		return $this->json(['assignments' => $out]);
	}

	/**
	 * Compliance matrix (R3): obligations per user for one assignment.
	 */
	#[NoAdminRequired]
	public function matrix(int $assignmentId): JSONResponse
	{
		$assignment = $this->assignments->requireEditable($this->uid(), $assignmentId);
		$rows = [];
		foreach ($this->latestRows((int)$assignment->getId()) as $o) {
			$rows[] = $this->obligationOut($o);
		}
		return $this->json(['assignment' => $this->out($assignment), 'rows' => $rows]);
	}

	/** Learner terminal decline for voluntary invitations (edge 48). */
	#[NoAdminRequired]
	public function decline(int $obligationId): JSONResponse
	{
		$this->access->assertAccess($this->uid());
		$o = $this->obligations->decline($this->uid(), $obligationId);
		return $this->json(['obligation' => $this->obligationOut($o)]);
	}

	/** Manager waiver with actor/time/reason audit stamp. */
	#[NoAdminRequired]
	public function waive(int $obligationId): JSONResponse
	{
		$reason = trim((string)$this->request->getParam('waiver_reason', ''));
		$o = $this->obligations->waive($this->uid(), $obligationId, $reason !== '' ? $reason : null);
		return $this->json(['obligation' => $this->obligationOut($o)]);
	}

	/**
	 * Compliance CSV — formula-injection-safe; manager-only.
	 */
	#[NoAdminRequired]
	public function matrixCsv(int $assignmentId): DataDownloadResponse
	{
		$assignment = $this->assignments->requireEditable($this->uid(), $assignmentId);
		$lines = ['user_id,status,due_at,completed_at'];
		foreach ($this->latestRows((int)$assignment->getId()) as $o) {
			$lines[] = implode(',', array_map(
				fn ($v) => '"' . str_replace('"', '""', CsvFormulaSanitizer::sanitize($v)) . '"',
				[
					$o->getUserId(),
					$o->getStatus(),
					$o->getWindowDue()?->format('Y-m-d') ?? '',
					$o->getCompletedAt()?->format('c') ?? '',
				]
			));
		}
		return new DataDownloadResponse(implode("\r\n", $lines) . "\r\n", 'compliance-' . $assignmentId . '.csv', 'text/csv');
	}

	/** Latest lifecycle row per user; renewal history must not duplicate matrix rows. */
	private function latestRows(int $assignmentId): array
	{
		$latest = [];
		foreach ($this->obligations->byAssignment($assignmentId) as $o) {
			$uid = $o->getUserId();
			$current = $latest[$uid] ?? null;
			if ($current === null
				|| $o->getCycle() > $current->getCycle()
				|| ($o->getCycle() === $current->getCycle() && (int)$o->getId() > (int)$current->getId())) {
				$latest[$uid] = $o;
			}
		}
		return array_values($latest);
	}

	private function obligationOut(Obligation $o): array
	{
		$user = $this->userManager->get($o->getUserId());
		return [
			'id' => $o->getId(),
			'assignment_id' => $o->getAssignmentId(),
			'user_id' => $o->getUserId(),
			'display_name' => $user?->getDisplayName(),
			'status' => $o->getStatus(),
			'window_start' => $o->getWindowStart()?->format('c'),
			'due_at' => $o->getWindowDue()?->format('Y-m-d'),
			'completed_at' => $o->getCompletedAt()?->format('c'),
			'cycle' => $o->getCycle(),
			'declined_at' => $o->getDeclinedAt()?->format('c'),
			'waived_by' => $o->getWaivedBy(),
			'waived_at' => $o->getWaivedAt()?->format('c'),
			'waiver_reason' => $o->getWaiverReason(),
		];
	}

	private function out(Assignment $a): array
	{
		return [
			'id' => $a->getId(),
			'course_id' => $a->getCourseId(),
			'title' => $a->getTitle(),
			'mandatory' => $a->getMandatory() === 1,
			'due_at' => $a->getDueAt()?->format('Y-m-d'),
			'available_from' => $a->getAvailableFrom()?->format('Y-m-d'),
			'recur_months' => $a->getRecurMonths(),
			'renewal_window_days' => $a->getRenewalWindowDays() ?? 60,
			'recur_mode' => $a->getRecurMode() ?? 'rolling',
			'anchor_month' => $a->getAnchorMonth(),
			'active' => $a->getActive() === 1,
		];
	}
}
