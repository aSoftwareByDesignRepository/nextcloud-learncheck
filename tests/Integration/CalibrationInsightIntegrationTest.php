<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Db\Response;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\LearningService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\ReportingService;
use OCP\IDBConnection;
use Test\TestCase;

/** Real-DB L4 proof: thirty-answer threshold, tag insight, and review-derived correctness. */
final class CalibrationInsightIntegrationTest extends TestCase
{
	private const OWNER = 'admin';

	private IDBConnection $db;
	private CourseService $courses;
	private QuestionService $questions;
	private LearningService $learning;
	private ReportingService $reports;
	private ResponseMapper $responses;
	/** @var array<string,list<int>> */
	private array $ids = ['course' => [], 'pool' => [], 'question' => [], 'response' => [], 'review' => []];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		$this->db = \OCP\Server::get(IDBConnection::class);
		if (!$this->db->tableExists('lrc_response')) {
			$this->markTestSkipped('lrc_response not present; run schema repair first.');
		}
		$this->courses = \OCP\Server::get(CourseService::class);
		$this->questions = \OCP\Server::get(QuestionService::class);
		$this->learning = \OCP\Server::get(LearningService::class);
		$this->reports = \OCP\Server::get(ReportingService::class);
		$this->responses = \OCP\Server::get(ResponseMapper::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->ids['review'] as $id) {
			$this->deleteWhere('lrc_review', 'id', $id);
		}
		foreach ($this->ids['response'] as $id) {
			$this->deleteWhere('lrc_response', 'id', $id);
		}
		foreach (['question' => 'lrc_question', 'pool' => 'lrc_pool', 'course' => 'lrc_course'] as $kind => $table) {
			foreach ($this->ids[$kind] as $id) {
				$this->deleteWhere($table, 'id', $id);
			}
		}
		parent::tearDown();
	}

	private function deleteWhere(string $table, string $column, int $id): void
	{
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($id)))->executeStatement();
		} catch (\Throwable) {
		}
	}

	private function insertResponse(string $uid, int $questionId, int $correct, int $confidence): Response
	{
		$response = new Response();
		$response->setQuestionId($questionId);
		$response->setUserId($uid);
		$response->setPayload('{"option_id":"a"}');
		$response->setCorrect($correct);
		$response->setAutoScored(1);
		$response->setNeedsReview(0);
		$response->setConfidence($confidence);
		$response->setRespondedAt(new \DateTime());
		$response->setCreatedAt(new \DateTime());
		$inserted = $this->responses->insert($response);
		$this->ids['response'][] = (int)$inserted->getId();
		return $inserted;
	}

	public function testThresholdedTagInsightUsesReviewEffectiveCorrectnessAcrossApiAndTranscript(): void
	{
		$token = 'calibration-int-' . bin2hex(random_bytes(8));
		$learner = 'calibration-learner-' . bin2hex(random_bytes(6));
		$course = $this->courses->create(self::OWNER, [
			'title' => 'Calibration integration ' . $token,
			'visibility' => 'instance',
			'published' => true,
			'source_ref' => $token,
		]);
		$courseId = (int)$course->getId();
		$this->ids['course'][] = $courseId;
		$pool = $this->questions->createPool(self::OWNER, $courseId, ['title' => 'Calibration pool ' . $token, 'source_ref' => $token]);
		$poolId = (int)$pool->getId();
		$this->ids['pool'][] = $poolId;
		$fire = $this->questions->createQuestion(self::OWNER, $poolId, [
			'type' => 'single',
			'stem' => 'Fire safety?',
			'payload' => ['options' => [['id' => 'a', 'text' => 'Correct', 'correct' => true], ['id' => 'b', 'text' => 'Wrong']]],
			'tags' => ['fire'],
			'source_ref' => $token . ':fire',
		]);
		$safety = $this->questions->createQuestion(self::OWNER, $poolId, [
			'type' => 'single',
			'stem' => 'General safety?',
			'payload' => ['options' => [['id' => 'a', 'text' => 'Correct', 'correct' => true], ['id' => 'b', 'text' => 'Wrong']]],
			'tags' => ['safety'],
			'source_ref' => $token . ':safety',
		]);
		$fireId = (int)$fire->getId();
		$safetyId = (int)$safety->getId();
		$this->ids['question'][] = $fireId;
		$this->ids['question'][] = $safetyId;

		for ($i = 0; $i < 28; $i++) {
			$this->insertResponse($learner, $fireId, 1, 1);
		}
		$reviewedWrong = $this->insertResponse($learner, $fireId, 0, 2);
		$this->insertResponse($learner, $safetyId, 0, 2);

		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_review')
			->setValue('response_id', $qb->createNamedParameter((int)$reviewedWrong->getId()))
			->setValue('reviewer_uid', $qb->createNamedParameter(self::OWNER))
			->setValue('verdict', $qb->createNamedParameter('accepted'))
			->setValue('resolved_at', $qb->createNamedParameter((new \DateTime())->format('Y-m-d H:i:s')))
			->executeStatement();
		$reviewId = (int)$this->db->lastInsertId('lrc_review');
		if ($reviewId > 0) {
			$this->ids['review'][] = $reviewId;
		}

		$api = $this->learning->calibration($learner, $courseId);
		$this->assertSame(30, $api['confidence_answers']);
		$this->assertTrue($api['sufficient_data']);
		$this->assertSame(['safety'], array_column($api['overconfident_tags'], 'tag'));
		$this->assertSame(1, $api['overconfident_tags'][0]['confident_wrong']);
		$this->assertSame(0.5, $api['buckets'][2]['accuracy'], 'accepted review must turn one high-confidence wrong answer effective-correct');

		$transcript = $this->reports->transcript($learner);
		$this->assertSame(30, $transcript['calibration']['confidence_answers']);
		$this->assertSame(['safety'], array_column($transcript['calibration']['overconfident_tags'], 'tag'));
	}
}
