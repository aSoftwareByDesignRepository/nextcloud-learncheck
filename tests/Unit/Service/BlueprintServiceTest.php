<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\BlueprintCache;
use OCA\LearnCheck\Db\BlueprintCacheMapper;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\Objective;
use OCA\LearnCheck\Db\ObjectiveLink;
use OCA\LearnCheck\Db\ObjectiveLinkMapper;
use OCA\LearnCheck\Db\ObjectiveMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Service\BlueprintService;
use OCA\LearnCheck\Service\CourseService;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;
use Test\TestCase;

final class BlueprintServiceTest extends TestCase
{
	private BlueprintService $service;
	private ObjectiveMapper $objectives;
	private ObjectiveLinkMapper $links;
	private ModuleMapper $modules;
	private QuestionMapper $questions;
	private BlueprintCacheMapper $cache;

	protected function setUp(): void
	{
		$this->objectives = $this->createMock(ObjectiveMapper::class);
		$this->links = $this->createMock(ObjectiveLinkMapper::class);
		$this->modules = $this->createMock(ModuleMapper::class);
		$this->questions = $this->createMock(QuestionMapper::class);
		$this->cache = $this->createMock(BlueprintCacheMapper::class);
		$this->service = new BlueprintService(
			$this->objectives,
			$this->links,
			$this->modules,
			$this->questions,
			$this->cache,
			$this->createMock(CourseService::class),
			$this->createMock(ILockingProvider::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	private function objective(int $id, ?int $weight = null): Objective
	{
		$o = new Objective();
		$o->setId($id);
		$o->setCourseId(7);
		$o->setTitle('Objective ' . $id);
		$o->setPosition($id);
		$o->setActive(1);
		$o->setBlueprintWeight($weight);
		return $o;
	}

	private function link(int $oid, string $type, int $target, int $weight = 1): ObjectiveLink
	{
		$l = new ObjectiveLink();
		$l->setObjectiveId($oid);
		$l->setTargetType($type);
		$l->setTargetId($target);
		$l->setWeight($weight);
		return $l;
	}

	private function module(int $id, string $kind, ?int $poolId = null, array $payload = []): Module
	{
		$m = new Module();
		$m->setId($id);
		$m->setKind($kind);
		$m->setTitle('Module ' . $id);
		$m->setRefPoolId($poolId);
		$m->setPayloadJson(json_encode($payload));
		return $m;
	}

	private function question(int $id, int $poolId, string $stem = 'Stem?', int $active = 1): Question
	{
		$q = new Question();
		$q->setId($id);
		$q->setPoolId($poolId);
		$q->setStem($stem);
		$q->setActive($active);
		return $q;
	}

	private function arrange(array $objectives, array $links, array $modules, array $questionsByPool): void
	{
		$this->objectives->method('findByCourse')->with(7, true)->willReturn($objectives);
		$this->links->method('findRowsByObjectives')->willReturn(array_map(static fn (ObjectiveLink $link): array => [
			'objective_id' => (int)$link->getObjectiveId(),
			'target_type' => (string)$link->getTargetType(),
			'target_id' => (int)$link->getTargetId(),
			'weight' => (int)$link->getWeight(),
		], $links));
		$this->modules->method('findByCourse')->with(7)->willReturn($modules);
		$questionRows = [];
		foreach ($questionsByPool as $poolId => $questions) {
			foreach ($questions as $question) {
				$questionRows[] = [
					'id' => (int)$question->getId(),
					'pool_id' => (int)$question->getPoolId(),
					'active' => (int)$question->getActive(),
					'stem' => $question->getStem() === null ? null : (string)$question->getStem(),
				];
			}
		}
		$this->questions->method('findRowsByCourse')->willReturn($questionRows);
	}

	private function compute(): array
	{
		return $this->service->compute(7, new \DateTimeImmutable('2026-12-04T12:00:00+00:00'));
	}

	public function testUncoveredAndZeroObjectiveWarningsAreExact(): void
	{
		$this->arrange([$this->objective(10)], [], [], []);
		$out = $this->compute();
		self::assertSame('warnings', $out['status']);
		self::assertSame(['objective_uncovered', 'not_taught', 'not_practiced', 'not_assessed'], $out['objectives'][0]['warnings']);

		$this->setUp();
		$this->arrange([], [], [], []);
		self::assertSame(['objectives_unmapped'], $this->compute()['course_warnings']);
	}

	public function testExamCoverageUsesContributionUnitsAndUnmappedDenominator(): void
	{
		$this->arrange(
			[$this->objective(10, 40), $this->objective(11, 40), $this->objective(12, 20)],
			[$this->link(10, 'question', 100, 5), $this->link(11, 'question', 101, 1)],
			[$this->module(50, 'exam', 20)],
			[20 => [
				$this->question(100, 20, 'Mapped A?'),
				$this->question(101, 20, 'Mapped B?'),
				$this->question(102, 20, 'Unmapped exam?'),
			]],
		);
		$out = $this->compute();
		$byId = array_column($out['objectives'], null, 'objective_id');
		self::assertSame(1.0, $out['unmapped_exam_weight']);
		self::assertEqualsWithDelta(71.4, $byId[10]['actual_exam_percent'], 0.05);
		self::assertEqualsWithDelta(14.3, $byId[11]['actual_exam_percent'], 0.05);
		self::assertEqualsWithDelta(0.0, $byId[12]['actual_exam_percent'], 0.05);
		self::assertContains('exam_coverage_skewed', $byId[11]['warnings']);
		self::assertContains('exam_coverage_skewed', $byId[12]['warnings']);
		self::assertSame(['exam_coverage_skewed'], $out['exam_warnings']);
		self::assertEqualsWithDelta(14.3, $out['unmapped_exam_percent'], 0.05);
	}

	public function testDirectQuestionLinkOverridesPoolInheritanceAndHighestPoolWeightWins(): void
	{
		$this->arrange(
			[$this->objective(10), $this->objective(11), $this->objective(12)],
			[
				$this->link(10, 'question', 100),
				$this->link(11, 'pool', 20, 5),
				$this->link(12, 'pool', 20, 3),
				$this->link(10, 'module', 40),
			],
			[$this->module(40, 'lesson')],
			[20 => [$this->question(100, 20, 'Direct?'), $this->question(101, 20, 'Inherited?')]],
		);
		$byId = array_column($this->compute()['objectives'], null, 'objective_id');
		self::assertSame(1, $byId[10]['active_question_count']);
		self::assertSame(1, $byId[11]['active_question_count']);
		self::assertSame(0, $byId[12]['active_question_count']);
	}

	public function testDuplicateStemsNormalizeUnicodeWidthCaseAndWhitespace(): void
	{
		$this->arrange([$this->objective(10)], [], [], [
			20 => [$this->question(100, 20, "  WHAT　IS  THIS? "), $this->question(101, 20, 'what is this?')],
		]);
		self::assertContains('duplicate_stem_risk', $this->compute()['course_warnings']);
	}

	public function testBrokenCheckpointReportsExamPoolAndMissingOrInactiveQuestions(): void
	{
		$lesson = $this->module(40, 'lesson', null, ['segments' => [
			['type' => 'checkpoint', 'question_ids' => [101, 199]],
		]]);
		$this->arrange([$this->objective(10)], [], [$lesson, $this->module(50, 'exam', 21)], [
			21 => [$this->question(101, 21, 'Exam checkpoint?')],
		]);
		$out = $this->compute();
		self::assertSame('exam_pool_question', $out['broken_checkpoints'][0]['reason']);
		self::assertSame('missing_or_inactive', $out['broken_checkpoints'][1]['reason']);
		self::assertContains('checkpoint_broken', $out['course_warnings']);
	}

	public function testFullyCoveredBlueprintIsValid(): void
	{
		$this->arrange(
			[$this->objective(10, 100)],
			[$this->link(10, 'module', 40), $this->link(10, 'pool', 20, 3), $this->link(10, 'pool', 21, 3)],
			[$this->module(40, 'lesson'), $this->module(50, 'exam', 21)],
			[20 => [$this->question(100, 20, 'Practice stem?')], 21 => [$this->question(101, 21, 'Exam stem?')]],
		);
		$out = $this->compute();
		self::assertSame('valid', $out['status']);
		self::assertSame([], $out['objectives'][0]['warnings']);
		self::assertSame(100.0, $out['objectives'][0]['actual_exam_percent']);
	}

	public function testCalculationFailureServesLabeledStalePayload(): void
	{
		$this->objectives->method('findByCourse')->willThrowException(new \RuntimeException('calculation failed'));
		$cachedPayload = [
			'generated_at' => '2026-12-04T11:00:00+00:00',
			'status' => 'valid',
			'objectives' => [],
			'course_warnings' => [],
			'exam_warnings' => [],
			'broken_checkpoints' => [],
			'unmapped_exam_weight' => 0.0,
			'unmapped_exam_percent' => null,
		];
		$cached = new BlueprintCache();
		$cached->setId(5);
		$cached->setPayloadJson(json_encode($cachedPayload));
		$this->cache->method('findByCourse')->willReturn($cached);

		$out = $this->service->blueprintForEditor('author', 7, new \DateTimeImmutable('2026-12-04T12:00:00+00:00'));
		self::assertTrue($out['stale']);
		self::assertSame('2026-12-04T11:00:00+00:00', $out['generated_at']);
		self::assertSame('valid', $out['status']);
	}
}
