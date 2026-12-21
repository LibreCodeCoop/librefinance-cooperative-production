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
 * @psalm-type LibreFinanceCooperativeProductionError = array{error: string, message?: string}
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
 *     productionModel: 'revenue_distribution'|'valued_entries',
 *     customerCostCategoryIds: list<int>,
 *     internalExpenseCategoryIds: list<int>,
 *     surplusCategoryIds: list<int>,
 *     capitalCategoryIds: list<int>,
 *     liquidDiscountCategoryIds: list<int>,
 *     memberAdvanceCategoryIds: list<int>,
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
 *     userId: ?string,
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
 *     source: string,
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
 *     source: string,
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
 *     source: string,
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
 *     contractSource: ?string,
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
 * @psalm-type LibreFinanceCooperativeProductionRunReason = array{
 *     code: string,
 *     reference: string,
 *     message: ?string,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionRunWarning = array{
 *     code: string,
 *     reference: string,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionRun = array{
 *     id: int,
 *     competence: string,
 *     revenueCompetence: string,
 *     source: 'calculated'|'imported',
 *     status: 'calculated'|'blocked'|'approved'|'superseded',
 *     inputHash: string,
 *     kernelVersion: string,
 *     importSource: ?string,
 *     externalKey: ?string,
 *     blockers: list<LibreFinanceCooperativeProductionRunReason>,
 *     warnings: list<LibreFinanceCooperativeProductionRunWarning>,
 *     createdBy: string,
 *     createdAt: int,
 *     approvedBy: ?string,
 *     approvedAt: ?int,
 *     supersededBy: ?int,
 *     supersededAt: ?int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionRunList = array{
 *     competence: ?string,
 *     runs: list<LibreFinanceCooperativeProductionRun>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionRunIndicator = array{
 *     key: string,
 *     value: string,
 *     unit: string,
 *     formula: ?string,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionRunLine = array{
 *     lineNo: int,
 *     kind: string,
 *     key: string,
 *     identity: ?string,
 *     documentId: ?int,
 *     journalId: ?int,
 *     categoryId: ?int,
 *     contactId: ?int,
 *     memberId: ?int,
 *     amountCents: int,
 *     detail: array<string, mixed>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionRunMember = array{
 *     memberId: int,
 *     taxId: string,
 *     seconds: int,
 *     shifts: ?int,
 *     weight: ?string,
 *     dependents: ?int,
 *     productionCents: int,
 *     surplusCents: ?int,
 *     frraCents: ?int,
 *     allowanceCents: ?int,
 *     grossCents: ?int,
 *     taxableCents: ?int,
 *     inssCents: ?int,
 *     irpfBaseCents: ?int,
 *     irpfCents: ?int,
 *     otherDiscountsCents: ?int,
 *     liquidDiscountCents: ?int,
 *     advancesCents: ?int,
 *     capitalCents: int,
 *     annualFrraCents: ?int,
 *     discountsCents: int,
 *     netCents: int,
 *     transferCents: ?int,
 *     taxYear: ?int,
 *     taxMonth: ?int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionRunDetail = array{
 *     run: LibreFinanceCooperativeProductionRun,
 *     indicators: list<LibreFinanceCooperativeProductionRunIndicator>,
 *     lines: list<LibreFinanceCooperativeProductionRunLine>,
 *     members: list<LibreFinanceCooperativeProductionRunMember>,
 *     memberFormulas: array<string, string>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionRunStatement = array{
 *     run: LibreFinanceCooperativeProductionRun,
 *     member: LibreFinanceCooperativeProductionRunMember,
 *     work: list<LibreFinanceCooperativeProductionRunLine>,
 *     deductions: list<LibreFinanceCooperativeProductionRunLine>,
 *     formulas: array<string, string>,
 *     valued?: list<LibreFinanceCooperativeProductionRunValuedGroup>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionClosingResult = array{
 *     competence: string,
 *     externalKey: string,
 *     runId: int,
 *     replayed: bool,
 *     status: 'calculated'|'blocked'|'approved'|'superseded',
 *     memberCount: int,
 *     replacedRunId: ?int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionClosingImport = array{
 *     source: string,
 *     closings: list<LibreFinanceCooperativeProductionClosingResult>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionPublicationSettings = array{
 *     configured: bool,
 *     inssContactId: ?int,
 *     irpfContactId: ?int,
 *     productionCategoryId: ?int,
 *     frraCategoryId: ?int,
 *     taxCategoryId: ?int,
 *     paymentBusinessDays: int,
 *     frraPaymentMonth: int,
 *     country: string,
 *     productionPrefix: string,
 *     frraPrefix: string,
 *     inssPrefix: string,
 *     irpfPrefix: string,
 *     updatedBy: ?string,
 *     updatedAt: ?int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionPublicationBill = array{
 *     seq: int,
 *     kind: string,
 *     memberId: ?int,
 *     number: string,
 *     contactId: int,
 *     categoryId: int,
 *     issueOn: string,
 *     dueOn: string,
 *     totalCents: int,
 *     withheldCents: int,
 *     invoiceId: ?int,
 *     obligationId: ?int,
 *     status: ?string,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionPublication = array{
 *     id: int,
 *     runId: int,
 *     competence: string,
 *     revision: int,
 *     idempotencyKey: string,
 *     status: 'pending'|'published'|'voided',
 *     createdBy: string,
 *     createdAt: int,
 *     publishedAt: ?int,
 *     voidedBy: ?string,
 *     voidedAt: ?int,
 *     voidReason: ?string,
 *     bills: list<LibreFinanceCooperativeProductionPublicationBill>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionPublicationList = array{
 *     runId: int,
 *     publications: list<LibreFinanceCooperativeProductionPublication>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionCapitalRetentionSettings = array{
 *     configured: bool,
 *     debitAccountId: ?int,
 *     creditAccountId: ?int,
 *     updatedBy: ?string,
 *     updatedAt: ?int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionCapitalRetentionEntry = array{
 *     seq: int,
 *     memberId: int,
 *     contactId: int,
 *     capitalCents: int,
 *     date: string,
 *     journalId: ?int,
 *     reversalJournalId: ?int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionCapitalRetention = array{
 *     id: int,
 *     runId: int,
 *     competence: string,
 *     revision: int,
 *     idempotencyKey: string,
 *     status: 'pending'|'posted'|'voided',
 *     debitAccountId: int,
 *     creditAccountId: int,
 *     totalCents: int,
 *     createdBy: string,
 *     createdAt: int,
 *     postedAt: ?int,
 *     voidedBy: ?string,
 *     voidedAt: ?int,
 *     voidReason: ?string,
 *     entries: list<LibreFinanceCooperativeProductionCapitalRetentionEntry>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionCapitalRetentionList = array{
 *     runId: int,
 *     retentions: list<LibreFinanceCooperativeProductionCapitalRetention>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionEntry = array{
 *     source: string,
 *     externalKey: string,
 *     memberId: int,
 *     contactId: int,
 *     contractRef: ?string,
 *     units: string,
 *     unitsKind: 'hours'|'shifts'|'units',
 *     amountCents: int,
 *     evidenceRef: ?string,
 *     batchHash: string,
 *     createdBy: string,
 *     createdAt: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionEntryMemberTotal = array{
 *     memberId: int,
 *     entryCount: int,
 *     amountCents: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionEntrySourceTotal = array{
 *     source: string,
 *     entryCount: int,
 *     amountCents: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionEntryList = array{
 *     competence: string,
 *     source: ?string,
 *     closed: bool,
 *     entryCount: int,
 *     totalCents: int,
 *     members: list<LibreFinanceCooperativeProductionEntryMemberTotal>,
 *     sources: list<LibreFinanceCooperativeProductionEntrySourceTotal>,
 *     entries: list<LibreFinanceCooperativeProductionEntry>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionEntryPost = array{
 *     competence: string,
 *     source: string,
 *     batchHash: string,
 *     received: int,
 *     inserted: int,
 *     replaced: int,
 *     removed: int,
 *     unchanged: int,
 *     entryCount: int,
 *     totalCents: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionEntryDelete = array{
 *     competence: string,
 *     source: string,
 *     removed: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionRunValuedGroup = array{
 *     contactId: int,
 *     contractRef: ?string,
 *     unitsKind: string,
 *     units: string,
 *     entryCount: int,
 *     amountCents: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionSettingsContribution = array{
 *     key: string,
 *     capabilities: list<string>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionCapabilities = array{
 *     models: list<string>,
 *     hoursSources: list<string>,
 *     settings: list<LibreFinanceCooperativeProductionSettingsContribution>,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionPaymentDestination = array{
 *     id: int,
 *     method: string,
 *     masked: string,
 *     verified: bool,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionPaymentBatchMember = array{
 *     memberId: int,
 *     contactId: int,
 *     name: ?string,
 *     invoiceId: int,
 *     number: string,
 *     netCents: int,
 *     openCents: int,
 *     billStatus: string,
 *     payable: bool,
 *     activeDestinations: int,
 *     destination: ?LibreFinanceCooperativeProductionPaymentDestination,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionExcludedMember = array{
 *     memberId: int,
 *     contactId: int,
 *     name: ?string,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionPaymentBatch = array{
 *     id: int,
 *     status: string,
 *     batchId: ?int,
 *     itemCount: int,
 *     totalCents: int,
 *     excluded: list<LibreFinanceCooperativeProductionExcludedMember>,
 *     createdBy: string,
 *     createdAt: int,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionPaymentBatchPreview = array{
 *     runId: int,
 *     competence: string,
 *     publicationId: int,
 *     members: list<LibreFinanceCooperativeProductionPaymentBatchMember>,
 *     payableCount: int,
 *     withoutDestinationCount: int,
 *     totalCents: int,
 *     batch: ?LibreFinanceCooperativeProductionPaymentBatch,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionPaymentBatchResult = array{
 *     created: bool,
 *     batch: ?LibreFinanceCooperativeProductionPaymentBatch,
 * }
 *
 * @psalm-type LibreFinanceCooperativeProductionMembersWithoutDestinationError = array{
 *     error: string,
 *     members: list<LibreFinanceCooperativeProductionExcludedMember>,
 * }
 */
final class ResponseDefinitions {
}
