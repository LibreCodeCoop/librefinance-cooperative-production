<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Minimal OCP HTTP client interfaces for unit tests outside Nextcloud. They
// declare only the methods this app calls and are skipped when the real OCP
// is loaded; tests use PHPUnit doubles, which fit either declaration.

namespace OCP\Http\Client;

if (!interface_exists(IResponse::class)) {
	interface IResponse {
		/** @return string|resource */
		public function getBody();

		public function getStatusCode(): int;

		public function getHeader(string $key): string;

		public function getHeaders(): array;
	}
}

if (!interface_exists(IClient::class)) {
	interface IClient {
		public function get(string $uri, array $options = []): IResponse;
	}
}

if (!interface_exists(IClientService::class)) {
	interface IClientService {
		public function newClient(): IClient;
	}
}
