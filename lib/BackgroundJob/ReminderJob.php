<?php

declare(strict_types=1);

namespace OCA\LearnCheck\BackgroundJob;

use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Db\ObligationMapper;
use OCA\LearnCheck\Integration\AzcOrgBridge;
use OCA\LearnCheck\Service\NotificationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Mandatory-training reminder ladder (§10.9d): renewal notice, T-30/T-7/due,
 * then one manager escalation. Delivery is claimed only after NotificationService
 * confirms dispatch; a transient notifier failure is retried on the next run.
 * Voluntary invitations and terminal declines are deliberately never nagged.
 */
class ReminderJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly ObligationMapper $obligations,
		private readonly AssignmentMapper $assignments,
		private readonly NotificationService $notifications,
		private readonly AzcOrgBridge $azcOrg,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run($argument): void
	{
		$now = new \DateTime();
		foreach ($this->assignments->findActive() as $a) {
			if ($a->getMandatory() !== 1) {
				continue;
			}
			foreach ($this->obligations->findByAssignment((int)$a->getId()) as $o) {
				if (!in_array($o->getStatus(), ['open', 'in_progress', 'overdue', 'expired_renewal'], true)) {
					continue;
				}
				$due = $o->getWindowDue();
				if ($due === null) {
					continue;
				}
				$dirty = false;
				$title = $a->getTitle() ?? ('Course #' . $a->getCourseId());
				if ($o->getCycle() > 1 && $o->getRenewalNotifiedAt() === null && $o->getStatus() !== 'expired_renewal') {
					if ($this->notifications->send($o->getUserId(), 'renewal_open', 'obligation', (string)$o->getId(), [$title])) {
						$o->setRenewalNotifiedAt($now);
						$dirty = true;
					}
				}

				$secondsLeft = $due->getTimestamp() - $now->getTimestamp();
				$daysLeft = (int)floor($secondsLeft / 86400);
				$dueToday = $due->format('Y-m-d') === $now->format('Y-m-d');
				if ($secondsLeft > 0 && !$dueToday) {
					if ($daysLeft > 7 && $daysLeft <= 30 && $o->getRemindT30At() === null) {
						if ($this->notifications->send($o->getUserId(), 'obligation_due', 'obligation', (string)$o->getId(), [$title])) {
							$o->setRemindT30At($now);
							$dirty = true;
						}
					} elseif ($daysLeft <= 7 && $o->getRemindT7At() === null) {
						if ($this->notifications->send($o->getUserId(), 'obligation_due', 'obligation', (string)$o->getId(), [$title])) {
							$o->setRemindT7At($now);
							$dirty = true;
						}
					}
				} else {
					if ($o->getRemindDueAt() === null) {
						if ($this->notifications->send($o->getUserId(), 'obligation_overdue', 'obligation', (string)$o->getId(), [$title])) {
							$o->setRemindDueAt($now);
							$dirty = true;
						}
					}
					if ($secondsLeft <= 0 && $o->getEscalatedAt() === null) {
						$allEscalationsAccepted = true;
						foreach ($this->escalationRecipients((string)$a->getCreatorUid(), $o->getUserId()) as $recipient) {
							if (!$this->notifications->send($recipient, 'obligation_escalated', 'obligation', (string)$o->getId(), [$title, $o->getUserId()])) {
								$allEscalationsAccepted = false;
							}
						}
						if ($allEscalationsAccepted) {
							$o->setEscalatedAt($now);
							$dirty = true;
						}
					}
				}

				if ($dirty) {
					$o->setUpdatedAt($now);
					$this->obligations->update($o);
				}
			}
		}
	}

	/** @return list<string> */
	private function escalationRecipients(string $creatorUid, string $learnerUid): array
	{
		$recipients = [];
		foreach (array_merge([$creatorUid], $this->azcOrg->managersFor($learnerUid)) as $uid) {
			$uid = trim($uid);
			if ($uid !== '') {
				$recipients[$uid] = true;
			}
		}
		return array_keys($recipients);
	}
}
