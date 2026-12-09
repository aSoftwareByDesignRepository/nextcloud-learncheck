<?php

declare(strict_types=1);

return [
	'routes' => [
		// ── Pages (web UI) ────────────────────────────────────────────
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'page#dashboard', 'url' => '/dashboard', 'verb' => 'GET'],
		['name' => 'page#library', 'url' => '/library', 'verb' => 'GET'],
		['name' => 'page#course', 'url' => '/course/{courseId}', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'page#practice', 'url' => '/courses/{courseId}/practice', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'page#author', 'url' => '/author', 'verb' => 'GET'],
		['name' => 'page#authorCourse', 'url' => '/author/course/{courseId}', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'page#authorQuestion', 'url' => '/author/question/{questionId}', 'verb' => 'GET', 'requirements' => ['questionId' => '\d+']],
		['name' => 'page#learn', 'url' => '/learn/{courseId}', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'page#session', 'url' => '/session/{attemptId}', 'verb' => 'GET', 'requirements' => ['attemptId' => '\d+']],
		['name' => 'page#flashcards', 'url' => '/flashcards/{courseId}', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'page#reviewQueue', 'url' => '/review', 'verb' => 'GET'],
		['name' => 'page#assignments', 'url' => '/assignments', 'verb' => 'GET'],
		['name' => 'page#certificates', 'url' => '/certificates', 'verb' => 'GET'],
		['name' => 'page#preferences', 'url' => '/preferences', 'verb' => 'GET'],
		['name' => 'page#reports', 'url' => '/reports', 'verb' => 'GET'],
		['name' => 'page#settings', 'url' => '/settings/{section}', 'verb' => 'GET', 'defaults' => ['section' => 'general']],
		['name' => 'page#license', 'url' => '/license', 'verb' => 'GET'],
		['name' => 'page#denied', 'url' => '/denied', 'verb' => 'GET'],

		// ── Public (no login) ─────────────────────────────────────────
		['name' => 'publicShare#page', 'url' => '/s/{token}', 'verb' => 'GET'],
		['name' => 'publicShare#questions', 'url' => '/s/{token}/questions', 'verb' => 'GET'],
		['name' => 'publicShare#answer', 'url' => '/s/{token}/answer', 'verb' => 'POST'],
		['name' => 'verify#page', 'url' => '/verify/{certId}', 'verb' => 'GET', 'requirements' => ['certId' => 'LRC-[0-9A-F]{16}']],
		['name' => 'verify#check', 'url' => '/api/v1/verify/{certId}', 'verb' => 'GET', 'requirements' => ['certId' => 'LRC-[0-9A-F]{16}']],

		// ── Course API ────────────────────────────────────────────────
		['name' => 'courseApi#listCourses', 'url' => '/api/v1/courses', 'verb' => 'GET'],
		['name' => 'courseApi#createCourse', 'url' => '/api/v1/courses', 'verb' => 'POST'],
		['name' => 'courseApi#getCourse', 'url' => '/api/v1/courses/{courseId}', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'courseApi#updateCourse', 'url' => '/api/v1/courses/{courseId}', 'verb' => 'PUT', 'requirements' => ['courseId' => '\d+']],
		['name' => 'courseApi#deleteCourse', 'url' => '/api/v1/courses/{courseId}', 'verb' => 'DELETE', 'requirements' => ['courseId' => '\d+']],
		['name' => 'courseApi#listShares', 'url' => '/api/v1/courses/{courseId}/shares', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'courseApi#addShare', 'url' => '/api/v1/courses/{courseId}/shares', 'verb' => 'POST', 'requirements' => ['courseId' => '\d+']],
		['name' => 'courseApi#removeShare', 'url' => '/api/v1/courses/{courseId}/shares/{shareId}', 'verb' => 'DELETE', 'requirements' => ['courseId' => '\d+', 'shareId' => '\d+']],

		// ── Pools + questions ─────────────────────────────────────────
		['name' => 'courseApi#listPools', 'url' => '/api/v1/courses/{courseId}/pools', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'courseApi#getPool', 'url' => '/api/v1/pools/{poolId}', 'verb' => 'GET', 'requirements' => ['poolId' => '\d+']],
		['name' => 'courseApi#createPool', 'url' => '/api/v1/courses/{courseId}/pools', 'verb' => 'POST', 'requirements' => ['courseId' => '\d+']],
		['name' => 'courseApi#updatePool', 'url' => '/api/v1/pools/{poolId}', 'verb' => 'PUT', 'requirements' => ['poolId' => '\d+']],
		['name' => 'courseApi#deletePool', 'url' => '/api/v1/pools/{poolId}', 'verb' => 'DELETE', 'requirements' => ['poolId' => '\d+']],
		['name' => 'courseApi#listQuestions', 'url' => '/api/v1/pools/{poolId}/questions', 'verb' => 'GET', 'requirements' => ['poolId' => '\d+']],
		['name' => 'courseApi#createQuestion', 'url' => '/api/v1/pools/{poolId}/questions', 'verb' => 'POST', 'requirements' => ['poolId' => '\d+']],
		['name' => 'courseApi#importQuestions', 'url' => '/api/v1/pools/{poolId}/questions/import', 'verb' => 'POST', 'requirements' => ['poolId' => '\d+']],
		['name' => 'integrationApi#status', 'url' => '/api/v1/integrations', 'verb' => 'GET'],
		['name' => 'integrationApi#listExtgates', 'url' => '/api/v1/extgates', 'verb' => 'GET'],
		['name' => 'integrationApi#getExtgate', 'url' => '/api/v1/extgates/{extgateId}', 'verb' => 'GET', 'requirements' => ['extgateId' => '\d+']],
		['name' => 'integrationApi#createExtgate', 'url' => '/api/v1/extgates', 'verb' => 'POST'],
		['name' => 'integrationApi#deleteExtgate', 'url' => '/api/v1/extgates/{extgateId}', 'verb' => 'DELETE', 'requirements' => ['extgateId' => '\d+']],
		['name' => 'mediaApi#index', 'url' => '/api/v1/media', 'verb' => 'GET'],
		['name' => 'mediaApi#create', 'url' => '/api/v1/media', 'verb' => 'POST'],
		['name' => 'mediaApi#file', 'url' => '/api/v1/media/file/{fileId}', 'verb' => 'GET', 'requirements' => ['fileId' => '\d+']],
		['name' => 'mediaApi#update', 'url' => '/api/v1/media/{mediaId}', 'verb' => 'PATCH', 'requirements' => ['mediaId' => '\d+']],
		['name' => 'mediaApi#delete', 'url' => '/api/v1/media/{mediaId}', 'verb' => 'DELETE', 'requirements' => ['mediaId' => '\d+']],
		['name' => 'courseApi#updateQuestion', 'url' => '/api/v1/questions/{questionId}', 'verb' => 'PUT', 'requirements' => ['questionId' => '\d+']],
		['name' => 'courseApi#deleteQuestion', 'url' => '/api/v1/questions/{questionId}', 'verb' => 'DELETE', 'requirements' => ['questionId' => '\d+']],

		// ── Modules ───────────────────────────────────────────────────
		// ── E6 study teams (read-only Circles aggregate) ─────────────
		['name' => 'studyTeamApi#circles', 'url' => '/api/v1/study-circles', 'verb' => 'GET'],
		['name' => 'studyTeamApi#card', 'url' => '/api/v1/courses/{courseId}/study-team', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],

		['name' => 'courseApi#listModules', 'url' => '/api/v1/courses/{courseId}/modules', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'courseApi#createModule', 'url' => '/api/v1/courses/{courseId}/modules', 'verb' => 'POST', 'requirements' => ['courseId' => '\d+']],
		['name' => 'courseApi#updateModule', 'url' => '/api/v1/modules/{moduleId}', 'verb' => 'PUT', 'requirements' => ['moduleId' => '\d+']],
		['name' => 'courseApi#deleteModule', 'url' => '/api/v1/modules/{moduleId}', 'verb' => 'DELETE', 'requirements' => ['moduleId' => '\d+']],
		['name' => 'courseApi#reorderModules', 'url' => '/api/v1/courses/{courseId}/modules/order', 'verb' => 'PUT', 'requirements' => ['courseId' => '\d+']],
		['name' => 'courseApi#moduleBody', 'url' => '/api/v1/modules/{moduleId}/body', 'verb' => 'GET', 'requirements' => ['moduleId' => '\d+']],
		['name' => 'courseApi#lessonPreview', 'url' => '/api/v1/lesson-preview', 'verb' => 'POST'],
		['name' => 'courseApi#recordDwell', 'url' => '/api/v1/modules/{moduleId}/dwell', 'verb' => 'POST', 'requirements' => ['moduleId' => '\d+']],


		// ── Learning objectives (learnability FM-01) ────────────────
		['name' => 'objectiveApi#listForCourse', 'url' => '/api/v1/courses/{courseId}/objectives', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'objectiveApi#create', 'url' => '/api/v1/courses/{courseId}/objectives', 'verb' => 'POST', 'requirements' => ['courseId' => '\d+']],
		['name' => 'objectiveApi#get', 'url' => '/api/v1/objectives/{objectiveId}', 'verb' => 'GET', 'requirements' => ['objectiveId' => '\d+']],
		['name' => 'objectiveApi#update', 'url' => '/api/v1/objectives/{objectiveId}', 'verb' => 'PUT', 'requirements' => ['objectiveId' => '\d+']],
		['name' => 'objectiveApi#delete', 'url' => '/api/v1/objectives/{objectiveId}', 'verb' => 'DELETE', 'requirements' => ['objectiveId' => '\d+']],
		['name' => 'objectiveApi#replaceLinks', 'url' => '/api/v1/objectives/{objectiveId}/links', 'verb' => 'PUT', 'requirements' => ['objectiveId' => '\d+']],
		['name' => 'objectiveApi#replacePrereqs', 'url' => '/api/v1/objectives/{objectiveId}/prereqs', 'verb' => 'PUT', 'requirements' => ['objectiveId' => '\d+']],
		['name' => 'misconceptionApi#listForCourse', 'url' => '/api/v1/courses/{courseId}/misconceptions', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'misconceptionApi#create', 'url' => '/api/v1/courses/{courseId}/misconceptions', 'verb' => 'POST', 'requirements' => ['courseId' => '\d+']],
		['name' => 'misconceptionApi#update', 'url' => '/api/v1/misconceptions/{misconceptionId}', 'verb' => 'PUT', 'requirements' => ['misconceptionId' => '\d+']],
		['name' => 'masteryApi#forCourse', 'url' => '/api/v1/courses/{courseId}/objective-mastery', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'blueprintApi#forCourse', 'url' => '/api/v1/courses/{courseId}/blueprint', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],

		// ── Learn API ─────────────────────────────────────────────────
		['name' => 'learnApi#startAttempt', 'url' => '/api/v1/modules/{moduleId}/attempts', 'verb' => 'POST', 'requirements' => ['moduleId' => '\d+']],
		['name' => 'learnApi#getAttempt', 'url' => '/api/v1/attempts/{attemptId}', 'verb' => 'GET', 'requirements' => ['attemptId' => '\d+']],
		['name' => 'learnApi#reviewAttempt', 'url' => '/api/v1/attempts/{attemptId}/review', 'verb' => 'GET', 'requirements' => ['attemptId' => '\d+']],
		['name' => 'learnApi#revealRecall', 'url' => '/api/v1/attempts/{attemptId}/recall-reveal', 'verb' => 'POST', 'requirements' => ['attemptId' => '\d+']],
		['name' => 'learnApi#respond', 'url' => '/api/v1/attempts/{attemptId}/responses', 'verb' => 'POST', 'requirements' => ['attemptId' => '\d+']],
		['name' => 'learnApi#submit', 'url' => '/api/v1/attempts/{attemptId}/submit', 'verb' => 'POST', 'requirements' => ['attemptId' => '\d+']],
		['name' => 'learnApi#learningHelp', 'url' => '/api/v1/responses/{responseId}/learning-help', 'verb' => 'POST', 'requirements' => ['responseId' => '\d+']],
		['name' => 'learnApi#cardQueue', 'url' => '/api/v1/courses/{courseId}/cardqueue', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'learnApi#reviewCard', 'url' => '/api/v1/questions/{questionId}/review', 'verb' => 'POST', 'requirements' => ['questionId' => '\d+']],
		['name' => 'learnApi#readiness', 'url' => '/api/v1/courses/{courseId}/readiness', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'learnApi#acknowledge', 'url' => '/api/v1/modules/{moduleId}/ack', 'verb' => 'POST', 'requirements' => ['moduleId' => '\d+']],
		['name' => 'learnApi#moduleProgress', 'url' => '/api/v1/me/modules/{moduleId}/progress', 'verb' => 'GET', 'requirements' => ['moduleId' => '\d+']],
		['name' => 'learnApi#completion', 'url' => '/api/v1/courses/{courseId}/completion', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'learnApi#myStats', 'url' => '/api/v1/me/stats', 'verb' => 'GET'],
		['name' => 'learnApi#myCardQueue', 'url' => '/api/v1/me/cardqueue', 'verb' => 'GET'],
		['name' => 'learnApi#myLedger', 'url' => '/api/v1/me/ledger', 'verb' => 'GET'],

		// ── Certificates ──────────────────────────────────────────────
		['name' => 'certificateApi#wallet', 'url' => '/api/v1/me/certificates', 'verb' => 'GET'],
		['name' => 'certificateApi#pdf', 'url' => '/api/v1/certificates/{certId}/pdf', 'verb' => 'GET', 'requirements' => ['certId' => 'LRC-[0-9A-F]{16}']],

		// ── v1.1 learning science + preferences ───────────────────────
		['name' => 'learningApi#sessionPlan', 'url' => '/api/v1/courses/{courseId}/learning/session-plan', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'learningApi#summary', 'url' => '/api/v1/courses/{courseId}/learning/summary', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'learningApi#weakSpots', 'url' => '/api/v1/courses/{courseId}/weak-spots', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'learningApi#calibration', 'url' => '/api/v1/courses/{courseId}/calibration', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'learningApi#getStudyPlan', 'url' => '/api/v1/courses/{courseId}/study-plan', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'learningApi#saveStudyPlan', 'url' => '/api/v1/courses/{courseId}/study-plan', 'verb' => 'PUT', 'requirements' => ['courseId' => '\d+']],
		['name' => 'learningApi#deleteStudyPlan', 'url' => '/api/v1/courses/{courseId}/study-plan', 'verb' => 'DELETE', 'requirements' => ['courseId' => '\d+']],
		['name' => 'learningApi#dailyChallenge', 'url' => '/api/v1/courses/{courseId}/daily-challenge', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'learningApi#submitDailyChallenge', 'url' => '/api/v1/courses/{courseId}/daily-challenge/submit', 'verb' => 'POST', 'requirements' => ['courseId' => '\d+']],
		['name' => 'learningApi#getPreferences', 'url' => '/api/v1/me/preferences', 'verb' => 'GET'],
		['name' => 'learningApi#savePreferences', 'url' => '/api/v1/me/preferences', 'verb' => 'PUT'],

		// ── Instructor learning heatmap (FM-10) ───────────────────────
		['name' => 'heatmapApi#forCourse', 'url' => '/api/v1/courses/{courseId}/learning-heatmap', 'verb' => 'GET', 'requirements' => ['courseId' => '\\d+']],
		['name' => 'heatmapApi#objectiveHeatmap', 'url' => '/api/v1/courses/{courseId}/objectives/heatmap', 'verb' => 'GET', 'requirements' => ['courseId' => '\\d+']],
		['name' => 'heatmapApi#forAssignment', 'url' => '/api/v1/assignments/{assignmentId}/learning-heatmap', 'verb' => 'GET', 'requirements' => ['assignmentId' => '\\d+']],
		['name' => 'heatmapApi#reteach', 'url' => '/api/v1/assignments/{assignmentId}/learning-heatmap/reteach', 'verb' => 'POST', 'requirements' => ['assignmentId' => '\\d+']],

		// ── Reporting (R1–R7, §10.9c) ─────────────────────────────────
		['name' => 'reportApi#transcript', 'url' => '/api/v1/me/transcript', 'verb' => 'GET'],
		['name' => 'exportApi#transcriptCsv', 'url' => '/api/v1/me/transcript.csv', 'verb' => 'GET'],
		['name' => 'reportApi#gdprExport', 'url' => '/api/v1/me/export', 'verb' => 'GET'],
		['name' => 'reportApi#gdprExportZip', 'url' => '/api/v1/me/export.zip', 'verb' => 'GET'],
		['name' => 'reportApi#poolHealth', 'url' => '/api/v1/pools/{poolId}/health', 'verb' => 'GET', 'requirements' => ['poolId' => '\d+']],
		['name' => 'reportApi#cohort', 'url' => '/api/v1/courses/{courseId}/cohort', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'reportApi#snapshot', 'url' => '/api/v1/assignments/{assignmentId}/snapshot', 'verb' => 'GET', 'requirements' => ['assignmentId' => '\d+']],
		['name' => 'reportApi#assignmentReport', 'url' => '/api/v1/assignments/{assignmentId}/report', 'verb' => 'GET', 'requirements' => ['assignmentId' => '\d+']],
		['name' => 'reportApi#complianceDashboard', 'url' => '/api/v1/reports/compliance', 'verb' => 'GET'],
		['name' => 'reportApi#certificateRegistry', 'url' => '/api/v1/reports/certificates', 'verb' => 'GET'],
		['name' => 'reportApi#usage', 'url' => '/api/v1/admin/usage', 'verb' => 'GET'],

		// ── Gamification ──────────────────────────────────────────────
		['name' => 'gamificationApi#profile', 'url' => '/api/v1/me/gamification', 'verb' => 'GET'],
		['name' => 'gamificationApi#setOptIn', 'url' => '/api/v1/courses/{courseId}/leaderboard-optin', 'verb' => 'PUT', 'requirements' => ['courseId' => '\d+']],
		['name' => 'gamificationApi#board', 'url' => '/api/v1/courses/{courseId}/leaderboard', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],

		// ── Assignments / obligations ─────────────────────────────────
		['name' => 'assignmentApi#index', 'url' => '/api/v1/assignments', 'verb' => 'GET'],
		['name' => 'assignmentApi#create', 'url' => '/api/v1/assignments', 'verb' => 'POST'],
		['name' => 'assignmentApi#archive', 'url' => '/api/v1/assignments/{assignmentId}/archive', 'verb' => 'POST', 'requirements' => ['assignmentId' => '\d+']],
		['name' => 'assignmentApi#listForCourse', 'url' => '/api/v1/courses/{courseId}/assignments', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'assignmentApi#matrix', 'url' => '/api/v1/assignments/{assignmentId}/matrix', 'verb' => 'GET', 'requirements' => ['assignmentId' => '\d+']],
		['name' => 'assignmentApi#matrixCsv', 'url' => '/api/v1/assignments/{assignmentId}/matrix.csv', 'verb' => 'GET', 'requirements' => ['assignmentId' => '\d+']],
		['name' => 'assignmentApi#decline', 'url' => '/api/v1/obligations/{obligationId}/decline', 'verb' => 'POST', 'requirements' => ['obligationId' => '\d+']],
		['name' => 'assignmentApi#waive', 'url' => '/api/v1/obligations/{obligationId}/waive', 'verb' => 'POST', 'requirements' => ['obligationId' => '\d+']],

		// ── Proof exports (NH-13 audit pack, NH-14 quiz print) ────────
		['name' => 'exportApi#auditPack', 'url' => '/api/v1/assignments/{assignmentId}/audit-pack.zip', 'verb' => 'GET', 'requirements' => ['assignmentId' => '\d+']],
		['name' => 'exportApi#transcriptPdf', 'url' => '/api/v1/me/transcript.pdf', 'verb' => 'GET'],
		['name' => 'exportApi#poolHealthCsv', 'url' => '/api/v1/pools/{poolId}/health.csv', 'verb' => 'GET', 'requirements' => ['poolId' => '\d+']],
		['name' => 'exportApi#assignmentReportCsv', 'url' => '/api/v1/assignments/{assignmentId}/report.csv', 'verb' => 'GET', 'requirements' => ['assignmentId' => '\d+']],
		['name' => 'exportApi#assignmentReportOds', 'url' => '/api/v1/assignments/{assignmentId}/report.ods', 'verb' => 'GET', 'requirements' => ['assignmentId' => '\d+']],
		['name' => 'exportApi#snapshotCsv', 'url' => '/api/v1/assignments/{assignmentId}/snapshot.csv', 'verb' => 'GET', 'requirements' => ['assignmentId' => '\d+']],
		['name' => 'exportApi#snapshotOds', 'url' => '/api/v1/assignments/{assignmentId}/snapshot.ods', 'verb' => 'GET', 'requirements' => ['assignmentId' => '\d+']],
		['name' => 'exportApi#complianceCsv', 'url' => '/api/v1/reports/compliance.csv', 'verb' => 'GET'],
		['name' => 'exportApi#complianceOds', 'url' => '/api/v1/reports/compliance.ods', 'verb' => 'GET'],
		['name' => 'exportApi#certificateRegistryCsv', 'url' => '/api/v1/reports/certificates.csv', 'verb' => 'GET'],
		['name' => 'exportApi#quizPrintPdf', 'url' => '/api/v1/pools/{poolId}/print.pdf', 'verb' => 'GET', 'requirements' => ['poolId' => '\d+']],

		// ── Review queue + flags ──────────────────────────────────────
		['name' => 'reviewApi#pending', 'url' => '/api/v1/courses/{courseId}/reviews', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'reviewApi#resolve', 'url' => '/api/v1/reviews/{reviewId}', 'verb' => 'POST', 'requirements' => ['reviewId' => '\d+']],
		['name' => 'reviewApi#flag', 'url' => '/api/v1/questions/{questionId}/flag', 'verb' => 'POST', 'requirements' => ['questionId' => '\d+']],
		['name' => 'reviewApi#flags', 'url' => '/api/v1/courses/{courseId}/flags', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'reviewApi#resolveFlag', 'url' => '/api/v1/flags/{flagId}/resolve', 'verb' => 'POST', 'requirements' => ['flagId' => '\d+']],

		// ── Share links ───────────────────────────────────────────────
		['name' => 'shareApi#adminList', 'url' => '/api/v1/admin/public-shares', 'verb' => 'GET'],
		['name' => 'shareApi#adminRevokeAll', 'url' => '/api/v1/admin/public-shares/revoke-all', 'verb' => 'POST'],
		['name' => 'shareApi#create', 'url' => '/api/v1/pools/{poolId}/shares', 'verb' => 'POST', 'requirements' => ['poolId' => '\d+']],
		['name' => 'shareApi#list', 'url' => '/api/v1/pools/{poolId}/shares', 'verb' => 'GET', 'requirements' => ['poolId' => '\d+']],
		['name' => 'shareApi#revoke', 'url' => '/api/v1/shares/{shareId}/revoke', 'verb' => 'POST', 'requirements' => ['shareId' => '\d+']],

		// ── Config & data transfer (test → production) ──────────────────
		['name' => 'transfer_api#status', 'url' => '/api/admin/transfer/status', 'verb' => 'GET'],
		['name' => 'transfer_api#export', 'url' => '/api/admin/transfer/export', 'verb' => 'POST'],
		['name' => 'transfer_api#preview', 'url' => '/api/admin/transfer/preview', 'verb' => 'POST'],
		['name' => 'transfer_api#apply', 'url' => '/api/admin/transfer/apply', 'verb' => 'POST'],
		['name' => 'transfer_api#reconcile', 'url' => '/api/admin/transfer/reconcile', 'verb' => 'POST'],

		// ── Settings / license ────────────────────────────────────────
		['name' => 'settingsApi#get', 'url' => '/api/v1/settings', 'verb' => 'GET'],
		['name' => 'settingsApi#saveAccess', 'url' => '/api/v1/settings/access', 'verb' => 'POST'],
		['name' => 'settingsApi#saveToggles', 'url' => '/api/v1/settings/toggles', 'verb' => 'POST'],
		['name' => 'settingsApi#applyLicense', 'url' => '/api/v1/settings/license', 'verb' => 'POST'],
		['name' => 'settingsApi#removeLicense', 'url' => '/api/v1/settings/license', 'verb' => 'DELETE'],
		['name' => 'settingsApi#searchUsers', 'url' => '/api/v1/settings/users/search', 'verb' => 'GET'],
		['name' => 'settingsApi#searchGroups', 'url' => '/api/v1/settings/groups/search', 'verb' => 'GET'],

		// ── AI assist ─────────────────────────────────────────────────
		['name' => 'aiApi#status', 'url' => '/api/v1/ai/status', 'verb' => 'GET'],
		['name' => 'aiApi#jobStatus', 'url' => '/api/v1/ai/jobs/{jobId}', 'verb' => 'GET', 'requirements' => ['jobId' => '\d+']],
		['name' => 'aiApi#draft', 'url' => '/api/v1/ai/draft', 'verb' => 'POST'],
		['name' => 'aiApi#improve', 'url' => '/api/v1/ai/improve', 'verb' => 'POST'],
		['name' => 'aiApi#reviewAssist', 'url' => '/api/v1/ai/review', 'verb' => 'POST'],
		['name' => 'aiApi#summary', 'url' => '/api/v1/ai/courses/{courseId}/summary', 'verb' => 'POST', 'requirements' => ['courseId' => '\d+']],

		// ── Companion (app-password auth via middleware) ──────────────
		['name' => 'companionApi#bootstrap', 'url' => '/companion/api/v1/bootstrap', 'verb' => 'GET'],
		['name' => 'companionApi#pack', 'url' => '/companion/api/v1/courses/{courseId}/pack', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'companionApi#packVersion', 'url' => '/companion/api/v1/courses/{courseId}/pack-version', 'verb' => 'GET', 'requirements' => ['courseId' => '\d+']],
		['name' => 'companionApi#sync', 'url' => '/companion/api/v1/sync', 'verb' => 'POST'],
		['name' => 'companionApi#stats', 'url' => '/companion/api/v1/stats', 'verb' => 'GET'],
	],
];
