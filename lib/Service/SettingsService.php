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
use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\ModuleSettings;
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
 */
final class SettingsService {
	private const TABLE = 'lfcp_settings';

	public function __construct(
		private IDBConnection $db,
		private FinanceApi $finance,
		private ITimeFactory $time,
	) {
	}

	/** @return LibreFinanceCooperativeProductionSettings */
	public function get(int $spaceId): array {
		$row = $this->row($spaceId);
		if ($row === null) {
			return array_merge(['configured' => false], (new ModuleSettings())->toArray(),
				['updatedBy' => null, 'updatedAt' => null]);
		}
		return array_merge(['configured' => true], self::fromRow($row)->toArray(),
			['updatedBy' => (string)$row['updated_by'], 'updatedAt' => (int)$row['updated_at']]);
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
	public function save(int $spaceId, ModuleSettings $settings, string $uid): array {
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
		$values = [
			'reference_percent' => [$settings->referencePercent, IQueryBuilder::PARAM_STR],
			'cap_multiplier' => [$settings->capMultiplier, IQueryBuilder::PARAM_STR],
			'hours_per_day' => [$settings->hoursPerDay, IQueryBuilder::PARAM_INT],
			'frra_divisor' => [$settings->frraDivisor, IQueryBuilder::PARAM_INT],
			'allowance_percent' => [$settings->allowancePercent, IQueryBuilder::PARAM_STR],
			'internal_contact_ids' => [json_encode($settings->internalContactIds, JSON_THROW_ON_ERROR), IQueryBuilder::PARAM_STR],
			'production_category_ids' => [json_encode($settings->productionCategoryIds, JSON_THROW_ON_ERROR), IQueryBuilder::PARAM_STR],
			'payment_day' => [$settings->paymentDay, $settings->paymentDay === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT],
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
		);
	}
}
