<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Minimal OCP setup check types for unit tests outside Nextcloud. Like the
// other stubs they declare only what this app calls and are skipped when the
// real ones are loaded.

namespace OCP\SetupCheck {
	if (!interface_exists(ISetupCheck::class)) {
		interface ISetupCheck {
			public function getCategory(): string;

			public function getName(): string;

			public function run(): SetupResult;
		}
	}

	if (!class_exists(SetupResult::class)) {
		class SetupResult {
			public const SUCCESS = 'success';
			public const INFO = 'info';
			public const WARNING = 'warning';
			public const ERROR = 'error';

			private function __construct(
				private string $severity,
				private ?string $description,
			) {
			}

			public static function success(?string $description = null): self {
				return new self(self::SUCCESS, $description);
			}

			public static function info(?string $description = null): self {
				return new self(self::INFO, $description);
			}

			public static function warning(?string $description = null): self {
				return new self(self::WARNING, $description);
			}

			public static function error(?string $description = null): self {
				return new self(self::ERROR, $description);
			}

			public function getSeverity(): string {
				return $this->severity;
			}

			public function getDescription(): ?string {
				return $this->description;
			}
		}
	}
}
