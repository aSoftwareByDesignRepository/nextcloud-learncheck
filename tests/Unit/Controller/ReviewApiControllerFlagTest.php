<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\ReviewApiController;
use OCA\LearnCheck\Db\Qflag;
use OCA\LearnCheck\Db\QflagMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Db\ReviewMapper;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\QuestionService;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Test\TestCase;

final class ReviewApiControllerFlagTest extends TestCase
{
	/** @var string|null captured reason passed to the mapper insert */
	private ?string $insertedReason = null;

	private function controller(array $params, ?Qflag $existing = null, ?QflagMapper $qflags = null): ReviewApiController
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $name, $default = null) => $params[$name] ?? $default);

		$question = new Question();
		$question->setId(21);
		$questions = $this->createMock(QuestionService::class);
		$questions->method('requireQuestion')->willReturn($question);

		$qflags ??= $this->createMock(QflagMapper::class);
		$qflags->method('findForUserQuestion')->willReturn($existing);

		return new ReviewApiController(
			$request,
			$session,
			$this->createMock(AccessControlService::class),
			$this->createMock(AttemptService::class),
			$this->createMock(ReviewMapper::class),
			$qflags,
			$this->createMock(QuestionMapper::class),
			$this->createMock(ResponseMapper::class),
			$questions,
			$this->createMock(CourseService::class),
		);
	}

	private function capturingMapper(): QflagMapper
	{
		$mapper = $this->createMock(QflagMapper::class);
		$mapper->method('findForUserQuestion')->willReturn(null);
		$mapper->method('insert')->willReturnCallback(function (Qflag $flag): Qflag {
			$this->insertedReason = $flag->getReason();
			$flag->setId(5);
			return $flag;
		});
		return $mapper;
	}

	public function testFlagAllowlistedCategoryRidesAsReasonPrefix(): void
	{
		$data = $this->controller(
			['category' => 'unclear', 'reason' => 'Which words are meant?'],
			null,
			$this->capturingMapper(),
		)->flag(21)->getData();
		$this->assertSame(5, $data['flag_id']);
		$this->assertSame('unclear: Which words are meant?', $this->insertedReason);
	}

	public function testFlagUnknownCategoryIsDroppedNotStored(): void
	{
		$this->controller(
			['category' => 'spam-injection', 'reason' => 'Broken option'],
			null,
			$this->capturingMapper(),
		)->flag(21);
		$this->assertSame('Broken option', $this->insertedReason);
	}

	public function testFlagWithoutCategoryKeepsPlainReason(): void
	{
		$this->controller(
			['reason' => 'No category given'],
			null,
			$this->capturingMapper(),
		)->flag(21);
		$this->assertSame('No category given', $this->insertedReason);
	}

	public function testFlagIsIdempotentForExistingOpenFlag(): void
	{
		$existing = new Qflag();
		$existing->setId(9);
		$qflags = $this->createMock(QflagMapper::class);
		$qflags->expects($this->never())->method('insert');
		$data = $this->controller(['reason' => 'again'], $existing, $qflags)->flag(21)->getData();
		$this->assertSame(9, $data['flag_id']);
	}
}
