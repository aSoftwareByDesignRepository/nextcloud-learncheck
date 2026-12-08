<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Attempt;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\ModprogMapper;
use OCA\LearnCheck\Db\MediaMapper;
use OCA\LearnCheck\Db\AttemptMapper;
use OCA\LearnCheck\Db\AttemptProjectionMapper;
use OCA\LearnCheck\Db\AttemptEventMapper;
use OCA\LearnCheck\Db\AttsnapMapper;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Db\ReviewMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CardStateService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ScoringService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * FM-11 (US-111): lesson checkpoint segments — write validation
 * (AC-111-5) and the practice attempt they produce (AC-111-2/6).
 */
class LessonCheckpointTest extends TestCase
{
	private function moduleService(ModuleMapper $modules, QuestionMapper $questions): ModuleService
	{
		return new ModuleService(
			$modules,
			$this->createMock(ModprogMapper::class),
			$this->createMock(CourseService::class),
			$this->createMock(PoolMapper::class),
			$questions,
			$this->createMock(SettingsService::class),
			$this->createMock(MediaMapper::class),
		);
	}

	private function question(int $id, int $poolId, bool $active = true): Question
	{
		$q = new Question();
		$q->setId($id);
		$q->setPoolId($poolId);
		$q->setActive($active ? 1 : 0);
		$q->setType('single');
		$q->setStem('stem');
		$q->setPayload('{}');
		return $q;
	}

	public function testCheckpointSegmentReferencingExamPoolQuestionIsRejected(): void
	{
		$examModule = new Module();
		$examModule->setKind('exam');
		$examModule->setRefPoolId(9);
		$modules = $this->createMock(ModuleMapper::class);
		$modules->method('findByCourse')->with(7)->willReturn([$examModule]);
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('findByIds')->with([55])->willReturn([$this->question(55, 9)]);

		$service = $this->moduleService($modules, $questions);
		$validate = new \ReflectionMethod(ModuleService::class, 'validateLessonSegments');
		try {
			$validate->invoke($service, ['segments' => [['type' => 'checkpoint', 'question_ids' => [55]]]], 7);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('checkpoint_exam_pool_forbidden', $e->getFields()['payload.segments'] ?? null);
		}
	}

	public function testCheckpointSegmentWithPracticeQuestionPasses(): void
	{
		$modules = $this->createMock(ModuleMapper::class);
		$modules->method('findByCourse')->willReturn([]);
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('findByIds')->willReturn([$this->question(55, 4)]);

		$service = $this->moduleService($modules, $questions);
		$validate = new \ReflectionMethod(ModuleService::class, 'validateLessonSegments');
		$validate->invoke($service, ['segments' => [
			['type' => 'worked_example', 'markdown' => 'x'],
			['type' => 'checkpoint', 'question_ids' => [55]],
		]], 7);
		$this->addToAssertionCount(1); // no exception = pass
	}

	public function testUnknownSegmentTypeIsRejected(): void
	{
		$service = $this->moduleService($this->createMock(ModuleMapper::class), $this->createMock(QuestionMapper::class));
		$validate = new \ReflectionMethod(ModuleService::class, 'validateLessonSegments');
		$this->expectException(ValidationException::class);
		$validate->invoke($service, ['segments' => [['type' => 'quiz']]], 7);
	}

	public function testLessonAttemptUsesCheckpointQuestionSetInAuthorOrder(): void
	{
		$module = new Module();
		$module->setId(31);
		$module->setKind('lesson');
		$module->setCourseId(7);
		$module->setPayloadJson((string)json_encode(['segments' => [
			['type' => 'reflection', 'markdown' => 'think'],
			['type' => 'checkpoint', 'question_ids' => [55, 77]],
		]]));

		$moduleService = $this->createMock(ModuleService::class);
		$moduleService->method('requireModule')->with('u1', 31)->willReturn($module);
		$moduleService->method('isUnlocked')->willReturn(true);
		$moduleService->method('examPoolIds')->with(7)->willReturn([]);

		$questions = $this->createMock(QuestionMapper::class);
		// Mapper returns unordered; the attempt must restore author order.
		$questions->method('findByIds')->with([55, 77])
			->willReturn([$this->question(77, 4), $this->question(55, 4)]);

		$course = new Course();
		$course->setInterleave(0);
		$course->setAdaptivePractice(0);
		$courses = $this->createMock(CourseService::class);
		$courses->method('get')->with(7)->willReturn($course);

		$pools = $this->createMock(PoolMapper::class);
		$attempts = $this->createMock(AttemptMapper::class);
		$attempts->method('findInProgress')->willReturn(null);
		$attempts->method('insert')->willReturnCallback(static function (Attempt $a): Attempt {
			$a->setId(900);
			return $a;
		});
		$db = $this->createMock(IDBConnection::class);
		$service = new AttemptService(
			$attempts,
			$this->createMock(AttemptProjectionMapper::class),
			$this->createMock(AttemptEventMapper::class),
			$this->createMock(AttsnapMapper::class),
			$this->createMock(ResponseMapper::class),
			$this->createMock(ReviewMapper::class),
			$questions,
			$pools,
			$this->createMock(ModuleMapper::class),
			$this->createMock(ScoringService::class),
			$courses,
			$moduleService,
			$this->createMock(CardStateService::class),
			$db,
		);

		$attempt = $service->start('u1', 31, '');
		$this->assertSame('practice', $attempt->getQuizKind());
		$this->assertNull($attempt->getPoolId());
		$this->assertSame([55, 77], json_decode((string)$attempt->getQuestionIds(), true));
		$this->assertTrue((json_decode((string)$attempt->getConfigJson(), true)['checkpoint'] ?? false));
	}

	public function testLessonWithoutCheckpointsIsStillNotAssessable(): void
	{
		$module = new Module();
		$module->setKind('lesson');
		$module->setPayloadJson('{}');
		$moduleService = $this->createMock(ModuleService::class);
		$moduleService->method('requireModule')->willReturn($module);
		$service = new AttemptService(
			$this->createMock(AttemptMapper::class),
			$this->createMock(AttemptProjectionMapper::class),
			$this->createMock(AttemptEventMapper::class),
			$this->createMock(AttsnapMapper::class),
			$this->createMock(ResponseMapper::class),
			$this->createMock(ReviewMapper::class),
			$this->createMock(QuestionMapper::class),
			$this->createMock(PoolMapper::class),
			$this->createMock(ModuleMapper::class),
			$this->createMock(ScoringService::class),
			$this->createMock(CourseService::class),
			$moduleService,
			$this->createMock(CardStateService::class),
			$this->createMock(IDBConnection::class),
		);
		try {
			$service->start('u1', 31, '');
			$this->fail('expected DomainException');
		} catch (DomainException $e) {
			$this->assertSame('bad_module_kind', $e->getErrorCode());
		}
	}
}
