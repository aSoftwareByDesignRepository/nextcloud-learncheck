<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Db;

use OCA\LearnCheck\Db\ImportMapper;
use OCP\IDBConnection;
use Test\TestCase;

final class ImportMapperFingerprintTest extends TestCase
{
	public function testFingerprintIsPerUserContentAddressed(): void
	{
		$mapper = new ImportMapper($this->createMock(IDBConnection::class));
		$content = "stem,type\nWhat?,single\n";
		$alice = $mapper->fingerprint('alice', $content);
		self::assertSame($alice, $mapper->fingerprint('alice', $content), 'same author + content is stable');
		self::assertNotSame($alice, $mapper->fingerprint('bob', $content), 'another author never collides');
		self::assertNotSame($alice, hash('sha256', $content), 'not the bare content hash');
		self::assertNotSame($alice, $mapper->fingerprint('alice', $content . 'x'), 'content still matters');
	}
}
