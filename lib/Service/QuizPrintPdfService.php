<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

/**
 * Quiz print PDF (NH-14 / US-095): two-part A4 portrait document —
 * question sheets first, then an answer key starting on its own page so a
 * teacher can detach it before copying. Self-contained PDF 1.4, core
 * WinAnsi fonts only, no external service ever sees question content.
 *
 * Pure renderer: input is a plain question list, output is the binary PDF.
 */
final class QuizPrintPdfService
{
	private const W = 595.28;
	private const H = 841.89;
	private const MARGIN = 56.0;
	private const BOTTOM = 64.0;

	/** @var list<string> page content streams */
	private array $pages = [];
	private string $ops = '';
	private float $y = 0.0;

	public function __construct(
		private readonly ScoringService $scoring = new ScoringService(),
	) {
	}

	/**
	 * @param list<array{number:int,stem:string,type:string,payload:array<string,mixed>,explanation:?string}> $questions
	 */
	public function build(string $title, array $questions): string
	{
		$this->pages = [];
		$this->startPage();

		// ── Part 1: question sheets ─────────────────────────────────
		$this->line($title, 16, true);
		$this->line('Name: ______________________________    Date: ______________', 10);
		$this->gap(10);

		foreach ($questions as $q) {
			$this->renderQuestion($q);
		}

		// ── Part 2: answer key on a fresh page (detachable) ─────────
		$this->startPage();
		$this->line('ANSWER KEY — teacher copy, detach before copying', 14, true);
		$this->line($title, 10);
		$this->gap(10);
		foreach ($questions as $q) {
			$this->renderKeyEntry($q);
		}

		$this->flushPage();
		return $this->pdf();
	}

	/** @param array{number:int,stem:string,type:string,payload:array<string,mixed>,explanation:?string} $q */
	private function renderQuestion(array $q): void
	{
		// Keep stem + at least one answer line together: rough reservation.
		$this->ensureSpace(90);
		$this->wrapped($q['number'] . '. ' . $q['stem'], 11, true, 0, 14);

		$type = $q['type'];
		$payload = $q['payload'];
		switch ($type) {
			case 'single':
			case 'multi':
				foreach (array_values((array)($payload['options'] ?? [])) as $i => $opt) {
					$label = chr(65 + $i);
					$text = is_array($opt) ? (string)($opt['text'] ?? ('Option ' . $label)) : (string)$opt;
					$this->wrapped('(   ) ' . $label . '. ' . $text, 10, false, 18, 13);
				}
				break;
			case 'truefalse':
				$this->line('(   ) True        (   ) False', 10, false, 18);
				break;
			case 'numeric':
				$this->line('Answer: ____________________', 10, false, 18);
				break;
			case 'freetext':
				for ($i = 0; $i < 3; $i++) {
					$this->ruledLine();
				}
				break;
			case 'ordering':
				// Alphabetical presentation is order-neutral: the printed
				// sequence can never leak the correct order.
				$items = array_values(array_map('strval', (array)($payload['items'] ?? [])));
				$printOrder = $items;
				sort($printOrder, SORT_STRING | SORT_FLAG_CASE);
				foreach ($printOrder as $item) {
					$this->wrapped('____  ' . $item, 10, false, 18, 13);
				}
				$this->line('Number the items in the correct order (1 = first).', 9, false, 18);
				break;
		}
		$this->gap(10);
	}

	/** @param array{number:int,stem:string,type:string,payload:array<string,mixed>,explanation:?string} $q */
	private function renderKeyEntry(array $q): void
	{
		$this->ensureSpace(44);
		$answer = $this->answerText($q);
		$this->wrapped($q['number'] . '. ' . $answer, 10, true, 0, 13);
		$explanation = trim((string)($q['explanation'] ?? ''));
		if ($explanation !== '') {
			$this->wrapped($explanation, 9, false, 18, 12);
		}
		$this->gap(4);
	}

	/** @param array{number:int,stem:string,type:string,payload:array<string,mixed>,explanation:?string} $q */
	private function answerText(array $q): string
	{
		$type = $q['type'];
		$payload = $q['payload'];
		$correct = $this->scoring->correctAnswer($type, $payload);
		switch ($type) {
			case 'single':
				$letter = $this->letterForOptionId($payload, $correct);
				return $letter !== null ? $letter : '(no correct option)';
			case 'multi':
				$letters = [];
				foreach ((array)$correct as $id) {
					$letter = $this->letterForOptionId($payload, $id);
					if ($letter !== null) {
						$letters[] = $letter;
					}
				}
				return $letters !== [] ? implode(', ', $letters) : '(no correct option)';
			case 'truefalse':
				return $correct ? 'True' : 'False';
			case 'freetext':
				$accepted = array_map('strval', (array)$correct);
				return $accepted !== [] ? implode('  /  ', $accepted) : '(review required)';
			case 'numeric':
				$value = (float)($correct['value'] ?? 0);
				$tol = (array)($correct['tolerance'] ?? []);
				$amount = isset($tol['amount']) ? (float)$tol['amount'] : 0.0;
				$mode = (string)($tol['mode'] ?? 'abs');
				$out = rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');
				if ($amount > 0.0) {
					$out .= ' +/- ' . ($mode === 'percent' ? $amount . '%' : rtrim(rtrim(sprintf('%.4F', $amount), '0'), '.'));
				}
				return $out;
			case 'ordering':
				$items = array_map('strval', (array)$correct);
				$numbered = [];
				foreach ($items as $i => $item) {
					$numbered[] = ($i + 1) . '. ' . $item;
				}
				return implode('  ->  ', $numbered);
		}
		return '(unsupported type)';
	}

