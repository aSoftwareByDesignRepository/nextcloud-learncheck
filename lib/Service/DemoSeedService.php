<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\AppInfo\Application;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\CourseMapper;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * Seeded demo course (US-111, MH-28): "Explore LearnCheck" — a
 * certification-track sequential path that IS the feature tour:
 *   lesson → practice checkpoint (6 questions, one per type) →
 *   timed exam (samples 5/6, 60% pass) → real verifiable certificate.
 *
 * Guarantees:
 *   - once-only: `seeded_once` appconfig + source_ref='lrc:demo' anchor —
 *     deleting the demo never recreates it (AC-3)
 *   - gated: `seed_demo` admin toggle must be on
 *   - l10n-keyed: every learner-facing string routes through IL10N (AC-4)
 *   - owned by a real uid (requester when author+, else first app/NC
 *     admin) so editing/deleting behaves like any course
 */
class DemoSeedService
{
	public const SOURCE_REF = 'lrc:demo';

	public function __construct(
		private readonly CourseService $courses,
		private readonly CourseMapper $courseMapper,
		private readonly QuestionService $questions,
		private readonly ModuleService $modules,
		private readonly SettingsService $settings,
		private readonly AccessControlService $access,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly IL10N $l,
	) {
	}

	/**
	 * Seed on first app use. Picks a content owner: the requester when
	 * they can author, else the first app admin, else first NC admin.
	 */
	public function seedIfNeeded(string $uid): ?Course
	{
		if (!$this->settings->isSeedDemoEnabled() || $this->settings->wasDemoSeeded()) {
			return null;
		}
		if ($this->courseMapper->findBySourceRef(self::SOURCE_REF) !== null) {
			$this->settings->markDemoSeeded(); // flag lost but demo present
			return null;
		}
		$owner = $this->access->isAuthor($uid) || $this->access->isAppAdmin($uid)
			? $uid
			: $this->pickAdminUid();
		if ($owner === null) {
			return null; // no user can own content yet — retry later
		}
		return $this->seed($owner);
	}

