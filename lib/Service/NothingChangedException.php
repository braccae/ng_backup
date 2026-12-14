<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

/** A full restore stopped before it changed anything: the installation can be opened again. */
class NothingChangedException extends \RuntimeException {
}
