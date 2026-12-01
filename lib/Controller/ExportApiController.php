<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AuditPackService;
use OCA\LearnCheck\Service\QuizPrintService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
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
