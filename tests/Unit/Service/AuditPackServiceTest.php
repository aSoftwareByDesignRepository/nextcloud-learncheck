<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\Completion;
use OCA\LearnCheck\Db\CompletionMapper;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\Obligation;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AssignmentService;
use OCA\LearnCheck\Service\AuditPackService;
use OCA\LearnCheck\Service\CertificatePdfService;
use OCA\LearnCheck\Service\CompletionService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ObligationService;
use OCA\LearnCheck\Service\OdsBuilder;
use OCP\IURLGenerator;
use Test\TestCase;

final class AuditPackServiceTest extends TestCase
{
	private AccessControlService $access;
	private AssignmentService $assignments;
	private ObligationService $obligations;
	private CompletionMapper $completions;
	private CompletionService $completionService;
	private CourseService $courses;
	private ModuleService $moduleService;
	private IURLGenerator $urls;
	private AuditPackService $s;

	protected function setUp(): void
	{
		$this->access = $this->createMock(AccessControlService::class);
		$this->assignments = $this->createMock(AssignmentService::class);
		$this->obligations = $this->createMock(ObligationService::class);
		$this->completions = $this->createMock(CompletionMapper::class);
		$this->completionService = $this->createMock(CompletionService::class);
		$this->courses = $this->createMock(CourseService::class);
		$this->moduleService = $this->createMock(ModuleService::class);
		$this->urls = $this->createMock(IURLGenerator::class);
		$this->urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $params) => 'https://cloud.example/verify/' . ($params['certId'] ?? '')
		);
		$this->s = new AuditPackService(
			$this->access,
			$this->assignments,
			$this->obligations,
			$this->completions,
			$this->completionService,
			$this->courses,
			$this->moduleService,
			new CertificatePdfService(),
			new OdsBuilder(),
			$this->urls,
		);
	}

	private function assignment(): Assignment
	{
		$a = new Assignment();
		$a->setId(7);
		$a->setCourseId(3);
		return $a;
	}

	private function course(): Course
	{
		$c = new Course();
		$c->setId(3);
		$c->setOwnerUid('owner');
		$c->setTitle('Fire Safety 2026');
		return $c;
	}

	private function obligation(string $uid, string $status = 'done'): Obligation
	{
		$o = new Obligation();
		$o->setUserId($uid);
		$o->setAssignmentId(7);
		$o->setStatus($status);
		$o->setCycle(1);
		$o->setWindowDue(new \DateTime('2026-03-01'));
		$o->setCompletedAt($status === 'done' ? new \DateTime('2026-02-10 12:00:00') : null);
		return $o;
	}

	private function completion(string $uid, string $certId, string $hash): Completion
	{
		$c = new Completion();
		$c->setUserId($uid);
		$c->setCourseId(3);
		$c->setCertId($certId);
		$c->setCourseTitle('Fire Safety 2026');
		$c->setHolderName($uid);
		$c->setContentHash($hash);
		$c->setScore(92.5);
		$c->setIssuedAt(new \DateTime('2026-02-10 12:00:00'));
		$c->setAcknowledgedAt(new \DateTime('2026-02-10 11:59:00'));
		return $c;
	}

	/** @return array<string,string> path => content */
	private function unzip(string $binary): array
	{
		$tmp = tempnam(sys_get_temp_dir(), 'ziptest-');
		file_put_contents($tmp, $binary);
		$zip = new \ZipArchive();
		$zip->open($tmp);
		$out = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
		}
		$zip->close();
		unlink($tmp);
		return $out;
	}

	private function wireHappyPath(string $currentHash): void
	{
		$this->assignments->method('requireEditable')->willReturn($this->assignment());
		$this->courses->method('get')->willReturn($this->course());
		$this->completionService->method('courseContentHash')->willReturn($currentHash);
		$module = new Module();
		$module->setId(11);
		$module->setKind('content');
		$module->setTitle('Intro');
		$module->setPosition(0);
		$module->setPayloadJson('{"body":"fire hot"}');
		$this->moduleService->method('listFor')->willReturn([$module]);
	}

	public function testManagerGateIsEnforced(): void
	{
		$this->access->expects($this->once())->method('assertManager')->with('boss');
		$this->wireHappyPath('hash-current');
		$this->obligations->method('byAssignment')->willReturn([]);
		$this->completions->method('findByCourse')->willReturn([]);
		$this->s->build('boss', 7);
	}

	public function testZipContainsMatrixCsvOdsSnapshotAndManifest(): void
	{
		$hash = str_repeat('a', 64);
		$this->wireHappyPath($hash);
		$this->obligations->method('byAssignment')->willReturn([$this->obligation('alice')]);
		$this->completions->method('findByCourse')->willReturn([
			$this->completion('alice', 'LRC-0123456789ABCDEF', $hash),
		]);

		$result = $this->s->build('boss', 7);
		$this->assertStringStartsWith('PK', $result['zip']);
		$this->assertStringContainsString('learncheck-audit-pack-7-', $result['filename']);
		$this->assertSame(1, $result['certificate_count']);
		$this->assertSame(1, $result['row_count']);

		$files = $this->unzip($result['zip']);
		foreach (['manifest.json', 'compliance-matrix.csv', 'compliance-matrix.ods', 'content-snapshot.json', 'certificates/LRC-0123456789ABCDEF.pdf'] as $path) {
			$this->assertArrayHasKey($path, $files, "missing {$path}");
		}
		$this->assertStringStartsWith('%PDF-1.4', $files['certificates/LRC-0123456789ABCDEF.pdf']);
		$this->assertStringStartsWith('PK', $files['compliance-matrix.ods']);
	}

	public function testMatrixRowCarriesFrozenHashAndMatchFlag(): void
	{
		$frozen = str_repeat('a', 64);
		$this->wireHappyPath($frozen);
		$this->obligations->method('byAssignment')->willReturn([$this->obligation('alice')]);
		$this->completions->method('findByCourse')->willReturn([
			$this->completion('alice', 'LRC-0123456789ABCDEF', $frozen),
		]);
		$files = $this->unzip($this->s->build('boss', 7)['zip']);
		$csv = $files['compliance-matrix.csv'];
		$this->assertStringContainsString('alice', $csv);
		$this->assertStringContainsString($frozen, $csv);
		$this->assertStringContainsString(',"yes"', $csv); // content_hash_matches_snapshot

		// Edited content → mismatch must surface, never be hidden.
		$this->wireHappyPathOnNewMock($frozen, str_repeat('b', 64), $files);
	}

	private function wireHappyPathOnNewMock(string $frozen, string $drifted, array $files): void
	{
		$completionService = $this->createMock(CompletionService::class);
		$completionService->method('courseContentHash')->willReturn($drifted);
		$s = new AuditPackService(
			$this->access,
			$this->assignments,
			$this->obligations,
			$this->completions,
			$completionService,
			$this->courses,
			$this->moduleService,
			new CertificatePdfService(),
			new OdsBuilder(),
			$this->urls,
		);
		$files2 = $this->unzip($s->build('boss', 7)['zip']);
		$this->assertStringContainsString(',"no"', $files2['compliance-matrix.csv']);
		$snapshot = json_decode($files2['content-snapshot.json'], true);
		$this->assertSame($drifted, $snapshot['content_hash']);
	}

	public function testManifestSha256MatchesEveryFile(): void
	{
		$this->wireHappyPath(str_repeat('c', 64));
		$this->obligations->method('byAssignment')->willReturn([$this->obligation('alice')]);
		$this->completions->method('findByCourse')->willReturn([]);
		$files = $this->unzip($this->s->build('boss', 7)['zip']);
		$manifest = json_decode($files['manifest.json'], true);
		$this->assertSame(1, $manifest['format_version']);
		$this->assertSame(7, $manifest['assignment_id']);
		foreach ($manifest['files'] as $entry) {
			$this->assertArrayHasKey($entry['path'], $files);
			$this->assertSame(hash('sha256', $files[$entry['path']]), $entry['sha256'], "hash mismatch for {$entry['path']}");
			$this->assertSame(strlen($files[$entry['path']]), $entry['bytes']);
		}
		// The manifest must not list itself (unverifiable self-reference).
		foreach ($manifest['files'] as $entry) {
			$this->assertNotSame('manifest.json', $entry['path']);
		}
	}

	public function testMatrixCsvIsFormulaInjectionSafe(): void
	{
		$this->wireHappyPath(str_repeat('d', 64));
		$this->obligations->method('byAssignment')->willReturn([$this->obligation('=cmd|/c calc!A1')]);
		$this->completions->method('findByCourse')->willReturn([]);
		$files = $this->unzip($this->s->build('boss', 7)['zip']);
		$this->assertStringContainsString('"' . "'=cmd|/c calc!A1" . '"', $files['compliance-matrix.csv']);
	}

	public function testSnapshotCarriesModulePayloadAndHashInputs(): void
	{
		$hash = str_repeat('e', 64);
		$this->wireHappyPath($hash);
		$this->obligations->method('byAssignment')->willReturn([]);
		$this->completions->method('findByCourse')->willReturn([]);
		$files = $this->unzip($this->s->build('boss', 7)['zip']);
		$snapshot = json_decode($files['content-snapshot.json'], true);
		$this->assertSame(3, $snapshot['course_id']);
		$this->assertSame($hash, $snapshot['content_hash']);
		$this->assertSame('{"body":"fire hot"}', $snapshot['modules'][0]['payload_json']);
		$this->assertSame(md5('{"body":"fire hot"}'), $snapshot['modules'][0]['payload_md5']);
	}

	public function testUncertifiedCompletionYieldsNoCertificateFile(): void
	{
		$this->wireHappyPath(str_repeat('f', 64));
		$this->obligations->method('byAssignment')->willReturn([$this->obligation('alice')]);
		$c = $this->completion('alice', 'LRC-0123456789ABCDEF', str_repeat('f', 64));
		$c->setCertId(null);
		$this->completions->method('findByCourse')->willReturn([$c]);
		$result = $this->s->build('boss', 7);
		$this->assertSame(0, $result['certificate_count']);
		$files = $this->unzip($result['zip']);
		foreach (array_keys($files) as $path) {
			$this->assertStringStartsNotWith('certificates/', $path);
		}
	}
}
