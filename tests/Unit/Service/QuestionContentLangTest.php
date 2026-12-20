<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\ScoringService;
use OCP\IConfig;
use Test\TestCase;

/**
 * FM-04 (test-v2 slice): payload.lang is stamped at create/update —
 * explicit value wins, author UI locale is the fallback (AS-03), and an
 * explicitly declared out-of-roster language is rejected rather than
 * silently normalized (NN-02).
 */
final class QuestionContentLangTest extends TestCase
{
	private PoolMapper $pools;
	private QuestionMapper $questionMapper;
	private CourseService $courses;
	private IConfig $config;
	private QuestionService $service;

	protected function setUp(): void
	{
		$this->pools = $this->createMock(PoolMapper::class);
		$this->questionMapper = $this->createMock(QuestionMapper::class);
		$this->courses = $this->createMock(CourseService::class);
		$this->config = $this->createMock(IConfig::class);
		$this->service = new QuestionService(
			$this->pools,
			$this->questionMapper,
			new ScoringService(),
			$this->courses,
			$this->config,
		);
	}

	private function pool(): Pool
	{
		$pool = new Pool();
		$pool->setId(11);
		$pool->setCourseId(7);
		return $pool;
	}

	private function storedQuestion(): Question
	{
		$q = new Question();
		$q->setId(55);
		$q->setPoolId(11);
		$q->setType('truefalse');
		$q->setStem('Stem');
		$q->setPayload(json_encode(['correct' => true]));
		return $q;
	}

	private function uiLocale(?string $locale): void
	{
		$this->config->method('getUserValue')
			->with('author1', 'core', 'locale', '')
			->willReturn($locale ?? '');
	}

	public function testCreateStampsAuthorUiLocaleWhenNoExplicitLang(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->uiLocale('de-DE');
		$payload = [];
		$this->questionMapper->method('insert')->willReturnCallback(static function (Question $q) use (&$payload): Question {
			$payload = json_decode($q->getPayload(), true);
			return $q;
		});

		$this->service->createQuestion('author1', 11, [
			'type' => 'truefalse',
			'stem' => 'Himmel ist blau',
			'payload' => ['correct' => true],
		]);
		$this->assertSame('de', $payload['lang'] ?? null);
	}

	public function testCreateExplicitLangWinsOverUiLocale(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->uiLocale('de-DE');
		$payload = [];
		$this->questionMapper->method('insert')->willReturnCallback(static function (Question $q) use (&$payload): Question {
			$payload = json_decode($q->getPayload(), true);
			return $q;
		});

		$this->service->createQuestion('author1', 11, [
			'type' => 'truefalse',
			'stem' => 'Sky is blue',
			'payload' => ['correct' => true],
			'lang' => 'en',
		]);
		$this->assertSame('en', $payload['lang'] ?? null);
	}

	public function testCreateRejectsOutOfRosterLang(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->questionMapper->expects($this->never())->method('insert');
		try {
			$this->service->createQuestion('author1', 11, [
				'type' => 'truefalse',
				'stem' => 'x',
				'payload' => ['correct' => true],
				'lang' => 'fr',
			]);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('supported: de, en', $e->getFields()['lang'] ?? null);
		}
	}

	public function testCreateGarbageLangRejected(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->questionMapper->expects($this->never())->method('insert');
		$this->expectException(ValidationException::class);
		$this->service->createQuestion('author1', 11, [
			'type' => 'truefalse',
			'stem' => 'x',
			'payload' => ['correct' => true],
			'lang' => 'klingon-9',
		]);
	}

	public function testUnmappableUiLocaleLeavesLangAbsent(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->uiLocale('fr-FR');
		$payload = [];
		$this->questionMapper->method('insert')->willReturnCallback(static function (Question $q) use (&$payload): Question {
			$payload = json_decode($q->getPayload(), true);
			return $q;
		});

		$this->service->createQuestion('author1', 11, [
			'type' => 'truefalse',
			'stem' => 'x',
			'payload' => ['correct' => true],
		]);
		$this->assertArrayNotHasKey('lang', $payload);
	}

	public function testUpdateExplicitLangRestamps(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->questionMapper->method('findById')->willReturn($this->storedQuestion());
		$payload = [];
		$this->questionMapper->method('update')->willReturnCallback(static function (Question $q) use (&$payload): Question {
			$payload = json_decode($q->getPayload(), true);
			return $q;
		});

		$this->service->updateQuestion('author1', 55, ['lang' => 'en']);
		$this->assertSame('en', $payload['lang'] ?? null);
	}

	public function testUpdateWithoutLangKeyLeavesStoredLangUntouched(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$q = $this->storedQuestion();
		$q->setPayload(json_encode(['correct' => true, 'lang' => 'de']));
		$this->questionMapper->method('findById')->willReturn($q);
		$payload = [];
		$this->questionMapper->method('update')->willReturnCallback(static function (Question $u) use (&$payload): Question {
			$payload = json_decode($u->getPayload(), true);
			return $u;
		});

		$this->service->updateQuestion('author1', 55, ['stem' => 'New stem']);
		$this->assertSame('de', $payload['lang'] ?? null);
	}

	public function testUpdateRejectsOutOfRosterLang(): void
	{
		$this->pools->method('findById')->willReturn($this->pool());
		$this->questionMapper->method('findById')->willReturn($this->storedQuestion());
		$this->questionMapper->expects($this->never())->method('update');
		$this->expectException(ValidationException::class);
		$this->service->updateQuestion('author1', 55, ['lang' => 'fr']);
	}
}
