<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service;

use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * In-memory stand-in for IDBConnection built from PHPUnit doubles. Tables
 * are lists of rows; selects return the rows matching the equality and IN
 * conditions (ordering is not applied); insertIgnoreConflict skips a row
 * whose unique key exists; a set() to '<column> + 1' bumps it; inserts, updates and deletes change
 * the tables and are recorded in $writes ($onWrite can make one fail); a
 * rollback restores the tables as they were at beginTransaction. Synthetic
 * data only.
 */
abstract class DatabaseTestCase extends TestCase {
	/** @var array<string, list<array<string, mixed>>> table → rows returned by selects */
	protected array $tables = [];

	/** @var list<array{op: string, table: string, values: array<string, mixed>, where: array<string, mixed>}> */
	protected array $writes = [];

	/** @var array{begin: int, commit: int, rollBack: int} */
	protected array $transactions = ['begin' => 0, 'commit' => 0, 'rollBack' => 0];

	/** @var (callable(array{op: string, table: string, values: array<string, mixed>, where: array<string, mixed>}): ?int)|null may throw or return the affected rows */
	protected $onWrite = null;

	private int $lastId = 0;

	/** Unique keys honoured by insertIgnoreConflict (other tables: all given columns). */
	private const UNIQUE = ['lfcp_closings' => ['space_id', 'competence']];

	/** @var array<string, list<array<string, mixed>>>|null */
	private ?array $snapshot = null;

