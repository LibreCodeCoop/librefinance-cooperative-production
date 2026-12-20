<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Controller;

use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use DomainException;
use OCA\LibreFinanceCooperativeProduction\Service\Production\OverrideService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProviderRegistry;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * @psalm-import-type LibreFinanceCooperativeProductionError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionOverride from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionOverrideList from ResponseDefinitions
 */
final class OverrideController extends ModuleApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
		private OverrideService $overrides,
		private ProviderRegistry $providers,
	) {
		parent::__construct($appName, $request, $finance, $session);
	}

	/**
	 * List the production overrides of LibreFinance entries
	 *
	 * @param int $spaceId Workspace identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionOverrideList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Overrides ordered by id
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/overrides')]
	public function index(int $spaceId): JSONResponse {
		return $this->gated($spaceId, fn (): array => ['overrides' => $this->overrides->list($spaceId)]);
	}

	/**
	 * Create or replace the production override of a LibreFinance cash event or document
	 *
	 * Holds the legacy entry adjustments; an override takes precedence, field by field, over the same adjustment kept in a core custom field (a payment takes its document's custom fields too), except that distinct never replaces a custom field ignore. A cash event (payment or standalone journal) counts in the month of its booking date, a document without payment in its due month, unless the override or a custom field sets the financial competence (at most 3 months away from that date; a custom field competence further away blocks until an override sets it). A payment without a competence of its own (override or journal custom field) counts in its document's competence (the document's override, else its custom field), so a document competence also moves its payments; one more than 3 months from a payment's booking date blocks the runs that read the payment. The discount and customer of a document's money are the document's: on a document payment only the competence and the treatment apply. An entry an approved run read cannot be overridden any more, and a competence cannot be set, changed or cleared when the old, the new or the entry's own month is the revenue month of an approved run; an override that only says distinct is always allowed.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $entityKind event (a cash event key from FinanceApi::cashEvents) or document (a LibreFinance invoice or bill id)
	 * @param string $entityKey alloc:<id>, hist:<id> or journal:<id> for an event; the document id for a document
	 * @param ?string $competence Financial competence YYYY-MM (transaction_of_month)
	 * @param ?string $discountPercent Fixed administrative discount percent, decimal above 0 up to 100 (discount_percentage)
	 * @param ?string $treatment include_pending (customer invoice counted even if unpaid; documents only), ignore (never counted) or distinct (a possible duplicate cash pairing of the entry is distinct money: the pairing is acknowledged, counting unchanged)
	 * @param ?int $customerContactId Contract customer of the entry (customer reference of a standalone journal or a bill), a contact of the workspace (inactive and historical contacts accepted)
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionOverride, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Override saved
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or customer contact not found
	 * 409: Concurrent change, an approved run read the entry or has the old, new or natural month as revenue month (competence_closed), or the LibreCode app owns the overrides (librecode_managed_by_app)
	 * 422: Invalid kind, key, competence, discount, treatment or an empty override
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/overrides')]
	public function save(int $spaceId, string $entityKind, string $entityKey, ?string $competence = null,
		?string $discountPercent = null, ?string $treatment = null, ?int $customerContactId = null): JSONResponse {
		return $this->gated($spaceId, function (string $uid) use ($spaceId, $entityKind, $entityKey, $competence,
			$discountPercent, $treatment, $customerContactId): array {
			$this->requireOwn();
			return $this->overrides->save($spaceId, $entityKind, $entityKey, $competence, $discountPercent, $treatment,
				$customerContactId, $uid);
		});
	}

	/**
	 * Remove a production override
	 *
	 * Refused like a save (competence_closed) when an approved run read the entry or its competence leaves or returns to an approved revenue month; an override that only says distinct can always be removed.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $overrideId Override identifier
	 * @return JSONResponse<Http::STATUS_OK, array{deleted: bool}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Override removed
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or override not found
	 * 409: An approved run read the entry or closes its month (competence_closed), concurrent change, or the LibreCode app owns the overrides (librecode_managed_by_app)
	 * 422: The core read API for modules is unavailable (core_read_api_unavailable)
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/overrides/{overrideId}')]
	public function delete(int $spaceId, int $overrideId): JSONResponse {
		return $this->gated($spaceId, function () use ($spaceId, $overrideId): array {
			$this->requireOwn();
			$this->overrides->delete($spaceId, $overrideId);
			return ['deleted' => true];
		});
	}

	/** @throws DomainException librecode_managed_by_app when the LibreCode app owns the overrides */
	private function requireOwn(): void {
		if ($this->providers->revenueFromApp()) {
			throw new DomainException('librecode_managed_by_app');
		}
	}
}
