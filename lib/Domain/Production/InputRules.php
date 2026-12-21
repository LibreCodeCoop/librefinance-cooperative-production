<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Production;

/**
 * Rules over the LibreFinance documents and cash events that a production
 * model and the module's member deductions share: the categories of a role,
 * the month an event or a document counts in under the model's merged
 * overrides, the adjustments listed on a line and the canonical tax id. No
 * I/O. A model passes its merged overrides (an app's own adjustments of the
 * documents and events, keyed 'event:<eventKey>' / 'document:<id>', each with
 * the values of {@see self::FIELDS} and their 'sources'); without overrides
 * every event counts in its booking month and every document in its due
 * month.
 */
final class InputRules {
	/** Kind of a line that is read but not counted. */
	public const KIND_EXCLUDED = 'excluded';
	/** Fields of a merged override, in the order adjustments list them. */
	public const FIELDS = ['competence', 'discountPercent', 'treatment', 'customerContactId'];

	/**
	 * The categories carrying a role: its roots and every descendant of one.
	 *
	 * @param array<int, array{kind: string, parentId: ?int}> $categories category tree by id
	 * @param list<int> $roots
	 * @return array<int, true>
	 */
	public static function withRole(array $categories, array $roots): array {
		$roots = array_fill_keys($roots, true);
		$out = [];
		foreach (array_keys($categories) as $id) {
			$seen = [];
			for ($cursor = $id; $cursor !== null && !isset($seen[$cursor]); $cursor = $categories[$cursor]['parentId'] ?? null) {
				$seen[$cursor] = true;
				if (isset($roots[$cursor])) {
					$out[$id] = true;
					break;
				}
			}
		}
		foreach (array_keys($roots) as $root) {
			$out[$root] = true;
		}
		return $out;
	}

	/**
	 * The month a cash event counts in: its own competence override, else,
	 * for a document payment, its document's competence override, else its
	 * booking month.
	 *
	 * @param array<string, mixed> $event
	 * @param array<string, array<string, mixed>> $overrides merged overrides
	 */
	public static function eventMonthOf(array $event, array $overrides): string {
		$own = $overrides['event:' . (string)$event['eventKey']]['competence'] ?? null;
		if ($own !== null) {
			return (string)$own;
		}
		$document = $event['documentId'] === null ? null : ($overrides['document:' . (int)$event['documentId']] ?? null);
		return (string)($document['competence'] ?? substr((string)$event['bookedOn'], 0, 7));
	}

	/**
	 * The month a document counts in by its own competence: its competence
	 * override, else its due month.
	 *
	 * @param array<string, mixed> $document
	 * @param array<string, mixed>|null $override merged override of the document
	 */
	public static function documentMonthOf(array $document, ?array $override): string {
		return (string)($override['competence'] ?? substr((string)$document['dueOn'], 0, 7));
	}

	/**
	 * Adjustments applied to a line: each override field of its entities, with
	 * source and value, entities in the order given.
	 *
	 * @param list<string> $keys override keys of the line's entities
	 * @param array<string, array<string, mixed>> $overrides merged overrides
	 * @return list<array{entity: string, field: string, source: string, value: string|int}>
	 */
	public static function adjustments(array $keys, array $overrides): array {
		$out = [];
		foreach ($keys as $key) {
			$override = $overrides[$key] ?? null;
			if ($override === null) {
				continue;
			}
			foreach (self::FIELDS as $field) {
				$source = $override['sources'][$field] ?? null;
				if ($source !== null && $override[$field] !== null) {
					$out[] = ['entity' => $key, 'field' => $field, 'source' => $source, 'value' => $override[$field]];
				}
			}
		}
		return $out;
	}

	/** Tax id with punctuation and spaces removed, upper case; null when not [0-9A-Z]{11,14}. */
	public static function taxId(string $value): ?string {
		$normalized = strtoupper(preg_replace('/[\s.\-\/]/', '', $value) ?? '');
		return preg_match('/^[0-9A-Z]{11,14}$/D', $normalized) ? $normalized : null;
	}
}
