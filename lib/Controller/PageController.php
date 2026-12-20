<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\AppInfo\Application;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\LicenseService;
use OCA\LearnCheck\Support\AssetRegistrar;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Util;
use OCP\IUserSession;
use OCP\IL10N;
use OCP\IConfig;

/**
 * Page chrome: every app page funnels through page() so navigation,
 * assets, and client hints never diverge. Nav items are role-gated —
 * authoring/assignments/reports only surface for their roles.
 */
class PageController extends Controller
{
	public function __construct(
		IRequest $request,
		private readonly IURLGenerator $urlGenerator,
		private readonly IUserSession $userSession,
		private readonly AccessControlService $access,
		private readonly IInitialState $initialState,
		private readonly IL10N $l,
		private readonly \OCA\LearnCheck\Service\DemoSeedService $demoSeed,
		private readonly \OCA\LearnCheck\Service\AttemptService $attempts,
		private readonly \OCA\LearnCheck\Service\ModuleService $modules,
		private readonly \OCA\LearnCheck\Service\CourseService $courses,
		private readonly \OCA\LearnCheck\Service\SettingsService $settings,
		private readonly \OCA\LearnCheck\Service\PreferenceService $preferences,
		private readonly LicenseService $licenseService,
		private readonly IConfig $config,
		private readonly \OCA\LearnCheck\ConfigTransfer\TransferReceiptStore $transferReceipts,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): RedirectResponse
	{
		return new RedirectResponse($this->urlGenerator->linkToRoute('learncheck.page.dashboard'));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function dashboard(): TemplateResponse
	{
		// US-111: first paint self-teaches — the demo seed runs once, on
		// the first request that can own or trigger it.
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid !== '') {
			$this->demoSeed->seedIfNeeded($uid);
		}
		return $this->page('dashboard', $this->l->t('Start'), 'dashboard', 'home');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function library(): TemplateResponse
	{
		return $this->page('library', $this->l->t('My courses'), 'library', 'library');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function course(int $courseId): TemplateResponse
	{
		return $this->page('course', $this->l->t('Course'), 'course', 'library', '', ['courseId' => $courseId]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function practice(int $courseId): RedirectResponse
	{
		$query = [];
		foreach (['size', 'mode', 'objective_id'] as $key) {
			$value = $this->request->getParam($key);
			if (is_scalar($value) && trim((string)$value) !== '') {
				$query[$key] = (string)$value;
			}
		}
		$query['practice'] = '1';
		return new RedirectResponse($this->urlGenerator->linkToRoute('learncheck.page.course', ['courseId' => $courseId]) . '?' . http_build_query($query));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function author(): TemplateResponse|RedirectResponse
	{
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->access->isAuthor($uid)) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('learncheck.page.denied'));
		}
		return $this->page('author', $this->l->t('Authoring'), 'author', 'authoring');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function authorCourse(int $courseId): TemplateResponse|RedirectResponse
	{
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->access->isAuthor($uid)) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('learncheck.page.denied'));
		}
		return $this->page('author', $this->l->t('Edit course'), 'author-course', 'authoring', '', ['courseId' => $courseId]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function authorQuestion(int $questionId): TemplateResponse|RedirectResponse
	{
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->access->isAuthor($uid)) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('learncheck.page.denied'));
		}
		return $this->page('author', $this->l->t('Edit question'), 'author-question', 'authoring', '', ['questionId' => $questionId]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function learn(int $courseId): TemplateResponse
	{
		return $this->page('learn', $this->l->t('Learn'), 'learn', 'play', '', ['courseId' => $courseId]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function session(int $attemptId): TemplateResponse
	{
		// First-run usability FM-01: the page title names the course and the
		// activity kind ("IREB Foundation · Übung") instead of the bare
		// system noun "Session" — the tester could not tell which training
		// they were in. Visibility is enforced by requireVisibleAttempt;
		// any failure falls back to the generic title and the API layer
		// still uniform-404s the attempt itself.
		$title = $this->l->t('Session');
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid !== '') {
			try {
				$attempt = $this->attempts->requireVisibleAttempt($uid, $attemptId);
				if ($attempt->getModuleId() !== null) {
					$courseId = (int)$this->modules->requireModule($uid, (int)$attempt->getModuleId())->getCourseId();
					$courseTitle = $this->courses->get($courseId)?->getTitle();
					if (is_string($courseTitle) && $courseTitle !== '') {
						$title = $courseTitle . ' · ' . $this->l->t($attempt->getQuizKind() === 'exam' ? 'Exam' : 'Practice');
					}
				}
			} catch (\Throwable) {
				$title = $this->l->t('Session');
			}
		}
		return $this->page('session', $title, 'session', 'play', '', ['attemptId' => $attemptId]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function flashcards(int $courseId): TemplateResponse
	{
		return $this->page('flashcards', $this->l->t('Flashcards'), 'flashcards', 'cards', '', ['courseId' => $courseId]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function reviewQueue(): TemplateResponse|RedirectResponse
	{
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->access->isAuthor($uid)) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('learncheck.page.denied'));
		}
		return $this->page('review', $this->l->t('Review queue'), 'review', 'review');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function assignments(): TemplateResponse|RedirectResponse
	{
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->access->isManager($uid)) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('learncheck.page.denied'));
		}
		return $this->page('assignments', $this->l->t('Assignments'), 'assignments', 'assignments');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function preferences(): TemplateResponse
	{
		return $this->page('preferences', $this->l->t('Preferences'), 'preferences', 'settings');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function certificates(): TemplateResponse
	{
		return $this->page('certificates', $this->l->t('Certificates'), 'certificates', 'graduation-cap', '', [], [
			'privacySettingsUrl' => $this->urlGenerator->linkToRoute('learncheck.page.settings', ['section' => 'privacy']),
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function reports(): TemplateResponse|RedirectResponse
	{
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->access->isManager($uid)) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('learncheck.page.denied'));
		}
		return $this->page('reports', $this->l->t('Reports'), 'reports', 'reports');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function settings(string $section = 'general'): TemplateResponse|RedirectResponse
	{
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		$isAdmin = $uid !== '' && $this->access->isAppAdmin($uid);
		// The privacy section doubles as the learner-facing GDPR export
		// surface (FM-05): non-admins get the export card only, every other
		// section stays admin-gated.
		if ($uid === '' || (!$isAdmin && $section !== 'privacy')) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('learncheck.page.denied'));
		}
		$sections = ['general', 'access', 'gamification', 'ai', 'privacy', 'integrations', 'transfer'];
		if (!in_array($section, $sections, true)) {
			$section = 'general';
		}
		$templateParams = ['privacyAdmin' => $isAdmin];
		if ($section === 'transfer') {
			$templateParams['transferLastReceipt'] = $this->transferReceipts->lastReceipt();
		}
		$title = (!$isAdmin && $section === 'privacy') ? $this->l->t('Privacy') : $this->l->t('Settings');
		return $this->page('settings', $title, 'settings-' . $section, 'settings', '', ['section' => $section], $templateParams);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function license(): TemplateResponse|RedirectResponse
	{
		// License state (customer id, instance id, seat meter) is admin-only —
		// the nav hides the entry but the URL must not be an oracle either.
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->access->isAppAdmin($uid)) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('learncheck.page.denied'));
		}
		$state = $this->licenseService->state();
		$meter = $this->licenseService->seatMeter();
		try {
			$requesttoken = (string)\OCP\Util::callRegister();
		} catch (\Throwable) {
			$requesttoken = '';
		}
		return $this->page('license', $this->l->t('License'), 'license-page', 'license', '', [], [
			'licenseState' => $state,
			'seatMeter' => $meter,
			'instanceId' => (string)$this->config->getSystemValue('instanceid', ''),
			'requesttoken' => $requesttoken,
			'apiLicenseUrl' => $this->urlGenerator->linkToRoute('learncheck.settingsApi.applyLicense'),
			'apiClearLicenseUrl' => $this->urlGenerator->linkToRoute('learncheck.settingsApi.removeLicense'),
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function denied(): TemplateResponse
	{
		return $this->page('denied', $this->l->t('No access'), 'denied', 'denied');
	}

	/**
	 * Shared page builder — nav groups, boot state, assets.
	 */
	private function page(string $pageId, string $title, string $template, string $icon, string $help = '', array $boot = [], array $templateParams = []): TemplateResponse
	{
		$assetScript = match (true) {
			$pageId === 'denied' => '',
			$pageId === 'settings' => 'settings',
			$pageId === 'license' => 'license',
			default => $template,
		};
		AssetRegistrar::register($assetScript);
		// author-course loads the files-picker and lesson-editor shared packs;
		// this wiring stays here because AssetRegistrar is a synced file.
		if ($assetScript === 'author-course' && is_file(__DIR__ . '/../../js/common/files-picker.js')) {
			Util::addScript(Application::APP_ID, 'common/files-picker');
		}
		if ($assetScript === 'author-course' && is_file(__DIR__ . '/../../js/common/lesson-editor.js')) {
			Util::addScript(Application::APP_ID, 'common/lesson-editor');
		}
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		$role = $uid !== '' ? $this->access->roleOf($uid) : 'none';

		$learnItems = [
			['id' => 'dashboard', 'label' => $this->l->t('Start'), 'hint' => $this->l->t('At a glance'), 'href' => $this->urlGenerator->linkToRoute('learncheck.page.dashboard'), 'icon' => 'home', 'active' => $pageId === 'dashboard'],
			['id' => 'library', 'label' => $this->l->t('My courses'), 'hint' => $this->l->t('Learn'), 'href' => $this->urlGenerator->linkToRoute('learncheck.page.library'), 'icon' => 'library', 'active' => in_array($pageId, ['library', 'course', 'learn', 'session', 'flashcards'], true)],
		];
		$learnItems[] = ['id' => 'preferences', 'label' => $this->l->t('Preferences'), 'hint' => $this->l->t('Your learning setup'), 'href' => $this->urlGenerator->linkToRoute('learncheck.page.preferences'), 'icon' => 'settings', 'active' => $pageId === 'preferences'];
		$learnItems[] = ['id' => 'certificates', 'label' => $this->l->t('Certificates'), 'hint' => $this->l->t('Your wallet'), 'href' => $this->urlGenerator->linkToRoute('learncheck.page.certificates'), 'icon' => 'graduation-cap', 'active' => $pageId === 'certificates'];
		$navGroups = [['label' => $this->l->t('Learn'), 'items' => $learnItems]];

		$authorItems = [];
		if (in_array($role, ['author', 'manager', 'admin'], true)) {
			$authorItems[] = ['id' => 'author', 'label' => $this->l->t('Authoring'), 'hint' => $this->l->t('Create content'), 'href' => $this->urlGenerator->linkToRoute('learncheck.page.author'), 'icon' => 'authoring', 'active' => $pageId === 'author'];
			$authorItems[] = ['id' => 'review', 'label' => $this->l->t('Review queue'), 'hint' => $this->l->t('Pending answers'), 'href' => $this->urlGenerator->linkToRoute('learncheck.page.reviewQueue'), 'icon' => 'review', 'active' => $pageId === 'review'];
		}
		if ($authorItems !== []) {
			$navGroups[] = ['label' => $this->l->t('Author'), 'items' => $authorItems];
		}

		$mgrItems = [];
		if (in_array($role, ['manager', 'admin'], true)) {
			$mgrItems[] = ['id' => 'assignments', 'label' => $this->l->t('Assignments'), 'hint' => $this->l->t('Compliance'), 'href' => $this->urlGenerator->linkToRoute('learncheck.page.assignments'), 'icon' => 'assignments', 'active' => $pageId === 'assignments'];
			$mgrItems[] = ['id' => 'reports', 'label' => $this->l->t('Reports'), 'hint' => $this->l->t('Insights'), 'href' => $this->urlGenerator->linkToRoute('learncheck.page.reports'), 'icon' => 'reports', 'active' => $pageId === 'reports'];
		}
		if ($mgrItems !== []) {
			$navGroups[] = ['label' => $this->l->t('Manage'), 'items' => $mgrItems];
		}

		$userPrefs = $uid !== '' ? $this->preferences->all($uid) : [];
		$this->initialState->provideInitialState('boot', [
			'apiBase' => '/api/v1',
			'role' => $role,
			'page' => $pageId,
			'params' => $boot,
			'preferences' => [
				'accessibility_large_text' => $userPrefs['accessibility_large_text'] ?? '0',
				'accessibility_reduced_motion' => $userPrefs['accessibility_reduced_motion'] ?? '0',
			],
			'editor' => [
				'default' => $this->settings->getEditorDefault(),
				'mode' => $userPrefs['editor_mode'] ?? 'auto',
				'allow_external_media' => $this->settings->isExternalMediaAllowed(),
			],
			'gamification' => [
				'gamification_enabled' => $this->settings->isGamificationEnabled(),
				'streaks_enabled' => $this->settings->areStreaksEnabled(),
				'xp_badges_enabled' => $this->settings->areXpBadgesEnabled(),
				'leaderboards_enabled' => $this->settings->areLeaderboardsEnabled(),
			],
		]);

		$settingsNav = [];
		if ($role === 'admin') {
			$sections = [
				'general' => [$this->l->t('General'), 'settings'],
				'access' => [$this->l->t('Access'), 'lock'],
				'gamification' => [$this->l->t('Gamification'), 'trophy'],
				'ai' => [$this->l->t('AI'), 'sparkles'],
				'privacy' => [$this->l->t('Privacy'), 'shield'],
				'integrations' => [$this->l->t('Integrations'), 'blocks'],
				'transfer' => [$this->l->t('Transfer'), 'repeat'],
			];
			foreach ($sections as $s => [$label, $icon]) {
				$settingsNav[] = [
					'id' => 'settings-' . $s,
					'label' => $label,
					'href' => $this->urlGenerator->linkToRoute('learncheck.page.settings', ['section' => $s]),
					'icon' => $icon,
					'active' => $pageId === 'settings' && ($boot['section'] ?? 'general') === $s,
				];
			}
			$settingsNav[] = [
				'id' => 'license',
				'label' => $this->l->t('License'),
				'href' => $this->urlGenerator->linkToRoute('learncheck.page.license'),
				'icon' => 'license',
				'active' => $pageId === 'license',
			];
		}

		return new TemplateResponse(Application::APP_ID, 'main', array_merge([
			'pageId' => $pageId,
			'pageTemplate' => $template,
			'pageTitle' => $title,
			'pageHelp' => $help,
			'pageIcon' => $icon,
			'roleLabel' => $this->roleLabel($role),
			'brandIcon' => 'graduation-cap',
			'brandTitle' => $this->l->t('LearnCheck'),
			'brandSubtitle' => $this->l->t('Learn. Check. Grow.'),
			'navGroups' => $navGroups,
			'settingsNav' => $settingsNav,
			'footerPartial' => __DIR__ . '/../../templates/parts/feedback-nav-footer.php',
			'urls' => ['home' => $this->urlGenerator->linkToRoute('learncheck.page.dashboard')],
			'clientHints' => $this->clientHints($uid),
			'boot' => $boot,
		], $templateParams));
	}

	/** Real per-user locale/timezone hints — never hardcoded en-US/UTC. */
	private function clientHints(string $uid): array
	{
		$locale = trim($uid !== '' ? (string)$this->config->getUserValue($uid, 'core', 'locale', '') : '');
		$timezone = trim($uid !== '' ? (string)$this->config->getUserValue($uid, 'core', 'timezone', '') : '');
		if ($locale === '') {
			$locale = trim((string)$this->config->getSystemValue('default_locale', 'en'));
		}
		if ($timezone === '') {
			$timezone = trim((string)$this->config->getSystemValue('default_timezone', 'UTC'));
		}
		$locale = str_replace('_', '-', $locale !== '' ? $locale : 'en');
		return [
			'locale' => $locale,
			'htmlLang' => $locale,
			'timezone' => $timezone !== '' ? $timezone : 'UTC',
		];
	}

	private function roleLabel(string $role): string
	{
		return match ($role) {
			'admin' => $this->l->t('Admin'),
			'manager' => $this->l->t('Manager'),
			'author' => $this->l->t('Author'),
			default => $this->l->t('Learner'),
		};
	}
}
