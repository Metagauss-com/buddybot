<?php
/**
 * Module schema: the ten tables and the trusted table-name helper (SRS 03 sections 2-3).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * DDL and identifiers. The only place a module table name is built (NFR-067).
 */
final class Schema {

	public const VERSION = 2;
	public const NAMES   = array( 'page_map', 'snapshots', 'digests', 'suggestions', 'discards', 'runs', 'jobs', 'ledger', 'notices', 'log' );

	/**
	 * InnoDB check result for this request.
	 *
	 * @var bool|null
	 */
	private static ?bool $innodb = null;

	/**
	 * Full table name for a schema name (prefix + constant suffix, never request data).
	 *
	 * @param string $name One of NAMES.
	 * @return string
	 * @throws \InvalidArgumentException When the name is unknown.
	 */
	public static function table( string $name ): string {
		if ( ! in_array( $name, self::NAMES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown module table.' );
		}
		global $wpdb;
		return $wpdb->prefix . 'bbai_' . $name;
	}

	/**
	 * This site's table prefix (the only place module code outside the repositories reads it).
	 *
	 * @return string
	 */
	public static function site_prefix(): string {
		global $wpdb;
		return (string) $wpdb->prefix;
	}

	/**
	 * All ten table names.
	 *
	 * @return array<string,string> name => full table name.
	 */
	public static function tables(): array {
		$out = array();
		foreach ( self::NAMES as $name ) {
			$out[ $name ] = self::table( $name );
		}
		return $out;
	}

	/**
	 * CREATE TABLE statements with prefix and charset substituted.
	 *
	 * @return array<string,string> name => statement.
	 */
	public static function sql(): array {
		global $wpdb;
		$out = array();
		foreach ( self::raw() as $name => $sql ) {
			$out[ $name ] = str_replace( array( '{$prefix}', '{$charset}' ), array( $wpdb->prefix, $wpdb->get_charset_collate() ), $sql );
		}
		return $out;
	}

	/**
	 * Runs dbDelta for every table (idempotent; adds, never drops).
	 *
	 * @return array dbDelta change list (empty when nothing changed).
	 */
	public static function install(): array {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		return (array) dbDelta( array_values( self::sql() ) );
	}

	/**
	 * Names of tables that do not exist (one SHOW TABLES query).
	 *
	 * @return string[]
	 */
	public static function missing_tables(): array {
		global $wpdb;
		$like     = $wpdb->esc_like( $wpdb->prefix . 'bbai_' ) . '%';
		$existing = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- module install check, must read the live schema
		$existing = array_map( 'strval', (array) $existing );
		$missing  = array();
		foreach ( self::tables() as $name => $table ) {
			if ( ! in_array( $table, $existing, true ) ) {
				$missing[] = $name;
			}
		}
		return $missing;
	}

	/**
	 * Drops every module table (tests only; the Uninstaller keeps its own copy, ARC-151).
	 *
	 * @return void
	 */
	public static function drop_all(): void {
		global $wpdb;
		foreach ( self::tables() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- dbDelta/DROP on module-owned table during install/uninstall; identifier from Schema::table(), not request data
		}
		self::$innodb = null;
	}

	/**
	 * Whether the jobs table uses InnoDB (checked once per request, DAT-124).
	 *
	 * @return bool
	 */
	public static function is_innodb(): bool {
		if ( null === self::$innodb ) {
			global $wpdb;
			$engine       = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', self::table( 'jobs' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- engine check, cached in a static for the request
			self::$innodb = is_string( $engine ) && 0 === strcasecmp( $engine, 'InnoDB' );
		}
		return self::$innodb;
	}

	/**
	 * Data + index bytes per module table (diagnostics bundle, LOG-071). One prepared query.
	 *
	 * @return array<string,int> name => bytes (missing tables absent).
	 */
	public static function table_sizes(): array {
		global $wpdb;
		$like = $wpdb->esc_like( $wpdb->prefix . 'bbai_' ) . '%';
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME AS t, DATA_LENGTH + INDEX_LENGTH AS b FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $like ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostics only, must read the live schema
		$by   = array();
		foreach ( (array) $rows as $r ) {
			$by[ (string) $r['t'] ] = (int) $r['b'];
		}
		$out = array();
		foreach ( self::tables() as $name => $table ) {
			if ( isset( $by[ $table ] ) ) {
				$out[ $name ] = $by[ $table ];
			}
		}
		return $out;
	}

	/**
	 * Database server version and connection charset (diagnostics bundle, LOG-071).
	 *
	 * @return array{server:string,charset:string}
	 */
	public static function server_info(): array {
		global $wpdb;
		return array(
			'server'  => (string) $wpdb->db_server_info(),
			'charset' => (string) $wpdb->charset,
		);
	}

	/**
	 * Raw CREATE TABLE statements, verbatim from SRS 03 section 3 ({$prefix} and {$charset} tokens).
	 *
	 * @return array<string,string>
	 */
	private static function raw(): array {
		$t = array();

		$t['page_map'] = <<<'SQL'
CREATE TABLE {$prefix}bbai_page_map (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url_hash char(40) NOT NULL,
  url varchar(2048) NOT NULL,
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(24) NOT NULL DEFAULT 'pending',
  resolver varchar(24) NOT NULL DEFAULT '',
  redirect_hops tinyint(3) unsigned NOT NULL DEFAULT 0,
  canonical_hash char(40) DEFAULT NULL,
  lang varchar(20) NOT NULL DEFAULT '',
  translation_group varchar(64) NOT NULL DEFAULT '',
  first_seen_gmt datetime DEFAULT NULL,
  last_seen_gmt datetime DEFAULT NULL,
  resolved_gmt datetime DEFAULT NULL,
  recheck_after_gmt datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY url_hash (url_hash),
  KEY post_id (post_id),
  KEY status_recheck (status,recheck_after_gmt),
  KEY last_seen (last_seen_gmt)
) {$charset};
SQL;

		$t['snapshots'] = <<<'SQL'
CREATE TABLE {$prefix}bbai_snapshots (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(12) NOT NULL,
  period_type varchar(8) NOT NULL DEFAULT 'week',
  period_start date NOT NULL,
  period_end date NOT NULL,
  page_id bigint(20) unsigned NOT NULL DEFAULT 0,
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  query_hash char(40) NOT NULL DEFAULT '',
  query varchar(255) NOT NULL DEFAULT '',
  row_kind varchar(8) NOT NULL DEFAULT 'query',
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  impressions int(10) unsigned NOT NULL DEFAULT 0,
  ctr decimal(7,6) NOT NULL DEFAULT 0,
  position decimal(6,2) NOT NULL DEFAULT 0,
  extra text,
  fetched_gmt datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY natural_key (source,period_type,period_start,page_id,query_hash),
  KEY post_period (post_id,period_end),
  KEY source_period (source,period_end),
  KEY query_period (query_hash,period_start)
) {$charset};
SQL;

		$t['digests'] = <<<'SQL'
CREATE TABLE {$prefix}bbai_digests (
  post_id bigint(20) unsigned NOT NULL,
  status varchar(24) NOT NULL DEFAULT 'dirty',
  content_hash char(64) NOT NULL DEFAULT '',
  meta_hash char(64) NOT NULL DEFAULT '',
  digest_version varchar(16) NOT NULL DEFAULT '',
  digest_json longtext,
  keywords_text text,
  links_out text,
  word_count int(10) unsigned NOT NULL DEFAULT 0,
  post_modified_gmt datetime DEFAULT NULL,
  dirty_gmt datetime DEFAULT NULL,
  dirty_reason varchar(24) NOT NULL DEFAULT '',
  analysed_gmt datetime DEFAULT NULL,
  tokens_in int(10) unsigned NOT NULL DEFAULT 0,
  tokens_out int(10) unsigned NOT NULL DEFAULT 0,
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  last_error varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY  (post_id),
  KEY status_dirty (status,dirty_gmt),
  KEY content_key (content_hash,digest_version)
) {$charset};
SQL;

		$t['suggestions'] = <<<'SQL'
CREATE TABLE {$prefix}bbai_suggestions (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id bigint(20) unsigned NOT NULL DEFAULT 0,
  plan_item_key varchar(64) NOT NULL DEFAULT '',
  origin varchar(12) NOT NULL DEFAULT 'generation',
  parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
  version smallint(5) unsigned NOT NULL DEFAULT 1,
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  related_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  type varchar(24) NOT NULL,
  status varchar(24) NOT NULL DEFAULT 'proposed',
  priority smallint(5) unsigned NOT NULL DEFAULT 0,
  title varchar(255) NOT NULL DEFAULT '',
  reasoning longtext,
  evidence longtext,
  payload longtext,
  undo_snapshot longtext,
  needs_input longtext,
  input_values longtext,
  verify_json longtext,
  impact_estimate text,
  outcome_json text,
  regen_reasons text,
  refine_state text,
  base_hash char(64) NOT NULL DEFAULT '',
  base_modified_gmt datetime DEFAULT NULL,
  fp_exact char(40) NOT NULL DEFAULT '',
  fp_topic char(40) NOT NULL DEFAULT '',
  simhash char(16) NOT NULL DEFAULT '',
  provider varchar(32) NOT NULL DEFAULT '',
  model varchar(80) NOT NULL DEFAULT '',
  prompt_version varchar(16) NOT NULL DEFAULT '',
  schema_version smallint(5) unsigned NOT NULL DEFAULT 1,
  tokens_in int(10) unsigned NOT NULL DEFAULT 0,
  tokens_out int(10) unsigned NOT NULL DEFAULT 0,
  cost_micros bigint(20) unsigned NOT NULL DEFAULT 0,
  regen_count tinyint(3) unsigned NOT NULL DEFAULT 0,
  needs_recheck tinyint(1) unsigned NOT NULL DEFAULT 0,
  discard_mode varchar(16) NOT NULL DEFAULT '',
  discard_reason varchar(190) NOT NULL DEFAULT '',
  last_error varchar(40) NOT NULL DEFAULT '',
  ops_total smallint(5) unsigned NOT NULL DEFAULT 0,
  ops_applied smallint(5) unsigned NOT NULL DEFAULT 0,
  pre_apply_revision_id bigint(20) unsigned NOT NULL DEFAULT 0,
  applied_revision_id bigint(20) unsigned NOT NULL DEFAULT 0,
  applied_hash char(64) NOT NULL DEFAULT '',
  created_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_gmt datetime DEFAULT NULL,
  updated_gmt datetime DEFAULT NULL,
  ready_gmt datetime DEFAULT NULL,
  opened_gmt datetime DEFAULT NULL,
  decided_gmt datetime DEFAULT NULL,
  decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
  applied_gmt datetime DEFAULT NULL,
  undone_gmt datetime DEFAULT NULL,
  outcome_due_gmt datetime DEFAULT NULL,
  expires_gmt datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY run_item (run_id,plan_item_key),
  KEY status_priority (status,priority),
  KEY post_status (post_id,status),
  KEY run_id (run_id),
  KEY parent_id (parent_id),
  KEY fp_exact (fp_exact),
  KEY fp_topic (fp_topic),
  KEY decided_gmt (decided_gmt),
  KEY outcome_due (outcome_due_gmt),
  KEY expires_gmt (expires_gmt)
) {$charset};
SQL;

		$t['discards'] = <<<'SQL'
CREATE TABLE {$prefix}bbai_discards (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scope varchar(12) NOT NULL,
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  type varchar(24) NOT NULL DEFAULT '',
  fp_exact char(40) NOT NULL DEFAULT '',
  fp_topic char(40) NOT NULL DEFAULT '',
  fp_content char(40) NOT NULL DEFAULT '',
  simhash char(16) NOT NULL DEFAULT '',
  tokens varchar(255) NOT NULL DEFAULT '',
  title varchar(255) NOT NULL DEFAULT '',
  reason_code varchar(32) NOT NULL DEFAULT '',
  reason_note varchar(500) NOT NULL DEFAULT '',
  suggestion_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_gmt datetime DEFAULT NULL,
  expires_gmt datetime DEFAULT NULL,
  restored_gmt datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY scope_post_fp (scope,post_id,fp_exact),
  KEY fp_topic (fp_topic),
  KEY fp_content (fp_content),
  KEY post_id (post_id)
) {$charset};
SQL;

		$t['runs'] = <<<'SQL'
CREATE TABLE {$prefix}bbai_runs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  idempotency_key varchar(64) NOT NULL DEFAULT '',
  trigger_type varchar(16) NOT NULL,
  mode varchar(12) NOT NULL DEFAULT 'analysis',
  status varchar(24) NOT NULL DEFAULT 'queued',
  stage varchar(16) NOT NULL DEFAULT '',
  pause_reason varchar(24) NOT NULL DEFAULT '',
  scope_json text,
  settings_json text,
  cursor_json text,
  estimate_json text,
  stats_json text,
  budget_cap_micros bigint(20) unsigned NOT NULL DEFAULT 0,
  spent_micros bigint(20) unsigned NOT NULL DEFAULT 0,
  tokens_in bigint(20) unsigned NOT NULL DEFAULT 0,
  tokens_out bigint(20) unsigned NOT NULL DEFAULT 0,
  jobs_total int(10) unsigned NOT NULL DEFAULT 0,
  jobs_done int(10) unsigned NOT NULL DEFAULT 0,
  jobs_failed int(10) unsigned NOT NULL DEFAULT 0,
  error_code varchar(40) NOT NULL DEFAULT '',
  error_message varchar(500) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_gmt datetime DEFAULT NULL,
  started_gmt datetime DEFAULT NULL,
  heartbeat_gmt datetime DEFAULT NULL,
  finished_gmt datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idempotency_key (idempotency_key),
  KEY status_created (status,created_gmt),
  KEY finished_gmt (finished_gmt)
) {$charset};
SQL;

		$t['jobs'] = <<<'SQL'
CREATE TABLE {$prefix}bbai_jobs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id bigint(20) unsigned NOT NULL,
  stage varchar(16) NOT NULL,
  item_type varchar(16) NOT NULL DEFAULT '',
  item_id bigint(20) unsigned NOT NULL DEFAULT 0,
  item_key varchar(64) NOT NULL,
  status varchar(16) NOT NULL DEFAULT 'pending',
  priority smallint(5) unsigned NOT NULL DEFAULT 10,
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  max_attempts tinyint(3) unsigned NOT NULL DEFAULT 4,
  next_attempt_gmt datetime DEFAULT NULL,
  lease_token char(32) NOT NULL DEFAULT '',
  lease_expires_gmt datetime DEFAULT NULL,
  input_hash char(64) NOT NULL DEFAULT '',
  input_json longtext,
  output_json longtext,
  raw_response longtext,
  provider varchar(32) NOT NULL DEFAULT '',
  model varchar(80) NOT NULL DEFAULT '',
  schema_version smallint(5) unsigned NOT NULL DEFAULT 1,
  prompt_version varchar(16) NOT NULL DEFAULT '',
  expected_seconds smallint(5) unsigned NOT NULL DEFAULT 0,
  exec_mode varchar(8) NOT NULL DEFAULT 'sync',
  batch_ref varchar(100) NOT NULL DEFAULT '',
  tokens_in int(10) unsigned NOT NULL DEFAULT 0,
  tokens_out int(10) unsigned NOT NULL DEFAULT 0,
  cost_micros bigint(20) unsigned NOT NULL DEFAULT 0,
  error_code varchar(40) NOT NULL DEFAULT '',
  error_message varchar(500) NOT NULL DEFAULT '',
  created_gmt datetime DEFAULT NULL,
  started_gmt datetime DEFAULT NULL,
  finished_gmt datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY run_stage_item (run_id,stage,item_key),
  KEY claim (status,next_attempt_gmt,priority),
  KEY run_stage_status (run_id,stage,status),
  KEY lease (status,lease_expires_gmt),
  KEY finished_gmt (finished_gmt)
) {$charset};
SQL;

