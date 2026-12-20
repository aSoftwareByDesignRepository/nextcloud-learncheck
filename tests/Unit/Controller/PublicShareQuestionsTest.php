<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\PublicShareController;
use OCA\LearnCheck\Db\AnonattemptMapper;
use OCA\LearnCheck\Db\AnonrespMapper;
use OCA\LearnCheck\Db\Pubshare;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Service\ScoringService;
use OCA\LearnCheck\Service\ShareLinkService;
use OCP\IRequest;
use Test\TestCase;

/**
 * FM-04/NN-03 class on the guest surface: a public share must serialize
 * through the same learner payload as every other learner surface. The old
 * ad-hoc unset leaked the ordering answer (items in canonical order) and
 * option-level explanations.
 */
final class PublicShareQuestionsTest extends TestCase
{
	private function controller(Question $question): PublicShareController
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnMap([['client_uuid', '', '']]);
		$share = new Pubshare();
		$share->setId(5);
		$share->setPoolId(11);
		$shares = $this->createMock(ShareLinkService::class);
		$shares->method('resolve')->with('tok')->willReturn($share);
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('findByPool')->with(11)->willReturn([$question]);
		return new PublicShareController(
			$request,
			$shares,
			$questions,
			$this->createMock(AnonattemptMapper::class),
			$this->createMock(AnonrespMapper::class),
			new ScoringService(),
		);
	}

	public function testOrderingPayloadIsShuffledAndStripped(): void
	{
		$q = new Question();
		$q->setId(31);
		$q->setType('ordering');
		$q->setStem('Put in order');
		$q->setActive(1);
		$q->setPayload(json_encode(['items' => ['first', 'second', 'third', 'fourth']]));

		$data = $this->controller($q)->questions('tok')->getData();
		$items = $data['questions'][0]['payload']['items'];
		self::assertCount(4, $items);
		self::assertEqualsCanonicalizing(['first', 'second', 'third', 'fourth'], $items);
		self::assertNotSame(['first', 'second', 'third', 'fourth'], $items, 'canonical answer order must not be served');
	}

	public function testOptionAnswerFieldsAreStripped(): void
	{
		$q = new Question();
		$q->setId(32);
		$q->setType('single');
		$q->setStem('Pick one');
		$q->setActive(1);
		$q->setPayload(json_encode([
			'options' => [
				['id' => 'a', 'text' => 'A', 'correct' => true, 'explanation' => 'secret why'],
				['id' => 'b', 'text' => 'B', 'correct' => false, 'feedback' => 'secret no'],
			],
			'explanation' => 'top secret',
		]));

		$data = $this->controller($q)->questions('tok')->getData();
		$payload = $data['questions'][0]['payload'];
		self::assertArrayNotHasKey('explanation', $payload);
		self::assertArrayNotHasKey('correct', $payload['options'][0]);
		self::assertArrayNotHasKey('explanation', $payload['options'][0]);
		self::assertArrayNotHasKey('feedback', $payload['options'][1]);
	}

	public function testInactiveQuestionsAreNotServed(): void
	{
		$q = new Question();
		$q->setId(33);
		$q->setType('single');
		$q->setStem('Inactive');
		$q->setActive(0);
		$q->setPayload('{}');

		$data = $this->controller($q)->questions('tok')->getData();
		self::assertSame([], $data['questions']);
	}
}
