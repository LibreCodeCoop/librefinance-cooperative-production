<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Controller;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\CustomerMappingService;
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
 * @psalm-import-type LibreFinanceCooperativeProductionCustomerMapping from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionCustomerMappingList from ResponseDefinitions
 */
final class CustomerMappingController extends ModuleApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
		private CustomerMappingService $mappings,
		private ProviderRegistry $providers,
	) {
		parent::__construct($appName, $request, $finance, $session);
	}

	/**
	 * List the mappings of external customers to LibreFinance contacts
	 *
	 * @param int $spaceId Workspace identifier
	 * @param ?string $source Only the mappings of this source: csv or kimai
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionCustomerMappingList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Mappings ordered by source and external ID
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 * 422: Invalid source
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/customer-mappings')]
	public function index(int $spaceId, ?string $source = null): JSONResponse {
		return $this->gated($spaceId, fn (): array => ['mappings' => $this->mappings->list($spaceId, $source)]);
	}

	/**
	 * Map an external customer to an active LibreFinance contact, replacing its previous mapping
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $source csv (the CSV customer_ref) or kimai (the numeric Kimai customer ID)
	 * @param string $externalId External customer reference, at most 64 characters
	 * @param int $contactId Active LibreFinance contact of the workspace
	 * @param ?string $externalName Optional label of the external customer, at most 255 characters
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionCustomerMapping, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Mapping saved
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or contact not found
	 * 409: Concurrent first save, or a kimai mapping while the Kimai connector app manages them
	 * 422: Invalid source, external ID or name
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/customer-mappings')]
	public function save(int $spaceId, string $source, string $externalId, int $contactId,
		?string $externalName = null): JSONResponse {
		return $this->gated($spaceId, function (string $uid) use ($spaceId, $source, $externalId, $contactId,
			$externalName): array {
			$this->requireOwnKimai($source);
			return $this->mappings->save($spaceId, $source, $externalId, $contactId, $externalName, $uid);
		});
	}

	/**
	 * Remove a customer mapping
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $mappingId Mapping identifier
	 * @return JSONResponse<Http::STATUS_OK, array{deleted: bool}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Mapping removed; stored hours keep their contact
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or mapping not found
	 * 409: A kimai mapping while the Kimai connector app manages them
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/customer-mappings/{mappingId}')]
	public function delete(int $spaceId, int $mappingId): JSONResponse {
		return $this->gated($spaceId, function () use ($spaceId, $mappingId): array {
			foreach ($this->mappings->list($spaceId, null) as $m) {
				if ($m['id'] === $mappingId) {
					$this->requireOwnKimai($m['source']);
				}
			}
			$this->mappings->delete($spaceId, $mappingId);
			return ['deleted' => true];
		});
	}

	/** @throws DomainException kimai_managed_by_connector for a kimai mapping while the Kimai connector app owns them */
	private function requireOwnKimai(string $source): void {
		if ($source === 'kimai' && $this->providers->kimaiFromConnector()) {
			throw new DomainException('kimai_managed_by_connector');
		}
	}
}
