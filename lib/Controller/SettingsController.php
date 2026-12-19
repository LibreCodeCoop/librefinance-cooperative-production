<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Controller;

use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\CategoryRoles;
use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\ModuleSettings;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * @psalm-import-type LibreFinanceCooperativeProductionError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionSettings from ResponseDefinitions
 */
final class SettingsController extends ModuleApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
		private SettingsService $settings,
	) {
		parent::__construct($appName, $request, $finance, $session);
	}

	/**
	 * Get the cooperative production settings of a workspace; defaults when none are stored
	 *
	 * @param int $spaceId Workspace identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Settings, with configured false when the defaults apply
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/settings')]
	public function show(int $spaceId): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->settings->get($spaceId));
	}

	/**
	 * Replace the cooperative production settings of a workspace; omitted fields take their defaults
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $referencePercent Reference percent P of the administrative fee, decimal 0..100 (default 25), stored canonical (no leading or trailing zeros)
	 * @param string $capMultiplier Fee cap multiplier, decimal 1..100 (default 2), stored canonical
	 * @param int $hoursPerDay Working hours per business day, 1..24 (default 8)
	 * @param int $frraDivisor FRRA divisor, 1..120 (default 12)
	 * @param string $allowancePercent Allowance percent of the base, decimal 0..100 (default 20), stored canonical
	 * @param list<int> $internalContactIds Active LibreFinance contacts that represent the cooperative itself, at most 50
	 * @param list<int> $productionCategoryIds Active leaf income categories of the workspace (those that classify sales invoices) that make up the production, at most 50
	 * @param ?int $paymentDay Day of month of the member payment, 1..31, or null
	 * @param list<int> $customerCostCategoryIds Expense categories (roots of subtrees, parents and inactive ones accepted) of the costs billed to a customer, at most 50
	 * @param list<int> $internalExpenseCategoryIds Expense categories (roots of subtrees) of the cooperative's internal expenses, at most 50
	 * @param list<int> $surplusCategoryIds Income categories (roots of subtrees) of the invoices that distribute surplus to the internal members, at most 50
	 * @param list<int> $capitalCategoryIds Income categories (roots of subtrees) of capital contributions, never distributed, at most 50
	 * @param list<int> $liquidDiscountCategoryIds Expense categories (roots of subtrees) of the bills deducted from the net of the member that is their contact (desconto líquido), at most 50
	 * @param list<int> $memberAdvanceCategoryIds Expense categories (roots of subtrees) of the advances paid to members (adiantamento), deducted from the net, at most 50
	 * @param 'revenue_distribution'|'valued_entries' $productionModel How the members' production is obtained: revenue_distribution (default; the next month's receipts distributed by worked hours) or valued_entries (the valued production entries posted for the month, see docs/PRODUCTION-ENTRIES.md)
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Settings saved
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module, internal contact or production category not found
	 * 409: Concurrent first save
	 * 422: Invalid setting, a production category that is not a leaf income category, overlapping category roles, or (with two or more roles) the core read API unavailable (core_read_api_unavailable)
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/settings')]
	public function update(int $spaceId, string $referencePercent = '25', string $capMultiplier = '2',
		int $hoursPerDay = 8, int $frraDivisor = 12, string $allowancePercent = '20',
		array $internalContactIds = [], array $productionCategoryIds = [], ?int $paymentDay = null,
		array $customerCostCategoryIds = [], array $internalExpenseCategoryIds = [], array $surplusCategoryIds = [],
		array $capitalCategoryIds = [], string $productionModel = ModuleSettings::REVENUE_DISTRIBUTION,
		array $liquidDiscountCategoryIds = [], array $memberAdvanceCategoryIds = []): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->settings->save($spaceId, new ModuleSettings(
			$referencePercent, $capMultiplier, $hoursPerDay, $frraDivisor, $allowancePercent,
			$internalContactIds, $productionCategoryIds, $paymentDay, $productionModel,
		), $uid, new CategoryRoles($customerCostCategoryIds, $internalExpenseCategoryIds, $surplusCategoryIds,
			$capitalCategoryIds, $liquidDiscountCategoryIds, $memberAdvanceCategoryIds)));
	}
}
