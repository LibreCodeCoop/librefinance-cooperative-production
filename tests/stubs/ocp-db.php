<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Minimal OCP database, time and credentials interfaces, the app bootstrap
// types (services read Application::APP_ID) and the LibreFinance FinanceApi,
// for service unit tests outside Nextcloud. Like
// ocp-http-client.php they declare only what this app calls, are skipped when
// the real ones are loaded, and are used through PHPUnit doubles only.

namespace OCP\DB\QueryBuilder {
	if (!interface_exists(IExpressionBuilder::class)) {
		interface IExpressionBuilder {
			public function eq($x, $y, $type = null);

			public function in($x, $y, $type = null);
		}
	}

	if (!interface_exists(IQueryBuilder::class)) {
		interface IQueryBuilder {
			public const PARAM_NULL = 0;
			public const PARAM_INT = 1;
			public const PARAM_STR = 2;
			public const PARAM_BOOL = 5;
			public const PARAM_INT_ARRAY = 101;
			public const PARAM_STR_ARRAY = 102;

			public function expr();

			public function select(...$selects);

			public function from($from, $alias = null);

			public function insert($insert = null);

			public function update($update = null, $alias = null);

			public function delete($delete = null, $alias = null);

			public function where(...$predicates);

			public function andWhere(...$where);

			public function orderBy($sort, $order = null);

			public function addOrderBy($sort, $order = null);

			public function setMaxResults($maxResults);

			public function forUpdate();

			public function values(array $values);

			public function set($key, $value);

			public function setValue($column, $value);

			public function createNamedParameter($value, $type = self::PARAM_STR, $placeHolder = null);

			public function createFunction($call);

			public function getColumnName($column, $tableAlias = '');

			public function executeQuery();

			public function executeStatement();

			public function getLastInsertId();
		}
	}
}

namespace OCP\DB {
	if (!interface_exists(IResult::class)) {
		interface IResult {
			public function fetchAssociative();

			public function fetchAllAssociative();
		}
	}

	if (!class_exists(Exception::class)) {
		class Exception extends \Exception {
			public const REASON_DEADLOCK = 5;
			public const REASON_UNIQUE_CONSTRAINT_VIOLATION = 14;
			public const REASON_LOCK_WAIT_TIMEOUT = 15;

			public function getReason(): ?int {
				return null;
			}
		}
	}
}

namespace OCP {
	if (!interface_exists(IDBConnection::class)) {
		interface IDBConnection {
			public function getQueryBuilder(): DB\QueryBuilder\IQueryBuilder;

			public function insertIgnoreConflict(string $table, array $values): int;

			public function beginTransaction();

			public function commit();

			public function rollBack();
		}
	}
}

namespace OCP\AppFramework\Bootstrap {
	if (!interface_exists(IRegistrationContext::class)) {
		interface IRegistrationContext {
		}
	}

	if (!interface_exists(IBootContext::class)) {
		interface IBootContext {
		}
	}

	if (!interface_exists(IBootstrap::class)) {
		interface IBootstrap {
			public function register(IRegistrationContext $context): void;

			public function boot(IBootContext $context): void;
		}
	}
}

namespace OCP\AppFramework {
	if (!class_exists(App::class)) {
		class App {
			public function __construct(string $appName, array $urlParams = []) {
			}
		}
	}
}

namespace OCP\EventDispatcher {
	if (!class_exists(Event::class)) {
		class Event {
		}
	}

	if (!interface_exists(IEventDispatcher::class)) {
		interface IEventDispatcher {
			public function dispatchTyped(Event $event): void;
		}
	}

	if (!interface_exists(IEventListener::class)) {
		interface IEventListener {
			public function handle(Event $event): void;
		}
	}
}

namespace OCP\AppFramework\Utility {
	if (!interface_exists(ITimeFactory::class)) {
		interface ITimeFactory {
			public function getTime(): int;

			public function getDateTime(string $time = 'now', ?\DateTimeZone $timezone = null): \DateTime;
		}
	}
}

namespace OCP\Security {
	if (!interface_exists(ICredentialsManager::class)) {
		interface ICredentialsManager {
			public function store(string $userId, string $identifier, $credentials): void;

			public function retrieve(string $userId, string $identifier);

			public function delete(string $userId, string $identifier): int;
		}
	}
}

