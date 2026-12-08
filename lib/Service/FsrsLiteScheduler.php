<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Cardstate;
use OCA\LearnCheck\Db\Cardtransition;
use OCA\LearnCheck\Db\CardtransitionMapper;

/**
 * FSRS-lite scheduler (§10.9g L1): a compact stability/difficulty
 * implementation that preserves Leitner-compatible box projection for existing
 * UI/readiness consumers.
 *
 * The no-history path is deliberately conservative and deterministic. Once a
 * learner has enough valid transition facts, four bounded logistic-memory
 * parameters are fitted from observed review intervals and binary outcomes
 * (lapses): intercept, interval decay, prior-success evidence, and prior-lapse
 * penalty. This is an honest FSRS-*lite* heuristic, not a claim of upstream
 * FSRS optimizer parity; insufficient or malformed history always falls back
 * to the fixed deterministic baseline instead of guessing.
 */
final class FsrsLiteScheduler implements CardScheduler
{
	public const ENGINE_NAME = 'fsrs';

	private const HISTORY_LIMIT = 240;
	private const MIN_EVENTS = 10;
	private const MIN_INTERVAL_SAMPLES = 4;
	private const RIDGE = 0.4;
	private const LEARNING_RATE = 0.15;
	private const FIT_ITERATIONS = 300;

	public function __construct(private readonly ?CardtransitionMapper $transitions = null)
	{
	}

	public function schedule(Cardstate $state, bool $correct, \DateTimeInterface $now, \DateTimeZone $userTz): array
	{
		$evidence = $this->historyEvidence((string)$state->getUserId());
		$fit = $this->fitEvidence($evidence);
		if ($fit !== null) {
			return $this->scheduleFitted($state, $correct, $now, $userTz, $fit, $evidence['counts']);
		}
		return $this->scheduleBaseline($state, $correct, $now, $userTz);
	}

	/**
	 * Three-way recall-first self-grade. FSRS remains evidence-honest despite
	 * its binary regression history: wrong is a failure, right is the normal
	 * success path, and close is a successful repetition deliberately shortened
	 * and capped to the Leitner-compatible box-2 projection instead of being
	 * silently treated as either full success or failure.
	 *
	 * @return array{box:int, due_at:\DateTimeImmutable, stability?:float, difficulty?:float, reps?:int}
	 */
	public function scheduleSelfGrade(Cardstate $state, string $grade, \DateTimeInterface $now, \DateTimeZone $userTz): array
	{
		if ($grade === 'wrong') {
			return $this->schedule($state, false, $now, $userTz);
		}
		$sched = $this->schedule($state, true, $now, $userTz);
		if ($grade === 'right') {
			return $sched;
		}
		if ($grade !== 'close') {
			throw new \InvalidArgumentException('unknown recall self-grade');
		}
		$stability = max(0.35, min(365.0, (float)($sched['stability'] ?? 1.0) * 0.55));
		$difficulty = min(10.0, (float)($sched['difficulty'] ?? 5.0) + 0.4);
		$intervalDays = max(1, (int)floor($stability));
		$local = \DateTimeImmutable::createFromInterface($now)->setTimezone($userTz)->setTime(0, 0);
		$sched['stability'] = round($stability, 4);
		$sched['difficulty'] = round($difficulty, 4);
		$sched['due_at'] = $local->modify('+' . $intervalDays . ' days');
		$sched['box'] = 2;
		return $sched;
	}

	/**
	 * Diagnostic/test seam for the four fitted parameters. Null means the
	 * deterministic no-history baseline is active because the evidence is too
	 * small, one-sided, malformed, or does not produce a decaying interval term.
	 *
	 * @return array{intercept: float, interval_decay: float, success_evidence: float, lapse_penalty: float}|null
	 */
	public function fittedParametersForUser(string $uid): ?array
	{
		return $this->fitEvidence($this->historyEvidence($uid));
	}

	/** Fixed-parameter fallback used before enough trustworthy history exists. */
	private function scheduleBaseline(Cardstate $state, bool $correct, \DateTimeInterface $now, \DateTimeZone $userTz): array
	{
		$stability = $state->getStability() ?? 1.0;
		$difficulty = $state->getDifficulty() ?? 5.0;
		$reps = $state->getReps() ?? 0;
		if ($correct) {
			$reps++;
			$difficulty = max(1.0, $difficulty - 0.25);
			$stability = min(365.0, $reps === 1 ? 1.2 : $stability * (1.35 + (10.0 - $difficulty) / 20.0));
		} else {
			$difficulty = min(10.0, $difficulty + 0.6);
			$stability = max(0.25, min(1.0, $stability * 0.35));
		}
		return $this->result($state, $correct, $now, $userTz, $stability, $difficulty, $reps);
	}

