<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Application;
use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\CategoryRoles;
use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\ModuleSettings;
use OCA\LibreFinanceCooperativeProduction\Domain\Publication\PublicationSettings;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Per-workspace settings in lfcp_settings. Callers pass the FinanceApi
 * module gate first; this service only validates and stores.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionSettings from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionPublicationSettings from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionCapitalRetentionSettings from ResponseDefinitions
 */
final class SettingsService {
	private const TABLE = 'lfcp_settings';
	private const RETENTION = 'lfcp_retention_settings';
	/** CategoryRoles key → column. */
	private const ROLE_COLUMNS = [
		'customerCostCategoryIds' => 'customer_cost_category_ids',
		'internalExpenseCategoryIds' => 'internal_expense_category_ids',
		'surplusCategoryIds' => 'surplus_category_ids',
		'capitalCategoryIds' => 'capital_category_ids',
		'liquidDiscountCategoryIds' => 'liquid_discount_category_ids',
		'memberAdvanceCategoryIds' => 'member_advance_category_ids',
	];

	public function __construct(
		private IDBConnection $db,
		private FinanceApi $finance,
		private ITimeFactory $time,
		/** Whether the core has the module read API (categoryTree); detected when null. */
		private ?bool $readApi = null,
	) {
	}

	/** @return LibreFinanceCooperativeProductionSettings */
	public function get(int $spaceId): array {
		$row = $this->row($spaceId);
		if ($row === null) {
			return array_merge(['configured' => false], (new ModuleSettings())->toArray(), (new CategoryRoles())->toArray(),
				['updatedBy' => null, 'updatedAt' => null]);
		}
		return array_merge(['configured' => true], self::fromRow($row)->toArray(), self::rolesFromRow($row)->toArray(),
			['updatedBy' => (string)$row['updated_by'], 'updatedAt' => (int)$row['updated_at']]);
	}

	/** Category roles of the workspace, none when no settings are stored. */
	public function roles(int $spaceId): CategoryRoles {
		$row = $this->row($spaceId);
		return $row === null ? new CategoryRoles() : self::rolesFromRow($row);
	}

	/** The validated settings, the defaults when the workspace has none stored. */
	public function settings(int $spaceId): ModuleSettings {
		$row = $this->row($spaceId);
		return $row === null ? new ModuleSettings() : self::fromRow($row);
	}