namespace OCA\LibreFinance\PublicAPI {
	if (!class_exists(FinanceApi::class)) {
		class FinanceApi {
			public function requireModule(int $spaceId, string $moduleId, string $role = 'viewer'): void {
				throw new \LogicException('stub: use a test double');
			}

			public function requireActiveContact(int $spaceId, string $moduleId, int $contactId,
				?string $documentKind = null): void {
				throw new \LogicException('stub: use a test double');
			}

			public function requireHistoricalContact(int $spaceId, string $moduleId, int $contactId,
				?string $documentKind = null): void {
				throw new \LogicException('stub: use a test double');
			}

			public function requireDocumentCategory(int $spaceId, string $moduleId, int $categoryId,
				string $documentKind, bool $historical = false): void {
				throw new \LogicException('stub: use a test double');
			}

			/** @return array<string, mixed> */
			public function cashEvents(int $spaceId, string $moduleId, string $from, string $through,
				?string $cursor = null, int $limit = 200): array {
				throw new \LogicException('stub: use a test double');
			}

			/**
			 * @param list<int> $ids
			 * @param list<string>|null $statuses
			 * @return array<string, mixed>
			 */
			public function documents(int $spaceId, string $moduleId, array $ids = [], ?string $kind = null,
				?string $dueFrom = null, ?string $dueThrough = null, ?array $statuses = null, int $afterId = 0): array {
				throw new \LogicException('stub: use a test double');
			}

			/** @return array<string, mixed> */
			public function categoryTree(int $spaceId, string $moduleId, int $afterId = 0): array {
				throw new \LogicException('stub: use a test double');
			}

			/**
			 * @param list<int> $ids
			 * @return array<string, mixed>
			 */
			public function contactsByIds(int $spaceId, string $moduleId, array $ids): array {
				throw new \LogicException('stub: use a test double');
			}

			/**
			 * @param list<int> $entityIds
			 * @param list<string> $fieldKeys
			 * @return array<int, array<string, mixed>>
			 */
			public function customFieldValues(int $spaceId, string $moduleId, string $entityKind, array $entityIds,
				array $fieldKeys): array {
				throw new \LogicException('stub: use a test double');
			}

			/**
			 * @param list<string> $taxIds
			 * @return array<string, mixed>
			 */
			public function contactsByTaxIds(int $spaceId, string $moduleId, array $taxIds): array {
				throw new \LogicException('stub: use a test double');
			}

			/**
			 * @param list<array<string, mixed>> $bills
			 * @return array{replayed: bool, currency: string, bills: list<array<string, mixed>>}
			 */
			public function createModuleBills(int $spaceId, string $moduleId, string $idempotencyKey, array $bills): array {
				throw new \LogicException('stub: use a test double');
			}

			/** @return array{bills: list<array<string, mixed>>} */
			public function voidModuleBills(int $spaceId, string $moduleId, string $idempotencyKey, string $reason): array {
				throw new \LogicException('stub: use a test double');
			}

			/**
			 * @param list<array<string, mixed>> $journals
			 * @return array{replayed: bool, currency: string, journals: list<array<string, mixed>>}
			 */
			public function postModuleJournals(int $spaceId, string $moduleId, string $idempotencyKey, array $journals): array {
				throw new \LogicException('stub: use a test double');
			}

			/** @return array{journals: list<array<string, mixed>>} */
			public function voidModuleJournals(int $spaceId, string $moduleId, string $idempotencyKey, string $reason): array {
				throw new \LogicException('stub: use a test double');
			}

			/**
			 * @param list<int> $ids
			 * @return array{contacts: list<array<string, mixed>>}
			 */
			public function payeeDestinationStatus(int $spaceId, string $moduleId, array $ids): array {
				throw new \LogicException('stub: use a test double');
			}

			/**
			 * @param list<array<string, mixed>> $items
			 * @return array<string, mixed>
			 */
			public function createPaymentBatchFromPayables(int $spaceId, string $moduleId, int $connectionId,
				string $description, int $scheduledAt, array $items, bool $bankScheduling = false): array {
				throw new \LogicException('stub: use a test double');
			}
		}
	}
}
