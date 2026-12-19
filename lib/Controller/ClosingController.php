<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Controller;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\HistoricalClosingParser;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\Production\HistoricalClosingService;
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
 * @psalm-import-type LibreFinanceCooperativeProductionClosingImport from ResponseDefinitions
 */
final class ClosingController extends ModuleApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
		private HistoricalClosingService $closings,
	) {
		parent::__construct($appName, $request, $finance, $session);
	}

	/**
	 * Import competences already closed in another system as read-only approved runs
	 *
	 * Format in docs/HISTORICAL-CLOSINGS.md: JSON closings, or a CSV (text or multipart file) with the columns Competência (or the competence parameter), Cooperado (member id or CPF/CNPJ), Horas, Produção, Líquido and optionally Plantões, Descontos, Repasse, INSS, IRPF. Idempotent by competence, source and external key: the same content again is a replay (200, with the run's current status), different content a conflict. With replace true, a closing whose competence is closed by an imported closing (any key) replaces it: the new run is approved, the old one superseded (replacedRunId); only while the old closing has no active capital retention and no active publication. Any error refuses the whole request.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $source Identifier of the other system, 1-32 of a-z 0-9 . _ - (e.g. coop-na-mao)
	 * @param ?list<array<string, mixed>> $closings JSON closings: competence, externalKey (default the competence), members (memberId or taxId, hours, shifts, production, discounts, net, transfer, inss, irpf, capital (the part of the discounts retained as capital, cota parte); numbers or strings, never booleans), optional totals and optional appropriations (documentId or eventKey with integer cents already distributed)
	 * @param ?string $csv CSV text instead of closings; omit both to send a multipart file
	 * @param ?string $competence Competence YYYY-MM of every CSV row when the CSV has no competence column
	 * @param ?string $externalKey External key of every CSV competence (default the competence)
	 * @param bool $replace Replace the imported closing of each competence whose content differs (the old run becomes superseded)
	 * @return JSONResponse<Http::STATUS_OK|Http::STATUS_CREATED, LibreFinanceCooperativeProductionClosingImport, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceCooperativeProductionError, array{}>|JSONResponse<Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionImportError, array{}>
	 *
	 * 200: Every closing was already imported with the same content
	 * 201: Closings imported (replays listed with replayed true)
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 * 409: Same key with different content without replace (import_conflict), competence already approved without replace (competence_already_approved), replace of a calculated run (closing_not_imported), of a closing with an active capital retention (closing_has_retention) or publication (closing_published), with other appropriations than the replaced closing (closing_appropriations_changed), or concurrent import
	 * 422: Invalid source or file; errors lists each rejected row with its column, code and competence
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/closings/import')]
	public function import(int $spaceId, string $source, ?array $closings = null, ?string $csv = null,
		?string $competence = null, ?string $externalKey = null, bool $replace = false): JSONResponse {
		$created = false;
		$response = $this->gated($spaceId, function (string $uid) use ($spaceId, $source, $closings, $csv, $competence,
			$externalKey, $replace, &$created): array {
			$result = $this->closings->import($spaceId, $source, $closings, $closings === null ? ($csv ?? $this->uploadedCsv()) : null,
				$competence, $externalKey, $uid, $replace);
			$created = $result['created'];
			return $result['result'];
		});
		if ($created && $response->getStatus() === Http::STATUS_OK) {
			$response->setStatus(Http::STATUS_CREATED);
		}
		return $response;
	}

	private function uploadedCsv(): string {
		$file = $this->request->getUploadedFile('file');
		if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
			|| !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
			throw new DomainException('closings_required');
		}
		if ((int)($file['size'] ?? 0) > HistoricalClosingParser::MAX_BYTES) {
			throw new DomainException('file_too_large');
		}
		$csv = file_get_contents($file['tmp_name'], false, null, 0, HistoricalClosingParser::MAX_BYTES + 1);
		if ($csv === false) {
			throw new DomainException('closings_required');
		}
		return $csv;
	}
}