	/**
	 * Replace the settings of the workspace. Internal contacts must be active
	 * contacts of the workspace, and production categories categories of the
	 * workspace that can classify the production's income (checked through
	 * FinanceApi).
	 *
	 * @return LibreFinanceCooperativeProductionSettings
	 */
	public function save(int $spaceId, ModuleSettings $settings, string $uid, CategoryRoles $roles = new CategoryRoles()): array {
		foreach ($settings->internalContactIds as $contactId) {
			$this->finance->requireActiveContact($spaceId, Application::APP_ID, $contactId);
		}
		foreach ($settings->productionCategoryIds as $categoryId) {
			// The production is the cooperative's revenue: each category must be an active,
			// leaf income category of this workspace, i.e. one that may classify a sales
			// invoice ('invoice'). Missing or foreign ids: category_not_found (404); an expense
			// category: category_kind_mismatch, a parent: category_not_leaf (422).
			$this->finance->requireDocumentCategory($spaceId, Application::APP_ID, $categoryId, 'invoice');
		}
		foreach (CategoryRoles::kinds() as $role => $kind) {
			foreach ($roles->{$role} as $categoryId) {
				// A role names the root of a subtree: parents and inactive (imported)
				// categories are accepted (historical check), the kind must match.
				$this->finance->requireDocumentCategory($spaceId, Application::APP_ID, $categoryId,
					$kind === 'income' ? 'invoice' : 'bill', true);
			}
		}
		$this->requireDisjointRoles($spaceId, $settings, $roles);
		$values = [
			'reference_percent' => [$settings->referencePercent, IQueryBuilder::PARAM_STR],
			'cap_multiplier' => [$settings->capMultiplier, IQueryBuilder::PARAM_STR],
			'hours_per_day' => [$settings->hoursPerDay, IQueryBuilder::PARAM_INT],
			'frra_divisor' => [$settings->frraDivisor, IQueryBuilder::PARAM_INT],
			'allowance_percent' => [$settings->allowancePercent, IQueryBuilder::PARAM_STR],
			'internal_contact_ids' => [json_encode($settings->internalContactIds, JSON_THROW_ON_ERROR), IQueryBuilder::PARAM_STR],
			'production_category_ids' => [json_encode($settings->productionCategoryIds, JSON_THROW_ON_ERROR), IQueryBuilder::PARAM_STR],
			'customer_cost_category_ids' => [json_encode($roles->customerCostCategoryIds, JSON_THROW_ON_ERROR), IQueryBuilder::PARAM_STR],
			'internal_expense_category_ids' => [json_encode($roles->internalExpenseCategoryIds, JSON_THROW_ON_ERROR), IQueryBuilder::PARAM_STR],
			'surplus_category_ids' => [json_encode($roles->surplusCategoryIds, JSON_THROW_ON_ERROR), IQueryBuilder::PARAM_STR],
			'capital_category_ids' => [json_encode($roles->capitalCategoryIds, JSON_THROW_ON_ERROR), IQueryBuilder::PARAM_STR],
			'liquid_discount_category_ids' => [json_encode($roles->liquidDiscountCategoryIds, JSON_THROW_ON_ERROR), IQueryBuilder::PARAM_STR],
			'member_advance_category_ids' => [json_encode($roles->memberAdvanceCategoryIds, JSON_THROW_ON_ERROR), IQueryBuilder::PARAM_STR],
			'payment_day' => [$settings->paymentDay, $settings->paymentDay === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT],
			'production_model' => [$settings->productionModel, IQueryBuilder::PARAM_STR],
			'updated_by' => [$uid, IQueryBuilder::PARAM_STR],
			'updated_at' => [$this->time->getTime(), IQueryBuilder::PARAM_INT],
		];
		$update = $this->db->getQueryBuilder();
		$update->update(self::TABLE);
		foreach ($values as $column => [$value, $type]) {
			$update->set($column, $update->createNamedParameter($value, $type));
		}
		$update->where($update->expr()->eq('space_id', $update->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		// Matched rows (Nextcloud enables MYSQL_ATTR_FOUND_ROWS): 0 means no row yet.
		if ($update->executeStatement() === 0) {
			$insert = $this->db->getQueryBuilder();
			$insert->insert(self::TABLE)
				->setValue('space_id', $insert->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT));
			foreach ($values as $column => [$value, $type]) {
				$insert->setValue($column, $insert->createNamedParameter($value, $type));
			}
			try {
				$insert->executeStatement();
			} catch (DbException $e) {
				if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw new DomainException('concurrent_change', previous: $e);
				}
				throw $e;
			}
		}
		return $this->get($spaceId);
	}

	/**
	 * Each category carries at most one role: no root may be given twice nor
	 * sit inside the subtree of another role's root (overlapping_category_roles).
	 */
	private function requireDisjointRoles(int $spaceId, ModuleSettings $settings, CategoryRoles $roles): void {
		$roots = ['production' => $settings->productionCategoryIds] + $roles->toArray();
		$owner = [];
		foreach ($roots as $role => $ids) {
			foreach ($ids as $id) {
				if (isset($owner[$id])) {
					throw new DomainException('overlapping_category_roles');
				}
				$owner[$id] = $role;
			}
		}
		if (count(array_filter($roots)) < 2) {
			return;
		}
		// The subtree check reads the category tree: refused cleanly on a core without the read API.
		if (!($this->readApi ?? method_exists($this->finance, 'categoryTree'))) {
			throw new DomainException('core_read_api_unavailable');
		}
		$parents = [];
		$after = 0;
		do {
			$page = $this->finance->categoryTree($spaceId, Application::APP_ID, $after);
			foreach ($page['categories'] ?? [] as $c) {
				$parents[(int)$c['id']] = $c['parentId'] === null ? null : (int)$c['parentId'];
			}
			$after = $page['nextAfterId'] ?? null;
		} while ($after !== null);
		foreach ($owner as $id => $role) {
			$seen = [$id => true];
			for ($cursor = $parents[$id] ?? null; $cursor !== null && !isset($seen[$cursor]); $cursor = $parents[$cursor] ?? null) {
				$seen[$cursor] = true;
				if (isset($owner[$cursor]) && $owner[$cursor] !== $role) {
					throw new DomainException('overlapping_category_roles');
				}
			}
		}
	}

