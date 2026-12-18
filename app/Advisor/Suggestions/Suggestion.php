<?php
/**
 * Suggestion value object (SRS 07, WP-15a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Suggestions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable view of a `suggestions` row as SuggestionRepository::find() returns it (JSON columns
 * decoded; `reasoning` is the JSON string WP-14 stores).
 */
final class Suggestion {

	/**
	 * Row.
	 *
	 * @var array
	 */
	private array $row;

	/**
	 * Constructor.
	 *
	 * @param array $row Row.
	 */
	private function __construct( array $row ) {
		$this->row = $row;
	}

	/**
	 * From a repository row.
	 *
	 * @param array $row Row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		return new self( $row );
	}

	/**
	 * Id.
	 *
	 * @return int
	 */
	public function id(): int {
		return (int) ( $this->row['id'] ?? 0 );
	}

	/**
	 * Run id.
	 *
	 * @return int
	 */
	public function run_id(): int {
		return (int) ( $this->row['run_id'] ?? 0 );
	}

	/**
	 * Type.
	 *
	 * @return string
	 */
	public function type(): string {
		return (string) ( $this->row['type'] ?? '' );
	}

	/**
	 * Status.
	 *
	 * @return string
	 */
	public function status(): string {
		return (string) ( $this->row['status'] ?? '' );
	}

	/**
	 * Target post id (0 for new posts).
	 *
	 * @return int
	 */
	public function post_id(): int {
		return (int) ( $this->row['post_id'] ?? 0 );
	}

	/**
	 * Related post id (merge).
	 *
	 * @return int
	 */
	public function related_post_id(): int {
		return (int) ( $this->row['related_post_id'] ?? 0 );
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title(): string {
		return (string) ( $this->row['title'] ?? '' );
	}

	/**
	 * Payload.
	 *
	 * @return array
	 */
	public function payload(): array {
		return is_array( $this->row['payload'] ?? null ) ? $this->row['payload'] : array();
	}

	/**
	 * Block ops of the payload.
	 *
	 * @return array[]
	 */
	public function ops(): array {
		$ops = $this->payload()['ops'] ?? array();
		return is_array( $ops ) ? array_values( array_filter( $ops, 'is_array' ) ) : array();
	}

	/**
	 * Raw reasoning (JSON string as stored, or an array).
	 *
	 * @return mixed
	 */
	public function reasoning() {
		return $this->row['reasoning'] ?? null;
	}

	/**
	 * Evidence records.
	 *
	 * @return array
	 */
	public function evidence(): array {
		return is_array( $this->row['evidence'] ?? null ) ? $this->row['evidence'] : array();
	}

	/**
	 * Needs-input definitions.
	 *
	 * @return array[]
	 */
	public function needs_input(): array {
		$n = $this->row['needs_input'] ?? array();
		return is_array( $n ) ? array_values( array_filter( $n, 'is_array' ) ) : array();
	}

	/**
	 * Saved input values (id => value).
	 *
	 * @return array<string,string>
	 */
	public function input_values(): array {
		$v = $this->row['input_values'] ?? array();
		return is_array( $v ) ? $v : array();
	}

	/**
	 * Base content hash at generation time.
	 *
	 * @return string
	 */
	public function base_hash(): string {
		return (string) ( $this->row['base_hash'] ?? '' );
	}

	/**
	 * Hash after apply.
	 *
	 * @return string
	 */
	public function applied_hash(): string {
		return (string) ( $this->row['applied_hash'] ?? '' );
	}

	/**
	 * Revision before apply.
	 *
	 * @return int
	 */
	public function pre_apply_revision_id(): int {
		return (int) ( $this->row['pre_apply_revision_id'] ?? 0 );
	}

	/**
	 * Revision after apply.
	 *
	 * @return int
	 */
	public function applied_revision_id(): int {
		return (int) ( $this->row['applied_revision_id'] ?? 0 );
	}

	/**
	 * Version.
	 *
	 * @return int
	 */
	public function version(): int {
		return (int) ( $this->row['version'] ?? 1 );
	}

	/**
	 * Parent id.
	 *
	 * @return int
	 */
	public function parent_id(): int {
		return (int) ( $this->row['parent_id'] ?? 0 );
	}

	/**
	 * Regeneration count.
	 *
	 * @return int
	 */
	public function regen_count(): int {
		return (int) ( $this->row['regen_count'] ?? 0 );
	}

	/**
	 * Ids of required inputs without a non-empty saved value.
	 *
	 * @return string[]
	 */
	public function required_inputs_missing(): array {
		$vals = $this->input_values();
		$out  = array();
		foreach ( $this->needs_input() as $n ) {
			$id = (string) ( $n['id'] ?? ( $n['key'] ?? '' ) );
			if ( '' === $id || empty( $n['required'] ) ) {
				continue;
			}
			if ( '' === trim( (string) ( $vals[ $id ] ?? '' ) ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * The row.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return $this->row;
	}
}
