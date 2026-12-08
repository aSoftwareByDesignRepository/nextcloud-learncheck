<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Cardstate;
use OCA\LearnCheck\Db\Response;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Support\RecallMetadata;
use OCP\IDBConnection;

/**
 * Single durable write path for learner flashcard self-reviews.
 *
 * A flashcard review is both a scheduler signal and an immutable answer fact:
 * confidence/calibration analytics read lrc_response, while XP/streaks read
 * the ledger. The claim, fact, and card transition therefore share one DB
 * transaction; a retried client_uuid is a full no-op (NN-02/edge 14).
 */
class FlashcardReviewService
{
	public function __construct(
		private readonly ResponseMapper $responses,
		private readonly CardStateService $cards,
		private readonly GamificationService $gamification,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * @param array{mode:string,committed:bool,options_revealed:bool,grade?:string}|null $recall
	 * @return array{state:?Cardstate,deduplicated:bool}
	 */
	public function record(string $uid, int $questionId, bool $correct, int $courseId, ?string $clientUuid, ?int $confidence, ?array $recall): array
	{
		RecallMetadata::assertSelfGradeConsistency($recall, $correct);
		$selfGradeOutcome = RecallMetadata::selfGradeOutcome($recall);
		$now = new \DateTime();
		$responseUuid = $clientUuid ?? ('srv:fc:' . bin2hex(random_bytes(16)));
		$payload = array_filter([
			'self_reported_correct' => $correct,
			'confidence' => $confidence,
			'recall' => $recall,
		], fn ($v) => $v !== null);
		$payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if ($payloadJson === false) {
			throw new \LogicException('flashcard response payload is not encodable');
		}

		$this->db->beginTransaction();
		try {
			if ($clientUuid !== null) {
				if (!$this->gamification->recordReviewClaimed($uid, $questionId, $correct, $courseId, $clientUuid, array_filter(['confidence' => $confidence], fn ($v) => $v !== null))) {
					$this->rollback();
					return ['state' => $this->cards->findForUserQuestion($uid, $questionId), 'deduplicated' => true];
				}
			} else {
				$this->gamification->recordReview($uid, $questionId, $correct, $courseId, null);
			}

			$response = new Response();
			$response->setAttemptId(null);
			$response->setQuestionId($questionId);
			$response->setUserId($uid);
			$response->setPayload($payloadJson);
			$response->setCorrect($correct ? 1 : 0);
			$response->setAutoScored(0);
			$response->setNeedsReview(0);
			$response->setRespondedAt($now);
			$response->setClientUuid($responseUuid);
			$response->setConfidence($confidence);
			$response->setRecall($recall === null ? null : json_encode($recall, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
			$response->setCreatedAt($now);
			$this->responses->insert($response);

			$state = $selfGradeOutcome !== null
				? $this->cards->applySelfGrade($uid, $questionId, $selfGradeOutcome, $now)
				: $this->cards->applyResult($uid, $questionId, $correct, $now);
			$this->db->commit();
			return ['state' => $state, 'deduplicated' => false];
		} catch (\Throwable $e) {
			$this->rollback();
			if ($clientUuid !== null && $this->isUniqueViolation($e) && $this->responses->findByClientUuid($responseUuid) !== null) {
				// Lost a same-uuid race after the winner committed. The durable
				// fact proves this is a replay; unrelated unique failures still
				// surface instead of being misreported as successful reviews.
				return ['state' => $this->cards->findForUserQuestion($uid, $questionId), 'deduplicated' => true];
			}
			throw $e;
		}
	}

	private function rollback(): void
	{
		if ($this->db->inTransaction()) {
			$this->db->rollBack();
		}
	}

	private function isUniqueViolation(\Throwable $e): bool
	{
		if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return true;
		}
		$previous = $e->getPrevious();
		return $previous instanceof \Throwable && $this->isUniqueViolation($previous);
	}
}
