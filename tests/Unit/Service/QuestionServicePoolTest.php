<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\ScoringService;
use Test\TestCase;

final class QuestionServicePoolTest extends TestCase
{
	private PoolMapper $pools;
	private QuestionMapper $questionMapper;
	private CourseService $courses;
	private QuestionService $service;

	protected function setUp(): void
	{
		$this->pools = $this->createMock(PoolMapper::class);
		$this->questionMapper = $this->createMock(QuestionMapper::class);
		$this->courses = $this->createMock(CourseService::class);
		$this->service = new QuestionService(
			$this->pools,
			$this->questionMapper,
			new ScoringService(),
			$this->courses,
		);
	}

	private function pool(): Pool
	{
		$pool = new Pool();
		$pool->setId(11);
		$pool->setCourseId(7);
		$pool->setTitle('Original');
		$pool->setFeedback('immediate');
		$pool->setRecallFirst(0);
		return $pool;
	}

	public function testListQuestionsRequiresEditAccessForAuthoringPayloads(): void
	{
		$this->pools->method('findById')->with(11)->willReturn($this->pool());
		$this->courses->expects($this->once())->method('requireEditable')->with('author1', 7);
		$this->questionMapper->expects($this->once())->method('findByPool')->with(11)->willReturn([]);
		$this->assertSame([], $this->service->listQuestions('author1', 11, true));
	}

	public function testUpdatePoolPersistsEditableFields(): void
	{
		$pool = $this->pool();
		$this->pools->method('findById')->with(11)->willReturn($pool);
		$this->courses->expects($this->once())->method('requireEditable')->with('author1', 7);
		$this->pools->expects($this->once())->method('update')->willReturnCallback(static function (Pool $updated): Pool {
			self::assertSame('Renamed', $updated->getTitle());
			self::assertSame('Notes', $updated->getDescription());
			self::assertSame(1, $updated->getRecallFirst());
			self::assertSame('deferred', $updated->getFeedback());
			self::assertSame(12, $updated->getSessionCap());
			self::assertNotNull($updated->getUpdatedAt());
			return $updated;
		});

		$out = $this->service->updatePool('author1', 11, [
			'title' => ' Renamed ',
			'description' => 'Notes',
			'recall_first' => 1,
			'feedback' => 'deferred',
			'session_cap' => 12,
		]);
		$this->assertSame('Renamed', $out->getTitle());
	}

	public function testUpdatePoolRejectsUnknownFeedbackMode(): void
	{
		$this->pools->method('findById')->with(11)->willReturn($this->pool());
		$this->pools->expects($this->never())->method('update');
		$this->expectException(ValidationException::class);
		$this->service->updatePool('author1', 11, ['feedback' => 'instant']);
	}

	public function testUpdatePoolRejectsWhitespaceTitleWithoutWrite(): void
	{
		$this->pools->method('findById')->with(11)->willReturn($this->pool());
		$this->pools->expects($this->never())->method('update');
		$this->expectException(ValidationException::class);
		$this->service->updatePool('author1', 11, ['title' => " \t "]);
	}

	public function testFormEncodedFalseDisablesRecallFirst(): void
	{
		$pool = $this->pool();
		$pool->setRecallFirst(1);
		$this->pools->method('findById')->with(11)->willReturn($pool);
		$this->pools->expects($this->once())->method('update')->willReturnCallback(static function (Pool $updated): Pool {
			self::assertSame(0, $updated->getRecallFirst());
			return $updated;
		});

		$this->service->updatePool('author1', 11, ['recall_first' => 'false']);
	}

	public function testCreatePoolRejectsInvalidFeedbackAndSessionCap(): void
	{
		$this->courses->method('requireEditable');
		$this->pools->expects($this->never())->method('insert');
		$this->expectException(ValidationException::class);
		$this->service->createPool('author1', 7, [
			'title' => 'Pool',
			'feedback' => 'instant',
			'session_cap' => 0,
		]);
	}

	public function testCreateAndUpdateQuestionPersistTopLevelMnemonicColumn(): void
	{
		$pool = $this->pool();
		$this->pools->method('findById')->with(11)->willReturn($pool);
		$payload = ['options' => [
			['id' => 'a', 'text' => 'Helmet', 'correct' => true],
			['id' => 'b', 'text' => 'Scarf', 'correct' => false],
		]];
		$this->questionMapper->expects($this->once())->method('insert')->willReturnCallback(static function (Question $created): Question {
			self::assertSame('Helmet first', $created->getMnemonic());
			$created->setId(99);
			return $created;
		});
		$created = $this->service->createQuestion('author1', 11, [
			'type' => 'single',
			'stem' => 'What protects your head?',
			'payload' => $payload,
			'mnemonic' => 'Helmet first',
		]);
		$this->assertSame('Helmet first', $created->getMnemonic());

		$this->questionMapper = $this->createMock(QuestionMapper::class);
		$this->service = new QuestionService($this->pools, $this->questionMapper, new ScoringService(), $this->courses);
		$this->questionMapper->method('findById')->with(99)->willReturn($created);
		$this->questionMapper->expects($this->once())->method('update')->willReturnCallback(static function (Question $updated): Question {
			self::assertSame('Pack, practice, sync', $updated->getMnemonic());
			return $updated;
		});
		$out = $this->service->updateQuestion('author1', 99, ['mnemonic' => 'Pack, practice, sync']);
		$this->assertSame('Pack, practice, sync', $out->getMnemonic());
	}
}
