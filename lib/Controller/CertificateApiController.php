<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\CertificatePdfService;
use OCA\LearnCheck\Service\CompletionService;
use OCA\LearnCheck\Db\CompletionMapper;
use OCA\LearnCheck\Exception\NotFoundException;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

/** Certificate wallet and signed PDF artifacts. */
class CertificateApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly CompletionMapper $completions,
		private readonly CompletionService $completionService,
		private readonly CertificatePdfService $pdfs,
		private readonly IURLGenerator $urls,
		private readonly \OCA\LearnCheck\Service\AssignmentAuthorizationService $assignmentAuth,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function wallet(): JSONResponse
	{
		$uid = $this->uid();
		$out = [];
		foreach ($this->completions->findForUser($uid) as $c) {
			if ($c->getCertId() === null || $c->getCertId() === '') {
				continue;
			}
			$out[] = [
				'cert_id' => $c->getCertId(),
				'course_id' => $c->getCourseId(),
				'course_title' => $c->getCourseTitle(),
				'issued_at' => $c->getIssuedAt()?->format('c'),
				'valid_until' => $c->getValidUntil()?->format('c'),
				'expired' => $c->getValidUntil() !== null && $c->getValidUntil() <= new \DateTime(),
				'verify_url' => $this->verifyUrl((string)$c->getCertId()),
				'pdf_url' => $this->urls->linkToRoute('learncheck.certificateApi.pdf', ['certId' => $c->getCertId()]),
				'signature_valid' => $c->getCertSignature() !== null ? $this->completionService->signatureValid($c) : null,
			];
		}
		return $this->json(['certificates' => $out]);
	}

	#[NoAdminRequired]
	public function pdf(string $certId): DataDownloadResponse
	{
		$c = $this->completions->findByCertId($certId);
		$uid = $this->uid();
		// Owner always; manager only for assignments they administer; app
		// admin instance-wide. Uniform 404 for everything else.
		$allowed = $c !== null && (
			$c->getUserId() === $uid
			|| $this->assignmentAuth->canManageAssignmentId($uid, $c->getAssignmentId() !== null ? (int)$c->getAssignmentId() : null)
		);
		if (!$allowed) {
			throw new NotFoundException();
		}
		$pdf = $this->pdfs->build($c, $this->verifyUrl($certId));
		return new DataDownloadResponse($pdf, 'learncheck-certificate-' . $certId . '.pdf', 'application/pdf');
	}

	private function verifyUrl(string $certId): string
	{
		return $this->urls->linkToRouteAbsolute('learncheck.verify.page', ['certId' => $certId]);
	}
}
