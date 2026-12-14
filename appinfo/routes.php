<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

return [
	'routes' => [
		['name' => 'AdminApi#status', 'url' => '/api/status', 'verb' => 'GET'],
		['name' => 'AdminApi#initKey', 'url' => '/api/key', 'verb' => 'POST'],
		['name' => 'AdminApi#downloadKit', 'url' => '/api/key/kit', 'verb' => 'GET'],
		['name' => 'AdminApi#confirmKit', 'url' => '/api/key/confirm', 'verb' => 'POST'],
		['name' => 'AdminApi#addSlot', 'url' => '/api/key/slots', 'verb' => 'POST'],
		['name' => 'AdminApi#replaceSlot', 'url' => '/api/key/slots/{slot}', 'verb' => 'PUT'],
		['name' => 'AdminApi#removeSlot', 'url' => '/api/key/slots/{slot}', 'verb' => 'DELETE'],
		['name' => 'AdminApi#trash', 'url' => '/api/targets/{targetId}/trash', 'verb' => 'GET'],
		['name' => 'AdminApi#untrash', 'url' => '/api/targets/{targetId}/trash/{snapshotId}', 'verb' => 'POST'],
		['name' => 'AdminApi#backends', 'url' => '/api/backends', 'verb' => 'GET'],
		['name' => 'AdminApi#addTarget', 'url' => '/api/targets', 'verb' => 'POST'],
		['name' => 'AdminApi#targetSettings', 'url' => '/api/targets/{id}/settings', 'verb' => 'GET'],
		['name' => 'AdminApi#updateTarget', 'url' => '/api/targets/{id}', 'verb' => 'PUT'],
		['name' => 'AdminApi#removeTarget', 'url' => '/api/targets/{id}', 'verb' => 'DELETE'],
		['name' => 'AdminApi#testTarget', 'url' => '/api/targets/{id}/test', 'verb' => 'POST'],
		['name' => 'AdminApi#hostKeys', 'url' => '/api/targets/{id}/host-keys', 'verb' => 'GET'],
		['name' => 'AdminApi#setHostKeys', 'url' => '/api/targets/{id}/host-keys', 'verb' => 'PUT'],
		['name' => 'AdminApi#scanHostKeys', 'url' => '/api/host-keys/scan', 'verb' => 'POST'],
		['name' => 'AdminApi#setTargetLimit', 'url' => '/api/targets/{id}/limit', 'verb' => 'PUT'],
		['name' => 'AdminApi#setTargetUploads', 'url' => '/api/targets/{id}/uploads', 'verb' => 'PUT'],
		['name' => 'AdminApi#startBackup', 'url' => '/api/backups', 'verb' => 'POST'],
		['name' => 'AdminApi#startVerify', 'url' => '/api/verifies', 'verb' => 'POST'],
		['name' => 'AdminApi#cancelVerify', 'url' => '/api/verifies/{id}', 'verb' => 'DELETE'],
		['name' => 'AdminApi#setTargetVerify', 'url' => '/api/targets/{id}/verify', 'verb' => 'PUT'],
		['name' => 'AdminApi#createMonitoringKey', 'url' => '/api/monitoring/key', 'verb' => 'POST'],
		['name' => 'AdminApi#revokeMonitoringKey', 'url' => '/api/monitoring/key', 'verb' => 'DELETE'],
		['name' => 'AdminApi#tick', 'url' => '/api/tick', 'verb' => 'POST'],
		['name' => 'AdminApi#setPauseHeavyJobs', 'url' => '/api/settings/pause-heavy-jobs', 'verb' => 'PUT'],
		['name' => 'AdminApi#setTargetSchedule', 'url' => '/api/targets/{id}/schedule', 'verb' => 'PUT'],
		['name' => 'AdminApi#snapshots', 'url' => '/api/targets/{targetId}/snapshots', 'verb' => 'GET'],
		['name' => 'AdminApi#setSnapshotNote', 'url' => '/api/targets/{targetId}/snapshots/{snapshotId}/note', 'verb' => 'PUT'],
		['name' => 'AdminApi#setSnapshotPinned', 'url' => '/api/targets/{targetId}/snapshots/{snapshotId}/pin', 'verb' => 'PUT'],
		['name' => 'AdminApi#browse', 'url' => '/api/targets/{targetId}/snapshots/{snapshotId}/browse', 'verb' => 'GET'],
		['name' => 'AdminApi#startRestore', 'url' => '/api/restores', 'verb' => 'POST'],
	],
	'ocs' => [
		['name' => 'Monitoring#status', 'url' => '/api/v1/status', 'verb' => 'GET'],
	],
];
