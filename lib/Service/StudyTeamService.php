<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Integration\CirclesBridge;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * E6 read-only study team card.
 *
 * Privacy contract: this service returns aggregate counters only. It never
 * returns member uids, per-member scores, names, or completion rows; NN-01
 * per-member comparison remains outside v1.1. Team streak means consecutive
 * user-local calendar dates on which every local active circle member met
 * their own LearnCheck daily minimum (reviews, daily challenge, durable goal,
 * or consumed freeze — the same qualifying rows as the personal streak).
 */
final class StudyTeamService
{
	private const QUALIFYING_KINDS = ['review', 'daily_challenge', 'freeze_used', 'daily_goal'];

	public function __construct(
		private readonly CourseService $courses,
		private readonly CirclesBridge $circles,
		private readonly IDBConnection $db,
		private readonly UserClock $clock,
	) {
	}

	/** @return array<string,mixed> */
	public function cardFor(string $uid, int $courseId): array
	{
		$course = $this->courses->requireVisible($uid, $courseId);
		$circleId = trim((string)($course->getTeamCircleId() ?? ''));
		if ($circleId === '') {
			return [
				'state' => 'unconfigured',
				'configured' => false,
				'privacy' => 'aggregate_only',
			];
		}
		if (!$this->circles->available()) {
			return [
				'state' => 'circles_unavailable',
				'configured' => true,
				'privacy' => 'aggregate_only',
			];
		}
		$membership = $this->circles->memberSnapshot($uid, $circleId);
		if ($membership === null) {
			return [
				'state' => 'not_member',
				'configured' => true,
				'privacy' => 'aggregate_only',
			];
		}

		$uids = $membership['member_user_ids'];
		$progress = $this->aggregateProgress($courseId, $uids);
		$streak = $this->teamStreak($uids);
		return [
			'state' => 'active',
			'configured' => true,
			'circle' => [
				'id' => $membership['circle_id'],
				'name' => $membership['name'],
			],
			'member_count' => count($uids),
			'progress' => $progress,
			'team_streak' => $streak,
			'privacy' => 'aggregate_only',
			'generated_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
		];
	}

