<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

/** Other database sessions stayed busy: the full restore stopped before it changed anything. */
final class OtherDatabaseSessionsException extends NothingChangedException {
}
