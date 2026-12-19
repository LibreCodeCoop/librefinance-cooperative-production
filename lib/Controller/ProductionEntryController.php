<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Controller;

use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProductionEntryService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * @psalm-import-type LibreFinanceCooperativeProductionError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionImportError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionEntryPost from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionEntryList from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionEntryDelete from ResponseDefinitions
 */
final class ProductionEntryController extends ModuleApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
		private ProductionEntryService $entries,
	) {
		parent::__construct($appName, $request, $finance, $session);
	}

	/**
	 * Post valued production entries of a worked competence
	 *
	 * For workspaces whose production model is valued_entries: a source app posts the valued result of the month (for example validated shifts priced by a contract table). All or nothing; idempotent per (source, externalKey): an identical entry is left as it is, a new one is added; a different content for a stored key is refused (409 entry_conflict) unless replace is true, which replaces every entry of the competence and source by this list. Refused once a run of the competence is approved (competence_closed), except an identical replay, which changes nothing. See docs/PRODUCTION-ENTRIES.md.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $competence Worked competence YYYY-MM
	 * @param string $source Source app, lowercase letters, digits, '.', '_' or '-', 1..32 characters
	 * @param list<array{externalKey: string, memberId: int, contactId: int, contractRef?: string, units: string, unitsKind: 'hours'|'shifts'|'units', amountCents: int, evidenceRef?: string}> $entries 1..20000 entries: externalKey (1..128 printable ASCII, unique per source), member, LibreFinance contact of the client, optional contract reference (≤ 80 characters), units (decimal string), units kind, amount in cents (≥ 0), optional evidence reference (≤ 120 characters, no personal data)
	 * @param bool $replace Replace every entry of the competence and source by this list
	 * @return JSONResponse<Http::STATUS_OK|Http::STATUS_CREATED, LibreFinanceCooperativeProductionEntryPost, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_REQUEST_ENTITY_TOO_LARGE, LibreFinanceCooperativeProductionError, array{}>|JSONResponse<Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionImportError, array{}>
	 *
	 * 200: Nothing changed (identical replay)
	 * 201: Entries stored
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 * 409: Competence closed, concurrent change, or entries conflicting with stored ones (entry_conflict; errors lists each entry with code entry_conflict or entry_in_other_competence)
	 * 413: Entries above 5 MiB of JSON (payload_too_large)
	 * 422: Invalid competence, source or entries (invalid_import with errors per entry: row = position from 1, column = field), unknown member or contact, or production model not valued_entries (valued_entries_disabled)
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/competences/{competence}/production-entries')]
	public function create(int $spaceId, string $competence, string $source = '', array $entries = [],
		bool $replace = false): JSONResponse {
		$changed = false;
		$response = $this->gated($spaceId, function (string $uid) use ($spaceId, $competence, $source, $entries, $replace,
			&$changed): array {
			$result = $this->entries->post($spaceId, $competence, $source, $entries, $replace, $uid);
			$changed = $result['changed'];
			return $result['result'];
		});
		if ($changed && $response->getStatus() === Http::STATUS_OK) {
			$response->setStatus(Http::STATUS_CREATED);
		}
		return $response;
	}

	/**
	 * List the valued production entries of a worked competence, with totals per member and per source
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $competence Worked competence YYYY-MM
	 * @param ?string $source Only the entries of this source
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionEntryList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Entries ordered by source and external key, totals per member and source, and whether the competence is closed
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 * 422: Invalid competence
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/competences/{competence}/production-entries')]
	public function index(int $spaceId, string $competence, ?string $source = null): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->entries->list($spaceId, $competence,
			$source === '' ? null : $source));
	}

	/**
	 * Remove every valued production entry of a source in an open competence
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $competence Worked competence YYYY-MM
	 * @param string $source Source whose entries are removed
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionEntryDelete, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Entries removed (removed may be 0)
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 * 409: Competence closed or concurrent change
	 * 422: Invalid competence or source
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/competences/{competence}/production-entries')]
	public function destroy(int $spaceId, string $competence, string $source = ''): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->entries->delete($spaceId, $competence, $source, $uid));
	}
}