	protected function db(): IDBConnection {
		$db = $this->createStub(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturnCallback(fn (): IQueryBuilder => $this->queryBuilder());
		$db->method('insertIgnoreConflict')->willReturnCallback(function (string $table, array $values): int {
			$write = ['op' => 'insertIgnore', 'table' => $table, 'values' => $values, 'where' => []];
			$this->writes[] = $write;
			$affected = $this->onWrite === null ? null : ($this->onWrite)($write);
			$key = array_intersect_key($values, array_flip(self::UNIQUE[$table] ?? array_keys($values)));
			foreach ($this->tables[$table] ?? [] as $row) {
				if (self::rowMatches($row, $key)) {
					return $affected ?? 0;
				}
			}
			$write['op'] = 'insert';
			$applied = $this->apply($write);
			return $affected ?? $applied;
		});
		$db->method('beginTransaction')->willReturnCallback(function (): void {
			$this->transactions['begin']++;
			$this->snapshot = $this->tables;
		});
		$db->method('commit')->willReturnCallback(function (): void {
			$this->transactions['commit']++;
			$this->snapshot = null;
		});
		$db->method('rollBack')->willReturnCallback(function (): void {
			$this->transactions['rollBack']++;
			$this->tables = $this->snapshot ?? $this->tables;
			$this->snapshot = null;
		});
		return $db;
	}

	/** @return list<array{op: string, table: string, values: array<string, mixed>, where: array<string, mixed>}> */
	protected function writesTo(string $table): array {
		return array_values(array_filter($this->writes, static fn (array $w): bool => $w['table'] === $table));
	}

	private function queryBuilder(): IQueryBuilder {
		$state = new \stdClass();
		$state->op = '';
		$state->table = '';
		$state->params = [];
		$state->values = [];
		$state->where = [];
		$q = $this->createStub(IQueryBuilder::class);
		$expr = $this->createStub(IExpressionBuilder::class);
		$expr->method('eq')->willReturnCallback(static function (string $column, string $param) use ($state): string {
			$state->where[$column] = $state->params[$param];
			return $column . ' = ' . $param;
		});
		$expr->method('in')->willReturnCallback(static function (string $column, string $param) use ($state): string {
			$state->where[$column] = $state->params[$param];
			return $column . ' IN ' . $param;
		});
		$q->method('expr')->willReturn($expr);
		$q->method('createNamedParameter')->willReturnCallback(static function (mixed $value) use ($state): string {
			$name = ':p' . count($state->params);
			$state->params[$name] = $value;
			return $name;
		});
		$q->method('select')->willReturnCallback(static function () use ($q, $state): IQueryBuilder {
			$state->op = 'select';
			return $q;
		});
		foreach (['from', 'insert', 'update', 'delete'] as $method) {
			$q->method($method)->willReturnCallback(static function (string $table) use ($q, $state, $method): IQueryBuilder {
				$state->op = $method === 'from' ? $state->op : $method;
				$state->table = $table;
				return $q;
			});
		}
		$q->method('values')->willReturnCallback(static function (array $values) use ($q, $state): IQueryBuilder {
			foreach ($values as $column => $param) {
				$state->values[$column] = $state->params[$param];
			}
			return $q;
		});
		$q->method('getColumnName')->willReturnCallback(static fn (string $column): string => $column);
		// SQL expressions: only '<column> + 1' (a counter bump) is understood.
		$q->method('createFunction')->willReturnCallback(static fn (string $call): string => 'fn:' . $call);
		foreach (['set', 'setValue'] as $method) {
			$q->method($method)->willReturnCallback(static function (string $column, string $param) use ($q, $state): IQueryBuilder {
				$state->values[$column] = str_starts_with($param, 'fn:') ? ['fn' => substr($param, 3)] : $state->params[$param];
				return $q;
			});
		}
		foreach (['where', 'andWhere', 'orderBy', 'addOrderBy', 'setMaxResults', 'forUpdate'] as $method) {
			$q->method($method)->willReturn($q);
		}
		$q->method('executeStatement')->willReturnCallback(function () use ($state): int {
			$write = ['op' => $state->op, 'table' => $state->table, 'values' => $state->values, 'where' => $state->where];
			$this->writes[] = $write;
			$affected = $this->onWrite === null ? null : ($this->onWrite)($write);
			$applied = $this->apply($write);
			return $affected ?? $applied;
		});
		$q->method('getLastInsertId')->willReturnCallback(fn (): int => $this->lastId);
		$q->method('executeQuery')->willReturnCallback(function () use ($state): IResult {
			$rows = array_values(array_filter($this->tables[$state->table] ?? [],
				static fn (array $row): bool => self::rowMatches($row, $state->where)));
			$result = $this->createStub(IResult::class);
			$result->method('fetchAllAssociative')->willReturn($rows);
			$result->method('fetchAssociative')->willReturn($rows[0] ?? false);
			return $result;
		});
		return $q;
	}

	/** @param array{op: string, table: string, values: array<string, mixed>, where: array<string, mixed>} $write */
	private function apply(array $write): int {
		$rows = $this->tables[$write['table']] ?? [];
		$count = 0;
		if ($write['op'] === 'insert') {
			$row = $write['values'];
			if (!array_key_exists('id', $row)) {
				$row = ['id' => ++$this->lastId] + $row;
			}
			$rows[] = $row;
			$count = 1;
		} else {
			foreach ($rows as $i => $row) {
				if (!self::rowMatches($row, $write['where'])) {
					continue;
				}
				$count++;
				if ($write['op'] === 'delete') {
					unset($rows[$i]);
				} else {
					$values = $write['values'];
					foreach ($values as $column => $value) {
						if (is_array($value) && isset($value['fn'])) {
							if (!preg_match('/^(\w+) \+ 1$/D', $value['fn'], $m)) {
								throw new \LogicException('unsupported expression ' . $value['fn']);
							}
							$values[$column] = (int)($row[$m[1]] ?? 0) + 1;
						}
					}
					$rows[$i] = array_replace($row, $values);
				}
			}
		}
		$this->tables[$write['table']] = array_values($rows);
		return $count;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $where column → value, or list of values for IN
	 */
	private static function rowMatches(array $row, array $where): bool {
		foreach ($where as $column => $value) {
			$cell = (string)($row[$column] ?? '');
			$allowed = array_map('strval', is_array($value) ? $value : [$value]);
			if (!in_array($cell, $allowed, true)) {
				return false;
			}
		}
		return true;
	}
}
