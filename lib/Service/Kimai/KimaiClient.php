<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Kimai;

use DateTimeImmutable;
use DomainException;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use Throwable;

/**
 * Read-only client of the Kimai 2 REST API through the Nextcloud HTTP client
 * (which applies the instance's proxy and local-address rules).
 *
 * Authentication is `Authorization: Bearer <API token>`. Collections are
 * paginated with `page`/`size` and the `X-Total-Pages` header. The token is
 * never logged, echoed or put in an exception: failures become fixed codes.
 */
final class KimaiClient {
	public const PAGE_SIZE = 100;
	public const MAX_PAGES = 1000;
	public const TIMEOUT = 30;

	public function __construct(private IClientService $clients) {
	}

	/**
	 * Every timesheet of every user that begins in the competence, with user,
	 * project (and its customer) and activity expanded (`full=true`). Kimai
	 * reads begin/end as local times of the API user.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function timesheets(string $baseUrl, #[\SensitiveParameter] string $token, string $competence): array {
		$first = new DateTimeImmutable($competence . '-01T00:00:00');
		return $this->collection($baseUrl, $token, '/api/timesheets', [
			'user' => 'all',
			'begin' => $first->format('Y-m-d\TH:i:s'),
			'end' => $first->modify('last day of this month')->format('Y-m-d\T23:59:59'),
			'full' => 'true',
			'orderBy' => 'begin',
			'order' => 'ASC',
		]);
	}

	/** @return array<string, mixed> Customer detail (has timeBudget) */
	public function customer(string $baseUrl, #[\SensitiveParameter] string $token, int $id): array {
		return $this->detail($baseUrl, $token, '/api/customers/' . $id);
	}

	/** @return array<string, mixed> Project detail (has timeBudget) */
	public function project(string $baseUrl, #[\SensitiveParameter] string $token, int $id): array {
		return $this->detail($baseUrl, $token, '/api/projects/' . $id);
	}

	/**
	 * @param array<string, string> $query
	 * @return list<array<string, mixed>>
	 */
	private function collection(string $baseUrl, #[\SensitiveParameter] string $token, string $path, array $query): array {
		$all = [];
		for ($page = 1; $page <= self::MAX_PAGES; $page++) {
			$response = $this->get($baseUrl, $token, $path, $query + ['page' => (string)$page, 'size' => (string)self::PAGE_SIZE]);
			$status = $response->getStatusCode();
			// Kimai answers 404 for a page past the end.
			if ($status === 404 && $page > 1) {
				return $all;
			}
			$records = $this->decode($response);
			if (!array_is_list($records)) {
				throw new DomainException('kimai_invalid_response');
			}
			foreach ($records as $record) {
				if (!is_array($record)) {
					throw new DomainException('kimai_invalid_response');
				}
				$all[] = $record;
			}
			$totalPages = (int)$response->getHeader('X-Total-Pages');
			if ($totalPages > 0) {
				if ($page >= $totalPages) {
					return $all;
				}
				if ($records === []) {
					throw new DomainException('kimai_invalid_response');
				}
			} elseif (count($records) < self::PAGE_SIZE) {
				return $all;
			}
		}
		throw new DomainException('kimai_too_many_pages');
	}

	/** @return array<string, mixed> */
	private function detail(string $baseUrl, #[\SensitiveParameter] string $token, string $path): array {
		$records = $this->decode($this->get($baseUrl, $token, $path, []));
		if (array_is_list($records) && $records !== []) {
			throw new DomainException('kimai_invalid_response');
		}
		return $records;
	}

	/** @param array<string, string> $query */
	private function get(string $baseUrl, #[\SensitiveParameter] string $token, string $path, array $query): IResponse {
		try {
			return $this->clients->newClient()->get(rtrim($baseUrl, '/') . $path, [
				'query' => $query,
				'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
				'timeout' => self::TIMEOUT,
				'http_errors' => false,
			]);
		} catch (Throwable $e) {
			// Never forward the transport message: keep failures to a fixed code.
			throw new DomainException('kimai_request_failed');
		}
	}

	/** @return array<array-key, mixed> */
	private function decode(IResponse $response): array {
		$status = $response->getStatusCode();
		if ($status === 401 || $status === 403) {
			throw new DomainException('kimai_unauthorized');
		}
		if ($status < 200 || $status >= 300) {
			throw new DomainException('kimai_request_failed');
		}
		$body = $response->getBody();
		if (is_resource($body)) {
			$body = stream_get_contents($body);
		}
		try {
			$data = json_decode((string)$body, true, 64, JSON_THROW_ON_ERROR);
		} catch (Throwable) {
			throw new DomainException('kimai_invalid_response');
		}
		if (!is_array($data)) {
			throw new DomainException('kimai_invalid_response');
		}
		return $data;
	}
}
