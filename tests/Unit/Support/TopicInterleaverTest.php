<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Support;

use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Support\TopicInterleaver;
use Test\TestCase;

final class TopicInterleaverTest extends TestCase
{
	private function q(int $id, int $poolId, array $tags = []): Question
	{
		$q = new Question();
		$q->setId($id);
		$q->setPoolId($poolId);
		$q->setTags(json_encode($tags));
		return $q;
	}

	public function testOrderAlternatesTagsWithoutChangingMembership(): void
	{
		$in = [
			$this->q(1, 10, ['math']),
			$this->q(2, 10, ['math']),
			$this->q(3, 11, ['science']),
			$this->q(4, 11, ['science']),
		];
		$out = TopicInterleaver::order($in);
		$this->assertSame([1, 3, 2, 4], array_map(static fn (Question $q): int => (int)$q->getId(), $out));
	}

	public function testPoolIsFallbackTopicAndSameTopicRemainderKeepsPriorityOrder(): void
	{
		$in = [
			$this->q(1, 10),
			$this->q(2, 10),
			$this->q(3, 11),
			$this->q(4, 10),
		];
		$out = TopicInterleaver::order($in);
		$this->assertSame([1, 3, 2, 4], array_map(static fn (Question $q): int => (int)$q->getId(), $out));
	}
	public function testTagNormalizationIsCaseInsensitiveBeforeSorting(): void
	{
		$in = [
			$this->q(1, 10, ['Zulu', 'alpha']),
			$this->q(2, 10, ['alpha']),
			$this->q(3, 11, ['zulu']),
		];
		$out = TopicInterleaver::order($in);
		$this->assertSame([1, 3, 2], array_map(static fn (Question $q): int => (int)$q->getId(), $out));
	}
}
