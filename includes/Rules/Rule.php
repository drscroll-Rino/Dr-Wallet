<?php
/**
 * A rule as the engine reads it (one `dr_wallet_rules` row with decoded config). Immutable by convention.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

final class Rule {

	/** @var int */
	public $id;
	/** @var string */
	public $name;
	/** @var string */
	public $type;
	/** @var bool */
	public $enabled;
	/** @var int */
	public $priority;
	/** @var string|null Site-time 'Y-m-d H:i:s'. */
	public $starts_at;
	/** @var string|null */
	public $ends_at;
	/** @var int[]|null null = every day. */
	public $days_of_week;
	/** @var string|null HH:MM */
	public $time_from;
	/** @var string|null HH:MM */
	public $time_to;
	/** @var array Normalised config (see RuleConfig). */
	public $config;
	/** @var bool Stored config passed validation; an unsound rule is skipped (`invalid_config`) rather than guessed at. */
	public $valid;

	public function __construct( array $row ) {
		$this->id        = (int) ( isset( $row['id'] ) ? $row['id'] : 0 );
		$this->name      = (string) ( isset( $row['name'] ) ? $row['name'] : '' );
		$this->type      = (string) ( isset( $row['type'] ) ? $row['type'] : '' );
		$this->enabled   = ! empty( $row['enabled'] );
		$this->priority  = (int) ( isset( $row['priority'] ) ? $row['priority'] : 0 );
		$this->starts_at = isset( $row['starts_at'] ) && '' !== $row['starts_at'] ? (string) $row['starts_at'] : null;
		$this->ends_at   = isset( $row['ends_at'] ) && '' !== $row['ends_at'] ? (string) $row['ends_at'] : null;
		$days            = isset( $row['days_of_week'] ) && '' !== $row['days_of_week'] && array() !== $row['days_of_week'] ? Windows::parseDays( $row['days_of_week'] ) : null;
		$this->days_of_week = ! empty( $days ) ? $days : null;
		$this->time_from = isset( $row['time_from'] ) && '' !== $row['time_from'] ? (string) $row['time_from'] : null;
		$this->time_to   = isset( $row['time_to'] ) && '' !== $row['time_to'] ? (string) $row['time_to'] : null;
		if ( in_array( $this->type, RuleConfig::TYPES, true ) ) {
			$n            = RuleConfig::normalize( $this->type, isset( $row['config'] ) ? $row['config'] : array() );
			$this->config = $n['config'];
			$this->valid  = empty( $n['errors'] );
		} else {
			$this->config = array( 'stackable' => 0, 'combine_with_codes' => 0, 'conditions' => array() );
			$this->valid  = false;
		}
	}

	public function stackable(): bool {
		return ! empty( $this->config['stackable'] );
	}

	public function combineWithCodes(): bool {
		return ! empty( $this->config['combine_with_codes'] );
	}

	public function conditions(): array {
		return isset( $this->config['conditions'] ) && is_array( $this->config['conditions'] ) ? $this->config['conditions'] : array();
	}
}
