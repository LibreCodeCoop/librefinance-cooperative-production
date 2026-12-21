<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Controller;

use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\MemberTerms;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * @psalm-import-type LibreFinanceCooperativeProductionError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionMemberVersion from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionMemberDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionMemberList from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionMemberCompetence from ResponseDefinitions
 */
final class MemberController extends ModuleApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
		private MemberService $members,
	) {
		parent::__construct($appName, $request, $finance, $session);
	}

	/**
	 * List the cooperative members with the terms valid in a competence, or their latest terms
	 *
	 * @param int $spaceId Workspace identifier
	 * @param ?string $competence Optional competence YYYY-MM
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionMemberList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Members; version is null for a member without terms in the competence; without a competence, the latest version and whether it covers the current month
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 * 422: Invalid competence
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/members')]
	public function index(int $spaceId, ?string $competence = null): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->members->list($spaceId, $competence));
	}

	/**
	 * Register a cooperative member linked to a LibreFinance contact, with its first terms
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $contactId Active LibreFinance contact of the workspace
	 * @param string $taxId CPF (11 digits) or CNPJ (14 characters, numeric or alphanumeric per IN RFB 2.229/2024) with valid check digits; punctuation is ignored and letters are uppercased
	 * @param string $weight Positive decimal weight, up to 6 fraction digits, stored canonical (no leading or trailing zeros)
	 * @param int $contractedHours Contracted hours per month, 0..744
	 * @param string $activeFrom First active competence YYYY-MM
	 * @param ?string $activeThrough Last active competence YYYY-MM, or null while active
	 * @param int $dependents Number of dependents, 0..99
	 * @param int $capitalDeductionMinor Fixed monthly capital deduction in minor units, not negative
	 * @param ?string $effectiveFrom Competence from which these terms apply, not after activeFrom; defaults to activeFrom
	 * @param ?string $userId Optional Nextcloud account of the member; null or empty leaves it unlinked
	 * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCooperativeProductionMemberDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 201: Member registered with version 1
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module, contact or Nextcloud account not found
	 * 409: Contact, tax identifier or Nextcloud account already registered
	 * 422: Invalid tax identifier or terms, or effectiveFrom after activeFrom
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/members')]
	public function create(int $spaceId, int $contactId, string $taxId, string $weight, int $contractedHours,
		string $activeFrom, ?string $activeThrough = null, int $dependents = 0, int $capitalDeductionMinor = 0,
		?string $effectiveFrom = null, ?string $userId = null): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->members->create($spaceId, $contactId, $taxId,
			new MemberTerms($effectiveFrom ?? $activeFrom, $dependents, $weight, $contractedHours,
				$activeFrom, $activeThrough, $capitalDeductionMinor), $uid, $userId), 201);
	}

	/**
	 * Link a cooperative member to a Nextcloud account, or unlink it
	 *
	 * The link is optional and does not change any calculation. A Nextcloud
	 * account belongs to at most one member of the workspace.
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $memberId Cooperative member identifier
	 * @param ?string $userId Nextcloud account id; null or empty removes the link
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionMemberDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Member with its account link
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module, member or Nextcloud account not found
	 * 409: The account is already linked to another member of the workspace
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/members/{memberId}/user')]
	public function linkUser(int $spaceId, int $memberId, ?string $userId = null): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->members->linkUser($spaceId, $memberId, $userId));
	}

	/**
	 * Get a cooperative member with the full history of its terms
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $memberId Cooperative member identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionMemberDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Member and versions in competence order
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or member not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/members/{memberId}')]
	public function show(int $spaceId, int $memberId): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->members->get($spaceId, $memberId));
	}

	/**
	 * Record new terms of a member, effective from a competence after every existing version
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $memberId Cooperative member identifier
	 * @param string $effectiveFrom Competence YYYY-MM from which these terms apply
	 * @param string $weight Positive decimal weight, up to 6 fraction digits, stored canonical (no leading or trailing zeros)
	 * @param int $contractedHours Contracted hours per month, 0..744
	 * @param string $activeFrom First active competence YYYY-MM
	 * @param ?string $activeThrough Last active competence YYYY-MM, or null while active
	 * @param int $dependents Number of dependents, 0..99
	 * @param int $capitalDeductionMinor Fixed monthly capital deduction in minor units, not negative
	 * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCooperativeProductionMemberVersion, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 201: Version recorded
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or member not found
	 * 409: A version already starts at or after this competence
	 * 422: Invalid terms
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/members/{memberId}/versions')]
	public function addVersion(int $spaceId, int $memberId, string $effectiveFrom, string $weight,
		int $contractedHours, string $activeFrom, ?string $activeThrough = null, int $dependents = 0,
		int $capitalDeductionMinor = 0): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->members->addVersion($spaceId, $memberId,
			new MemberTerms($effectiveFrom, $dependents, $weight, $contractedHours,
				$activeFrom, $activeThrough, $capitalDeductionMinor), $uid), 201);
	}

	/**
	 * Get the terms of a member valid in a competence
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $memberId Cooperative member identifier
	 * @param string $competence Competence YYYY-MM
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionMemberCompetence, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Version valid in the competence and whether the membership covers it
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or member not found, or no version before the competence
	 * 422: Invalid competence
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/members/{memberId}/competences/{competence}')]
	public function forCompetence(int $spaceId, int $memberId, string $competence): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->members->forCompetence($spaceId, $memberId, $competence));
	}
}
