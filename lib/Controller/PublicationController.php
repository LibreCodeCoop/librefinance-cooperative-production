<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Controller;

use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Domain\Publication\PublicationSettings;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\Production\PublicationService;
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
 * @psalm-import-type LibreFinanceCooperativeProductionPublicationSettings from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionPublication from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionPublicationList from ResponseDefinitions
 */
final class PublicationController extends ModuleApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
		private SettingsService $settings,
		private PublicationService $publications,
	) {
		parent::__construct($appName, $request, $finance, $session);
	}

	/**
	 * Get how approved runs are published as LibreFinance bills; defaults when none are stored
	 *
	 * @param int $spaceId Workspace identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionPublicationSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Publication settings, with configured false when the defaults apply
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/settings/publication')]
	public function showSettings(int $spaceId): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->settings->getPublication($spaceId));
	}

	/**
	 * Replace the publication settings of a workspace; omitted fields take their defaults
	 *
	 * The production settings must be saved first.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param ?int $inssContactId Active contact (the tax authority) that receives the INSS withheld from members
	 * @param ?int $irpfContactId Active contact (the tax authority) that receives the IRPF withheld from members
	 * @param ?int $productionCategoryId Active leaf expense category of the members' production bills (PDC)
	 * @param ?int $frraCategoryId Active leaf expense category of the FRRA bills
	 * @param ?int $taxCategoryId Active leaf expense category of the INSS and IRPF bills
	 * @param int $paymentBusinessDays Business days (Monday to Friday except the Brazilian national holidays) after the first day of the payment month on which members are paid when no payment day is set, 0..22 (default 5)
	 * @param int $frraPaymentMonth Month in which the FRRA is paid, 1..12 (default 12)
	 * @param string $country ISO 3166-1 alpha-2 country of the bills (default BR)
	 * @param string $productionPrefix Number prefix of the production bills (default PDC_)
	 * @param string $frraPrefix Number prefix of the FRRA bills (default FRRA_)
	 * @param string $inssPrefix Number prefix of the INSS bills (default INSS_)
	 * @param string $irpfPrefix Number prefix of the IRPF bills (default IRRF_)
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionPublicationSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Publication settings saved
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module, contact or category not found
	 * 422: Invalid setting, a category that is not an active leaf expense category, or production settings not saved yet (settings_not_configured)
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/settings/publication')]
	public function updateSettings(int $spaceId, ?int $inssContactId = null, ?int $irpfContactId = null,
		?int $productionCategoryId = null, ?int $frraCategoryId = null, ?int $taxCategoryId = null,
		int $paymentBusinessDays = 5, int $frraPaymentMonth = 12, string $country = 'BR',
		string $productionPrefix = 'PDC_', string $frraPrefix = 'FRRA_', string $inssPrefix = 'INSS_',
		string $irpfPrefix = 'IRRF_'): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->settings->savePublication($spaceId,
			new PublicationSettings($inssContactId, $irpfContactId, $productionCategoryId, $frraCategoryId, $taxCategoryId,
				$paymentBusinessDays, $frraPaymentMonth, $country, $productionPrefix, $frraPrefix, $inssPrefix, $irpfPrefix),
			$uid));
	}

	/**
	 * Publish an approved run as LibreFinance bills
	 *
	 * One production bill per member (gross production with the INSS and IRPF withheld recorded, allowance and discounts; total = net), one FRRA bill per member with a reserve and one bill per withheld tax to its government contact, created all or nothing and idempotently (key lfcp:run:<runId>:r<revision>). A repeated call returns the publication (200); a call after an interrupted one completes it.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $runId Run identifier
	 * @return JSONResponse<Http::STATUS_OK|Http::STATUS_CREATED, LibreFinanceCooperativeProductionPublication, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Already published; the publication
	 * 201: Bills created
	 * 401: Authentication required
	 * 403: Manager role required, module or a LibreFinance capability disabled
	 * 404: Workspace, module, run, contact or category not found
	 * 409: Run not approved or imported, competence published by another run, natural persons paid in another tax year (tax_year_boundary), a run whose FRRA settlement does not match the FRRA payment month (frra_annual_settlement: calculate again), an FRRA settlement month whose earlier months are not all published with their FRRA bills (frra_source_not_published), bill number already used, fiscal period closed, idempotency conflict or concurrent change
	 * 422: Publication not configured, a member without a positive net, LibreFinance bill API unavailable (core_bill_api_unavailable) or a bill refused by LibreFinance
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/runs/{runId}/publish')]
	public function publish(int $spaceId, int $runId): JSONResponse {
		$created = false;
		$response = $this->gated($spaceId, function (string $uid) use ($spaceId, $runId, &$created): array {
			$result = $this->publications->publish($spaceId, $runId, $uid);
			$created = $result['created'];
			return $result['publication'];
		});
		if ($created && $response->getStatus() === Http::STATUS_OK) {
			$response->setStatus(Http::STATUS_CREATED);
		}
		return $response;
	}

	/**
	 * Withdraw the publication of a run: cancel its unpaid bills
	 *
	 * Refused by LibreFinance, and nothing changes, while any bill is paid, allocated or settled. The numbers of the cancelled bills stay reserved: a later publication of the competence uses the next revision, whose numbers end in -R<n>.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $runId Run identifier
	 * @param string $reason Why the bills are cancelled, 1..255 characters
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionPublication, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Publication voided
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module, run or active publication not found
	 * 409: A bill is paid, allocated or settled (invoice_not_cancellable, invoice_has_dependents), FRRA bills counted as paid by a published FRRA settlement month (frra_year_settled) or concurrent change
	 * 422: Invalid reason or LibreFinance bill API unavailable
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/runs/{runId}/unpublish')]
	public function unpublish(int $spaceId, int $runId, string $reason = ''): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->publications->unpublish($spaceId, $runId, $reason, $uid));
	}

	/**
	 * List the publications of a run, newest first
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $runId Run identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionPublicationList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Publications with their planned and created bills
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or run not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/runs/{runId}/publication')]
	public function show(int $spaceId, int $runId): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->publications->list($spaceId, $runId));
	}
}
