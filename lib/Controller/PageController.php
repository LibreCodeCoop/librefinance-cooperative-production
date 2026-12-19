<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Controller;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IURLGenerator;

/**
 * The module has no page of its own: its link opens the canonical LibreFinance
 * shell on the cooperative production view, after the server-side module gate.
 */
final class PageController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private FinanceApi $finance,
		private IURLGenerator $urls,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/spaces/{spaceId}')]
	public function index(int $spaceId): Response {
		try {
			$this->finance->requireModule($spaceId, Application::APP_ID, ModuleApiController::REQUIRED_ROLE);
		} catch (DomainException) {
			return new NotFoundResponse();
		}
		$base = $this->urls->linkToRoute('librefinance.page.index');
		return new RedirectResponse($base . '?spaceId=' . $spaceId . '&view=cooperativeProduction');
	}
}
