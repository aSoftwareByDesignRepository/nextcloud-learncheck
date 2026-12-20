<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Activity\ActivityEventService;
use OCA\LearnCheck\Db\Completion;
use OCA\LearnCheck\Db\CompletionMapper;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\Modprog;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;

/**
 * Completions + certificates (§10.6): append-only records, hash-chained
 * entries (prev_hash → entry_hash), public verify by unguessable
 * verify-token (stored hashed). Digital acknowledgement (MH-19) is a
 * hard gate for cert-tracked courses.
 */
class CompletionService
{
	public function __construct(
		private readonly CompletionMapper $completions,
		private readonly ModuleService $moduleService,
		private readonly CourseService $courses,
		private readonly TokenService $tokens,
		private readonly IConfig $config,
		private readonly QuestionMapper $questions,
		private readonly ?IUserManager $userManager = null,
		private readonly ?ActivityEventService $activity = null,
		private readonly ?ILockingProvider $locking = null,
	) {
	}

	/**
	 * Evaluate completion: all required modules done → issue (or return
	 * the existing) completion. Idempotent per user+course.
	 */
	public function evaluate(string $uid, int $courseId): ?Completion
	{
		$course = $this->courses->get($courseId);
		if ($course === null) {
			throw new NotFoundException();
		}
		$modules = $this->moduleService->listFor($uid, $courseId);
		$progress = $this->moduleService->progressMap($uid, $courseId);
		$ackEvidence = null;
		$requiredModuleSeen = false;
		foreach ($modules as $m) {
			if ($m->getRequired() !== 1 || $m->getPretest() === 1) {
				continue;
			}
			$requiredModuleSeen = true;
			$p = $progress[(int)$m->getId()] ?? null;
			if ($p === null || $p->getStatus() !== 'done') {
				return null;
			}
			if ($m->getKind() === 'ack') {
				$payload = json_decode((string)$m->getPayloadJson(), true) ?: [];
				$statement = (string)($payload['statement'] ?? '');
				$ackEvidence = [
					'at' => $p->getCompletedAt() ?? new \DateTime(),
					'version' => self::ackTextVersion($statement),
				];
			}
		}
		if (!$requiredModuleSeen) {
			return null;
		}
		// US-091: certification is impossible without an explicit, required
		// acknowledgement module. A missing module is an authoring defect and
		// must fail closed, never silently issue proof.
		if ($course->getCertTrack() === 1 && $ackEvidence === null) {
			return null;
		}
		if ($this->locking === null) {
			return $this->issue($uid, $course, $ackEvidence);
		}
		// lrc_completion has no unique (user, course) key and the hash chain
		// is global: unserialized check-then-insert can issue two certificates
		// for one learner or fork the genesis link. Completions are rare, so
		// one chain-wide lock is cheap and closes both races.
		$lockKey = 'learncheck-completion-issue';
		$this->locking->acquireLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE, 'completion issue');
		try {
			return $this->issue($uid, $course, $ackEvidence);
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function issue(string $uid, Course $course, ?array $ackEvidence): Completion
	{
		$courseId = (int)$course->getId();
		$existing = $this->completions->findForUserCourse($uid, $courseId);
		if ($existing !== null) {
			return $existing;
		}
		$c = new Completion();
		$c->setUserId($uid);
		$c->setCourseId($courseId);
		$now = new \DateTime();
		$c->setIssuedAt($now);
		$c->setCourseTitle($course->getTitle());
		$c->setHolderName($this->displayName($uid));
		$c->setLateCompletion(0);
		if ($ackEvidence !== null) {
			$c->setAcknowledgedAt($ackEvidence['at']);
			$c->setAckTextVersion($ackEvidence['version']);
		}
		$c->setValidUntil($this->validUntil($course));
		if ($course->getCertTrack() === 1) {
			$c->setCertId($this->tokens->mintCertId());
			$verifyToken = $this->tokens->mint();
			$c->setVerifyTokenHash($this->tokens->hash($verifyToken));
			$c->setContentHash($this->courseContentHash($course));
		} else {
			// NULL (not '') — both columns are unique-indexed; NULLs coexist.
			$c->setCertId(null);
			$c->setVerifyTokenHash(null);
			$c->setContentHash('');
		}
		$inserted = $this->completions->insertChained($c, function (Completion $row, ?Completion $latest) use ($course): void {
			$row->setPrevHash($latest?->getEntryHash() ?? 'GENESIS');
			if ($course->getCertTrack() === 1) {
				[$signature, $publicKey] = $this->signCompletion($row);
				$row->setCertSignature($signature);
				$row->setCertPublicKey($publicKey);
			}
			$row->setEntryHash($this->entryHash($row));
		});
		$courseTitle = (string)($inserted->getCourseTitle() ?? $course->getTitle());
		$this->activity?->completionIssued($uid, $courseId, $courseTitle);
		if ($inserted->getCertId() !== null) {
			$this->activity?->certificateIssued($uid, $courseId, $courseTitle, (string)$inserted->getCertId());
		}
		return $inserted;
	}

	/** Versioned acknowledgement statement hash stored on completion evidence. */
	public static function ackTextVersion(string $statement): string
	{
		return substr(hash('sha256', $statement), 0, 16);
	}

	/**
	 * MH-19 ack: completes the ack module → unblocks evaluation.
	 *
	 * New clients echo the statement version they rendered. When present it
	 * must match the current author text exactly: otherwise the learner would
	 * sign a version race without ever seeing the replaced statement. Legacy
	 * clients that omit the additive field keep the pre-existing explicit
	 * acknowledgement path; the completion evidence still stores the server-
	 * owned current statement hash.
	 */
	public function acknowledge(string $uid, int $moduleId, ?string $ackTextVersion = null): Modprog
	{
		$module = $this->moduleService->requireModule($uid, $moduleId);
		if (!$this->moduleService->isUnlocked($uid, $module)) {
			throw new DomainException('module_locked', 'Finish the previous module first', 423);
		}
		if ($module->getKind() === 'ack') {
			$payload = json_decode((string)$module->getPayloadJson(), true) ?: [];
			$statement = (string)($payload['statement'] ?? '');
			if (trim($statement) === '') {
				throw new DomainException('ack_statement_missing', 'The acknowledgement text is missing. Contact the course author.', 409);
			}
			$currentVersion = self::ackTextVersion($statement);
			if ($ackTextVersion !== null && !hash_equals($currentVersion, $ackTextVersion)) {
				throw new DomainException('ack_statement_stale', 'The acknowledgement text changed. Review the current statement again.', 409);
			}
			return $this->moduleService->markDone($uid, $moduleId);
		}
		if ($module->getKind() !== 'lesson') {
			throw new DomainException('not_ack_module', 'Module does not require acknowledgement', 422);
		}
		// Lesson completion is two-factor by design: minimum dwell AND an
		// explicit learner confirmation. Either alone is gameable or accidental.
		$progress = $this->moduleService->progressMap($uid, (int)$module->getCourseId())[(int)$moduleId] ?? null;
		$threshold = max(0, (int)$module->getMinDwellSeconds());
		if ($progress === null || $progress->getDwellSeconds() < $threshold) {
			throw new DomainException('dwell_required', 'Read the lesson before confirming completion', 409);
		}
		return $this->moduleService->markDone($uid, $moduleId);
	}

	/** Public verify: look up by cert id — unguessable, non-sequential. */
	public function verify(string $certId): ?array
	{
		if (!preg_match('/^LRC-[0-9A-F]{16}$/', $certId)) {
			return null;
		}
		$c = $this->completions->findByCertId($certId);
		if ($c === null) {
			return null;
		}
		$course = $this->courses->get((int)$c->getCourseId());
		$valid = $c->getValidUntil() === null || $c->getValidUntil() > new \DateTime();
		return [
			'cert_id' => $c->getCertId(),
			'course_title' => $c->getCourseTitle() ?? $course?->getTitle(),
			'holder_name' => $c->getHolderName(),
			'issued_at' => $c->getIssuedAt()?->format('c'),
			'valid_until' => $c->getValidUntil()?->format('c'),
			'valid' => $valid,
			'acknowledged' => $c->getAcknowledgedAt() !== null,
			'signature_algorithm' => $c->getCertSignature() !== null ? 'Ed25519' : null,
			'signature' => $c->getCertSignature(),
			'public_key' => $c->getCertPublicKey(),
			'signature_valid' => $c->getCertSignature() !== null ? $this->signatureValid($c) : null,
		];
	}

	/** Verify the Ed25519 certificate signature over immutable proof fields. */
	public function signatureValid(Completion $c): bool
	{
		$sig = $c->getCertSignature();
		$pub = $c->getCertPublicKey();
		if ($sig === null || $pub === null || !function_exists('sodium_crypto_sign_verify_detached')) {
			return false;
		}
		$rawSig = base64_decode($sig, true);
		$rawPub = base64_decode($pub, true);
		return is_string($rawSig) && is_string($rawPub)
			&& sodium_crypto_sign_verify_detached($rawSig, $this->canonicalPayload($c), $rawPub);
	}

	/** @return array{0:string,1:string} signature and public key, both base64 */
	private function signCompletion(Completion $c): array
	{
		if (!function_exists('sodium_crypto_sign_keypair')) {
			throw new \RuntimeException('LearnCheck certificate signing requires the PHP sodium extension');
		}
		$secret = (string)$this->config->getAppValue('learncheck', 'cert_sign_secret', '');
		$public = (string)$this->config->getAppValue('learncheck', 'cert_sign_public', '');
		if ($secret === '' || $public === '') {
			$keypair = sodium_crypto_sign_keypair();
			$secret = base64_encode(sodium_crypto_sign_secretkey($keypair));
			$public = base64_encode(sodium_crypto_sign_publickey($keypair));
			$this->config->setAppValue('learncheck', 'cert_sign_secret', $secret);
			$this->config->setAppValue('learncheck', 'cert_sign_public', $public);
		}
		$rawSecret = base64_decode($secret, true);
		$rawPublic = base64_decode($public, true);
		if (!is_string($rawSecret) || !is_string($rawPublic)) {
			throw new \RuntimeException('LearnCheck certificate signing key is corrupt');
		}
		return [
			base64_encode(sodium_crypto_sign_detached($this->canonicalPayload($c), $rawSecret)),
			base64_encode($rawPublic),
		];
	}

	private function canonicalPayload(Completion $c): string
	{
		return implode('|', [
			'LRC-CERT-v1',
			(string)$c->getCertId(),
			(string)$c->getCourseId(),
			(string)$c->getContentHash(),
			(string)($c->getIssuedAt()?->format('U') ?? ''),
			(string)($c->getValidUntil()?->format('U') ?? ''),
		]);
	}

	private function displayName(string $uid): string
	{
		$user = $this->userManager?->get($uid);
		$name = trim((string)($user?->getDisplayName() ?? ''));
		return $name !== '' ? $name : $uid;
	}


	/** Hash-chain tamper check: entry_hash covers the row + prev link. */
	public function chainValid(Completion $c): bool
	{
		return hash_equals((string)$c->getEntryHash(), $this->entryHash($c));
	}

	private function entryHash(Completion $c): string
	{
		return hash('sha256', implode('|', [
			(string)$c->getCourseId(),
			(string)($c->getIssuedAt()?->format('U') ?? ''),
			(string)$c->getCertId(),
			(string)$c->getContentHash(),
			(string)($c->getPrevHash() ?? ''),
			$this->instanceSecret(),
		]));
	}

	/**
	 * Deterministic course-content hash — single source of truth for the
	 * value frozen into every completion record. The audit pack recomputes
	 * it through this exact method so a drifting hash is always evidence
	 * of edited content, never of a diverging algorithm.
	 */
	public function courseContentHash(Course $course): string
	{
		$parts = [(string)$course->getId(), (string)$course->getTitle()];
		$poolIds = [];
		foreach ($this->moduleService->listForCourseInternal((int)$course->getId()) as $m) {
			$parts[] = implode(':', [
				'm',
				(string)$m->getId(),
				(string)$m->getKind(),
				(string)$m->getPosition(),
				(string)$m->getRequired(),
				md5((string)$m->getPayloadJson()),
			]);
			if ($m->getRefPoolId() !== null) {
				$poolIds[(int)$m->getRefPoolId()] = true;
			}
		}
		// Quiz/exam modules reference pools; hashing only the reference would
		// let question edits escape the certificate proof. Freeze every active
		// question payload reachable from the module graph into the hash.
		foreach (array_keys($poolIds) as $poolId) {
			foreach ($this->questions->findByPool((int)$poolId) as $q) {
				$parts[] = implode(':', [
					'q',
					(string)$q->getId(),
					(string)$q->getType(),
					md5((string)$q->getStem()),
					md5((string)$q->getPayload()),
					md5((string)($q->getExplanation() ?? '')),
					md5((string)($q->getMnemonic() ?? '')),
					md5((string)($q->getTags() ?? '')),
					(string)$q->getActive(),
				]);
			}
		}
		return hash('sha256', implode('|', $parts));
	}

	private function validUntil(Course $course): ?\DateTime
	{
		$months = $course->getCertValidityMonths();
		if ($months === null || $months <= 0) {
			return null;
		}
		return (new \DateTime())->modify("+{$months} months");
	}

	private function instanceSecret(): string
	{
		$secret = (string)$this->config->getSystemValue('secret', '');
		return $secret !== '' ? $secret : 'learncheck-no-secret';
	}
}
