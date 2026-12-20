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
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProviderRegistry;
use OCA\LibreFinanceCooperativeProduction\Service\SectorContactService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * @psalm-import-type LibreFinanceCooperativeProductionError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionSectorContactList from ResponseDefinitions
 */
final class SectorContactController extends ModuleApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
		private SectorContactService $sectors,
		private ProviderRegistry $providers,
	) {
		parent::__construct($appName, $request, $finance, $session);
	}

	/**
	 * List the sector contacts: the LibreFinance contact of each legacy customer `<tax id>|<sector>`
	 *
	 * @param int $spaceId Workspace identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionSectorContactList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Sector contacts ordered by tax id and sector
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/settings/sector-contacts')]
	public function index(int $spaceId): JSONResponse {
		return $this->gated($spaceId, fn (): array => ['sectorContacts' => $this->sectors->list($spaceId)]);
	}

	/**
	 * Replace the sector contacts of a workspace
	 *
	 * An entry whose LibreFinance custom fields carry customer_cnpj and sector (the legacy customer `<tax id>|<sector>`, for example one department of a public body) takes the contact mapped here as its customer (calculation memory source sector_mapping); without a mapping it blocks the run (customer_sector_unresolved). An explicit override still wins. The mappings the entries of a run name are part of its input hash: a change makes the approval of a calculated run inputs_changed and never changes approved runs. Rows that do not change keep who saved them and when.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param ?list<array{taxId: string, sector: string, contactId: int}> $sectorContacts Required: the whole list, at most 1000 rows: tax id (punctuation and spaces ignored, stored upper case, 1..40 digits or letters), sector (trimmed, stored in lower case, 1..120 characters), LibreFinance contact of the workspace (archived contacts accepted); each (tax id, sector) once. An empty list removes every mapping
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionSectorContactList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Sector contacts saved
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or contact not found
	 * 409: Concurrent change, or the LibreCode app owns the sector contacts (librecode_managed_by_app)
	 * 422: Missing or invalid list (invalid_sector_contacts), more than 1000 rows (too_many_sector_contacts), invalid tax id (invalid_tax_id) or sector (invalid_sector), or a (tax id, sector) pair repeated (duplicate_sector_contact)
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/settings/sector-contacts')]
	public function replace(int $spaceId, ?array $sectorContacts = null): JSONResponse {
		return $this->gated($spaceId, function (string $uid) use ($spaceId, $sectorContacts): array {
			$this->requireOwn();
			return ['sectorContacts' => $this->sectors->replace($spaceId, $sectorContacts, $uid)];
		});
	}

	/**
	 * Remove the sector contact of one tax id and sector
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $taxId Tax id, punctuation and case ignored
	 * @param string $sector Sector, surrounding spaces and case ignored
	 * @return JSONResponse<Http::STATUS_OK, array{deleted: bool}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Sector contact removed
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or mapping not found
	 * 409: The LibreCode app owns the sector contacts (librecode_managed_by_app)
	 * 422: Invalid tax id or sector
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/settings/sector-contacts')]
	public function delete(int $spaceId, string $taxId = '', string $sector = ''): JSONResponse {
		return $this->gated($spaceId, function () use ($spaceId, $taxId, $sector): array {
			$this->requireOwn();
			$this->sectors->delete($spaceId, $taxId, $sector);
			return ['deleted' => true];
		});
	}

	/** @throws DomainException librecode_managed_by_app when the LibreCode app owns the sector contacts */
	private function requireOwn(): void {
		if ($this->providers->revenueFromApp()) {
			throw new DomainException('librecode_managed_by_app');
		}
	}
}
