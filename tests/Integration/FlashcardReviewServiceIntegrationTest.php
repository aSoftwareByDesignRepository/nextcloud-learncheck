<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\FlashcardReviewService;
use OCA\LearnCheck\Service\QuestionService;
use OCP\IDBConnection;
use Test\TestCase;

/** Real-DB proof that web flashcard reviews are durable response facts and idempotent. */
final class FlashcardReviewServiceIntegrationTest extends TestCase
{
	private const OWNER = 'admin';

	private IDBConnection $db;
	private CourseService $courses;
	private QuestionService $questions;
	private FlashcardReviewService $reviews;
	private ResponseMapper $responses;
	/** @var array<string,list<int>> */
	private array $ids = ['course' => [], 'pool' => [], 'question' => [], 'response' => [], 'cardstate' => [], 'ledger' => []];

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
		$this->reviews = \OCP\Server::get(FlashcardReviewService::class);
		$this->responses = \OCP\Server::get(ResponseMapper::class);
	}

	protected function tearDown(): void
	{
		foreach (['response' => 'lrc_response', 'cardstate' => 'lrc_cardstate', 'ledger' => 'lrc_ledger', 'question' => 'lrc_question', 'pool' => 'lrc_pool', 'course' => 'lrc_course'] as $kind => $table) {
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

	private function collectIds(string $table, string $whereColumn, mixed $value, string $kind): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from($table)->where($qb->expr()->eq($whereColumn, $qb->createNamedParameter($value)));
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$this->ids[$kind][] = (int)$row['id'];
		}
	}

	public function testFlashcardReviewPersistsConfidenceRecallAndDedupesWholeOperation(): void
	{
		$token = 'flashcard-review-' . bin2hex(random_bytes(8));
		$learner = 'flashcard-learner-' . bin2hex(random_bytes(6));
		$course = $this->courses->create(self::OWNER, [
			'title' => 'Flashcard review integration ' . $token,
			'visibility' => 'instance',
			'published' => true,
			'source_ref' => $token,
		]);
		$courseId = (int)$course->getId();
		$this->ids['course'][] = $courseId;
		$pool = $this->questions->createPool(self::OWNER, $courseId, ['title' => 'Flashcard pool ' . $token, 'source_ref' => $token]);
		$poolId = (int)$pool->getId();
		$this->ids['pool'][] = $poolId;
		$question = $this->questions->createQuestion(self::OWNER, $poolId, [
			'type' => 'single',
			'stem' => 'Which protect your head?',
			'payload' => ['options' => [['id' => 'a', 'text' => 'Helmet', 'correct' => true], ['id' => 'b', 'text' => 'Cap', 'correct' => false]]],
			'source_ref' => $token . ':q',
		]);
		$questionId = (int)$question->getId();
		$this->ids['question'][] = $questionId;
		$uuid = 'fcint' . bin2hex(random_bytes(12));
		$recall = ['mode' => 'self_grade', 'committed' => true, 'options_revealed' => true];

		$first = $this->reviews->record($learner, $questionId, true, $courseId, $uuid, 2, $recall);
		$this->assertFalse($first['deduplicated']);
		$this->assertNotNull($first['state']);
		$firstBox = (int)$first['state']->getBox();

		$second = $this->reviews->record($learner, $questionId, true, $courseId, $uuid, 2, $recall);
		$this->assertTrue($second['deduplicated']);
		$this->assertSame($firstBox, (int)$second['state']->getBox());

		$fact = $this->responses->findByClientUuid($uuid);
		$this->assertNotNull($fact);
		$this->ids['response'][] = (int)$fact->getId();
		$this->assertSame(2, (int)$fact->getConfidence());
		$this->assertSame(1, (int)$fact->getCorrect());
		$this->assertSame(0, (int)$fact->getAutoScored());
		$this->assertSame($recall, json_decode((string)$fact->getRecall(), true));
		$this->assertStringContainsString('"self_reported_correct":true', (string)$fact->getPayload());

		$closeRecall = ['mode' => 'self_grade', 'committed' => true, 'options_revealed' => true, 'grade' => 'close'];
		$closeUuid = 'fcclose' . bin2hex(random_bytes(12));
		$close = $this->reviews->record($learner, $questionId, false, $courseId, $closeUuid, 1, $closeRecall);
		$this->assertFalse($close['deduplicated']);
		$this->assertSame(2, (int)$close['state']->getBox(), 'close maps honestly to the distinct box-2 scheduler outcome');
		$this->assertSame(1, (int)$close['state']->getLapses(), 'close remains incorrect in strict binary accuracy facts');
		$closeFact = $this->responses->findByClientUuid($closeUuid);
		$this->assertNotNull($closeFact);
		$this->ids['response'][] = (int)$closeFact->getId();
		$this->assertSame(0, (int)$closeFact->getCorrect());
		$this->assertSame($closeRecall, json_decode((string)$closeFact->getRecall(), true));

		$this->collectIds('lrc_cardstate', 'question_id', $questionId, 'cardstate');
		$this->collectIds('lrc_ledger', 'client_uuid', $uuid, 'ledger');
		$this->collectIds('lrc_ledger', 'client_uuid', $closeUuid, 'ledger');
		$this->assertCount(2, $this->ids['ledger']);
	}
}
