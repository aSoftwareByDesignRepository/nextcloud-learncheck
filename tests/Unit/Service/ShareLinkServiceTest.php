<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\Pubshare;
use OCA\LearnCheck\Db\PubshareMapper;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\SettingsService;
use OCA\LearnCheck\Service\ShareLinkService;
use OCA\LearnCheck\Service\TokenService;
use Test\TestCase;

final class ShareLinkServiceTest extends TestCase
{
	private PubshareMapper $shares;
	private TokenService $tokens;
	private QuestionService $questions;
	private SettingsService $settings;
	private ModuleService $modules;
	private ShareLinkService $service;

	protected function setUp(): void
	{
		$this->shares = $this->createMock(PubshareMapper::class);
		$this->tokens = $this->createMock(TokenService::class);
		$this->questions = $this->createMock(QuestionService::class);
		$this->settings = $this->createMock(SettingsService::class);
		$this->modules = $this->createMock(ModuleService::class);
		$this->service = new ShareLinkService($this->shares, $this->tokens, $this->questions, $this->settings, $this->modules);
	}

	private function pool(int $courseId = 7): Pool
	{
		$pool = new Pool();
		$pool->setId(11);
		$pool->setCourseId($courseId);
		return $pool;
	}

	public function testExamPoolCannotBeSharedPublicly(): void
	{
		$this->settings->method('arePublicSharesEnabled')->willReturn(true);
		$this->questions->method('requirePool')->with('author1', 11, true)->willReturn($this->pool());
		$this->modules->method('examPoolIds')->with(7)->willReturn([11]);
		$this->shares->expects($this->never())->method('insert');
		$this->expectException(NotFoundException::class);
		$this->service->create('author1', 11);
	}

	public function testPracticePoolStillCreatesAShare(): void
	{
		$this->settings->method('arePublicSharesEnabled')->willReturn(true);
		$this->questions->method('requirePool')->with('author1', 11, true)->willReturn($this->pool());
		$this->modules->method('examPoolIds')->with(7)->willReturn([99]);
		$this->tokens->method('mint')->willReturn('tok');
		$this->tokens->method('hash')->with('tok')->willReturn('hashed');
		$this->shares->expects($this->once())->method('insert')->willReturnCallback(static function (Pubshare $share): Pubshare {
			self::assertSame('hashed', $share->getTokenHash());
			self::assertSame(11, $share->getPoolId());
			$share->setId(3);
			return $share;
		});

		$out = $this->service->create('author1', 11, 'label');
		self::assertSame('tok', $out['url_token']);
		self::assertSame(3, $out['share']->getId());
	}
}