	/** Direct seed (occ path) — still once-only + flag-gated. */
	public function seed(string $ownerUid): ?Course
	{
		if ($this->settings->wasDemoSeeded()
			|| $this->courseMapper->findBySourceRef(self::SOURCE_REF) !== null) {
			return null;
		}
		$course = $this->courses->create($ownerUid, [
			'title' => $this->l->t('Explore LearnCheck'),
			'description' => $this->l->t('A guided tour: lesson, all six question types, practice, and a timed exam ending in a real certificate.'),
			'visibility' => 'instance',
			'published' => true,
			'path_mode' => 'sequential',
			'cert_track' => true,
			'source_ref' => self::SOURCE_REF,
		]);
		$cid = (int)$course->getId();

		// Module 1 — welcome lesson
		$this->modules->create($ownerUid, $cid, [
			'title' => $this->l->t('Welcome'),
			'kind' => 'lesson',
			'payload' => ['body_markdown' => $this->l->t(
				"LearnCheck turns any Nextcloud into a learning platform.\n\n- Courses are **paths**: lessons, quiz checkpoints, exams — in order or free.\n- Answers give instant feedback with explanations.\n- Finish this path and you earn a real, verifiable certificate.\n\nAuthors write lessons in rich text or markdown — your choice per module."
			)],
		]);

		// Pool + six questions — one of each type, each with explanation + tag
		$pool = $this->questions->createPool($ownerUid, $cid, [
			'title' => $this->l->t('Tour questions'),
			'description' => $this->l->t('One question per supported type.'),
		]);
		$pid = (int)$pool->getId();
		$questions = [
			'single' => [
				'stem' => $this->l->t('Which statement about LearnCheck is correct?'),
				'payload' => ['options' => [
					['id' => 'a', 'text' => $this->l->t('It runs inside your Nextcloud — your data stays yours'), 'correct' => true],
					['id' => 'b', 'text' => $this->l->t('It uploads your answers to a cloud service'), 'correct' => false],
					['id' => 'c', 'text' => $this->l->t('It only works on weekdays'), 'correct' => false],
				]],
				'explanation' => $this->l->t('Self-hosted: everything lives in your own instance.'),
				'tags' => ['tour', 'single'],
			],
			'multi' => [
				'stem' => $this->l->t('Which of these are learning activities in LearnCheck?'),
				'payload' => ['options' => [
					['id' => 'a', 'text' => $this->l->t('Practice sessions'), 'correct' => true],
					['id' => 'b', 'text' => $this->l->t('Flashcards'), 'correct' => true],
					['id' => 'c', 'text' => $this->l->t('Timed exams'), 'correct' => true],
					['id' => 'd', 'text' => $this->l->t('Video calls'), 'correct' => false],
				]],
				'explanation' => $this->l->t('Practice, flashcards and exams are built in — calls are not.'),
				'tags' => ['tour', 'multi'],
			],
			'truefalse' => [
				'stem' => $this->l->t('Certificates in LearnCheck can be verified via a public link.'),
				'payload' => ['correct' => true],
				'explanation' => $this->l->t('Every certificate has a public verify URL.'),
				'tags' => ['tour', 'truefalse'],
			],
			'freetext' => [
				'stem' => $this->l->t('In one word: what does a learner collect for correct answers? (hint: X?)'),
				'payload' => ['accepted' => ['XP', 'xp', 'experience points'], 'similarity' => 0.8],
				'explanation' => $this->l->t('XP — the gamification ledger tracks them.'),
				'tags' => ['tour', 'freetext'],
			],
			'numeric' => [
				'stem' => $this->l->t('How many question types does LearnCheck support?'),
				'payload' => ['value' => 6, 'tolerance' => ['amount' => 0]],
				'explanation' => $this->l->t('Single, multi, true/false, free text, numeric, ordering.'),
				'tags' => ['tour', 'numeric'],
			],
			'ordering' => [
				'stem' => $this->l->t('Put the typical learning flow in order.'),
				'payload' => ['items' => [
					$this->l->t('Read the lesson'),
					$this->l->t('Practice the checkpoint'),
					$this->l->t('Pass the exam'),
					$this->l->t('Receive the certificate'),
				]],
				'explanation' => $this->l->t('Lesson → practice → exam → certificate.'),
				'tags' => ['tour', 'ordering'],
			],
		];
		$seedLang = \OCA\LearnCheck\Support\TfLabels::normalizeLang($this->l->getLanguageCode());
		$pos = 0;
		foreach ($questions as $type => $q) {
			$pos++;
			$this->questions->createQuestion($ownerUid, $pid, [
				'type' => $type,
				'stem' => $q['stem'],
				'payload' => $q['payload'],
				'explanation' => $q['explanation'],
				'tags' => $q['tags'],
				'position' => $pos,
				'lang' => $seedLang,
			]);
		}

		// Exam questions live in a dedicated assessment pool. Copying the tour
		// set keeps the demo concise without ever mixing certification items
		// into practice, flashcards, daily challenge, or weak-spot repair.
		$examPool = $this->questions->createPool($ownerUid, $cid, [
			'title' => $this->l->t('Graduation exam questions'),
			'description' => $this->l->t('Assessment-only copies of the tour questions.'),
		]);
		$examPid = (int)$examPool->getId();
		$pos = 0;
		foreach ($questions as $type => $q) {
			$pos++;
			$this->questions->createQuestion($ownerUid, $examPid, [
				'type' => $type,
				'stem' => $q['stem'],
				'payload' => $q['payload'],
				'explanation' => $q['explanation'],
				'tags' => array_values(array_unique(array_merge($q['tags'], ['exam']))),
				'position' => $pos,
				'lang' => $seedLang,
			]);
		}

		// Module 2 — practice checkpoint (no pass bar: it teaches, not gates)
		$this->modules->create($ownerUid, $cid, [
			'title' => $this->l->t('Practice checkpoint'),
			'kind' => 'quiz',
			'payload' => ['pool_id' => $pid, 'pass_percent' => 0, 'question_count' => 6],
		]);

		// Module 3 — the exam that issues the certificate (samples 5 of 6)
		$this->modules->create($ownerUid, $cid, [
			'title' => $this->l->t('Graduation exam'),
			'kind' => 'exam',
			'payload' => [
				'pool_id' => $examPid,
				'pass_percent' => 60,
				'duration_minutes' => 10,
				'question_count' => 5,
			],
		]);

		// Module 4 — explicit legal acknowledgement. Cert-track completion
		// fails closed without this module; it must be part of the demo path.
		$this->modules->create($ownerUid, $cid, [
			'title' => $this->l->t('Acknowledgement'),
			'kind' => 'ack',
			'payload' => ['statement' => $this->l->t('I have taken note of the training content.')],
		]);

		$this->settings->markDemoSeeded();
		return $course;
	}

	private function pickAdminUid(): ?string
	{
		foreach ($this->settings->getAppAdminUserIds() as $uid) {
			if ($this->userManager->userExists($uid)) {
				return $uid;
			}
		}
		$admins = $this->groupManager->get('admin')?->getUsers() ?? [];
		foreach ($admins as $u) {
			return $u->getUID(); // first NC admin owns the demo
		}
		return null;
	}
}
