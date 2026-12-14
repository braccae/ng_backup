<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

/** A location is in use (a backup, restore, check or cleanup): try again later. */
final class LocationBusyException extends \RuntimeException {
}
