<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Activity\ActivityEventService;
use OCA\LearnCheck\Db\Completion;
use OCA\LearnCheck\Db\CompletionMapper;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\Modprog;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Service\CompletionService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\TokenService;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Security\ISecureRandom;
use Test\TestCase;

final class CompletionServiceTest extends TestCase
{
	private function course(): Course
	{
		$course = new Course();
		$course->setId(7);
		$course->setTitle('Safety');
		$course->setOwnerUid('owner');
		$course->setCertTrack(1);
		$course->setCertValidityMonths(null);
		return $course;
	}

	private function service(CompletionMapper $completions, ModuleService $modules, CourseService $courses, IConfig $config, IUserManager $users, ?ActivityEventService $activity = null, ?ILockingProvider $locking = null): CompletionService
	{
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturnCallback(static fn (int $len): string => random_bytes($len));
		$questionMapper = $this->createMock(QuestionMapper::class);
		$questionMapper->method('findByPool')->willReturn([]);
		return new CompletionService($completions, $modules, $courses, new TokenService($random), $config, $questionMapper, $users, $activity, $locking);
	}

	public function testCompletionChainLinksRowsAndSurvivesIdentityErasure(): void
	{
		$course = $this->course();
		$completions = $this->createMock(CompletionMapper::class);
		$modules = $this->createMock(ModuleService::class);
		$courses = $this->createMock(CourseService::class);
		$config = $this->createMock(IConfig::class);
		$users = $this->createMock(IUserManager::class);

		$courses->method('get')->willReturn($course);
		$ackModule = new Module();
		$ackModule->setId(11);
		$ackModule->setCourseId(7);
		$ackModule->setKind('ack');
		$ackModule->setRequired(1);
		$ackModule->setPayloadJson(json_encode(['statement' => 'I have taken note of the training content']));
		$ackProgress = new Modprog();
		$ackProgress->setModuleId(11);
		$ackProgress->setStatus('done');
		$ackProgress->setCompletedAt(new \DateTime('2026-01-02T03:04:05+00:00'));
		$modules->method('listFor')->willReturn([$ackModule]);
		$modules->method('progressMap')->willReturn([11 => $ackProgress]);
		$config->method('getAppValue')->willReturnCallback(function (string $app, string $key, string $default = '') {
			static $pair = null;
			if ($pair === null) {
				$kp = sodium_crypto_sign_keypair();
				$pair = [
					'cert_sign_secret' => base64_encode(sodium_crypto_sign_secretkey($kp)),
					'cert_sign_public' => base64_encode(sodium_crypto_sign_publickey($kp)),
				];
			}
			return $pair[$key] ?? $default;
		});
		$config->method('getSystemValue')->willReturn('instance-secret');
		$user = $this->createMock(IUser::class);
		$user->method('getDisplayName')->willReturn('Alice Example');
		$users->method('get')->willReturn($user);

		$inserted = [];
		$completions->method('insertChained')->willReturnCallback(function (Completion $c, callable $prepare) use (&$inserted) {
			$prepare($c, $inserted === [] ? null : $inserted[array_key_last($inserted)]);
			$c->setId(count($inserted) + 1);
			$inserted[] = $c;
			return $c;
		});
		$completions->method('findForUserCourse')->willReturn(null);

		$activity = $this->createMock(ActivityEventService::class);
		$events = [];
		$activity->method('completionIssued')->willReturnCallback(function (string $uid, int $courseId, string $title) use (&$events): bool {
			$events[] = ['completion', $uid, $courseId, $title];
			return true;
		});
		$activity->method('certificateIssued')->willReturnCallback(function (string $uid, int $courseId, string $title, string $certId) use (&$events): bool {
			$events[] = ['certificate', $uid, $courseId, $title, $certId];
			return true;
		});

		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects($this->exactly(2))->method('acquireLock')->with('learncheck-completion-issue', ILockingProvider::LOCK_EXCLUSIVE, 'completion issue');
		$locking->expects($this->exactly(2))->method('releaseLock')->with('learncheck-completion-issue', ILockingProvider::LOCK_EXCLUSIVE);
		$s = $this->service($completions, $modules, $courses, $config, $users, $activity, $locking);
		$first = $s->evaluate('alice', 7);
		$second = $s->evaluate('bob', 7);

		$this->assertNotNull($first);
		$this->assertNotNull($second);
		$this->assertSame('GENESIS', $first->getPrevHash());
		$this->assertSame($first->getEntryHash(), $second->getPrevHash());
		$this->assertTrue($s->chainValid($first));
		$this->assertTrue($s->signatureValid($first));
		$this->assertSame('Alice Example', $first->getHolderName());
		$this->assertSame('2026-01-02T03:04:05+00:00', $first->getAcknowledgedAt()->format('c'));
		$this->assertSame(substr(hash('sha256', 'I have taken note of the training content'), 0, 16), $first->getAckTextVersion());
		$this->assertSame([
			['completion', 'alice', 7, 'Safety'],
			['certificate', 'alice', 7, 'Safety', $first->getCertId()],
			['completion', 'bob', 7, 'Safety'],
			['certificate', 'bob', 7, 'Safety', $second->getCertId()],
		], $events);

		// Erasure blanks mutable identity columns. Cryptographic proof fields
		// deliberately exclude them, so the certificate remains verifiable
		// without retaining personal data.
		$first->setUserId('');
		$first->setHolderName('');
		$this->assertTrue($s->chainValid($first));
		$this->assertTrue($s->signatureValid($first));
	}

