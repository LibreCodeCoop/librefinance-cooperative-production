<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Minimal OCP event types for unit tests outside Nextcloud. Like the other
// stubs they declare only what this app calls and are skipped when the real
// ones are loaded.

namespace OCP\EventDispatcher {
	if (!class_exists(Event::class)) {
		class Event {
		}
	}

	if (!interface_exists(IEventListener::class)) {
		/** @template T of Event */
		interface IEventListener {
			public function handle(Event $event): void;
		}
	}
}