		$t['ledger'] = <<<'SQL'
CREATE TABLE {$prefix}bbai_ledger (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id bigint(20) unsigned NOT NULL DEFAULT 0,
  job_id bigint(20) unsigned DEFAULT NULL,
  attempt tinyint(3) unsigned NOT NULL DEFAULT 1,
  usage_date date NOT NULL,
  provider varchar(32) NOT NULL,
  model varchar(80) NOT NULL,
  tier varchar(12) NOT NULL DEFAULT '',
  purpose varchar(16) NOT NULL DEFAULT '',
  tokens_in int(10) unsigned NOT NULL DEFAULT 0,
  tokens_out int(10) unsigned NOT NULL DEFAULT 0,
  tokens_cache_read int(10) unsigned NOT NULL DEFAULT 0,
  tokens_cache_write int(10) unsigned NOT NULL DEFAULT 0,
  tokens_reasoning int(10) unsigned NOT NULL DEFAULT 0,
  unit varchar(16) NOT NULL DEFAULT 'usd_micros',
  cost_micros bigint(20) unsigned NOT NULL DEFAULT 0,
  price_version varchar(16) NOT NULL DEFAULT '',
  cost_estimated tinyint(1) unsigned NOT NULL DEFAULT 0,
  status varchar(10) NOT NULL DEFAULT 'settled',
  is_batch tinyint(1) unsigned NOT NULL DEFAULT 0,
  request_id varchar(100) NOT NULL DEFAULT '',
  http_status smallint(5) unsigned NOT NULL DEFAULT 0,
  created_gmt datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY job_attempt (job_id,attempt),
  KEY usage_date (usage_date),
  KEY run_id (run_id),
  KEY provider_model (provider,model,usage_date)
) {$charset};
SQL;

