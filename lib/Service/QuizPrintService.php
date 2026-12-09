<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;

/**
 * Quiz print orchestration (NH-14 / US-095): author-gated access, question
 * selection (count + order), deterministic shuffling, then hands a plain
 * question list to the pure renderer. Answer keys never leave the server
 * side of this service — the PDF contains both parts in one document so
 * nothing can be intercepted mid-print.
 */
class QuizPrintService
{
	public const MAX_QUESTIONS = 200;
	public const ORDERS = ['position', 'random'];

	public function __construct(
		private readonly PoolMapper $pools,
		private readonly QuestionMapper $questions,
		private readonly CourseService $courses,
		private readonly QuizPrintPdfService $pdf,
	) {
	}

	/**
	 * @return array{pdf:string,question_count:int,seed:?string,pool_title:string}
	 */
	public function build(string $uid, int $poolId, ?int $count, string $order, ?string $seed): array
	{
		$pool = $this->pools->findById($poolId);
		if ($pool === null) {
			throw new NotFoundException();
		}
		// Answer-key exposure: printing is an author operation, never a
		// learner-visible one — edit rights on the backing course required.
		$this->courses->requireEditable($uid, (int)$pool->getCourseId());

		if (!in_array($order, self::ORDERS, true)) {
			throw new ValidationException(['order' => 'position or random']);
		}

		$rows = array_values(array_filter(
			$this->questions->findByPool($poolId),
			static fn ($q) => (int)$q->getActive() === 1
		));
		if ($rows === []) {
			throw new ValidationException(['pool' => 'no active questions to print']);
		}

		if ($order === 'random') {
			$seed = $seed !== null && preg_match('/^[a-zA-Z0-9-]{1,64}$/', $seed) ? $seed : bin2hex(random_bytes(8));
			// Deterministic seeded shuffle: the same seed reprints the same
			// sheet, so parallel classes can share or differ deliberately.
			$decorated = [];
			foreach ($rows as $i => $row) {
				$decorated[] = ['k' => hash('sha256', $seed . '|' . $i . '|' . $row->getId()), 'v' => $row];
			}
			usort($decorated, static fn ($a, $b) => $a['k'] <=> $b['k']);
			$rows = array_map(static fn ($x) => $x['v'], $decorated);
		} else {
			usort($rows, static fn ($a, $b) => [(int)$a->getPosition(), (int)$a->getId()] <=> [(int)$b->getPosition(), (int)$b->getId()]);
			$seed = null;
		}

		if ($count !== null) {
			if ($count < 1 || $count > self::MAX_QUESTIONS) {
				throw new ValidationException(['count' => '1..' . self::MAX_QUESTIONS]);
			}
			$rows = array_slice($rows, 0, $count);
		} else {
			$rows = array_slice($rows, 0, self::MAX_QUESTIONS);
		}

		$list = [];
		$n = 0;
		foreach ($rows as $row) {
			$payload = json_decode((string)$row->getPayload(), true);
			$list[] = [
				'number' => ++$n,
				'stem' => (string)$row->getStem(),
				'type' => (string)$row->getType(),
				'payload' => is_array($payload) ? $payload : [],
				'explanation' => $row->getExplanation(),
			];
		}

		return [
			'pdf' => $this->pdf->build((string)$pool->getTitle(), $list),
			'question_count' => $n,
			'seed' => $seed,
			'pool_title' => (string)$pool->getTitle(),
		];
	}
}
