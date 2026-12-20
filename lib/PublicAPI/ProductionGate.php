<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Application;
use OCP\IUserSession;

/**
 * The module's access rule, for its own routes and for the routes of apps
 * that extend it: the LibreFinance module gate of this module with the
 * manager role (members' terms and the production memory reveal each
 * member's pay) and a signed-in user. Call it before any work.
 */
final class ProductionGate {
	public const REQUIRED_ROLE = 'manager';

	public function __construct(
		private FinanceApi $finance,
		private IUserSession $session,
	) {
	}

	/**
	 * @return string the current user ID
	 * @throws DomainException permission_denied, module_disabled, space_not_found,
	 *     module_not_found or authentication_required
	 */
	public function require(int $spaceId): string {
		$this->finance->requireModule($spaceId, Application::APP_ID, self::REQUIRED_ROLE);
		$uid = $this->session->getUser()?->getUID();
		if ($uid === null) {
			throw new DomainException('authentication_required');
		}
		return $uid;
	}
}