	/**
	 * @param array{intercept: float, interval_decay: float, success_evidence: float, lapse_penalty: float} $fit
	 * @param array<int, array{correct: int, wrong: int}> $counts
	 */
	private function scheduleFitted(Cardstate $state, bool $correct, \DateTimeInterface $now, \DateTimeZone $userTz, array $fit, array $counts): array
	{
		$questionId = (int)$state->getQuestionId();
		$count = $counts[$questionId] ?? [
			'correct' => max(0, (int)($state->getReps() ?? 0)),
			'wrong' => max(0, (int)$state->getLapses()),
		];
		$successes = $count['correct'] + ($correct ? 1 : 0);
		$lapses = $count['wrong'] + ($correct ? 0 : 1);

		// Positive evidence means easier material. Both coefficient branches are
		// bounded so an odd-but-converged small sample cannot produce extreme cards.
		$evidence = $fit['success_evidence'] * log1p(min(50, $successes))
			+ $fit['lapse_penalty'] * log1p(min(50, $lapses));
		$difficulty = $this->clamp(1.0, 10.0, 5.0 - (2.0 * $evidence));

		// Invert P(recall)=sigmoid(b0 + b1*log(1+t) + evidence) for a target
		// retention level. Wrong answers target a higher retention floor, which
		// necessarily produces a shorter same-day repair interval.
		$target = $correct ? 0.80 : 0.90;
		$linearWithoutInterval = $fit['intercept'] + $evidence;
		$logOnePlusDays = ($this->logit($target) - $linearWithoutInterval) / $fit['interval_decay'];
		$days = exp($this->clamp(-2.0, 6.0, $logOnePlusDays)) - 1.0;
		$stability = $correct ? $this->clamp(1.0, 365.0, $days) : $this->clamp(0.25, 1.0, $days);

		$reps = max(0, (int)($state->getReps() ?? 0)) + ($correct ? 1 : 0);
		return $this->result($state, $correct, $now, $userTz, $stability, $difficulty, $reps);
	}

	private function result(Cardstate $state, bool $correct, \DateTimeInterface $now, \DateTimeZone $userTz, float $stability, float $difficulty, int $reps): array
	{
		$intervalDays = max(0, (int)floor($stability));
		$local = \DateTimeImmutable::createFromInterface($now)->setTimezone($userTz)->setTime(0, 0);
		$due = $correct ? $local->modify('+' . max(1, $intervalDays) . ' days') : $local;
		// Box projection: keeps legacy dashboards meaningful while the real
		// scheduling signal lives in stability/difficulty/reps.
		$box = $correct ? min(LeitnerScheduler::MAX_BOX, max(1, (int)ceil(log(max(1.0, $stability + 1.0), 2)))) : 1;
		return [
			'box' => $box,
			'due_at' => $due,
			'stability' => round($stability, 4),
			'difficulty' => round($difficulty, 4),
			'reps' => $reps,
		];
	}

