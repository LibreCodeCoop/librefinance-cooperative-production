<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Controller;

use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * @psalm-import-type LibreFinanceCooperativeProductionError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionRunList from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionRunDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionRunStatement from ResponseDefinitions
 */
final class RunController extends ModuleApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
		private RunService $runs,
	) {
		parent::__construct($appName, $request, $finance, $session);
	}

	/**
	 * List the production runs of a workspace, newest first
	 *
	 * @param int $spaceId Workspace identifier
	 * @param ?string $competence Only the runs of this worked competence YYYY-MM
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionRunList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Run headers (status, input hash, approval, supersession, blocking reasons)
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 * 422: Invalid competence
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/runs')]
	public function index(int $spaceId, ?string $competence = null): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->runs->list($spaceId, $competence));
	}

	/**
	 * Calculate a worked competence from the current LibreFinance data, overrides, member terms and hours
	 *
	 * Receipts, costs and expenses are those of the revenue month (the month after the worked one). With the same inputs as an existing run that is not superseded, that run is returned (200) instead of a new one. A month that cannot be calculated safely is stored as a blocked run with reason codes and no results. Earlier unapproved runs of the competence become superseded; an approved run stays approved until another is approved with supersede.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $competence Worked competence YYYY-MM
	 * @return JSONResponse<Http::STATUS_OK|Http::STATUS_CREATED, LibreFinanceCooperativeProductionRunDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Same inputs as an existing run; that run with its memory
	 * 201: New run (calculated or blocked) with its memory
	 * 401: Authentication required
	 * 403: Manager role required, module or a LibreFinance capability disabled
	 * 404: Workspace or module not found
	 * 422: Invalid competence or LibreFinance read API unavailable (core_read_api_unavailable)
	 * 500: The app's PHP dependencies are not installed (module_dependencies_missing, with a fixed message)
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/competences/{competence}/runs')]
	public function calculate(int $spaceId, string $competence): JSONResponse {
		$created = false;
		$response = $this->gated($spaceId, function (string $uid) use ($spaceId, $competence, &$created): array {
			$result = $this->runs->calculate($spaceId, $competence, $uid);
			$created = $result['created'];
			return $result['run'];
		});
		if ($created && $response->getStatus() === Http::STATUS_OK) {
			$response->setStatus(Http::STATUS_CREATED);
		}
		return $response;
	}

	/**
	 * Get a run with its full calculation memory
	 *
	 * Every indicator with its formula, every input line with the LibreFinance ids it came from (cash event keys, document, journal, category and contact ids; excluded lines carry their reason) and every member statement.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $runId Run identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionRunDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Run and memory
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or run not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/runs/{runId}')]
	public function show(int $spaceId, int $runId): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->runs->get($spaceId, $runId));
	}

	/**
	 * Get one member's statement in a run
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $runId Run identifier
	 * @param int $memberId Member identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionRunStatement, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Statement with the work lines that weighted the member
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module, run or member of the run not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/runs/{runId}/members/{memberId}')]
	public function statement(int $spaceId, int $runId, int $memberId): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->runs->statement($spaceId, $runId, $memberId));
	}

	/**
	 * Approve a calculated run; it becomes immutable and closes the competence
	 *
	 * The inputs are assembled again and must still give the run's input hash. When the competence already has an approved run (calculated or imported), supersede must be true and that run becomes superseded.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $runId Run identifier
	 * @param bool $supersede Replace the approved run of the competence
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionRunDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Run approved
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or run not found
	 * 409: Run blocked, already approved or superseded, inputs changed since the calculation, competence already approved without supersede, a receipt appropriated beyond its face value by a concurrent approval (over_appropriated), an FRRA reserve of a year whose settlement month is already approved (frra_year_settled), or concurrent change
	 * 422: LibreFinance read API unavailable
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/runs/{runId}/approve')]
	public function approve(int $spaceId, int $runId, bool $supersede = false): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->runs->approve($spaceId, $runId, $supersede, $uid));
	}
}
