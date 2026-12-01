<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Public;

use OCA\LearnCheck\Db\CompletionMapper;
use OCA\LearnCheck\Public\DutyTypeGateReadFacade;
use OCA\LearnCheck\Public\LrcCompletionReadFacade;
use Test\TestCase;

/**
 * Static facade-probe contract: sibling consumers must keep one stable seam,
 * and the DutyCheck gate must consume that seam rather than completion storage.
 */
final class FacadeContractProbeTest extends TestCase
{
	public function testCompletionFacadeExposesOnlyTheTwoContractReads(): void
	{
		$this->assertGreaterThanOrEqual(1, LrcCompletionReadFacade::FACADE_VERSION);
		foreach (['hasCompleted', 'completionFor'] as $method) {
			$this->assertTrue(method_exists(LrcCompletionReadFacade::class, $method), $method . ' missing');
			$reflection = new \ReflectionMethod(LrcCompletionReadFacade::class, $method);
			$this->assertSame(['uid', 'courseId'], array_map(static fn ($p) => $p->getName(), $reflection->getParameters()));
		}
	}

	public function testCompletionForContractShapeIsDocumentedAndAllowlisted(): void
	{
		$method = new \ReflectionMethod(LrcCompletionReadFacade::class, 'completionFor');
		$doc = (string)$method->getDocComment();
		foreach (['completionId', 'courseId', 'courseTitle', 'score', 'certId', 'issuedAt', 'validUntil', 'valid', 'lateCompletion'] as $key) {
			$this->assertStringContainsString($key, $doc);
		}
		foreach (['verifyTokenHash', 'certSignature', 'certPrivateKey'] as $secret) {
			$this->assertStringNotContainsString($secret, $doc);
		}
	}

	public function testIntegrationBridgesHaveNoStaticSiblingDependency(): void
	{
		foreach (['AzcOrgBridge', 'TicketCheckKbBridge'] as $class) {
			$path = dirname(__DIR__, 3) . '/lib/Integration/' . $class . '.php';
			$source = (string)file_get_contents($path);
			$this->assertStringNotContainsString('use OCA\\ArbeitszeitCheck\\', $source);
			$this->assertStringNotContainsString('use OCA\\TicketCheck\\', $source);
			$this->assertStringNotContainsString('new \\OCA\\ArbeitszeitCheck\\', $source);
			$this->assertStringNotContainsString('new \\OCA\\TicketCheck\\', $source);
		}
	}

	public function testDutyGateConsumesCompletionFacadeNeverCompletionMapper(): void
	{
		$constructor = new \ReflectionMethod(DutyTypeGateReadFacade::class, '__construct');
		$types = array_map(static function (\ReflectionParameter $parameter): ?string {
			$type = $parameter->getType();
			return $type instanceof \ReflectionNamedType ? $type->getName() : null;
		}, $constructor->getParameters());

		$this->assertContains(LrcCompletionReadFacade::class, $types);
		$this->assertNotContains(CompletionMapper::class, $types);
		$this->assertTrue(method_exists(DutyTypeGateReadFacade::class, 'verdictFor'));
		$this->assertGreaterThanOrEqual(1, DutyTypeGateReadFacade::FACADE_VERSION);
	}
}