	/** The publication settings of the workspace, the defaults when none are stored. */
	public function publication(int $spaceId): PublicationSettings {
		$row = $this->row($spaceId);
		return $row === null || ($row['pub_updated_at'] ?? null) === null ? new PublicationSettings() : self::publicationFromRow($row);
	}

	/** @return LibreFinanceCooperativeProductionPublicationSettings */
	public function getPublication(int $spaceId): array {
		$row = $this->row($spaceId);
		$configured = $row !== null && ($row['pub_updated_at'] ?? null) !== null;
		return array_merge(['configured' => $configured],
			($configured ? self::publicationFromRow($row) : new PublicationSettings())->toArray(),
			['updatedBy' => $configured ? (string)$row['pub_updated_by'] : null,
				'updatedAt' => $configured ? (int)$row['pub_updated_at'] : null]);
	}

	/**
	 * Replace the publication settings of the workspace (stored with its
	 * production settings, which must be saved first: settings_not_configured).
	 * Government contacts must be active contacts that may receive a bill and
	 * categories active leaf expense categories (checked through FinanceApi).
	 *
	 * @return LibreFinanceCooperativeProductionPublicationSettings
	 */
	public function savePublication(int $spaceId, PublicationSettings $settings, string $uid): array {
		foreach ([$settings->inssContactId, $settings->irpfContactId] as $contactId) {
			if ($contactId !== null) {
				$this->finance->requireActiveContact($spaceId, Application::APP_ID, $contactId, 'bill');
			}
		}
		foreach ([$settings->productionCategoryId, $settings->frraCategoryId, $settings->taxCategoryId] as $categoryId) {
			if ($categoryId !== null) {
				// Bills are classified by an active leaf expense category (category_kind_mismatch,
				// category_not_leaf, category_not_found otherwise).
				$this->finance->requireDocumentCategory($spaceId, Application::APP_ID, $categoryId, 'bill');
			}
		}
		$int = static fn (?int $v): array => [$v, $v === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT];
		$values = [
			'pub_inss_contact_id' => $int($settings->inssContactId),
			'pub_irpf_contact_id' => $int($settings->irpfContactId),
			'pub_production_category_id' => $int($settings->productionCategoryId),
			'pub_frra_category_id' => $int($settings->frraCategoryId),
			'pub_tax_category_id' => $int($settings->taxCategoryId),
			'pub_payment_business_days' => [$settings->paymentBusinessDays, IQueryBuilder::PARAM_INT],
			'pub_frra_payment_month' => [$settings->frraPaymentMonth, IQueryBuilder::PARAM_INT],
			'pub_country' => [$settings->country, IQueryBuilder::PARAM_STR],
			'pub_prefixes' => [json_encode([$settings->productionPrefix, $settings->frraPrefix, $settings->inssPrefix,
				$settings->irpfPrefix], JSON_THROW_ON_ERROR), IQueryBuilder::PARAM_STR],
			'pub_updated_by' => [$uid, IQueryBuilder::PARAM_STR],
			'pub_updated_at' => [$this->time->getTime(), IQueryBuilder::PARAM_INT],
		];
		$update = $this->db->getQueryBuilder();
		$update->update(self::TABLE);
		foreach ($values as $column => [$value, $type]) {
			$update->set($column, $update->createNamedParameter($value, $type));
		}
		$update->where($update->expr()->eq('space_id', $update->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		if ($update->executeStatement() === 0) {
			throw new DomainException('settings_not_configured');
		}
		return $this->getPublication($spaceId);
	}

	/**
	 * The two accounts of the capital retention entry, null until configured.
	 * Stored apart from the production settings (lfcp_retention_settings):
	 * a workspace that only imports historical closings configures them too.
	 *
	 * @return array{debitAccountId: int, creditAccountId: int}|null
	 */
	public function retention(int $spaceId): ?array {
		$row = $this->retentionRow($spaceId);
		if ($row === null) {
			return null;
		}
		return ['debitAccountId' => (int)$row['debit_account_id'], 'creditAccountId' => (int)$row['credit_account_id']];
	}

	/** @return LibreFinanceCooperativeProductionCapitalRetentionSettings */
	public function getRetention(int $spaceId): array {
		$row = $this->retentionRow($spaceId);
		return ['configured' => $row !== null,
			'debitAccountId' => $row === null ? null : (int)$row['debit_account_id'],
			'creditAccountId' => $row === null ? null : (int)$row['credit_account_id'],
			'updatedBy' => $row === null ? null : (string)$row['updated_by'],
			'updatedAt' => $row === null ? null : (int)$row['updated_at']];
	}

	/**
	 * Replace the accounts of the capital retention entry. Independent of the
	 * production settings. Two distinct positive account ids; LibreFinance
	 * checks them when posting (active leaf accounts of the book currency,
	 * never a bank account).
	 *
	 * @return LibreFinanceCooperativeProductionCapitalRetentionSettings
	 */
	public function saveRetention(int $spaceId, int $debitAccountId, int $creditAccountId, string $uid): array {
		if ($debitAccountId < 1 || $creditAccountId < 1 || $debitAccountId === $creditAccountId) {
			throw new DomainException('invalid_retention_accounts');
		}
		$values = [
			'debit_account_id' => $debitAccountId,
			'credit_account_id' => $creditAccountId,
			'updated_by' => $uid,
			'updated_at' => $this->time->getTime(),
		];
		$update = $this->db->getQueryBuilder();
		$update->update(self::RETENTION);
		foreach ($values as $column => $value) {
			$update->set($column, $update->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
		}
		$update->where($update->expr()->eq('space_id', $update->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		// Matched rows (Nextcloud enables MYSQL_ATTR_FOUND_ROWS): 0 means no row yet.
		if ($update->executeStatement() === 0) {
			$insert = $this->db->getQueryBuilder();
			$insert->insert(self::RETENTION)
				->setValue('space_id', $insert->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT));
			foreach ($values as $column => $value) {
				$insert->setValue($column, $insert->createNamedParameter($value,
					is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
			}
			try {
				$insert->executeStatement();
			} catch (DbException $e) {
				if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw new DomainException('concurrent_change', previous: $e);
				}
				throw $e;
			}
		}
		return $this->getRetention($spaceId);
	}

	/** @return array<string, mixed>|null */
	private function retentionRow(int $spaceId): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::RETENTION)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		$row = $q->executeQuery()->fetchAssociative();
		return $row === false ? null : $row;
	}

	/** @param array<string, mixed> $row */
	private static function publicationFromRow(array $row): PublicationSettings {
		$int = static fn (mixed $v): ?int => $v === null ? null : (int)$v;
		$prefixes = json_decode((string)$row['pub_prefixes'], true, 4, JSON_THROW_ON_ERROR);
		return new PublicationSettings(
			$int($row['pub_inss_contact_id']),
			$int($row['pub_irpf_contact_id']),
			$int($row['pub_production_category_id']),
			$int($row['pub_frra_category_id']),
			$int($row['pub_tax_category_id']),
			(int)$row['pub_payment_business_days'],
			(int)$row['pub_frra_payment_month'],
			(string)$row['pub_country'],
			...array_map('strval', $prefixes),
		);
	}

	/** @return array<string, mixed>|null */
	private function row(int $spaceId): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		$row = $q->executeQuery()->fetchAssociative();
		return $row === false ? null : $row;
	}

	/** @param array<string, mixed> $row */
	private static function fromRow(array $row): ModuleSettings {
		return new ModuleSettings(
			(string)$row['reference_percent'],
			(string)$row['cap_multiplier'],
			(int)$row['hours_per_day'],
			(int)$row['frra_divisor'],
			(string)$row['allowance_percent'],
			array_map('intval', json_decode((string)$row['internal_contact_ids'], true, 4, JSON_THROW_ON_ERROR)),
			array_map('intval', json_decode((string)$row['production_category_ids'], true, 4, JSON_THROW_ON_ERROR)),
			$row['payment_day'] === null ? null : (int)$row['payment_day'],
			// Rows saved before 0.7.0 have no model: the revenue distribution.
			($row['production_model'] ?? null) === null || $row['production_model'] === ''
				? ModuleSettings::REVENUE_DISTRIBUTION : (string)$row['production_model'],
		);
	}

	/** @param array<string, mixed> $row */
	private static function rolesFromRow(array $row): CategoryRoles {
		$ids = [];
		foreach (self::ROLE_COLUMNS as $role => $column) {
			$value = $row[$column] ?? null;
			$ids[$role] = $value === null || $value === ''
				? [] : array_map('intval', json_decode((string)$value, true, 4, JSON_THROW_ON_ERROR));
		}
		return new CategoryRoles(...$ids);
	}
}
