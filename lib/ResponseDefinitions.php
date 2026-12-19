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
 *
 * @psalm-type LibreFinanceCooperativeProductionImportErrorRow = array{
 *     row: int,
 *     column: ?string,
 *     code: string,
 *     reference?: string,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionImportError = array{
 *     error: string,
 *     errors?: list<LibreFinanceCooperativeProductionImportErrorRow>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionHoursImport = array{
 *     batchId: int,
 *     competence: string,
 *     source: 'csv'|'kimai',
 *     rowCount: int,
 *     entryCount: int,
 *     skippedCount: int,
 *     totalSeconds: int,
 *     replacedRows: int,
 *     contractedCustomers: ?int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionHoursBatch = array{
 *     id: int,
 *     source: 'csv'|'kimai',
 *     rowCount: int,
 *     entryCount: int,
 *     skippedCount: int,
 *     totalSeconds: int,
 *     createdBy: string,
 *     createdAt: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionHoursRow = array{
 *     memberId: int,
 *     contactId: int,
 *     source: 'csv'|'kimai',
 *     seconds: int,
 *     entryCount: int,
 *     batchId: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionHoursMember = array{
 *     memberId: int,
 *     seconds: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionHoursCustomer = array{
 *     contactId: int,
 *     seconds: int,
 *     contractedSeconds: ?int,
 *     contractSource: 'manual'|'kimai'|null,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionHoursSummary = array{
 *     competence: string,
 *     closed: bool,
 *     totalSeconds: int,
 *     batches: list<LibreFinanceCooperativeProductionHoursBatch>,
 *     members: list<LibreFinanceCooperativeProductionHoursMember>,
 *     customers: list<LibreFinanceCooperativeProductionHoursCustomer>,
 *     rows: list<LibreFinanceCooperativeProductionHoursRow>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionCustomerMapping = array{
 *     id: int,
 *     source: 'csv'|'kimai',
 *     externalId: string,
 *     externalName: ?string,
 *     contactId: int,
 *     updatedBy: string,
 *     updatedAt: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionCustomerMappingList = array{
 *     mappings: list<LibreFinanceCooperativeProductionCustomerMapping>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionKimaiSettings = array{
 *     configured: bool,
 *     baseUrl: ?string,
 *     userField: 'id'|'username'|'accountNumber',
 *     tokenSet: bool,
 *     updatedBy: ?string,
 *     updatedAt: ?int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionKimaiLink = array{
 *     memberId: int,
 *     kimaiUser: string,
 *     updatedBy: string,
 *     updatedAt: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionKimaiLinkList = array{
 *     links: list<LibreFinanceCooperativeProductionKimaiLink>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionKimaiLinkResult = array{
 *     memberId: int,
 *     kimaiUser: ?string,
 * }
 */
final class ResponseDefinitions {
}
