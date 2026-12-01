<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\QuestionImportService;
use OCA\LearnCheck\Service\QuestionService;
use Test\TestCase;

final class QuestionImportServiceTest extends TestCase
{
	public function testValidRowsImportAndMalformedRowsAreReported(): void
	{
		$qs = $this->createMock(QuestionService::class);
		$seen = [];
		$qs->expects($this->exactly(2))->method('createQuestion')
			->willReturnCallback(function ($uid, $poolId, $data) use (&$seen) {
				$seen[] = $data;
				$q = new Question();
				$q->setId(count($seen));
				return $q;
			});
		$csv = "type,stem,options,correct,explanation,tags\n"
			. "single,Capital?,Paris|London|Berlin,a,Because,geo|easy\n"
			. "bogus,Bad row,,,,\n"
			. "truefalse,Sky is blue,,true,,,";
		$result = (new QuestionImportService($qs))->import('author', 7, $csv);
		$this->assertSame(2, $result['imported']);
		$this->assertSame(1, $result['failed']);
		$this->assertSame(3, $result['errors'][0]['line']);
		$this->assertSame([1, 2], $result['created_question_ids']);
		$this->assertSame('single', $seen[0]['type']);
		$this->assertTrue($seen[0]['payload']['options'][0]['correct']);
		$this->assertFalse($seen[0]['payload']['options'][1]['correct']);
		$this->assertSame(['geo', 'easy'], $seen[0]['tags']);
		$this->assertTrue($seen[1]['payload']['correct']);
	}

	public function testDryRunValidatesWithoutWrites(): void
	{
		$qs = $this->createMock(QuestionService::class);
		$qs->expects($this->never())->method('createQuestion');
		$csv = "type,stem,accepted\nfreetext,Capital?,Paris|paris\n";
		$result = (new QuestionImportService($qs))->import('author', 7, $csv, true);
		$this->assertSame(1, $result['imported']);
		$this->assertSame([], $result['created_question_ids']);
	}

	public function testMissingRequiredHeaderRejected(): void
	{
		$this->expectException(ValidationException::class);
		(new QuestionImportService($this->createMock(QuestionService::class)))->import('author', 7, "type\nsingle\n");
	}

	public function testNumericAndOrderingColumnsBuildPayloads(): void
	{
		$qs = $this->createMock(QuestionService::class);
		$payloads = [];
		$qs->method('createQuestion')->willReturnCallback(function ($u, $p, $data) use (&$payloads) {
			$payloads[] = $data['payload'];
			$q = new Question();
			$q->setId(1);
			return $q;
		});
		$csv = "type,stem,value,tolerance,tolerance_mode,items\n"
			. "numeric,Answer,42,5,percent,\n"
			. "ordering,Order,,,,one|two|three\n";
		(new QuestionImportService($qs))->import('author', 7, $csv);
		$this->assertSame(42.0, $payloads[0]['value']);
		$this->assertSame(['amount' => 5.0, 'mode' => 'percent'], $payloads[0]['tolerance']);
		$this->assertSame(['one', 'two', 'three'], $payloads[1]['items']);
	}
}
