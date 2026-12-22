<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\CertificateApiController;
use OCA\LearnCheck\Db\Completion;
use OCA\LearnCheck\Db\CompletionMapper;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AssignmentAuthorizationService;
use OCA\LearnCheck\Service\CertificatePdfService;
use OCA\LearnCheck\Service\CompletionService;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use Test\TestCase;

/**
 * Certificate PDF access: owner always; a manager only for assignments they
 * administer; everybody else uniform-404 (never an existence oracle).
 */
final class CertificateApiControllerTest extends TestCase
{
	private function controller(string $sessionUid, ?Completion $completion, bool $canManage): CertificateApiController
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($sessionUid);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$completions = $this->createMock(CompletionMapper::class);
		$completions->method('findByCertId')->with('LRC-ABC')->willReturn($completion);
		$auth = $this->createMock(AssignmentAuthorizationService::class);
		$auth->method('canManageAssignmentId')->willReturn($canManage);
		$pdfs = $this->createMock(CertificatePdfService::class);
		$pdfs->method('build')->willReturn('%PDF-1.4');
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.example/verify/LRC-ABC');
		return new CertificateApiController(
			$this->createMock(IRequest::class),
			$session,
			$this->createMock(AccessControlService::class),
			$completions,
			$this->createMock(CompletionService::class),
			$pdfs,
			$urls,
			$auth,
		);
	}

	private function completion(string $owner, ?int $assignmentId): Completion
	{
		$c = new Completion();
		$c->setUserId($owner);
		$c->setCourseId(7);
		$c->setAssignmentId($assignmentId);
		$c->setCertId('LRC-ABC');
		return $c;
	}

	public function testOwnerCanDownload(): void
	{
		$res = $this->controller('alice', $this->completion('alice', 5), false)->pdf('LRC-ABC');
		self::assertInstanceOf(DataDownloadResponse::class, $res);
	}

	public function testManagerOfThatAssignmentCanDownload(): void
	{
		$res = $this->controller('mgr', $this->completion('alice', 5), true)->pdf('LRC-ABC');
		self::assertInstanceOf(DataDownloadResponse::class, $res);
	}

	public function testForeignManagerGetsUniform404(): void
	{
		$this->expectException(NotFoundException::class);
		$this->controller('mgr', $this->completion('alice', 5), false)->pdf('LRC-ABC');
	}

	public function testUnknownCertificateGetsUniform404(): void
	{
		$this->expectException(NotFoundException::class);
		$this->controller('mgr', null, true)->pdf('LRC-ABC');
	}
}
