<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Db\Extgate;
use OCA\LearnCheck\Db\ExtgateMapper;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Integration\AzcOrgBridge;
use OCA\LearnCheck\Integration\SiblingApps;
use OCA\LearnCheck\Integration\TasksBridge;
use OCA\LearnCheck\Integration\TicketCheckKbBridge;
use OCA\LearnCheck\Public\DutyTypeGateReadFacade;
use OCA\LearnCheck\Public\LrcCompletionReadFacade;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\CourseService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/** Suite-integration status and external-gate configuration (§10.9). */
class IntegrationApiController extends ApiController
{
	private const KINDS = ['dc_dutytype'];

	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly SiblingApps $siblings,
		private readonly ExtgateMapper $extgates,
		private readonly CourseService $courses,
		private readonly AzcOrgBridge $azcOrg,
		private readonly TicketCheckKbBridge $ticketcheckKb,
		private readonly TasksBridge $tasks,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function status(): JSONResponse
	{
		// Backward-compatible booleans stay in `integrations`; `details` is
		// additive and carries probe reasons so consumers can hide exactly the
		// right affordance instead of inventing their own sibling detection.
		return $this->json([
			'integrations' => $this->siblings->summary(),
			'details' => [
				'azc' => $this->azcOrg->status(),
				'dutycheck' => [
					'app' => $this->siblings->dutycheck(),
					'completion_read' => $this->localFacadeUsable(LrcCompletionReadFacade::class, ['hasCompleted', 'completionFor']),
					'duty_gate_read' => $this->localFacadeUsable(DutyTypeGateReadFacade::class, ['verdictFor']),
					'reason' => $this->siblings->dutycheck() ? null : 'disabled',
				],
				'ticketcheck' => $this->ticketcheckKb->status(),
				'tasks' => $this->tasks->status($this->uid()),
			],
		]);
	}

	/** @param list<string> $methods */
	private function localFacadeUsable(string $class, array $methods): bool
	{
		if (!class_exists($class) || !defined($class . '::FACADE_VERSION')) {
			return false;
		}
		foreach ($methods as $method) {
			if (!method_exists($class, $method)) {
				return false;
			}
		}
		return true;
	}

	#[NoAdminRequired]
	public function listExtgates(): JSONResponse
	{
		$this->access->assertAppAdmin($this->uid());
		return $this->json(['extgates' => array_map(fn (Extgate $g) => $this->out($g), $this->extgates->findAll())]);
	}

	#[NoAdminRequired]
	public function getExtgate(int $extgateId): JSONResponse
	{
		$this->access->assertAppAdmin($this->uid());
		$gate = $this->extgates->findById($extgateId);
		if ($gate === null) {
			throw new NotFoundException();
		}
		return $this->json(['extgate' => $this->out($gate)]);
	}

	#[NoAdminRequired]
	public function createExtgate(): JSONResponse
	{
		$this->access->assertAppAdmin($this->uid());
		$kind = trim((string)$this->request->getParam('kind', ''));
		$extRef = trim((string)$this->request->getParam('ext_ref', ''));
		$courseId = (int)$this->request->getParam('course_id', 0);
		$errors = [];
		if (!in_array($kind, self::KINDS, true)) {
			$errors['kind'] = 'unsupported integration gate kind';
		}
		if ($extRef === '' || strlen($extRef) > 191) {
			$errors['ext_ref'] = 'external reference required (max 191 chars)';
		}
		if ($courseId <= 0) {
			$errors['course_id'] = 'positive course id required';
		}
		if ($errors !== []) {
			throw new ValidationException($errors);
		}
		// The referenced course must exist; use the course service visibility
		// contract so typos and foreign ids fail uniformly.
		$this->courses->requireVisible($this->uid(), $courseId);
		foreach ($this->extgates->findByKindRef($kind, $extRef) as $existing) {
			if ((int)$existing->getCourseId() === $courseId) {
				return $this->json(['extgate' => $this->out($existing), 'deduped' => true], 200);
			}
		}
		$gate = new Extgate();
		$gate->setKind($kind);
		$gate->setExtRef($extRef);
		$gate->setCourseId($courseId);
		$gate->setCreatedAt(new \DateTime());
		$this->extgates->insert($gate);
		return $this->json(['extgate' => $this->out($gate)], 201);
	}

	#[NoAdminRequired]
	public function deleteExtgate(int $extgateId): JSONResponse
	{
		$this->access->assertAppAdmin($this->uid());
		$gate = $this->extgates->findById($extgateId);
		if ($gate === null) {
			throw new NotFoundException();
		}
		$this->extgates->delete($gate);
		return $this->json(['ok' => true]);
	}

	/** @return array<string,mixed>|null */
	private function decodeConfig(?string $raw): ?array
	{
		$decoded = json_decode((string)$raw, true);
		return is_array($decoded) ? $decoded : null;
	}

	private function out(Extgate $gate): array
	{
		return [
			'id' => (int)$gate->getId(),
			'kind' => $gate->getKind(),
			'ext_ref' => $gate->getExtRef(),
			'course_id' => (int)$gate->getCourseId(),
			'config' => $this->decodeConfig($gate->getConfigJson()),
			'created_at' => $gate->getCreatedAt()?->format(\DateTime::ATOM),
		];
	}
}
