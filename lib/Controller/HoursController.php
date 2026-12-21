<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Controller;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\HoursCsvParser;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\HoursImportService;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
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
 * @psalm-import-type LibreFinanceCooperativeProductionHoursImport from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionHoursSummary from ResponseDefinitions
 */
final class HoursController extends ModuleApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
		private HoursService $hours,
		private HoursImportService $imports,
	) {
		parent::__construct($appName, $request, $finance, $session);
	}

	/**
	 * Worked hours of a competence per member and customer, with the contracted hours per customer
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $competence Worked competence YYYY-MM
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionHoursSummary, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Totals per member and per customer, the stored rows per source and the current batch of each source
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 * 422: Invalid competence
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/hours/{competence}')]
	public function show(int $spaceId, string $competence): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->hours->summary($spaceId, $competence));
	}

	/**
	 * Import the worked hours of a competence from CSV, replacing the competence's CSV rows
	 *
	 * The CSV comes as the `csv` text (JSON body) or as a multipart `file`. Header columns, one of each pair: member_id or member_tax_id; customer_contact_id or customer_ref (mapped external customer of source csv); date (YYYY-MM-DD) or competence (YYYY-MM); seconds or duration (h:mm or h:mm:ss). Delimiter comma, semicolon or tab. Any invalid row refuses the whole file.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $competence Worked competence YYYY-MM; every row must fall in it
	 * @param ?string $csv CSV text, at most 5 MiB and 50000 rows; omit to send a multipart file
	 * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCooperativeProductionHoursImport, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceCooperativeProductionError, array{}>|JSONResponse<Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionImportError, array{}>
	 *
	 * 201: Hours stored; earlier CSV rows of the competence replaced
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 * 409: Competence closed or concurrent import
	 * 422: Invalid competence or file; errors lists each rejected row (header = row 1) with its column and code
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/hours/{competence}/csv')]
	public function importCsv(int $spaceId, string $competence, ?string $csv = null): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->imports->importCsv($spaceId, $competence,
			$csv ?? $this->uploadedCsv(), $uid), 201);
	}

	/**
	 * Import the worked hours of a competence from Kimai, replacing the competence's Kimai rows
	 *
	 * Reads through the kimai hours source of the Kimai connector app: every finished timesheet that begins in the competence, Kimai users matched to members and Kimai customers to contacts by that app; any unlinked user or unmapped customer refuses the import. Which entries count and the derived contracts follow the workspace's time tracker rules (those of the LibreCode app when installed: entries of external customers count only on projects with a time budget that are active in the month, the others are counted as skipped; internal customers count every project); without them every entry counts.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $competence Worked competence YYYY-MM
	 * @param bool $contracted Also derive the contracted hours of the imported external customers by the time tracker rules (a manual contract of the same customer takes precedence)
	 * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCooperativeProductionHoursImport, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_BAD_GATEWAY, LibreFinanceCooperativeProductionError, array{}>|JSONResponse<Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionImportError, array{}>
	 *
	 * 201: Hours stored; earlier Kimai rows of the competence replaced
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 * 409: Competence closed or concurrent import
	 * 422: Invalid competence, the Kimai connector app not installed (hours_source_unavailable), Kimai not configured, or rejected timesheets (row = Kimai timesheet ID, reference = Kimai user or customer ID)
	 * 502: Kimai unreachable, refused the token or answered an invalid response
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/hours/{competence}/kimai')]
	public function importKimai(int $spaceId, string $competence, bool $contracted = true): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->imports->importKimai($spaceId, $competence,
			$contracted, $uid), 201);
	}

	/**
	 * Replace the manually contracted hours per customer of a competence
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $competence Worked competence YYYY-MM
	 * @param list<array{contactId: int, seconds: int}> $contracts Contracted seconds per active customer contact (1..360000000, that is up to 100000 hours: a contract covers every member working for the customer), at most 500; an empty list removes the manual contracts. A Kimai-derived contract of the same customer is kept, shadowed by the manual one, and applies again once the manual one is removed
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionHoursSummary, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Contracts saved; the competence summary
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or contact not found
	 * 409: Competence closed or concurrent change
	 * 422: Invalid competence or contract
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/hours/{competence}/contracted')]
	public function saveContracted(int $spaceId, string $competence, array $contracts = []): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->hours->saveContracted($spaceId, $competence,
			array_values($contracts), $uid));
	}

	private function uploadedCsv(): string {
		$file = $this->request->getUploadedFile('file');
		if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
			|| !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
			throw new DomainException('csv_required');
		}
		if ((int)($file['size'] ?? 0) > HoursCsvParser::MAX_BYTES) {
			throw new DomainException('file_too_large');
		}
		$csv = file_get_contents($file['tmp_name'], false, null, 0, HoursCsvParser::MAX_BYTES + 1);
		if ($csv === false) {
			throw new DomainException('csv_required');
		}
		return $csv;
	}
}
