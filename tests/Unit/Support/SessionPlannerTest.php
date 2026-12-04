<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Support;

use OCA\LearnCheck\Support\SessionPlanner;
use Test\TestCase;

final class SessionPlannerTest extends TestCase
{
	private const NOW = 1796385600; // 2026-12-04T12:00:00+00:00

	/** @param array<string,mixed> $overrides @return array<string,mixed> */
	private function input(array $overrides = []): array
	{
		return array_merge([
			'user_id' => 'learner',
			'course_id' => 7,
			'user_local_day' => '2026-12-04',
			'requested_size' => 10,
			'effective_size' => 10,
			'mode' => 'normal',
			'module_id' => null,
			'pool_id' => null,
			'objective_id' => null,
			'include_prereqs' => false,
			'generated_at_unix' => self::NOW,
			'adaptive' => true,
			'interleave' => false,
			'scope_recall_first' => false,
			'candidates' => [],
			'objective_states' => [],
			'cap_truncated' => 0,
			'excluded' => ['exam_pool_questions' => 0, 'inactive_questions' => 0],
		], $overrides);
	}

	/** @param array<string,mixed> $overrides @return array<string,mixed> */
	private function candidate(int $id, array $overrides = []): array
	{
		return array_merge([
			'question_id' => $id,
			'pool_id' => 20,
			'objective_ids' => [],
			'recall_first' => false,
			'has_response' => false,
			'due_at_unix' => null,
			'difficulty' => null,
		], $overrides);
	}

	public function testSeedUsesExactCanonicalJsonVector(): void
	{
		$plan = SessionPlanner::compose($this->input());
		self::assertSame('lsp1', $plan['plan_version']);
		self::assertSame('7c1bd9adedf7d1ef817eaaa2caddec49920c457322e574b1f2f76f6a6ff767f4', $plan['seed']);
		self::assertSame('2026-12-04T12:00:00+00:00', $plan['generated_at']);
		self::assertSame(0, $plan['size']);
		self::assertSame(10, $plan['requested_size']);
		self::assertTrue($plan['partial']);
		self::assertSame(['due' => 0, 'weak_objective' => 0, 'new' => 0, 'maintenance' => 0, 'transfer' => 0], $plan['composition']);
	}

	public function testNormalModeScoresExactFactorTable(): void
	{
		$candidate = $this->candidate(101, [
			'objective_ids' => [12],
			'has_response' => true,
			'due_at_unix' => self::NOW,
			'difficulty' => 8.0,
		]);
		$states = [12 => ['state' => 'needs_review', 'mastery_score' => 40.0, 'threshold' => 80, 'archived' => false]];

		$score = SessionPlanner::scoreCandidate($candidate, $states, 'normal', true, self::NOW);
		self::assertSame(100.0, $score['contributions']['due']);
		self::assertSame(40.0, $score['contributions']['weak_objective']);
		self::assertSame(0.0, $score['contributions']['new']);
		self::assertSame(0.0, $score['contributions']['maintenance']);
		self::assertSame(6.0, $score['difficulty_points']);
		self::assertSame(146.0, $score['total']);
	}

	public function testGuidedAndChallengeModeScoresUseTheirExactRows(): void
	{
		$candidate = $this->candidate(101, [
			'objective_ids' => [12],
			'has_response' => true,
			'due_at_unix' => self::NOW - 1,
			'difficulty' => 8.0,
		]);
		$states = [12 => ['state' => 'decaying', 'mastery_score' => 40.0, 'threshold' => 80, 'archived' => false]];

		$guided = SessionPlanner::scoreCandidate($candidate, $states, 'guided', true, self::NOW);
		self::assertSame(100.0, $guided['contributions']['due']);
		self::assertSame(30.0, $guided['contributions']['weak_objective']);
		self::assertSame(0.0, $guided['difficulty_points']);
		self::assertSame(130.0, $guided['total']);

		$challenge = SessionPlanner::scoreCandidate($candidate, $states, 'challenge', true, self::NOW);
		self::assertSame(80.0, $challenge['contributions']['due']);
		self::assertSame(50.0, $challenge['contributions']['weak_objective']);
		self::assertSame(12.0, $challenge['difficulty_points']);
		self::assertSame(142.0, $challenge['total']);
	}

	public function testAdaptiveOffZerosOnlyWeakObjectiveAndDifficulty(): void
	{
		$due = $this->candidate(101, [
			'objective_ids' => [12],
			'has_response' => true,
			'due_at_unix' => self::NOW,
			'difficulty' => 10.0,
		]);
		$new = $this->candidate(102, ['objective_ids' => [12], 'difficulty' => 10.0]);
		$states = [12 => ['state' => 'needs_review', 'mastery_score' => 0.0, 'threshold' => 80, 'archived' => false]];

		$dueScore = SessionPlanner::scoreCandidate($due, $states, 'challenge', false, self::NOW);
		self::assertSame(80.0, $dueScore['total']);
		self::assertSame(0.0, $dueScore['contributions']['weak_objective']);
		self::assertSame(0.0, $dueScore['difficulty_points']);

		$newScore = SessionPlanner::scoreCandidate($new, $states, 'guided', false, self::NOW);
		self::assertSame(40.0, $newScore['total']);
		self::assertSame(40.0, $newScore['contributions']['new']);
	}

