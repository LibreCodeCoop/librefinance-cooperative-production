<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Controller;

use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\Production\MembersWithoutDestination;
use OCA\LibreFinanceCooperativeProduction\Service\Production\PaymentBatchService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * @psalm-import-type LibreFinanceCooperativeProductionError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionMembersWithoutDestinationError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionPaymentBatchPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionPaymentBatchResult from ResponseDefinitions
 */
final class PaymentBatchController extends ModuleApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
		private PaymentBatchService $batches,
	) {
		parent::__construct($appName, $request, $finance, $session);
	}

	/**
	 * Preview the payment batch of a published run: each member's production bill, its open amount and payment destination
	 *
	 * Destinations are masked. Read-only.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $runId Run identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionPaymentBatchPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Members, open amounts, destinations and the batch already created for the run, if any
	 * 401: Authentication required
	 * 403: Manager role required, module or a LibreFinance capability disabled
	 * 404: Workspace, module or run not found
	 * 409: Run not approved, imported or not published (run_not_published)
	 * 422: LibreFinance refused a read, or its payment batch API is unavailable (core_payment_api_unavailable)
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/runs/{runId}/payment-batch/preview')]
	public function preview(int $spaceId, int $runId): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->batches->preview($spaceId, $runId));
	}

	/**
	 * Create a draft LibreFinance payment batch that pays each member's open production bill of a published run
	 *
	 * One item per member at the bill's open amount, to the member's preferred payment destination. Nothing is sent: the batch is a draft that a person submits in LibreFinance (Finanças > Pagamentos), where the workspace's approval rule applies. A second call returns the batch already created for the run (200) unless again is true.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $runId Run identifier
	 * @param int $connectionId Bank connection that pays (must support outbound payments)
	 * @param int $counterAccountId Expense or liability account the settlement of each bill debits
	 * @param int $scheduledAt When to pay, Unix time in seconds
	 * @param string $description Batch description (default: the competence)
	 * @param bool $bankScheduling Let the bank schedule the payments by date when it can
	 * @param bool $excludeWithoutDestination Leave out the members without a payment destination instead of refusing
	 * @param bool $again Create a new batch even when one was created for the run (after cancelling it in LibreFinance)
	 * @return JSONResponse<Http::STATUS_OK|Http::STATUS_CREATED, LibreFinanceCooperativeProductionPaymentBatchResult, array{}>|JSONResponse<Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionMembersWithoutDestinationError, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: A batch was already created for the run
	 * 201: Draft batch created
	 * 401: Authentication required
	 * 403: Manager role required, module or a LibreFinance capability disabled, or the caller may not read payment destinations (payees_read_required)
	 * 404: Workspace, module, run, bank connection, bill or account not found
	 * 409: Run not approved, imported or not published, a bill already in another live batch (payable_in_other_batch) or no longer open, or a request in progress (payment_batch_in_progress)
	 * 422: Members without a payment destination (members_without_destination, listed), nothing to pay, LibreFinance's payment batch API unavailable (core_payment_api_unavailable), or a batch refused by LibreFinance
	 * 503: The bank's payment provider is unavailable
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/runs/{runId}/payment-batch')]
	public function create(int $spaceId, int $runId, int $connectionId, int $counterAccountId, int $scheduledAt,
		string $description = '', bool $bankScheduling = false, bool $excludeWithoutDestination = false,
		bool $again = false): JSONResponse {
		$created = false;
		$without = null;
		$response = $this->gated($spaceId, function (string $uid) use ($spaceId, $runId, $connectionId, $counterAccountId,
			$scheduledAt, $description, $bankScheduling, $excludeWithoutDestination, $again, &$created, &$without): array {
			try {
				$result = $this->batches->create($spaceId, $runId, $connectionId, $counterAccountId, $scheduledAt,
					$description, $bankScheduling, $excludeWithoutDestination, $again, $uid);
			} catch (MembersWithoutDestination $e) {
				$without = $e->members;
				throw $e;
			}
			$created = $result['created'];
			return $result;
		});
		if ($without !== null) {
			return new JSONResponse(['error' => MembersWithoutDestination::CODE, 'members' => $without],
				Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		if ($created && $response->getStatus() === Http::STATUS_OK) {
			$response->setStatus(Http::STATUS_CREATED);
		}
		return $response;
	}
}
