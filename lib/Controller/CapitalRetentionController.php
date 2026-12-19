<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Controller;

use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\Production\CapitalRetentionService;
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
 * @psalm-import-type LibreFinanceCooperativeProductionCapitalRetentionSettings from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionCapitalRetention from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionCapitalRetentionList from ResponseDefinitions
 */
final class CapitalRetentionController extends ModuleApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
		private SettingsService $settings,
		private CapitalRetentionService $retentions,
	) {
		parent::__construct($appName, $request, $finance, $session);
	}

	/**
	 * Get the accounts of the capital retention entry; configured false until they are saved
	 *
	 * @param int $spaceId Workspace identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionCapitalRetentionSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Capital retention settings
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/settings/capital-retention')]
	public function showSettings(int $spaceId): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->settings->getRetention($spaceId));
	}

	/**
	 * Replace the accounts of the capital retention entry
	 *
	 * Each member's retained capital is debited to the clearing account and credited to the account of the capital retained to be regularized. LibreFinance checks the accounts when posting: active leaf accounts of the book currency, never a bank account. Independent of the production settings: a workspace that only imports historical closings configures them too.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $debitAccountId LibreFinance account debited, a clearing account (suggested: "Folha importada a regularizar")
	 * @param int $creditAccountId LibreFinance account credited (suggested: "Integralização retida em folha a regularizar"), distinct from the debit account
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionCapitalRetentionSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Capital retention settings saved
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 * 422: Missing, equal or invalid accounts (invalid_retention_accounts)
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/settings/capital-retention')]
	public function updateSettings(int $spaceId, int $debitAccountId = 0, int $creditAccountId = 0): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->settings->saveRetention($spaceId, $debitAccountId,
			$creditAccountId, $uid));
	}

	/**
	 * Record in LibreFinance the capital retained from each member in an approved run
	 *
	 * One journal per member whose retained capital (capitalCents) is positive, dated the last day of the worked competence: debit the clearing account, credit the account of the capital retained to be regularized, both attributed to the member's contact. Calculated and imported runs alike. Changes no production, discount, net, bank balance or imported capital position. Posted all or nothing and idempotently (key lfcp:cap:<runId>:r<revision>). A repeated call returns the retention (200); a call after an interrupted one completes it.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $runId Run identifier
	 * @return JSONResponse<Http::STATUS_OK|Http::STATUS_CREATED, LibreFinanceCooperativeProductionCapitalRetention, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Already recorded; the retention
	 * 201: Journals posted
	 * 401: Authentication required
	 * 403: Manager role required, module or a LibreFinance capability disabled
	 * 404: Workspace, module, run, member or account not found
	 * 409: Run not approved, competence recorded by another run (competence_already_retained), fiscal period closed, idempotency conflict or concurrent change
	 * 422: Accounts not configured (capital_retention_not_configured), no member with retained capital (nothing_to_retain), a bank account (bank_account_not_allowed) or another account refused by LibreFinance, or LibreFinance journal API unavailable (core_journal_api_unavailable)
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/runs/{runId}/capital-retention')]
	public function retain(int $spaceId, int $runId): JSONResponse {
		$created = false;
		$response = $this->gated($spaceId, function (string $uid) use ($spaceId, $runId, &$created): array {
			$result = $this->retentions->retain($spaceId, $runId, $uid);
			$created = $result['created'];
			return $result['retention'];
		});
		if ($created && $response->getStatus() === Http::STATUS_OK) {
			$response->setStatus(Http::STATUS_CREATED);
		}
		return $response;
	}

	/**
	 * Withdraw the capital retention of a run: reverse its journals
	 *
	 * LibreFinance reverses each journal on the current date (the current fiscal period must be open). A later retention of the competence uses the next revision.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $runId Run identifier
	 * @param string $reason Why the retention is withdrawn, 1..255 characters
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionCapitalRetention, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Retention voided
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module, run or active retention not found
	 * 409: Fiscal period closed or concurrent change
	 * 422: Invalid reason or LibreFinance journal API unavailable
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/runs/{runId}/capital-retention/void')]
	public function void(int $spaceId, int $runId, string $reason = ''): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->retentions->void($spaceId, $runId, $reason, $uid));
	}

	/**
	 * List the capital retentions of a run, newest first
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $runId Run identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionCapitalRetentionList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Retentions with their entries per member
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or run not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/runs/{runId}/capital-retention')]
	public function show(int $spaceId, int $runId): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->retentions->list($spaceId, $runId));
	}
}
