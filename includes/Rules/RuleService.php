<?php
/**
 * Admin changes to rules. Every change runs inside Ledger::atomicOp() (same transaction protocol as the wallet writes) and
 * writes its audit row with Ledger::auditWithin() in that transaction, so what changed, who changed it and when is
 * recorded atomically with the change. Capability `manage_woocommerce` is re-checked here.
 *
 * Audit actions: rule_created, rule_updated, rule_enabled, rule_disabled, rule_priority_changed, rule_deleted.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\InvalidOperation;
use DrWallet\Ledger;
use DrWallet\NotAuthorized;

class RuleService {

	/** @var Ledger */
	private $ledger;
	/** @var RuleStore */
	private $store;
	/** @var callable fn(int $userId, string $cap): bool */
	private $canFn;
	/** @var callable fn(int): string */
	private $randomFn;

	/** @param array $deps can (callable), random (callable). */
	public function __construct( Ledger $ledger, RuleStore $store, array $deps = array() ) {
		$this->ledger   = $ledger;
		$this->store    = $store;
		$this->canFn    = isset( $deps['can'] ) ? $deps['can'] : static function ( $uid, $cap ) {
			return function_exists( 'user_can' ) && user_can( (int) $uid, $cap );
		};
		$this->randomFn = isset( $deps['random'] ) ? $deps['random'] : 'random_bytes';
	}

	public function store(): RuleStore {
		return $this->store;
	}

	/**
	 * @param array $spec Output of RuleConfig::validate()['spec'] (must have no errors).
	 * @return int New rule id.
	 */
	public function create( int $actor, array $spec ): int {
		$this->requireCap( $actor );
		$now = $this->ledger->now();
		$id  = 0;
		$this->ledger->atomicOp(
			$this->key( 'create', 0 ),
			'rule_admin',
			array( $actor ),
			function () use ( $actor, $spec, $now, &$id ) {
				$id = $this->store->insert( $this->row( $spec ) + array( 'created_at' => $now, 'updated_at' => $now, 'created_by' => $actor ) );
				$this->ledger->auditWithin( $actor, 'rule_created', null, array( 'rule_id' => $id, 'name' => $spec['name'], 'type' => $spec['type'], 'enabled' => $spec['enabled'], 'priority' => $spec['priority'] ) );
				return array( 'id' => $id );
			}
		);
		return $id;
	}

	/** @param array $spec Validated spec; the type cannot change. */
	public function update( int $actor, int $id, array $spec ): void {
		$this->requireCap( $actor );
		$now = $this->ledger->now();
		$this->ledger->atomicOp(
			$this->key( 'update', $id ),
			'rule_admin',
			array( $actor ),
			function () use ( $actor, $id, $spec, $now ) {
				$old = $this->store->get( $id );
				if ( null === $old ) {
					throw new InvalidOperation( 'Unknown rule.' );
				}
				if ( $old['type'] !== $spec['type'] ) {
					throw new InvalidOperation( 'The type of a rule cannot be changed.' );
				}
				$new     = $this->row( $spec );
				$changed = array();
				foreach ( $new as $k => $v ) {
					if ( $old[ $k ] != $v ) { // phpcs:ignore WordPress.PHP.StrictComparisons -- ints from the DB vs ints/strings in the spec.
						$changed[] = $k;
					}
				}
				$this->store->update( $id, $new + array( 'updated_at' => $now ) );
				$this->ledger->auditWithin( $actor, 'rule_updated', null, array( 'rule_id' => $id, 'name' => $spec['name'], 'changed' => $changed ) );
				return array( 'id' => $id );
			}
		);
	}

	public function setEnabled( int $actor, int $id, bool $enable ): void {
		$this->requireCap( $actor );
		$now = $this->ledger->now();
		$this->ledger->atomicOp(
			$this->key( $enable ? 'enable' : 'disable', $id ),
			'rule_admin',
			array( $actor ),
			function () use ( $actor, $id, $enable, $now ) {
				$old = $this->store->get( $id );
				if ( null === $old ) {
					throw new InvalidOperation( 'Unknown rule.' );
				}
				$this->store->update( $id, array( 'enabled' => $enable ? 1 : 0, 'updated_at' => $now ) );
				$this->ledger->auditWithin( $actor, $enable ? 'rule_enabled' : 'rule_disabled', null, array( 'rule_id' => $id, 'name' => $old['name'] ) );
				return array( 'id' => $id );
			}
		);
	}

	public function setPriority( int $actor, int $id, int $priority ): void {
		$this->requireCap( $actor );
		if ( $priority < 0 || $priority > 9999 ) {
			throw new InvalidOperation( 'Priority must be from 0 to 9999.' );
		}
		$now = $this->ledger->now();
		$this->ledger->atomicOp(
			$this->key( 'priority', $id ),
			'rule_admin',
			array( $actor ),
			function () use ( $actor, $id, $priority, $now ) {
				$old = $this->store->get( $id );
				if ( null === $old ) {
					throw new InvalidOperation( 'Unknown rule.' );
				}
				$this->store->update( $id, array( 'priority' => $priority, 'updated_at' => $now ) );
				$this->ledger->auditWithin( $actor, 'rule_priority_changed', null, array( 'rule_id' => $id, 'name' => $old['name'], 'priority' => array( (int) $old['priority'], $priority ) ) );
				return array( 'id' => $id );
			}
		);
	}

	public function delete( int $actor, int $id ): void {
		$this->requireCap( $actor );
		$this->ledger->atomicOp(
			$this->key( 'delete', $id ),
			'rule_admin',
			array( $actor ),
			function () use ( $actor, $id ) {
				$old = $this->store->get( $id );
				if ( null === $old ) {
					throw new InvalidOperation( 'Unknown rule.' );
				}
				$this->store->delete( $id );
				$this->ledger->auditWithin( $actor, 'rule_deleted', null, array( 'rule_id' => $id, 'name' => $old['name'], 'type' => $old['type'] ) );
				return array( 'id' => $id );
			}
		);
	}

	/**
	 * Audit the per-type on/off switches (the option itself is written by the caller after this succeeds).
	 *
	 * @param array<string,bool> $map type => enabled.
	 */
	public function recordTypes( int $actor, array $map ): void {
		$this->requireCap( $actor );
		$this->ledger->atomicOp(
			$this->key( 'types', 0 ),
			'rule_admin',
			array( $actor ),
			function () use ( $actor, $map ) {
				$this->ledger->auditWithin( $actor, 'rule_types_changed', null, array( 'types' => $map ) );
				return array( 'ok' => true );
			}
		);
	}

	/** Columns of a validated spec. */
	private function row( array $spec ): array {
		return array(
			'name'         => $spec['name'],
			'type'         => $spec['type'],
			'enabled'      => (int) $spec['enabled'],
			'priority'     => (int) $spec['priority'],
			'starts_at'    => $spec['starts_at'],
			'ends_at'      => $spec['ends_at'],
			'days_of_week' => $spec['days_of_week'],
			'time_from'    => $spec['time_from'],
			'time_to'      => $spec['time_to'],
			'config'       => $spec['config'],
		);
	}

	private function requireCap( int $actor ): void {
		if ( $actor <= 0 || ! call_user_func( $this->canFn, $actor, 'manage_woocommerce' ) ) {
			throw new NotAuthorized( 'Missing capability: manage_woocommerce' );
		}
	}

	/** Admin actions have no natural idempotency key: a random one keeps them from colliding. */
	private function key( string $action, int $id ): string {
		return 'ruleadmin:' . $action . ':' . $id . ':' . bin2hex( (string) call_user_func( $this->randomFn, 8 ) );
	}
}
