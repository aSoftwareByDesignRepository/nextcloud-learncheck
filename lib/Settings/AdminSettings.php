<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Alexander Mäule
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LearnCheck\Settings;

use OCA\LearnCheck\Support\AssetRegistrar;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;

/**
 * NC administration settings pointer. Real configuration lives inside the
 * app so delegated LearnCheck administrators — who need not be Nextcloud
 * sysadmins — can manage access, AI, privacy, integrations and license.
 */
class AdminSettings implements ISettings
{
	public function __construct(
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	public function getForm(): TemplateResponse
	{
		AssetRegistrar::registerStyles();
		return new TemplateResponse('learncheck', 'settings/admin', [
			'settingsUrl' => $this->urlGenerator->linkToRoute('learncheck.page.settings', ['section' => 'general']),
		]);
	}

	public function getSection(): string
	{
		return 'learncheck';
	}

	public function getPriority(): int
	{
		return 10;
	}
}
