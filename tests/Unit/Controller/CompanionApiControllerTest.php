<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\CompanionApiController;
use OCA\LearnCheck\Db\Cardstate;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\Media;
use OCA\LearnCheck\Db\MediaMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Db\SynceventMapper;
use OCA\LearnCheck\Exception\AppAccessDeniedException;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CardStateService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\GamificationService;
use OCA\LearnCheck\Service\LicenseService;
use OCA\LearnCheck\Service\MasteryProjectionService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCA\LearnCheck\Service\ObligationService;
use OCA\LearnCheck\Service\PreferenceService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\SessionPlanService;
use OCA\LearnCheck\Service\SettingsService;
use OCA\LearnCheck\Support\TfLabels;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\L10N\IFactory as IL10NFactory;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Test\TestCase;

final class CompanionApiControllerTest extends TestCase
{
	public function testSyncForwardsOccurredAtToGamificationAndCardstate(): void
	{
		$occurred = new \DateTimeImmutable('2026-01-03T10:15:00+00:00');
		$events = [[
			'question_id' => 5,
			'correct' => true,
			'client_uuid' => 'cu-companion-1',
			'answer' => 'a',
			'occurred_at' => $occurred->format('c'),
			'recall' => ['mode' => 'self_grade', 'committed' => true, 'options_revealed' => true, 'grade' => 'right'],
		]];
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnMap([
			['events', [], $events],
		]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$question = new Question();
		$question->setType('single');
		$question->setPoolId(10);
		$pool = new Pool();
		$pool->setId(10);
		$pool->setCourseId(7);
		$pool->setRecallFirst(1);
		$questions = $this->createMock(QuestionService::class);
		$questions->method('requireQuestion')->with('learner1', 5)->willReturn($question);
		$questions->method('requirePool')->with('learner1', 10)->willReturn($pool);
		$modules = $this->createMock(ModuleService::class);
		$modules->method('examPoolIds')->with(7)->willReturn([]);

		$syncEvents = $this->createMock(SynceventMapper::class);
		$syncEvents->method('claim')->willReturn(true);
		$responses = $this->createMock(ResponseMapper::class);
		$responses->method('insert')->willReturnArgument(0);

		$gamificationArgs = null;
		$gamification = $this->createMock(GamificationService::class);
		$gamification->expects($this->once())
			->method('recordReviewClaimed')
			->willReturnCallback(function (...$args) use (&$gamificationArgs) {
				$gamificationArgs = $args;
				return true;
			});

		$cardArgs = null;
		$cards = $this->createMock(CardStateService::class);
		$cards->expects($this->once())
			->method('applySelfGrade')
			->willReturnCallback(function (...$args) use (&$cardArgs) {
				$cardArgs = $args;
				return new Cardstate();
			});

		$settings = $this->createMock(SettingsService::class);
		$settings->method('isOfflineSyncAllowed')->willReturn(true);
		$db = $this->createMock(IDBConnection::class);
		$db->method('inTransaction')->willReturn(true);

		$controller = new CompanionApiController(
			$request,
			$session,
			$this->createMock(AccessControlService::class),
			$this->createMock(CourseService::class),
			$questions,
			$cards,
			$this->createMock(AttemptService::class),
			$gamification,
			$this->createMock(ObligationService::class),
			$modules,
			$this->createMock(LicenseService::class),
			$settings,
			$syncEvents,
			$responses,
			$this->createMock(PreferenceService::class),
			$db,
			$this->createMock(MediaMapper::class),
			$this->createMock(ObjectiveService::class),
			$this->createMock(MasteryProjectionService::class),
			$this->createMock(SessionPlanService::class),
		);

		$data = $controller->sync()->getData();
		$this->assertSame(1, $data['applied']);
		$this->assertSame(0, $data['deduped']);
		$this->assertSame('learner1', $gamificationArgs[0]);
		$this->assertSame(5, $gamificationArgs[1]);
		$this->assertTrue($gamificationArgs[2]);
		$this->assertSame('cu-companion-1', $gamificationArgs[4]);
		$this->assertSame($occurred->format('c'), $gamificationArgs[5]['occurred_at']);
		$this->assertInstanceOf(\DateTimeInterface::class, $gamificationArgs[6]);
		$this->assertSame($occurred->format('c'), $gamificationArgs[6]->format('c'));
		$this->assertSame('right', $cardArgs[2]);
		$this->assertInstanceOf(\DateTimeInterface::class, $cardArgs[3]);
		$this->assertSame($occurred->format('c'), $cardArgs[3]->format('c'));
	}

	public function testSyncSkipsExamPoolPracticeEventBeforeAnyMutation(): void
	{
		$events = [[
			'question_id' => 5,
			'correct' => true,
			'client_uuid' => 'cu-companion-exam',
			'answer' => 'a',
		]];
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnMap([['events', [], $events]]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$question = new Question();
		$question->setType('single');
		$question->setPoolId(10);
		$pool = new Pool();
		$pool->setId(10);
		$pool->setCourseId(7);
		$questions = $this->createMock(QuestionService::class);
		$questions->method('requireQuestion')->willReturn($question);
		$questions->method('requirePool')->willReturn($pool);
		$modules = $this->createMock(ModuleService::class);
		$modules->method('examPoolIds')->with(7)->willReturn([10]);

		$syncEvents = $this->createMock(SynceventMapper::class);
		$syncEvents->expects($this->never())->method('claim');
		$responses = $this->createMock(ResponseMapper::class);
		$responses->expects($this->never())->method('insert');
		$gamification = $this->createMock(GamificationService::class);
		$gamification->expects($this->never())->method('recordReviewClaimed');
		$cards = $this->createMock(CardStateService::class);
		$cards->expects($this->never())->method('applyResult');
		$settings = $this->createMock(SettingsService::class);
		$settings->method('isOfflineSyncAllowed')->willReturn(true);
		$db = $this->createMock(IDBConnection::class);
		$db->method('inTransaction')->willReturn(true);

		$controller = new CompanionApiController(
			$request,
			$session,
			$this->createMock(AccessControlService::class),
			$this->createMock(CourseService::class),
			$questions,
			$cards,
			$this->createMock(AttemptService::class),
			$gamification,
			$this->createMock(ObligationService::class),
			$modules,
			$this->createMock(LicenseService::class),
			$settings,
			$syncEvents,
			$responses,
			$this->createMock(PreferenceService::class),
			$db,
			$this->createMock(MediaMapper::class),
			$this->createMock(ObjectiveService::class),
			$this->createMock(MasteryProjectionService::class),
			$this->createMock(SessionPlanService::class),
		);

		$data = $controller->sync()->getData();
		$this->assertSame(0, $data['applied']);
		$this->assertSame(1, $data['skipped']);
		$this->assertSame(['cu-companion-exam'], $data['consumed']);
		$this->assertSame('exam_bound', $data['rejected'][0]['reason']);
		$this->assertSame('cu-companion-exam', $data['rejected'][0]['client_uuid']);
		$this->assertFalse($data['rejected'][0]['retryable']);
	}
	public function testPackCarriesPracticeFeedbackPacingAndMnemonicContract(): void
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		$l10nFactory = $this->createMock(IL10NFactory::class);
		$l10nFactory->method('get')->willReturn($l10n);
		$request = $this->createMock(IRequest::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$course = new Course();
		$course->setId(7);
		$course->setTitle('Safety');
		$course->setDescription(null);
		$course->setPathMode('free');
		$course->setAdaptivePractice(0);
		$course->setInterleave(0);
		$courses = $this->createMock(CourseService::class);
		$courses->method('requireVisible')->with('learner1', 7)->willReturn($course);

		$pool = new Pool();
		$pool->setId(10);
		$pool->setCourseId(7);
		$pool->setRecallFirst(0);
		$pool->setFeedback('deferred');
		$pool->setSessionCap(5);
		$question = new Question();
		$question->setId(21);
		$question->setPoolId(10);
		$question->setType('single');
		$question->setStem('What protects your head?');
		$question->setPayload(json_encode(['mnemonic' => 'Helmet first', 'options' => []], JSON_THROW_ON_ERROR));
		$question->setExplanation('Head injuries are severe.');
		$question->setActive(1);
		$questions = $this->createMock(QuestionService::class);
		$questions->method('poolsForCourse')->with('learner1', 7)->willReturn([$pool]);
		$questions->method('listQuestions')->with('learner1', 10)->willReturn([$question]);

		$settings = $this->createMock(SettingsService::class);
		$settings->method('isOfflineSyncAllowed')->willReturn(true);
		$settings->method('getPackMaxQuestions')->willReturn(50);
		$module = new Module();
		$module->setId(31);
		$module->setKind('quiz');
		$module->setTitle('Diagnostic pretest');
		$module->setPosition(0);
		$module->setRequired(0);
		$module->setPretest(1);
		$module->setMinDwellSeconds(0);
		$module->setPayloadJson('{"pool_id":10}');
		$lesson = new Module();
		$lesson->setId(32);
		$lesson->setKind('lesson');
		$lesson->setTitle('Safety lesson');
		$lesson->setPosition(1);
		$lesson->setRequired(1);
		$lesson->setPretest(0);
		$lesson->setMinDwellSeconds(3);
		$lesson->setPayloadJson(json_encode([
			'body_markdown' => "Read this.\n\n![Helmet diagram](nc:file/101)\n\n[video: Correct fit](nc:file/102)",
		], JSON_THROW_ON_ERROR));
		$modules = $this->createMock(ModuleService::class);
		$modules->method('listFor')->willReturn([$module, $lesson]);
		$image = new Media();
		$image->setFileId(101);
		$image->setAltText('Helmet diagram');
		$image->setMime('image/png');
		$video = new Media();
		$video->setFileId(102);
		$video->setAltText('Correct fit');
		$video->setTranscript('A narrator demonstrates correct helmet fit.');
		$video->setMime('video/mp4');
		$mediaMapper = $this->createMock(MediaMapper::class);
		$mediaMapper->method('findByFileId')->willReturnCallback(static fn (int $fileId) => match ($fileId) {
			101 => $image,
			102 => $video,
			default => null,
		});
		$cards = $this->createMock(CardStateService::class);
		$cards->method('dueQueue')->willReturn([]);
		$preferences = $this->createMock(PreferenceService::class);
		$preferences->method('get')->willReturn('1');

		$controller = new CompanionApiController(
			$request,
			$session,
			$this->createMock(AccessControlService::class),
			$courses,
			$questions,
			$cards,
			$this->createMock(AttemptService::class),
			$this->createMock(GamificationService::class),
			$this->createMock(ObligationService::class),
			$modules,
			$this->createMock(LicenseService::class),
			$settings,
			$this->createMock(SynceventMapper::class),
			$this->createMock(ResponseMapper::class),
			$preferences,
			$this->createMock(IDBConnection::class),
			$mediaMapper,
			$this->createMock(ObjectiveService::class),
			$this->createMock(MasteryProjectionService::class),
			$this->createMock(SessionPlanService::class),
			new TfLabels($l10nFactory),
		);

		$data = $controller->pack(7)->getData();
		$this->assertSame('deferred', $data['questions'][0]['feedback']);
		$this->assertSame(5, $data['questions'][0]['session_cap']);
		$this->assertSame('Helmet first', $data['questions'][0]['mnemonic']);
		$this->assertSame('Head injuries are severe.', $data['questions'][0]['explanation']);
		$this->assertTrue($data['modules'][0]['pretest']);
		$this->assertFalse($data['modules'][0]['required']);
		$this->assertSame(101, $data['media'][0]['file_id']);
		$this->assertSame('Helmet diagram', $data['media'][0]['alt_text']);
		$this->assertSame(102, $data['media'][1]['file_id']);
		$this->assertSame('A narrator demonstrates correct helmet fit.', $data['media'][1]['transcript']);
		$this->assertSame('video/mp4', $data['media'][1]['mime']);

		$version = $controller->packVersion(7)->getData();
		$this->assertSame($data['pack_version'], $version['pack_version']);
		$this->assertSame(7, $version['course_id']);
		$this->assertArrayNotHasKey('questions', $version);
		$this->assertArrayNotHasKey('modules', $version);
		$this->assertArrayNotHasKey('course', $version);

		$module->setPretest(0);
		$this->assertNotSame($data['pack_version'], $controller->pack(7)->getData()['pack_version']);
		$module->setPretest(1);
		$module->setTitle('Diagnostic pretest renamed');
		$this->assertNotSame($data['pack_version'], $controller->pack(7)->getData()['pack_version']);
		$module->setTitle('Diagnostic pretest');
		$this->assertSame($data['pack_version'], $controller->pack(7)->getData()['pack_version']);
		$question->setStem('What protects your head on a bike?');
		$this->assertNotSame($data['pack_version'], $controller->packVersion(7)->getData()['pack_version']);

		// FM-04 AC1/AC5 (offline): a true/false pack question carries the
		// labels of its CONTENT language, not the viewer's.
		$question->setType('truefalse');
		$question->setPayload(json_encode(['correct' => true, 'lang' => 'de'], JSON_THROW_ON_ERROR));
		$packed = $controller->pack(7)->getData();
		$row = null;
		foreach ($packed['questions'] as $item) {
			if ((int)$item['id'] === 21) {
				$row = $item;
				break;
			}
		}
		$this->assertNotNull($row);
		$this->assertSame(['true' => 'True', 'false' => 'False'], $row['tf_labels']);
	}

	/**
	 * PACK-6 / AC-108-5: a pack that exceeds the configured question limit is
	 * truncated at the limit and honestly labeled via pack_policy.truncated.
	 */
	public function testPackHonorsMaxQuestionsAndLabelsTruncation(): void
	{
		$request = $this->createMock(IRequest::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$course = new Course();
		$course->setId(7);
		$course->setAdaptivePractice(0);
		$course->setInterleave(0);
		$courses = $this->createMock(CourseService::class);
		$courses->method('requireVisible')->willReturn($course);

		$pool = new Pool();
		$pool->setId(10);
		$pool->setCourseId(7);
		$make = static function (int $id): Question {
			$q = new Question();
			$q->setId($id);
			$q->setPoolId(10);
			$q->setType('single');
			$q->setStem('Q' . $id);
			$q->setPayload('{"options":[]}');
			$q->setActive(1);
			return $q;
		};
		$questions = $this->createMock(QuestionService::class);
		$questions->method('poolsForCourse')->willReturn([$pool]);
		$questions->method('listQuestions')->willReturn([$make(21), $make(22), $make(23)]);

		$settings = $this->createMock(SettingsService::class);
		$settings->method('isOfflineSyncAllowed')->willReturn(true);
		$settings->method('getPackMaxQuestions')->willReturn(2);
		$cards = $this->createMock(CardStateService::class);
		$cards->method('dueQueue')->willReturn([]);
		$modules = $this->createMock(ModuleService::class);
		$modules->method('listFor')->willReturn([]);
		$preferences = $this->createMock(PreferenceService::class);
		$preferences->method('get')->willReturn('1');

		$controller = new CompanionApiController(
			$request,
			$session,
			$this->createMock(AccessControlService::class),
			$courses,
			$questions,
			$cards,
			$this->createMock(AttemptService::class),
			$this->createMock(GamificationService::class),
			$this->createMock(ObligationService::class),
			$modules,
			$this->createMock(LicenseService::class),
			$settings,
			$this->createMock(SynceventMapper::class),
			$this->createMock(ResponseMapper::class),
			$preferences,
			$this->createMock(IDBConnection::class),
			$this->createMock(MediaMapper::class),
			$this->createMock(ObjectiveService::class),
			$this->createMock(MasteryProjectionService::class),
			$this->createMock(SessionPlanService::class),
		);

		$data = $controller->pack(7)->getData();
		$this->assertCount(2, $data['questions']);
		$this->assertSame(2, $data['pack_policy']['max_questions']);
		$this->assertTrue($data['pack_policy']['truncated']);
	}

	public function testOfflineDisabledPackAndSyncUseCapabilityDenialNotLicenseContract(): void
	{
		$request = $this->createMock(IRequest::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$settings = $this->createMock(SettingsService::class);
		$settings->method('isOfflineSyncAllowed')->willReturn(false);

		$controller = new CompanionApiController(
			$request,
			$session,
			$this->createMock(AccessControlService::class),
			$this->createMock(CourseService::class),
			$this->createMock(QuestionService::class),
			$this->createMock(CardStateService::class),
			$this->createMock(AttemptService::class),
			$this->createMock(GamificationService::class),
			$this->createMock(ObligationService::class),
			$this->createMock(ModuleService::class),
			$this->createMock(LicenseService::class),
			$settings,
			$this->createMock(SynceventMapper::class),
			$this->createMock(ResponseMapper::class),
			$this->createMock(PreferenceService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(MediaMapper::class),
			$this->createMock(ObjectiveService::class),
			$this->createMock(MasteryProjectionService::class),
			$this->createMock(SessionPlanService::class),
		);

		foreach ([
			static fn () => $controller->pack(7),
			static fn () => $controller->packVersion(7),
			static fn () => $controller->sync(),
		] as $call) {
			try {
				$call();
				$this->fail('expected offline_disabled DomainException');
			} catch (DomainException $e) {
				$this->assertSame(DomainException::class, get_class($e));
				$this->assertSame('offline_disabled', $e->getErrorCode());
				$this->assertSame(403, $e->getHttpStatus());
			}
		}
	}


	public function testStatsExposesTopLevelStreakFreezeStatus(): void
	{
		$request = $this->createMock(IRequest::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$gamification = $this->createMock(GamificationService::class);
		$gamification->method('xpFor')->willReturn(42);
		$gamification->method('streak')->willReturn(7);
		$gamification->method('freezeStatus')->willReturn(['earned' => 2, 'used' => 1, 'available' => 1]);
		$gamification->method('profile')->willReturn(['xp' => 42, 'streak' => 7]);
		$obligations = $this->createMock(ObligationService::class);
		$obligations->method('openFor')->with('learner1')->willReturn([]);

		$controller = new CompanionApiController(
			$request,
			$session,
			$this->createMock(AccessControlService::class),
			$this->createMock(CourseService::class),
			$this->createMock(QuestionService::class),
			$this->createMock(CardStateService::class),
			$this->createMock(AttemptService::class),
			$gamification,
			$obligations,
			$this->createMock(ModuleService::class),
			$this->createMock(LicenseService::class),
			$this->createMock(SettingsService::class),
			$this->createMock(SynceventMapper::class),
			$this->createMock(ResponseMapper::class),
			$this->createMock(PreferenceService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(MediaMapper::class),
			$this->createMock(ObjectiveService::class),
			$this->createMock(MasteryProjectionService::class),
			$this->createMock(SessionPlanService::class),
		);

		$data = $controller->stats()->getData();
		$this->assertSame(42, $data['xp']);
		$this->assertSame(7, $data['streak']);
		$this->assertSame(['earned' => 2, 'used' => 1, 'available' => 1], $data['freezes']);
		$this->assertSame(['xp' => 42, 'streak' => 7], $data['profile']);
	}

	public function testBootstrapExposesEditorCapabilitiesWithoutCompanionAuthoring(): void
	{
		$request = $this->createMock(IRequest::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('author1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$access = $this->createMock(AccessControlService::class);
		$access->method('roleOf')->with('author1')->willReturn('author');
		$license = $this->createMock(LicenseService::class);
		$license->method('state')->willReturn(['state' => 'licensed']);
		$settings = $this->createMock(SettingsService::class);
		$settings->method('allToggles')->willReturn(['editor_default' => 'markdown']);
		$settings->method('getPackMaxQuestions')->willReturn(50);
		$settings->method('getEditorDefault')->willReturn('markdown');
		$srsEngine = 'fsrs';
		$preferences = $this->createMock(PreferenceService::class);
		$preferences->method('get')->willReturnCallback(static function (string $uid, string $key) use (&$srsEngine): string {
			return match ($key) {
				'confidence_capture' => '0',
				'editor_mode' => 'rich',
				'srs_engine' => $srsEngine,
				default => '',
			};
		});

		$controller = new CompanionApiController(
			$request,
			$session,
			$access,
			$this->createMock(CourseService::class),
			$this->createMock(QuestionService::class),
			$this->createMock(CardStateService::class),
			$this->createMock(AttemptService::class),
			$this->createMock(GamificationService::class),
			$this->createMock(ObligationService::class),
			$this->createMock(ModuleService::class),
			$license,
			$settings,
			$this->createMock(SynceventMapper::class),
			$this->createMock(ResponseMapper::class),
			$preferences,
			$this->createMock(IDBConnection::class),
			$this->createMock(MediaMapper::class),
			$this->createMock(ObjectiveService::class),
			$this->createMock(MasteryProjectionService::class),
			$this->createMock(SessionPlanService::class),
		);

		$data = $controller->bootstrap()->getData();
		$this->assertSame('markdown', $data['capabilities']['editor']['default']);
		$this->assertSame('rich', $data['capabilities']['editor']['mode']);
		$this->assertFalse($data['capabilities']['editor']['authoring']);
		$this->assertSame('fsrs', $data['capabilities']['srs_engine']);
		$srsEngine = 'sm2';
		$this->assertSame('leitner', $controller->bootstrap()->getData()['capabilities']['srs_engine']);
	}

	public function testCompanionApiEnforcesTheAccessDoor(): void
	{
		$session = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('restricted1');
		$session->method('getUser')->willReturn($user);
		$access = $this->createMock(AccessControlService::class);
		$access->expects($this->once())->method('assertAccess')->with('restricted1')
			->willThrowException(new AppAccessDeniedException());
		$controller = new CompanionApiController(
			$this->createMock(IRequest::class),
			$session,
			$access,
			$this->createMock(CourseService::class),
			$this->createMock(QuestionService::class),
			$this->createMock(CardStateService::class),
			$this->createMock(AttemptService::class),
			$this->createMock(GamificationService::class),
			$this->createMock(ObligationService::class),
			$this->createMock(ModuleService::class),
			$this->createMock(LicenseService::class),
			$this->createMock(SettingsService::class),
			$this->createMock(SynceventMapper::class),
			$this->createMock(ResponseMapper::class),
			$this->createMock(PreferenceService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(MediaMapper::class),
			$this->createMock(ObjectiveService::class),
			$this->createMock(MasteryProjectionService::class),
			$this->createMock(SessionPlanService::class),
		);
		$this->expectException(AppAccessDeniedException::class);
		$controller->stats();
	}
}

