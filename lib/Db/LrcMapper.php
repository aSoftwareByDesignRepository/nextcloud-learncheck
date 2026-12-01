<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;

/**
 * Shared mapper base for lrc_* tables. Keeps the schema's NOT NULL
 * created_at/updated_at columns honest without forcing every service to
 * remember to stamp them.
 *
 * @template T of Entity
 * @extends QBMapper<T>
 */
abstract class LrcMapper extends QBMapper
{
	public function insert(Entity $entity): Entity
	{
		$now = new \DateTime();
		$fields = $entity->getFieldTypes();
		if (isset($fields['createdAt']) && $entity->getCreatedAt() === null) {
			$entity->setCreatedAt($now);
		}
		if (isset($fields['updatedAt'])) {
			$entity->setUpdatedAt($now);
		}
		return parent::insert($entity);
	}

	public function update(Entity $entity): Entity
	{
		if (isset($entity->getFieldTypes()['updatedAt'])) {
			$entity->setUpdatedAt(new \DateTime());
		}
		return parent::update($entity);
	}
}
