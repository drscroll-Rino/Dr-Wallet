<?php
/**
 * Persistence boundary for discount rules (SQL in WpdbRuleStore; tests use MemoryRuleStore).
 *
 * Rows: id, name, type, enabled (0|1), priority, starts_at|null, ends_at|null (site time), days_of_week (CSV|null),
 * time_from|null, time_to|null, config (array), created_at, updated_at (UTC), created_by.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

interface RuleStore {

	/** @throws \RuntimeException On failure. */
	public function insert( array $row ): int;

	public function get( int $id ): ?array;

	/** @param array $fields Subset of: name, enabled, priority, starts_at, ends_at, days_of_week, time_from, time_to, config, updated_at. */
	public function update( int $id, array $fields ): void;

	public function delete( int $id ): void;

	/** @return array[] Every rule, by priority then id. */
	public function all(): array;

	/** @return array[] Enabled rules only, by priority then id. */
	public function enabled(): array;
}
