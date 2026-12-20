<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

/**
 * How a cooperative obtains each member's production of a worked month.
 * The module keeps everything else: members and their terms, the run
 * cycle (calculate, approve, supersede), the settlement of each member
 * (INSS, IRPF, FRRA, allowance, capital, deductions), the annual FRRA and
 * the publication. A model is registered on RegisterProductionProvidersEvent
 * and selected by the workspace setting production_model (its id).
 *
 * A model only reads, through the ProductionContext; it never writes core
 * or module tables. The module hashes what the model returns: a model must
 * put in ProductionInput::$hashHead and $hashTail everything that can change
 * its result, so a run is recalculated only when its inputs change.
 */
interface ProductionModel {
	/** The contract this interface describes; a model of another contract is not used. */
	public const CONTRACT_VERSION = 1;

	/** Stable id stored in the workspace setting production_model, 1..32 characters [a-z0-9_]. */
	public function id(): string;

	/** ProductionModel::CONTRACT_VERSION of the module the model was written for. */
	public function contractVersion(): int;

	/** Stored on each run (1..32 characters): a change of rules is a new kernel version. */
	public function kernelVersion(): string;

	/**
	 * Read the inputs of a worked competence (YYYY-MM). Blockers stop the
	 * calculation (the run is stored as blocked with them); warnings are
	 * stored with the run.
	 */
	public function assemble(ProductionContext $context, string $competence): ProductionInput;

	/**
	 * Each member's production from the assembled input; called only when
	 * the input has no blockers. A DomainException blocks the run with its
	 * message.
	 */
	public function calculate(ProductionContext $context, ProductionInput $input): ProductionOutcome;

	/**
	 * Digest of inputs that can change between the calculation and the
	 * approval without the approval seeing it in the hash (read again under
	 * the competence lock), or null when there is none. Must equal
	 * ProductionInput::$approvalDigest of an unchanged competence.
	 */
	public function approvalDigest(ProductionContext $context, string $competence): ?string;

	/**
	 * Checks of the model under the approval lock (after the run is marked
	 * approved, before the commit); a DomainException refuses the approval
	 * with its message as error code.
	 */
	public function assertApprovable(ProductionContext $context, int $runId): void;
}