		$t['notices'] = <<<'SQL'
CREATE TABLE {$prefix}bbai_notices (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  type varchar(24) NOT NULL DEFAULT '',
  level varchar(10) NOT NULL DEFAULT 'info',
  code varchar(40) NOT NULL DEFAULT '',
  dedupe_key varchar(120) NOT NULL DEFAULT '',
  occurrences int(10) unsigned NOT NULL DEFAULT 1,
  title varchar(190) NOT NULL DEFAULT '',
  body text,
  link varchar(500) NOT NULL DEFAULT '',
  actions text,
  payload text,
  suggestion_id bigint(20) unsigned NOT NULL DEFAULT 0,
  run_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_gmt datetime DEFAULT NULL,
  updated_gmt datetime DEFAULT NULL,
  read_gmt datetime DEFAULT NULL,
  dismissed_gmt datetime DEFAULT NULL,
  done_gmt datetime DEFAULT NULL,
  done_by bigint(20) unsigned NOT NULL DEFAULT 0,
  emailed_gmt datetime DEFAULT NULL,
  expires_gmt datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY dedupe_key (dedupe_key),
  KEY user_unread (user_id,read_gmt),
  KEY type_created (type,created_gmt),
  KEY created_gmt (created_gmt)
) {$charset};
SQL;

		$t['log'] = <<<'SQL'
CREATE TABLE {$prefix}bbai_log (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_gmt datetime NOT NULL,
  level smallint(5) unsigned NOT NULL DEFAULT 200,
  channel varchar(24) NOT NULL DEFAULT '',
  code varchar(40) NOT NULL DEFAULT '',
  message varchar(500) NOT NULL DEFAULT '',
  context longtext,
  run_id bigint(20) unsigned NOT NULL DEFAULT 0,
  job_id bigint(20) unsigned NOT NULL DEFAULT 0,
  request_id char(12) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY level_created (level,created_gmt),
  KEY channel_created (channel,created_gmt),
  KEY run_id (run_id),
  KEY code (code)
) {$charset};
SQL;

		return $t;
	}
}
