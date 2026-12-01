<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\QuizPrintPdfService;
use OCA\LearnCheck\Service\QuizPrintService;
use Test\TestCase;

final class QuizPrintServiceTest extends TestCase
{
	private PoolMapper $pools;
	private QuestionMapper $questions;
	private CourseService $courses;
	private QuizPrintService $s;

	protected function setUp(): void
	{
		$this->pools = $this->createMock(PoolMapper::class);
		$this->questions = $this->createMock(QuestionMapper::class);
		$this->courses = $this->createMock(CourseService::class);
		$this->s = new QuizPrintService(
			$this->pools,
			$this->questions,
			$this->courses,
			new QuizPrintPdfService(),
		);
	}

	private function pool(): Pool
	{
		$pool = new Pool();
		$pool->setId(5);
		$pool->setCourseId(9);
		$pool->setTitle('Fire Safety');
		return $pool;
	}

	private function question(int $id, string $stem, int $active = 1, int $position = 0): Question
	{
		$q = new Question();
		$q->setId($id);
		$q->setPoolId(5);
		$q->setType('truefalse');
		$q->setStem($stem);
		$q->setPayload(json_encode(['correct' => true]));
		$q->setActive($active);
		$q->setPosition($position);
		return $q;
	}

	public function testUnknownPoolIsUniform404(): void
	{
		$this->pools->method('findById')->willReturn(null);
		$this->expectException(NotFoundException::class);
		$this->s->build('author', 5, null, 'position', null);
	}

	public function testEditRightsAreEnforcedOnTheCourse(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->courses->expects($this->once())
			->method('requireEditable')
			->with('author', 9);
		$this->questions->method('findByPool')->willReturn([$this->question(1, 'Q1')]);
		$result = $this->s->build('author', 5, null, 'position', null);
		$this->assertStringStartsWith('%PDF-1.4', $result['pdf']);
		$this->assertSame(1, $result['question_count']);
	}

	public function testInactiveQuestionsAreExcluded(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->questions->method('findByPool')->willReturn([
			$this->question(1, 'Active one', 1),
			$this->question(2, 'Disabled one', 0),
		]);
		$result = $this->s->build('author', 5, null, 'position', null);
		$this->assertSame(1, $result['question_count']);
		$this->assertStringContainsString('Active one', $result['pdf']);
		$this->assertStringNotContainsString('Disabled one', $result['pdf']);
	}

	public function testEmptyPoolRejected(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->questions->method('findByPool')->willReturn([]);
		$this->expectException(ValidationException::class);
		$this->s->build('author', 5, null, 'position', null);
	}

	public function testInvalidOrderRejected(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->expectException(ValidationException::class);
		$this->s->build('author', 5, null, 'sideways', null);
	}

	public function testCountOutOfRangeRejected(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->questions->method('findByPool')->willReturn([$this->question(1, 'Q1')]);
		$this->expectException(ValidationException::class);
		$this->s->build('author', 5, 0, 'position', null);
	}

	public function testCountTruncatesSelection(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->questions->method('findByPool')->willReturn([
			$this->question(1, 'Q1', 1, 0),
			$this->question(2, 'Q2', 1, 1),
			$this->question(3, 'Q3', 1, 2),
		]);
		$result = $this->s->build('author', 5, 2, 'position', null);
		$this->assertSame(2, $result['question_count']);
	}

	public function testRandomOrderIsDeterministicPerSeed(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$rows = [];
		for ($i = 1; $i <= 8; $i++) {
			$rows[] = $this->question($i, "Question number {$i}", 1, $i);
		}
		$this->questions->method('findByPool')->willReturn($rows);
		$a = $this->s->build('author', 5, null, 'random', 'class-a');
		$b = $this->s->build('author', 5, null, 'random', 'class-a');
		// Same seed → same selection order → byte-identical sheet bodies.
		$this->assertSame($a['pdf'], $b['pdf']);
		$this->assertSame('class-a', $a['seed']);
	}

	public function testPositionOrderNeverExposesSeed(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->questions->method('findByPool')->willReturn([$this->question(1, 'Q1')]);
		$result = $this->s->build('author', 5, null, 'position', 'ignored');
		$this->assertNull($result['seed']);
	}
}
