<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getAnonattemptId()
 * @method void setAnonattemptId(int $v)
 * @method int getQuestionId()
 * @method void setQuestionId(int $v)
 * @method ?int getCorrect()
 * @method void setCorrect(?int $v)
 * @method ?\DateTime getRespondedAt()
 * @method void setRespondedAt(?\DateTime $v)
 */
class Anonresp extends Entity
{
	protected ?int $anonattemptId = null;
	protected ?int $questionId = null;
	protected ?int $correct = null;
	protected ?\DateTime $respondedAt = null;

	public function __construct()
	{
		$this->addType('anonattemptId', 'integer');
		$this->addType('questionId', 'integer');
		$this->addType('correct', 'integer');
		$this->addType('respondedAt', 'datetime');
	}
}