	public function testCourseWithoutRequiredModulesDoesNotCompleteVacuously(): void
	{
		$course = $this->course();
		$course->setCertTrack(0);
		$completions = $this->createMock(CompletionMapper::class);
		$modules = $this->createMock(ModuleService::class);
		$courses = $this->createMock(CourseService::class);
		$config = $this->createMock(IConfig::class);
		$users = $this->createMock(IUserManager::class);
		$courses->method('get')->willReturn($course);
		$modules->method('listFor')->willReturn([]);
		$modules->method('progressMap')->willReturn([]);
		$completions->expects($this->never())->method('insertChained');
		$this->assertNull($this->service($completions, $modules, $courses, $config, $users)->evaluate('alice', 7));
	}

	public function testCertTrackFailsClosedWithoutRequiredAcknowledgement(): void
	{
		$course = $this->course();
		$completions = $this->createMock(CompletionMapper::class);
		$modules = $this->createMock(ModuleService::class);
		$courses = $this->createMock(CourseService::class);
		$config = $this->createMock(IConfig::class);
		$users = $this->createMock(IUserManager::class);
		$courses->method('get')->willReturn($course);
		$modules->method('listFor')->willReturn([]);
		$modules->method('progressMap')->willReturn([]);
		$completions->expects($this->never())->method('insertChained');
		$this->assertNull($this->service($completions, $modules, $courses, $config, $users)->evaluate('alice', 7));
	}

	private function acknowledgementModule(string $statement): Module
	{
		$module = new Module();
		$module->setId(11);
		$module->setCourseId(7);
		$module->setKind('ack');
		$module->setRequired(1);
		$module->setPayloadJson(json_encode(['statement' => $statement]));
		return $module;
	}

	public function testAcknowledgementWithMatchingStatementVersionCompletes(): void
	{
		$statement = 'I have taken note of the training content';
		$module = $this->acknowledgementModule($statement);
		$completions = $this->createMock(CompletionMapper::class);
		$modules = $this->createMock(ModuleService::class);
		$courses = $this->createMock(CourseService::class);
		$config = $this->createMock(IConfig::class);
		$users = $this->createMock(IUserManager::class);
		$modules->method('requireModule')->with('alice', 11)->willReturn($module);
		$modules->method('isUnlocked')->with('alice', $module)->willReturn(true);
		$progress = new Modprog();
		$progress->setStatus('done');
		$modules->expects($this->once())->method('markDone')->with('alice', 11)->willReturn($progress);

		$result = $this->service($completions, $modules, $courses, $config, $users)
			->acknowledge('alice', 11, CompletionService::ackTextVersion($statement));

		$this->assertSame('done', $result->getStatus());
	}