	/**
	 * Build per-card interval/outcome samples. Rows with malformed timestamps
	 * or non-binary correctness are ignored; enough valid rows can still fit.
	 *
	 * @return array{samples: list<array{0: float, 1: float, 2: float, 3: float, 4: int}>, events: int, counts: array<int, array{correct: int, wrong: int}>}
	 */
	private function historyEvidence(string $uid): array
	{
		if ($uid === '' || $this->transitions === null) {
			return ['samples' => [], 'events' => 0, 'counts' => []];
		}
		$rows = array_values(array_filter(
			$this->transitions->findRecentForUser($uid, self::HISTORY_LIMIT),
			static fn (Cardtransition $row): bool => $row->getOccurredAt() instanceof \DateTimeInterface
				&& in_array((int)$row->getCorrect(), [0, 1], true)
				&& (int)$row->getQuestionId() > 0
		));
		usort($rows, static function (Cardtransition $a, Cardtransition $b): int {
			return [(int)$a->getQuestionId(), $a->getOccurredAt()->getTimestamp(), (int)$a->getId()]
				<=> [(int)$b->getQuestionId(), $b->getOccurredAt()->getTimestamp(), (int)$b->getId()];
		});

		$samples = [];
		$counts = [];
		$previous = [];
		foreach ($rows as $row) {
			$qid = (int)$row->getQuestionId();
			$correct = (int)$row->getCorrect() === 1;
			$counts[$qid] ??= ['correct' => 0, 'wrong' => 0];
			if (isset($previous[$qid])) {
				$elapsedDays = ($row->getOccurredAt()->getTimestamp() - $previous[$qid]->getTimestamp()) / 86400.0;
				if ($elapsedDays > 0.001 && $elapsedDays <= 365.0) {
					$samples[] = [
						1.0,
						log1p(min(365.0, $elapsedDays)),
						log1p(min(50, $counts[$qid]['correct'])),
						log1p(min(50, $counts[$qid]['wrong'])),
						$correct ? 1 : 0,
					];
				}
			}
			$counts[$qid][$correct ? 'correct' : 'wrong']++;
			$previous[$qid] = $row->getOccurredAt();
		}

		return [
			'samples' => $samples,
			'events' => count($rows),
			'counts' => $counts,
		];
	}

	/**
	 * @param array{samples: list<array{0: float, 1: float, 2: float, 3: float, 4: int}>, events: int, counts: array<int, array{correct: int, wrong: int}>} $evidence
	 * @return array{intercept: float, interval_decay: float, success_evidence: float, lapse_penalty: float}|null
	 */
	private function fitEvidence(array $evidence): ?array
	{
		$samples = $evidence['samples'];
		if ($evidence['events'] < self::MIN_EVENTS || count($samples) < self::MIN_INTERVAL_SAMPLES) {
			return null;
		}
		$outcomes = array_unique(array_map(static fn (array $sample): int => $sample[4], $samples));
		if (count($outcomes) < 2) {
			return null;
		}

		$beta = [0.0, 0.0, 0.0, 0.0];
		$n = count($samples);
		for ($iteration = 0; $iteration < self::FIT_ITERATIONS; $iteration++) {
			$gradient = [0.0, 0.0, 0.0, 0.0];
			foreach ($samples as $sample) {
				$x = array_slice($sample, 0, 4);
				$p = $this->sigmoid($this->dot($beta, $x));
				$error = $p - (float)$sample[4];
				for ($j = 0; $j < 4; $j++) {
					$gradient[$j] += $error * $x[$j];
				}
			}
			for ($j = 0; $j < 4; $j++) {
				// L2 shrinkage keeps separable tiny histories finite and deterministic.
				$gradient[$j] = ($gradient[$j] / $n) + (self::RIDGE * $beta[$j] / $n);
				$beta[$j] -= self::LEARNING_RATE * $gradient[$j];
			}
			// Projected-gradient bounds encode the meaning of the four parameters:
			// recall decays with interval, successes never make recall worse, and
			// lapses never make recall better. Without these constraints tiny samples
			// can invert causality through collinearity.
			$beta[0] = $this->clamp(-8.0, 8.0, $beta[0]);
			$beta[1] = $this->clamp(-8.0, -0.01, $beta[1]);
			$beta[2] = $this->clamp(0.0, 8.0, $beta[2]);
			$beta[3] = $this->clamp(-8.0, 0.0, $beta[3]);
		}

		// A memory model whose recall does not decay with elapsed interval is not
		// safe evidence for adaptive spacing; use the baseline rather than inventing
		// a parameter sign.
		if ($beta[1] >= -0.01) {
			return null;
		}
		return [
			'intercept' => round($beta[0], 6),
			'interval_decay' => round($beta[1], 6),
			'success_evidence' => round($beta[2], 6),
			'lapse_penalty' => round($beta[3], 6),
		];
	}

	/** @param list<float> $a @param list<float> $b */
	private function dot(array $a, array $b): float
	{
		return ($a[0] * $b[0]) + ($a[1] * $b[1]) + ($a[2] * $b[2]) + ($a[3] * $b[3]);
	}

	private function sigmoid(float $z): float
	{
		if ($z >= 0) {
			return 1.0 / (1.0 + exp(-$z));
		}
		$exp = exp($z);
		return $exp / (1.0 + $exp);
	}

	private function logit(float $p): float
	{
		return log($p / (1.0 - $p));
	}

	private function clamp(float $min, float $max, float $value): float
	{
		return max($min, min($max, $value));
	}
}
