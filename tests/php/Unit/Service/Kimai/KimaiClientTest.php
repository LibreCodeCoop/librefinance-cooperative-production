<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\Kimai;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\KimaiTimesheetMapper;
use OCA\LibreFinanceCooperativeProduction\Service\Kimai\KimaiClient;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Hours\KimaiTimesheetMapperTest;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Kimai REST client against a fake IClient; synthetic token and data only. */
final class KimaiClientTest extends TestCase {
	private const BASE = 'https://kimai.example.invalid';
	private const TOKEN = 'synthetic-token-not-real';

	/** @var list<array{url: string, options: array<string, mixed>}> */
	private array $calls = [];

	/** @param callable(string, array<string, mixed>): IResponse $handler */
	private function client(callable $handler): KimaiClient {
		$http = $this->createStub(IClient::class);
		$http->method('get')->willReturnCallback(function (string $url, array $options = []) use ($handler): IResponse {
			$this->calls[] = ['url' => $url, 'options' => $options];
			return $handler($url, $options);
		});
		$service = $this->createStub(IClientService::class);
		$service->method('newClient')->willReturn($http);
		return new KimaiClient($service);
	}

	/** @param array<string, string> $headers */
	private function response(int $status, mixed $body, array $headers = []): IResponse {
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn(is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR));
		$response->method('getHeader')->willReturnCallback(static fn (string $key): string => $headers[$key] ?? '');
		$response->method('getHeaders')->willReturn(array_map(static fn (string $v): array => [$v], $headers));
		return $response;
	}

	public function testFetchesEveryPageWithBearerTokenAndMonthRange(): void {
		$pages = [
			1 => array_map(static fn (int $i): array => KimaiTimesheetMapperTest::sheet($i, 10, 100, 1000, 60), range(1, 100)),
			2 => [KimaiTimesheetMapperTest::sheet(101, 11, 100, 1000, 120)],
		];
		$client = $this->client(fn (string $url, array $o): IResponse
			=> $this->response(200, $pages[(int)$o['query']['page']], ['X-Total-Pages' => '2']));
		$sheets = $client->timesheets(self::BASE . '/', self::TOKEN, '2026-02');
		self::assertCount(101, $sheets);
		self::assertCount(2, $this->calls);
		self::assertSame(self::BASE . '/api/timesheets', $this->calls[0]['url']);
		$options = $this->calls[1]['options'];
		self::assertSame('Bearer ' . self::TOKEN, $options['headers']['Authorization']);
		self::assertFalse($options['http_errors']);
		self::assertSame(['user' => 'all', 'begin' => '2026-02-01T00:00:00', 'end' => '2026-02-28T23:59:59',
			'full' => 'true', 'orderBy' => 'begin', 'order' => 'ASC', 'page' => '2', 'size' => '100'], $options['query']);
		$mapped = KimaiTimesheetMapper::map(array_map(static function (array $s): array {
			$s['begin'] = '2026-02-03T08:00:00-0300';
			return $s;
		}, $sheets), '2026-02', 'id', ['10' => 1, '11' => 2], ['1000' => 9]);
		self::assertCount(101, $mapped['entries']);
	}

	public function testWithoutTotalPagesStopsOnShortPageOr404(): void {
		$client = $this->client(fn (string $url, array $o): IResponse => $this->response(200, []));
		self::assertSame([], $client->timesheets(self::BASE, self::TOKEN, '2026-01'));
		self::assertCount(1, $this->calls);

		$this->calls = [];
		$full = array_map(static fn (int $i): array => ['id' => $i], range(1, 100));
		$client = $this->client(fn (string $url, array $o): IResponse
			=> (int)$o['query']['page'] === 1 ? $this->response(200, $full) : $this->response(404, ['code' => 404]));
		self::assertCount(100, $client->timesheets(self::BASE, self::TOKEN, '2026-01'));
		self::assertCount(2, $this->calls);
	}

	public function testDetailsHaveTimeBudget(): void {
		$client = $this->client(fn (string $url): IResponse => $this->response(200,
			str_ends_with($url, '/api/customers/1000') ? ['id' => 1000, 'timeBudget' => 36000] : ['id' => 100, 'timeBudget' => 7200]));
		self::assertSame(36000, $client->customer(self::BASE, self::TOKEN, 1000)['timeBudget']);
		self::assertSame(7200, $client->project(self::BASE, self::TOKEN, 100)['timeBudget']);
		self::assertSame(self::BASE . '/api/projects/100', $this->calls[1]['url']);
		self::assertSame([], $this->calls[1]['options']['query']);
	}

	public function testFailuresBecomeFixedCodesWithoutTheToken(): void {
		$cases = [
			'kimai_unauthorized' => fn (): IResponse => $this->response(401, ['message' => 'Unauthorized']),
			'kimai_request_failed' => fn (): IResponse => $this->response(500, 'oops'),
			'kimai_invalid_response' => fn (): IResponse => $this->response(200, '<html>'),
		];
		$cases['kimai_request_failed_transport'] = static function (): IResponse {
			throw new RuntimeException('cURL error for Bearer ' . self::TOKEN);
		};
		foreach ($cases as $code => $handler) {
			try {
				$this->client($handler)->timesheets(self::BASE, self::TOKEN, '2026-01');
				self::fail('expected failure ' . $code);
			} catch (DomainException $e) {
				self::assertSame(str_replace('_transport', '', $code), $e->getMessage());
				self::assertStringNotContainsString(self::TOKEN, $e->getMessage());
				self::assertNull($e->getPrevious());
			}
		}
	}

	public function testEmptyPageBeforeLastIsRefused(): void {
		$client = $this->client(fn (): IResponse => $this->response(200, [], ['X-Total-Pages' => '3']));
		$this->expectExceptionObject(new DomainException('kimai_invalid_response'));
		$client->timesheets(self::BASE, self::TOKEN, '2026-01');
	}
}
