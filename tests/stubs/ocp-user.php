<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Minimal OCP user types for unit tests outside Nextcloud. Like the other
// stubs they declare only what this app calls and are skipped when the real
// ones are loaded.

namespace OCP {
	if (!interface_exists(IUser::class)) {
		interface IUser {
			public function getUID(): string;
		}
	}

	if (!interface_exists(IUserManager::class)) {
		interface IUserManager {
			public function get(string $uid): ?IUser;
		}
	}
}
