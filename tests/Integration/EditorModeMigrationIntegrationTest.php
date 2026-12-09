<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Migration\Version1012Date20261207100000;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use Test\TestCase;

/**
 * Executes the §10.9e legacy editor-mode migration against the real database.
 * The guided/expert mapping is data migration behavior, not just source text.
 */
final class EditorModeMigrationIntegrationTest extends TestCase
{
	private IDBConnection $db;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		parent::setUp();
		$this->db = \OCP\Server::get(IDBConnection::class);
		if (!$this->db->tableExists('lrc_pref')) {
			$this->markTestSkipped('lrc_pref not present; run schema repair first.');
		}
	}

	public function testLegacyEditorModeValuesMigrateToSpecVocabulary(): void
	{
		$suffix = substr(bin2hex(random_bytes(6)), 0, 12);
		$guided = 'lrced_g_' . $suffix;
		$expert = 'lrced_e_' . $suffix;
		$control = 'lrced_c_' . $suffix;
		$users = [$guided, $expert, $control];
		try {
			$this->insertPref($guided, 'editor_mode', 'guided');
			$this->insertPref($expert, 'editor_mode', 'expert');
			$this->insertPref($control, 'editor_mode', 'rich');
			$this->insertPref($control, 'srs_engine', 'leitner');

			$schema = $this->createMock(ISchemaWrapper::class);
			$schema->method('hasTable')->with('lrc_pref')->willReturn(true);
			$output = $this->createMock(IOutput::class);
			$migration = new Version1012Date20261207100000($this->db);
			$migration->postSchemaChange($output, static fn (): ISchemaWrapper => $schema, []);

			self::assertSame('auto', $this->prefValue($guided, 'editor_mode'));
			self::assertSame('markdown', $this->prefValue($expert, 'editor_mode'));
			self::assertSame('rich', $this->prefValue($control, 'editor_mode'));
			self::assertSame('leitner', $this->prefValue($control, 'srs_engine'));
		} finally {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('lrc_pref')
				->where($qb->expr()->in('user_id', $qb->createNamedParameter($users, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
	}

	private function insertPref(string $uid, string $key, string $value): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_pref')
			->setValue('user_id', $qb->createNamedParameter($uid))
			->setValue('key', $qb->createNamedParameter($key))
			->setValue('value', $qb->createNamedParameter($value))
			->setValue('updated_at', $qb->createNamedParameter((new \DateTime())->format('Y-m-d H:i:s')));
		$qb->executeStatement();
	}

	private function prefValue(string $uid, string $key): ?string
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('value')
			->from('lrc_pref')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('key', $qb->createNamedParameter($key)));
		$value = $qb->executeQuery()->fetchOne();
		return $value === false ? null : (string)$value;
	}
}
