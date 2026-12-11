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

	/** @var string|null captured free-text comment passed to the mapper insert */
	private ?string $insertedComment = null;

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
			$this->insertedComment = $flag->getComment();
			$flag->setId(5);
			return $flag;
		});
		return $mapper;
	}

	public function testFlagAllowlistedCategoryIsReasonTokenAndTextIsComment(): void
	{
		$data = $this->controller(
			['category' => 'unclear', 'reason' => 'Which words are meant?'],
			null,
			$this->capturingMapper(),
		)->flag(21)->getData();
		$this->assertSame(5, $data['flag_id']);
		// reason is VARCHAR(32): token only, never free text (a 2000-char
		// reason 500'd the insert on a real DB — found 2026-12-11).
		$this->assertSame('unclear', $this->insertedReason);
		$this->assertSame('Which words are meant?', $this->insertedComment);
	}

	public function testFlagUnknownCategoryIsDroppedToNeutralToken(): void
	{
		$this->controller(
			['category' => 'spam-injection', 'reason' => 'Broken option'],
			null,
			$this->capturingMapper(),
		)->flag(21);
		$this->assertSame('report', $this->insertedReason);
		$this->assertSame('Broken option', $this->insertedComment);
	}

	public function testFlagWithoutCategoryUsesNeutralTokenAndComment(): void
	{
		$this->controller(
			['reason' => 'No category given'],
			null,
			$this->capturingMapper(),
		)->flag(21);
		$this->assertSame('report', $this->insertedReason);
		$this->assertSame('No category given', $this->insertedComment);
	}

	public function testFlagLongReasonFitsCommentColumn(): void
	{
		$long = str_repeat('ü', 3000);
		$this->controller(
			['category' => 'wrong', 'reason' => $long],
			null,
			$this->capturingMapper(),
		)->flag(21);
		$this->assertSame('wrong', $this->insertedReason);
		$this->assertSame(2000, mb_strlen((string)$this->insertedComment));
	}

	public function testFlagEmptyReasonIsRejectedAndNeverInserted(): void
	{
		$qflags = $this->createMock(QflagMapper::class);
		$qflags->expects($this->never())->method('insert');
		try {
			$this->controller(['reason' => ''], null, $qflags)->flag(21);
			$this->fail('expected ValidationException');
		} catch (\OCA\LearnCheck\Exception\ValidationException $e) {
			$this->assertArrayHasKey('reason', $e->getFields());
		}
	}

	public function testFlagWhitespaceOnlyReasonIsRejectedAndNeverInserted(): void
	{
		$qflags = $this->createMock(QflagMapper::class);
		$qflags->expects($this->never())->method('insert');
		try {
			$this->controller(['reason' => "  \n\t "], null, $qflags)->flag(21);
			$this->fail('expected ValidationException');
		} catch (\OCA\LearnCheck\Exception\ValidationException $e) {
			$this->assertArrayHasKey('reason', $e->getFields());
		}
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

	public function testFlagOverRecentLimitThrows429(): void
	{
		$qflags = $this->createMock(QflagMapper::class);
		$qflags->method('countRecentByUser')->willReturn(10);
		$qflags->expects($this->never())->method('insert');
		try {
			$this->controller(['reason' => 'spam'], null, $qflags)->flag(21);
			$this->fail('expected RateLimitedException');
		} catch (\OCA\LearnCheck\Exception\RateLimitedException $e) {
			$this->assertSame(429, $e->getHttpStatus());
			$this->assertSame('rate_limited', $e->getErrorCode());
		}
	}

	public function testFlagUnderLimitInserts(): void
	{
		$mapper = $this->capturingMapper();
		$mapper->method('countRecentByUser')->willReturn(9);
		$data = $this->controller(['reason' => 'legit'], null, $mapper)->flag(21)->getData();
		$this->assertSame(5, $data['flag_id']);
	}

	public function testReflagIdempotentEvenWhenOverLimit(): void
	{
		$existing = new Qflag();
		$existing->setId(9);
		$qflags = $this->createMock(QflagMapper::class);
		$qflags->method('countRecentByUser')->willReturn(50);
		$qflags->expects($this->never())->method('insert');
		$data = $this->controller(['reason' => 'again'], $existing, $qflags)->flag(21)->getData();
		$this->assertSame(9, $data['flag_id']);
	}
}
