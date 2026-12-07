<?php
/**
 * Minimal global `wpdb` stand-in: records update() calls so WpdbCodeStore's column whitelist runs for real in a
 * unit test. Loaded with require_once by the tests that need it (it is a global class, so not autoloaded).
 */

if ( ! class_exists( 'wpdb' ) ) {
	class wpdb { // phpcs:ignore
		public $prefix     = 'wp_';
		public $last_error = '';
		public $updates    = array();

		public function update( $table, $data, $where ) {
			$this->updates[] = array( 'table' => $table, 'data' => $data, 'where' => $where );
			return 1;
		}
	}
}
