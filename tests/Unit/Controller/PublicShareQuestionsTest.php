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
use OCA\LearnCheck\Support\TfLabels;
use OCP\IRequest;
use OCP\IL10N;
use OCP\L10N\IFactory;
use Test\TestCase;

/**
 * FM-04/NN-03 class on the guest surface: a public share must serialize
 * through the same learner payload as every other learner surface. The old
 * ad-hoc unset leaked the ordering answer (items in canonical order) and
 * option-level explanations.
 */
final class PublicShareQuestionsTest extends TestCase
{
	private function controller(Question $question, ?TfLabels $tfLabels = null): PublicShareController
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
			$tfLabels,
		);
	}

	/** Catalog-backed labels: rendered label == shipped l10n source. */
	private function tfLabelsFromCatalogs(): TfLabels
	{
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturnCallback(function (string $app, ?string $lang = null): IL10N {
			$catalog = json_decode(
				(string)file_get_contents(dirname(__DIR__, 3) . '/l10n/' . $lang . '.json'),
				true
			);
			$l10n = $this->createMock(IL10N::class);
			$l10n->method('t')->willReturnCallback(
				static fn (string $text, array $parameters = []): string => $catalog['translations'][$text] ?? $text
			);
			return $l10n;
		});
		return new TfLabels($factory);
	}

	public function testTrueFalsePayloadCarriesContentLanguageLabels(): void
	{
		$q = new Question();
		$q->setId(34);
		$q->setType('truefalse');
		$q->setStem('Statement');
		$q->setActive(1);
		$q->setPayload(json_encode(['correct' => true, 'lang' => 'en']));

		$data = $this->controller($q, $this->tfLabelsFromCatalogs())->questions('tok')->getData();
		self::assertSame('True', $data['questions'][0]['tf_labels']['true']);
		self::assertSame('False', $data['questions'][0]['tf_labels']['false']);
	}

	public function testTrueFalseWithoutLangKeepsViewerFallback(): void
	{
		$q = new Question();
		$q->setId(35);
		$q->setType('truefalse');
		$q->setStem('Statement');
		$q->setActive(1);
		$q->setPayload(json_encode(['correct' => true]));

		$data = $this->controller($q, $this->tfLabelsFromCatalogs())->questions('tok')->getData();
		self::assertNull($data['questions'][0]['tf_labels']);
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