	public function testPrimaryReasonUsesSpecifiedTiePrecedence(): void
	{
		$candidate = $this->candidate(101, ['objective_ids' => [12]]);
		$states = [12 => ['state' => 'needs_review', 'mastery_score' => 50.0, 'threshold' => 80, 'archived' => false]];
		$plan = SessionPlanner::compose($this->input([
			'requested_size' => 1,
			'effective_size' => 1,
			'candidates' => [$candidate],
			'objective_states' => $states,
		]));

		self::assertSame(30.0, SessionPlanner::scoreCandidate($candidate, $states, 'normal', true, self::NOW)['contributions']['weak_objective']);
		self::assertSame('weak_objective', $plan['items'][0]['reason'], 'weak_objective ties new at 30 points and wins by precedence');
	}

	public function testHashTieBreakIsDeterministicAndPartialIsHonest(): void
	{
		$candidates = [
			$this->candidate(101),
			$this->candidate(57),
			$this->candidate(203),
		];
		$input = $this->input([
			'requested_size' => 3,
			'effective_size' => 2,
			'candidates' => $candidates,
		]);
		$plan = SessionPlanner::compose($input);
		$seed = $plan['seed'];
		$expected = [101, 57, 203];
		usort($expected, static fn (int $a, int $b): int => hash('sha256', $seed . ':' . $a) <=> hash('sha256', $seed . ':' . $b) ?: $a <=> $b);

		self::assertSame(array_slice($expected, 0, 2), array_column($plan['items'], 'question_id'));
		self::assertSame(2, $plan['size']);
		self::assertTrue($plan['partial'], 'only two of three requested items fit the effective size');
		self::assertSame(2, array_sum($plan['composition']));
		self::assertSame($plan, SessionPlanner::compose($input), 'identical facts replay byte-identically');
	}

	public function testGreedyInterleavingPrefersHighestRankedDifferentTopic(): void
	{
		$a = $this->candidate(11, [
			'objective_ids' => [1],
			'has_response' => true,
			'due_at_unix' => self::NOW,
		]);
		$b = $this->candidate(12, [
			'objective_ids' => [1],
			'has_response' => true,
			'difficulty' => 7.0,
		]);
		$c = $this->candidate(13, [
			'objective_ids' => [2],
			'has_response' => true,
		]);
		$plan = SessionPlanner::compose($this->input([
			'requested_size' => 3,
			'effective_size' => 3,
			'interleave' => true,
			'candidates' => [$c, $b, $a],
		]));

		self::assertSame([11, 13, 12], array_column($plan['items'], 'question_id'));
		self::assertTrue($plan['ordering']['interleaving_enabled']);
		self::assertSame(2, $plan['ordering']['cross_topic_switches']);
	}

	public function testInterleaveOffKeepsSortedOrderAndStatesDisabled(): void
	{
		$a = $this->candidate(11, ['objective_ids' => [1], 'has_response' => true, 'due_at_unix' => self::NOW]);
		$b = $this->candidate(12, ['objective_ids' => [1], 'has_response' => true, 'difficulty' => 7.0]);
		$c = $this->candidate(13, ['objective_ids' => [2], 'has_response' => true]);
		$plan = SessionPlanner::compose($this->input([
			'requested_size' => 3,
			'effective_size' => 3,
			'interleave' => false,
			'candidates' => [$c, $b, $a],
		]));

		self::assertSame([11, 12, 13], array_column($plan['items'], 'question_id'));
		self::assertFalse($plan['ordering']['interleaving_enabled']);
		self::assertSame(1, $plan['ordering']['cross_topic_switches'], 'switch count describes final sequence even when reordering is off');
	}

	public function testCompositionCoversEveryPrimaryReasonExactlyOnce(): void
	{
		$weak = $this->candidate(21, ['objective_ids' => [12]]);
		$due = $this->candidate(22, ['has_response' => true, 'due_at_unix' => self::NOW]);
		$new = $this->candidate(23);
		$maintenance = $this->candidate(24, ['has_response' => true]);
		$states = [12 => ['state' => 'needs_review', 'mastery_score' => 0.0, 'threshold' => 80, 'archived' => false]];
		$plan = SessionPlanner::compose($this->input([
			'requested_size' => 4,
			'effective_size' => 4,
			'candidates' => [$maintenance, $new, $due, $weak],
			'objective_states' => $states,
			'cap_truncated' => 2,
			'excluded' => ['exam_pool_questions' => 5, 'inactive_questions' => 3],
		]));

		$reasons = array_column($plan['items'], 'reason');
		sort($reasons);
		self::assertSame(['due', 'maintenance', 'new', 'weak_objective'], $reasons);
		self::assertSame(['due' => 1, 'weak_objective' => 1, 'new' => 1, 'maintenance' => 1, 'transfer' => 0], $plan['composition']);
		self::assertSame(count($plan['items']), array_sum($plan['composition']));
		self::assertSame(['exam_pool_questions' => 5, 'inactive_questions' => 3, 'cap_truncated' => 2], $plan['excluded']);
	}
}