	public function testAcknowledgementWithoutOptionalVersionKeepsLegacyExplicitPath(): void
	{
		$module = $this->acknowledgementModule('I have taken note of the training content');
		$completions = $this->createMock(CompletionMapper::class);
		$modules = $this->createMock(ModuleService::class);
		$courses = $this->createMock(CourseService::class);
		$config = $this->createMock(IConfig::class);
		$users = $this->createMock(IUserManager::class);
		$modules->method('requireModule')->willReturn($module);
		$modules->method('isUnlocked')->willReturn(true);
		$progress = new Modprog();
		$progress->setStatus('done');
		$modules->expects($this->once())->method('markDone')->willReturn($progress);

		$this->assertSame('done', $this->service($completions, $modules, $courses, $config, $users)->acknowledge('alice', 11)->getStatus());
	}

	public function testAcknowledgementStaleStatementVersionFailsClosed(): void
	{
		$module = $this->acknowledgementModule('I have taken note of the training content');
		$completions = $this->createMock(CompletionMapper::class);
		$modules = $this->createMock(ModuleService::class);
		$courses = $this->createMock(CourseService::class);
		$config = $this->createMock(IConfig::class);
		$users = $this->createMock(IUserManager::class);
		$modules->method('requireModule')->willReturn($module);
		$modules->method('isUnlocked')->willReturn(true);
		$modules->expects($this->never())->method('markDone');

		try {
			$this->service($completions, $modules, $courses, $config, $users)->acknowledge('alice', 11, '0000000000000000');
			$this->fail('expected stale statement rejection');
		} catch (DomainException $e) {
			$this->assertSame('ack_statement_stale', $e->getErrorCode());
			$this->assertSame(409, $e->getHttpStatus());
		}
	}

	public function testAcknowledgementVersionCommitsToExactStatementBytes(): void
	{
		$statement = '  I have taken note of the training content  ';
		$module = $this->acknowledgementModule($statement);
		$completions = $this->createMock(CompletionMapper::class);
		$modules = $this->createMock(ModuleService::class);
		$courses = $this->createMock(CourseService::class);
		$config = $this->createMock(IConfig::class);
		$users = $this->createMock(IUserManager::class);
		$modules->method('requireModule')->willReturn($module);
		$modules->method('isUnlocked')->willReturn(true);
		$modules->expects($this->never())->method('markDone');

		try {
			$this->service($completions, $modules, $courses, $config, $users)->acknowledge('alice', 11, CompletionService::ackTextVersion(trim($statement)));
			$this->fail('expected normalized statement version rejection');
		} catch (DomainException $e) {
			$this->assertSame('ack_statement_stale', $e->getErrorCode());
		}
	}

	public function testAcknowledgementMissingStatementFailsClosed(): void
	{
		$module = $this->acknowledgementModule('   ');
		$completions = $this->createMock(CompletionMapper::class);
		$modules = $this->createMock(ModuleService::class);
		$courses = $this->createMock(CourseService::class);
		$config = $this->createMock(IConfig::class);
		$users = $this->createMock(IUserManager::class);
		$modules->method('requireModule')->willReturn($module);
		$modules->method('isUnlocked')->willReturn(true);
		$modules->expects($this->never())->method('markDone');

		try {
			$this->service($completions, $modules, $courses, $config, $users)->acknowledge('alice', 11);
			$this->fail('expected missing statement rejection');
		} catch (DomainException $e) {
			$this->assertSame('ack_statement_missing', $e->getErrorCode());
			$this->assertSame(409, $e->getHttpStatus());
		}
	}

}
