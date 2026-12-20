<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * NN-02/NN-10 invariant: `lrc_attempt` is the immutable start fact table —
 * it has no `state`, `score`, `passed`, or `submitted_at` columns. Mutable
 * state lives on `lrc_attempt_proj` (alias `ap`). Any SQL that qualifies one
 * of those columns on an alias bound to `lrc_attempt` produces "Unknown
 * column" 500s — this exact regression broke transcripts on 2026-12-04 and
 * the cohort report's score bands until 2026-12-20.
 *
 * The scan binds aliases per `FROM`/`JOIN *PREFIX*lrc_attempt <alias>`
 * occurrence and flags `<alias>.<mutable col>` inside the same statement
 * region. `lrc_attempt_proj`, `lrc_attempt_event`, and `lrc_anonattempt`
 * (real state columns) are out of scope by construction; the projection
 * backfill is the single legitimate legacy-column reader and is whitelisted.
 */
final class AttemptFactTableInvariantTest extends TestCase
{
	private const MUTABLE = 'state|score|passed|submitted_at';
	private const BACKFILL = 'lib/Migration/AttemptProjectionBackfill.php';

	public function testNoSqlReadsMutableColumnsOnAttemptFactAlias(): void
	{
		$root = dirname(__DIR__, 3) . '/lib';
		$violations = [];
		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		foreach ($it as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}
			$rel = 'lib/' . substr($file->getPathname(), strlen($root) + 1);
			if ($rel === self::BACKFILL) {
				continue;
			}
			$src = (string)file_get_contents($file->getPathname());
			if (!str_contains($src, 'lrc_attempt')) {
				continue;
			}
			// FROM/JOIN *PREFIX*lrc_attempt <alias> — exact table only: the
			// trailing \s refuses lrc_attempt_proj / lrc_attempt_event matches.
			if (!preg_match_all('/lrc_attempt\s+([a-zA-Z][a-zA-Z0-9_]*)/', $src, $m, PREG_OFFSET_CAPTURE)) {
				continue;
			}
			foreach ($m[1] as [$alias]) {
				// File-level granularity: same-alias reuse across statements is
				// rare; a fire here means a human must disambiguate anyway.
				if (preg_match('/\b' . preg_quote($alias, '/') . '\.(' . self::MUTABLE . ')\b/', $src, $hit)) {
					$violations[] = $rel . ': ' . $alias . '.' . $hit[1];
				}
			}
		}
		self::assertSame([], $violations, 'mutable attempt state must come from lrc_attempt_proj (ap.*), never the lrc_attempt fact table');
	}
}
