<?php
/**
 * Minimal global wpdb stand-in for unit tests of repository callers (dev only).
 * get_col() answers SELECT id ... LIMIT n with n ids; query() answers DELETE with the id count.
 */
if ( ! class_exists( 'wpdb', false ) ) {
	class wpdb {
		public $prefix     = 'wp_';
		public $last_args  = array();
		public $queries    = array();
		public $count_rows = 0;
		public function prepare( $sql, ...$args ) {
			$this->last_args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
			return $sql;
		}
		public function get_col( $sql ) {
			$this->queries[] = $sql;
			$limit           = (int) end( $this->last_args );
			return range( 1, max( 1, $limit ) );
		}
		public function query( $sql ) {
			$this->queries[] = $sql;
			return 0 === strpos( $sql, 'DELETE' ) ? count( $this->last_args ) : 0;
		}
		public function get_var( $sql ) {
			$this->queries[] = $sql;
			return $this->count_rows;
		}
		public function get_results( $sql, $output = null ) {
			$this->queries[] = $sql;
			return array();
		}
	}
}
