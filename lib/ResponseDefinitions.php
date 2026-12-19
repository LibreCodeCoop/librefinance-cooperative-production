<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction;

/**
 * Native OpenAPI response types of the cooperative production module.
 *
 * @psalm-type LibreFinanceCooperativeProductionError = array{error: string}
 *
 * @psalm-type LibreFinanceCooperativeProductionSettings = array{
 *     configured: bool,
 *     referencePercent: string,
 *     capMultiplier: string,
 *     hoursPerDay: int,
 *     frraDivisor: int,
 *     allowancePercent: string,
 *     internalContactIds: list<int>,
 *     productionCategoryIds: list<int>,
 *     paymentDay: ?int,
 *     updatedBy: ?string,
 *     updatedAt: ?int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionMemberVersion = array{
 *     id: int,
 *     memberId: int,
 *     effectiveFrom: string,
 *     dependents: int,
 *     weight: string,
 *     contractedHours: int,
 *     activeFrom: string,
 *     activeThrough: ?string,
 *     capitalDeductionMinor: int,
 *     createdBy: string,
 *     createdAt: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionMember = array{
 *     id: int,
 *     contactId: int,
 *     taxId: string,
 *     taxIdKind: 'cpf'|'cnpj',
 *     createdBy: string,
 *     createdAt: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionMemberDetail = array{
 *     member: LibreFinanceCooperativeProductionMember,
 *     versions: list<LibreFinanceCooperativeProductionMemberVersion>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionMemberEntry = array{
 *     member: LibreFinanceCooperativeProductionMember,
 *     version: ?LibreFinanceCooperativeProductionMemberVersion,
 *     active: bool,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionMemberList = array{
 *     competence: ?string,
 *     members: list<LibreFinanceCooperativeProductionMemberEntry>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionMemberCompetence = array{
 *     competence: string,
 *     member: LibreFinanceCooperativeProductionMember,
 *     version: LibreFinanceCooperativeProductionMemberVersion,
 *     active: bool,
 * }
 */
final class ResponseDefinitions {
}
