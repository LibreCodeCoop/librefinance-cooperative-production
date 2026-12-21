<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Controller;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Dependencies;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionGate;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Every action passes the module gate (ProductionGate) before any work: the
 * module requires the manager role, because members' terms and the
 * production memory reveal each member's pay. Gate and domain errors become
 * stable `{error: code}` bodies with the core's status codes.
 */
abstract class ModuleApiController extends Controller {
	public const REQUIRED_ROLE = ProductionGate::REQUIRED_ROLE;

	private ProductionGate $gate;

	public function __construct(
		string $appName,
		IRequest $request,
		FinanceApi $finance,
		IUserSession $session,
	) {
		parent::__construct($appName, $request);
		$this->gate = new ProductionGate($finance, $session);
	}

	/** @param callable(string): array<string, mixed> $work receives the current user ID */
	protected function gated(int $spaceId, callable $work, int $status = 200): JSONResponse {
		try {
			return new JSONResponse($work($this->gate->require($spaceId)), $status);
		} catch (ImportErrors $e) {
			return new JSONResponse(['error' => $e->getMessage(), 'errors' => $e->errors], self::status($e->getMessage()));
		} catch (DomainException $e) {
			$code = $e->getMessage();
			return new JSONResponse($code === Dependencies::ERROR ? ['error' => $code, 'message' => Dependencies::MESSAGE]
				: ['error' => $code], self::status($code));
		}
	}

	public static function status(string $code): int {
		return match ($code) {
			'authentication_required' => 401,
			'permission_denied', 'module_disabled', 'payees_read_required' => 403,
			'space_not_found', 'module_not_found', 'contact_not_found', 'category_not_found',
			'member_not_found', 'member_version_not_found', 'mapping_not_found', 'run_not_found',
			'override_not_found', 'publication_not_found', 'invoice_not_found', 'capital_retention_not_found',
			'account_not_found', 'module_journals_not_found', 'connection_not_found', 'payable_not_found',
			'payment_account_not_found', 'user_not_found' => 404,
			'member_conflict', 'member_user_conflict', 'version_not_after_latest', 'concurrent_change', 'competence_closed',
			'kimai_user_conflict', 'kimai_managed_by_connector', 'librecode_managed_by_app', 'run_blocked', 'run_already_approved', 'run_superseded', 'inputs_changed',
			'competence_already_approved', 'import_conflict', 'over_appropriated', 'run_not_approved', 'run_imported',
			'competence_already_published', 'idempotency_conflict', 'invoice_number_conflict', 'fiscal_period_closed',
			'invoice_not_cancellable', 'invoice_has_dependents', 'tax_year_boundary',
			'frra_annual_settlement', 'frra_source_not_published', 'frra_year_settled', 'competence_already_retained', 'account_reference_busy', 'closing_not_imported',
			'closing_has_retention', 'closing_published', 'closing_appropriations_changed', 'entry_conflict',
			'run_not_published', 'payment_batch_in_progress', 'payable_in_other_batch', 'payable_not_open',
			'sync_connection_inactive' => 409,
			'payload_too_large' => 413,
			Dependencies::ERROR => 500,
			'kimai_request_failed', 'kimai_unauthorized', 'kimai_invalid_response', 'kimai_too_many_pages' => 502,
			'payment_provider_unavailable' => 503,
			default => 422,
		};
	}
}