	/**
	 * Mean per-member required-module completion. Averaging ratios (rather
	 * than summing completions) keeps partially-started members honest while
	 * still exposing no per-member value.
	 *
	 * @param list<string> $uids
	 * @return array{percent:?float,required_module_count:int,completed_required_assignments:int,total_required_assignments:int}
	 */
	private function aggregateProgress(int $courseId, array $uids): array
	{
		$required = (int)$this->db->executeQuery(
			'SELECT COUNT(*) FROM *PREFIX*lrc_module WHERE course_id = ? AND required = 1 AND pretest = 0',
			[$courseId]
		)->fetchOne();
		$totalAssignments = $required * count($uids);
		if ($required === 0 || $uids === []) {
			return [
				'percent' => null,
				'required_module_count' => $required,
				'completed_required_assignments' => 0,
				'total_required_assignments' => $totalAssignments,
			];
		}

		$doneByUser = array_fill_keys($uids, 0);
		foreach (array_chunk($uids, 200) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('mp.user_id')
				->selectAlias($qb->createFunction('COUNT(DISTINCT mp.module_id)'), 'n')
				->from('lrc_modprog', 'mp')
				->innerJoin('mp', 'lrc_module', 'm', $qb->expr()->eq('mp.module_id', 'm.id'))
				->where($qb->expr()->eq('m.course_id', $qb->createNamedParameter($courseId)))
				->andWhere($qb->expr()->eq('m.required', $qb->createNamedParameter(1)))
				->andWhere($qb->expr()->eq('m.pretest', $qb->createNamedParameter(0)))
				->andWhere($qb->expr()->eq('mp.status', $qb->createNamedParameter('done')))
				->andWhere($qb->expr()->in('mp.user_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
				->groupBy('mp.user_id');
			foreach ($qb->executeQuery()->fetchAll() as $row) {
				$doneByUser[(string)$row['user_id']] = (int)$row['n'];
			}
		}

		$ratioSum = 0.0;
		$completed = 0;
		foreach ($doneByUser as $done) {
			$done = min($done, $required);
			$completed += $done;
			$ratioSum += $done / $required;
		}
		return [
			'percent' => round(($ratioSum / count($uids)) * 100, 1),
			'required_module_count' => $required,
			'completed_required_assignments' => $completed,
			'total_required_assignments' => $totalAssignments,
		];
	}

	/**
	 * @param list<string> $uids
	 * @return array{days:int,all_members_met_today:bool}
	 */
	private function teamStreak(array $uids): array
	{
		if ($uids === []) {
			return ['days' => 0, 'all_members_met_today' => false];
		}
		$endDates = [];
		$allMetToday = true;
		$todayByUser = [];
		foreach ($uids as $uid) {
			$todayByUser[$uid] = $this->clock->dayFor($uid);
		}
		// A team streak can never exceed the bounded lookback below. Filtering
		// ledger rows to that window keeps the member-only read bounded instead
		// of scanning each member's full learning history on every card render.
		$probeCursor = min($todayByUser);
		$cursor = (new \DateTimeImmutable($probeCursor . ' 00:00:00', new \DateTimeZone('UTC')))->modify('-370 days')->format('Y-m-d');
		$qualifying = $this->qualifyingDaysByUser($uids, $cursor);
		foreach ($uids as $uid) {
			$today = $todayByUser[$uid];
			$days = $qualifying[$uid] ?? [];
			if (!isset($days[$today])) {
				$allMetToday = false;
				$today = (new \DateTimeImmutable($today . ' 00:00:00', new \DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
			}
			$endDates[$uid] = $today;
		}
		// Streak offsets are per-member, not one global calendar date: members
		// can live on opposite sides of the date line, so offset zero may be
		// different Y-m-d strings while still representing each member's own
		// current day.
		$streak = 0;
		for ($offset = 0; $offset < 370; $offset++) {
			foreach ($endDates as $uid => $endDate) {
				$day = (new \DateTimeImmutable($endDate . ' 00:00:00', new \DateTimeZone('UTC')))
					->modify('-' . $offset . ' days')
					->format('Y-m-d');
				if (!isset(($qualifying[$uid] ?? [])[$day])) {
					break 2;
				}
			}
			$streak++;
		}
		return ['days' => $streak, 'all_members_met_today' => $allMetToday];
	}

	/**
	 * Batch equivalent of LedgerMapper::streakQualifyingDaysForUser, preserving
	 * the personal-streak kind semantics while avoiding one ledger query per
	 * circle member.
	 *
	 * @param list<string> $uids
	 * @return array<string,array<string,bool>> uid => day => true
	 */
	private function qualifyingDaysByUser(array $uids, string $sinceDay): array
	{
		$goals = array_fill_keys($uids, max(1, (int)PreferenceService::DEFAULTS['daily_goal']));
		foreach (array_chunk($uids, 200) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('user_id', 'value')
				->from('lrc_pref')
				->where($qb->expr()->eq('key', $qb->createNamedParameter('daily_goal')))
				->andWhere($qb->expr()->in('user_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			foreach ($qb->executeQuery()->fetchAll() as $row) {
				$goals[(string)$row['user_id']] = max(1, min(200, (int)$row['value']));
			}
		}

		$reviews = [];
		$qualified = [];
		foreach (array_chunk($uids, 200) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('user_id', 'day', 'kind')
				->selectAlias($qb->func()->count('id'), 'n')
				->from('lrc_ledger')
				->where($qb->expr()->in('user_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($qb->expr()->in('kind', $qb->createNamedParameter(self::QUALIFYING_KINDS, IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($qb->expr()->gte('day', $qb->createNamedParameter($sinceDay)))
				->groupBy('user_id')
				->addGroupBy('day')
				->addGroupBy('kind');
			foreach ($qb->executeQuery()->fetchAll() as $row) {
				$uid = (string)$row['user_id'];
				$day = (string)$row['day'];
				$kind = (string)$row['kind'];
				$n = (int)$row['n'];
				if ($kind === 'review') {
					$reviews[$uid][$day] = ($reviews[$uid][$day] ?? 0) + $n;
				} elseif ($n > 0) {
					$qualified[$uid][$day] = true;
				}
			}
		}
		foreach ($reviews as $uid => $days) {
			foreach ($days as $day => $count) {
				if ($count >= ($goals[$uid] ?? 10)) {
					$qualified[$uid][$day] = true;
				}
			}
		}
		return $qualified;
	}
}
