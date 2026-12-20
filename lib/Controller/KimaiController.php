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
use OCA\LibreFinanceCooperativeProduction\Service\KimaiSettingsService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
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
 * @psalm-import-type LibreFinanceCooperativeProductionKimaiSettings from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionKimaiLinkList from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionKimaiLinkResult from ResponseDefinitions
 */
final class KimaiController extends ModuleApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
		private KimaiSettingsService $kimai,
		private MemberService $members,
		private ProviderRegistry $providers,
	) {
		parent::__construct($appName, $request, $finance, $session);
	}

	/**
	 * Get the Kimai connection of a workspace; the API token is never returned
	 *
	 * @param int $spaceId Workspace identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionKimaiSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Base URL, member link field and whether a token is stored
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/kimai')]
	public function show(int $spaceId): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->kimai->get($spaceId));
	}

	/**
	 * Save the Kimai connection of a workspace
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $baseUrl HTTPS address of the Kimai installation, without /api, query or credentials
	 * @param string $userField Kimai user attribute stored in the member links: id, username or accountNumber
	 * @param ?string $token Kimai API token, stored encrypted in the Nextcloud credentials manager; null keeps the stored token (refused with kimai_token_required when the base URL changes while a token is stored), an empty string removes it
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionKimaiSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Connection saved
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 * 409: Concurrent first save, or the Kimai connector app manages the connection
	 * 422: Invalid base URL, user field or token, or a new base URL without a token
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/kimai')]
	public function update(int $spaceId, string $baseUrl, string $userField = 'id',
		#[\SensitiveParameter] ?string $token = null): JSONResponse {
		return $this->gated($spaceId, function (string $uid) use ($spaceId, $baseUrl, $userField, $token): array {
			$this->requireOwnKimai();
			return $this->kimai->save($spaceId, $baseUrl, $userField, $token, $uid);
		});
	}

	/**
	 * List the links of members to Kimai users
	 *
	 * @param int $spaceId Workspace identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionKimaiLinkList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Links ordered by member
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace or module not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/kimai/links')]
	public function links(int $spaceId): JSONResponse {
		return $this->gated($spaceId, fn (): array => ['links' => $this->kimai->links($spaceId)]);
	}

	/**
	 * Link a member to a Kimai user, or remove the link
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $memberId Cooperative member identifier
	 * @param ?string $kimaiUser Value of the configured Kimai user field (id, username or accountNumber), at most 190 characters; null removes the link
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceCooperativeProductionKimaiLinkResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceCooperativeProductionError, array{}>
	 *
	 * 200: Link saved or removed
	 * 401: Authentication required
	 * 403: Manager role required or module disabled
	 * 404: Workspace, module or member not found
	 * 409: Kimai user already linked to another member, or the Kimai connector app manages the links
	 * 422: Invalid Kimai user
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/members/{memberId}/kimai')]
	public function link(int $spaceId, int $memberId, ?string $kimaiUser = null): JSONResponse {
		return $this->gated($spaceId, function (string $uid) use ($spaceId, $memberId, $kimaiUser): array {
			$this->requireOwnKimai();
			$this->members->get($spaceId, $memberId);
			return $this->kimai->link($spaceId, $memberId, $kimaiUser, $uid);
		});
	}

	/** @throws DomainException kimai_managed_by_connector when the Kimai connector app owns the connection */
	private function requireOwnKimai(): void {
		if ($this->providers->kimaiFromConnector()) {
			throw new DomainException('kimai_managed_by_connector');
		}
	}
}