	/** Map a correct option id onto its printed letter (A = first option). */
	private function letterForOptionId(array $payload, mixed $id): ?string
	{
		foreach (array_values((array)($payload['options'] ?? [])) as $i => $opt) {
			if (is_array($opt) && (string)($opt['id'] ?? '') === (string)$id) {
				return chr(65 + $i);
			}
		}
		return null;
	}

	// ── layout primitives ──────────────────────────────────────────

	private function startPage(): void
	{
		if ($this->ops !== '') {
			$this->flushPage();
		}
		$this->ops = '';
		$this->y = self::H - self::MARGIN;
	}

	private function flushPage(): void
	{
		if ($this->ops !== '') {
			$this->pages[] = $this->ops;
			$this->ops = '';
		}
	}

	private function ensureSpace(float $needed): void
	{
		if ($this->y - $needed < self::BOTTOM) {
			$this->startPage();
		}
	}

	private function line(string $text, int $size, bool $bold = false, float $indent = 0.0): void
	{
		$this->ensureSpace($size + 6);
		$this->ops .= $this->textOp(self::MARGIN + $indent, $this->y, $text, $size, $bold);
		$this->y -= $size + 6;
	}

	/** Word-wrapped block; approximates Helvetica advance widths. */
	private function wrapped(string $text, int $size, bool $bold, float $indent, float $lineHeight): void
	{
		$maxWidth = self::W - 2 * self::MARGIN - $indent;
		// Average glyph width ≈ 0.5 em is a deliberate over-estimate for
		// mixed-case Latin text: lines break early, never overflow.
		$maxChars = max(12, (int)floor($maxWidth / ($size * 0.5)));
		foreach (explode("\n", $text) as $hardLine) {
			$remaining = trim($hardLine);
			while (strlen($remaining) > $maxChars) {
				$cut = strrpos(substr($remaining, 0, $maxChars), ' ');
				if ($cut === false || $cut < 8) {
					$cut = $maxChars;
				}
				$this->ensureSpace($lineHeight + 2);
				$this->ops .= $this->textOp(self::MARGIN + $indent, $this->y, substr($remaining, 0, $cut), $size, $bold);
				$this->y -= $lineHeight;
				$remaining = trim(substr($remaining, $cut));
			}
			if ($remaining !== '' || $hardLine === '') {
				$this->ensureSpace($lineHeight + 2);
				$this->ops .= $this->textOp(self::MARGIN + $indent, $this->y, $remaining, $size, $bold);
				$this->y -= $lineHeight;
			}
		}
	}

	private function ruledLine(): void
	{
		$this->ensureSpace(24);
		$y = $this->y - 14;
		$this->ops .= sprintf('0.55 0.58 0.66 RG 0.7 w %.2F %.2F m %.2F %.2F l S', self::MARGIN + 18, $y, self::W - self::MARGIN, $y) . "\n";
		$this->y -= 24;
	}

	private function gap(float $points): void
	{
		$this->y -= $points;
	}

	// ── PDF primitives (same WinAnsi/escape rules as certificates) ──

	private function textOp(float $x, float $y, string $text, int $size, bool $bold): string
	{
		$font = $bold ? '/F2' : '/F1';
		return sprintf(
			'0.12 0.16 0.24 rg BT %s %d Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET',
			$font,
			$size,
			$x,
			$y,
			$this->escape($this->winAnsi($text))
		) . "\n";
	}

	private function winAnsi(string $text): string
	{
		$out = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
		if ($out === false) {
			$out = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
		}
		return $out;
	}

	private function escape(string $text): string
	{
		return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $text);
	}

	private function pdf(): string
	{
		// Object layout: 1 catalog, 2 pages, then per page (page obj +
		// content obj), then the two font objects at the end.
		$pageCount = count($this->pages);
		$font1Id = 3 + 2 * $pageCount;
		$font2Id = $font1Id + 1;

		$objects = [
			1 => '<< /Type /Catalog /Pages 2 0 R >>',
		];
		$kids = [];
		for ($i = 0; $i < $pageCount; $i++) {
			$kids[] = (3 + 2 * $i) . ' 0 R';
		}
		$objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $pageCount . ' >>';
		for ($i = 0; $i < $pageCount; $i++) {
			$pageId = 3 + 2 * $i;
			$contentId = $pageId + 1;
			$ops = $this->pages[$i];
			$objects[$pageId] = sprintf(
				'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 %d 0 R /F2 %d 0 R >> >> /Contents %d 0 R >>',
				self::W,
				self::H,
				$font1Id,
				$font2Id,
				$contentId
			);
			$objects[$contentId] = '<< /Length ' . strlen($ops) . " >>\nstream\n" . $ops . 'endstream';
		}
		$objects[$font1Id] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objects[$font2Id] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		ksort($objects);

		$pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = [0];
		foreach ($objects as $id => $body) {
			$offsets[$id] = strlen($pdf);
			$pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen($pdf);
		$size = $font2Id + 1;
		$pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";
		for ($i = 1; $i < $size; $i++) {
			$pdf .= sprintf('%010d 00000 n ', $offsets[$i]) . "\n";
		}
		$pdf .= "trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
		return $pdf;
	}
}
