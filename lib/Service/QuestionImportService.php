<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Exception\ValidationException;

/**
 * CSV/TSV question import (US-010 AC-4, US-114). Valid rows import even when
 * neighboring rows are malformed; every rejected row is reported with its
 * original line number. Import is author-initiated and never partially hides
 * errors.
 *
 * Documented header schema (payload_json is the escape hatch for exact API
 * payloads; otherwise type-specific columns are used):
 * type,stem,payload_json,options,correct,accepted,value,tolerance,tolerance_mode,items,explanation,tags
 */
final class QuestionImportService
{
	private const REQUIRED_HEADERS = ['type', 'stem'];

	public function __construct(
		private readonly QuestionService $questions,
	) {
	}

	/**
	 * @return array{imported:int,failed:int,errors:list<array{line:int,message:string}>,created_question_ids:list<int>}
	 */
	public function import(string $uid, int $poolId, string $content, bool $dryRun = false): array
	{
		if (trim($content) === '') {
			throw new ValidationException(['file' => 'CSV content is empty']);
		}
		$delimiter = str_contains(substr($content, 0, 4096), "\t") ? "\t" : ',';
		$stream = fopen('php://temp', 'r+');
		if ($stream === false) {
			throw new \RuntimeException('Unable to parse import content');
		}
		fwrite($stream, $content);
		rewind($stream);
		$header = fgetcsv($stream, 0, $delimiter, '"', '');
		if (!is_array($header)) {
			throw new ValidationException(['file' => 'header row missing']);
		}
		$header = array_map(static fn ($h) => strtolower(trim((string)$h)), $header);
		foreach (self::REQUIRED_HEADERS as $required) {
			if (!in_array($required, $header, true)) {
				throw new ValidationException(['file' => 'missing required column: ' . $required]);
			}
		}
		$errors = [];
		$imported = 0;
		$created = [];
		$line = 1;
		while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
			$line++;
			if ($row === [null] || count(array_filter($row, static fn ($v) => trim((string)$v) !== '')) === 0) {
				continue;
			}
			try {
				$data = $this->rowToQuestionData($header, $row);
				if ($dryRun) {
					// Validate through the same payload validator used by real writes.
					$type = (string)$data['type'];
					$payload = (array)$data['payload'];
					$this->validateOnly($type, $payload, (string)$data['stem']);
					$imported++;
				} else {
					$q = $this->questions->createQuestion($uid, $poolId, $data);
					$created[] = (int)$q->getId();
					$imported++;
				}
			} catch (\Throwable $e) {
				$errors[] = ['line' => $line, 'message' => $e instanceof ValidationException ? json_encode($e->getFields()) : $e->getMessage()];
			}
		}
		fclose($stream);
		return [
			'imported' => $imported,
			'failed' => count($errors),
			'errors' => $errors,
			'created_question_ids' => $created,
		];
	}

	private function validateOnly(string $type, array $payload, string $stem): void
	{
		// QuestionService is the single write path in real imports. In dry-run,
		// use the same scorer validation without touching the database.
		$scoring = new ScoringService();
		$scoring->validatePayload($type, $payload);
		if (trim($stem) === '') {
			throw new ValidationException(['stem' => 'stem required']);
		}
	}

	/** @param list<string> $header @param list<string|null> $row */
	private function rowToQuestionData(array $header, array $row): array
	{
		$cells = [];
		foreach ($header as $i => $name) {
			$cells[$name] = trim((string)($row[$i] ?? ''));
		}
		$type = strtolower($cells['type'] ?? '');
		$payload = [];
		if (($cells['payload_json'] ?? '') !== '') {
			$decoded = json_decode($cells['payload_json'], true);
			if (!is_array($decoded)) {
				throw new ValidationException(['payload_json' => 'valid JSON object required']);
			}
			$payload = $decoded;
		} else {
			$payload = $this->payloadFromColumns($type, $cells);
		}
		return [
			'type' => $type,
			'stem' => $cells['stem'] ?? '',
			'payload' => $payload,
			'explanation' => ($cells['explanation'] ?? '') !== '' ? $cells['explanation'] : null,
			'tags' => $this->splitList($cells['tags'] ?? ''),
		];
	}

	/** @param array<string,string> $c */
	private function payloadFromColumns(string $type, array $c): array
	{
		return match ($type) {
			'single', 'multi' => $this->choicePayload($c),
			'truefalse' => ['correct' => in_array(strtolower($c['correct'] ?? ''), ['1', 'true', 'yes'], true)],
			'freetext' => array_filter([
				'accepted' => $this->splitList($c['accepted'] ?? ''),
				'similarity' => ($c['similarity'] ?? '') !== '' ? (float)$c['similarity'] : null,
				'match' => array_filter([
					'case' => $this->boolColumn($c['match_case'] ?? null),
					'diacritics' => $this->boolColumn($c['match_diacritics'] ?? null),
					'whitespace' => $this->boolColumn($c['match_whitespace'] ?? null),
				], static fn ($v) => $v !== null),
			], static fn ($v) => $v !== null && $v !== []),
			'numeric' => [
				'value' => is_numeric(str_replace(',', '.', $c['value'] ?? '')) ? (float)str_replace(',', '.', $c['value']) : null,
				'tolerance' => [
					'amount' => ($c['tolerance'] ?? '') !== '' ? (float)str_replace(',', '.', $c['tolerance']) : 0.0,
					'mode' => in_array($c['tolerance_mode'] ?? '', ['abs', 'percent'], true) ? $c['tolerance_mode'] : 'abs',
				],
			],
			'ordering' => ['items' => $this->splitList($c['items'] ?? '')],
			default => throw new ValidationException(['type' => 'unknown question type: ' . $type]),
		};
	}

	private function choicePayload(array $c): array
	{
		$correct = array_flip($this->splitList($c['correct'] ?? ''));
		$options = [];
		foreach ($this->splitList($c['options'] ?? '') as $i => $text) {
			$id = chr(97 + $i);
			$options[] = ['id' => $id, 'text' => $text, 'correct' => isset($correct[$id]) || isset($correct[$text])];
		}
		return ['options' => $options];
	}

	/** @return list<string> */
	private function splitList(string $value): array
	{
		return array_values(array_filter(array_map('trim', preg_split('/\s*\|\s*/', $value) ?: []), static fn ($v) => $v !== ''));
	}

	private function boolColumn(?string $value): ?bool
	{
		if ($value === null || trim($value) === '') {
			return null;
		}
		return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
	}
}
