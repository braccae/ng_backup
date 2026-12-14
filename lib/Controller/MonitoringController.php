<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Controller;

use OCA\NgBackup\AppInfo\Application;
use OCA\NgBackup\Service\MonitoringService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/** The read-only status for monitoring tools, opened with a key in a header instead of a login. */
final class MonitoringController extends OCSController {
	/** In a header: an address with the key in it would end up in log files. */
	public const HEADER = 'NGB-Token';

	public function __construct(
		IRequest $request,
		private MonitoringService $monitoring,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'ng_backup_monitoring')]
	public function status(): DataResponse {
		// The same answer when monitoring is off: it does not tell whether there is a key.
		if (!$this->monitoring->isKey($this->request->getHeader(self::HEADER))) {
			$response = new DataResponse([], Http::STATUS_UNAUTHORIZED);
			$response->throttle();
			return $response;
		}
		return new DataResponse($this->monitoring->status());
	}
}
