<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req TST-036
 * @covers-req NFR-011
 */
class ModuleGrepTest extends TestCase {

	/**
	 * WP-20b: the only files whose name may carry the premium suffix (stripped from the free zip).
	 */
	private const PREMIUM_FILES = array(
		'app/Advisor/Premium/Loader__premium_only.php',
		'app/Advisor/Providers/Multi_Provider_Router__premium_only.php',
		'app/Advisor/Pipeline/Detectors/Content_Decay__premium_only.php',
		'app/Advisor/Pipeline/Detectors/Cannibalisation__premium_only.php',
		'app/Advisor/Pipeline/Detectors/Yoy__premium_only.php',
		'app/Advisor/Notifications/Webhook_Notifier__premium_only.php',
		'app/Advisor/Notifications/Client_Digest__premium_only.php',
	);

	private function files() {
		$root = dirname( __DIR__, 3 );
		$it   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/app/Advisor', \FilesystemIterator::SKIP_DOTS ) );
		$out  = array();
		foreach ( $it as $f ) {
			if ( false !== strpos( $f->getPathname(), '/node_modules/' ) ) {
				continue; // Dev-only npm packages (WP-18a); not shipped.
			}
			if ( false !== strpos( $f->getPathname(), '/Licensing/freemius/' ) ) {
				continue; // Vendored Freemius SDK (WP-20a): third-party, not our code.
			}
			if ( 'php' === $f->getExtension() ) {
				$out[ substr( $f->getPathname(), strlen( $root ) + 1 ) ] = file_get_contents( $f->getPathname() );
			}
		}
		ksort( $out );
		return $out;
	}

	public function test_single_network_path() {
		$hits = array();
		foreach ( $this->files() as $rel => $src ) {
			$n = preg_match_all( '/\bwp_remote_request\s*\(/', $src );
			if ( $n ) {
				$hits[ $rel ] = $n;
			}
			$this->assertDoesNotMatchRegularExpression( '/\b(wp_remote_(get|post|head)|wp_safe_remote_\w+|curl_\w+|fsockopen)\s*\(|file_get_contents\(\s*[\'"]http/', $src, $rel );
		}
		$this->assertSame( array( 'app/Advisor/Http/Client.php' => 1 ), $hits );
	}

	public function test_secret_options_read_only_in_secret_store() {
		foreach ( $this->files() as $rel => $src ) {
			if ( in_array( $rel, array( 'app/Advisor/Support/Secret_Store.php', 'app/Advisor/Uninstaller.php', 'app/Advisor/Storage/Options.php' ), true ) ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/get_option\(\s*(Options::(PROVIDER_KEYS|GOOGLE_SA|GOOGLE_RELAY)\b|[\'"]bbai_(provider_keys|google_sa|google_relay)[\'"])/', $src, $rel );
		}
	}

	public function test_no_return_true_and_base64_decode_only_in_encryption() {
		foreach ( $this->files() as $rel => $src ) {
			$this->assertStringNotContainsString( '__return_true', $src, $rel );
			if ( 'app/Advisor/Support/Encryption.php' !== $rel ) {
				$this->assertDoesNotMatchRegularExpression( '/\bbase64_decode\s*\(/', $src, $rel );
			}
		}
	}

	/**
	 * @covers-req LOG-021
	 */
	public function test_no_error_log_or_network_in_logging_health_diagnostics() {
		foreach ( $this->files() as $rel => $src ) {
			if ( ! preg_match( '#^app/Advisor/(Logging|Health|Diagnostics)/|^app/Advisor/Support/ErrorCatalogue\.php$#', $rel ) ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/\b(error_log|wp_remote_\w+|curl_\w+|fsockopen)\s*\(/', $src, $rel );
		}
	}

	/**
	 * @covers-req AIP-001
	 * @covers-req AIP-003
	 * @covers-req NFR-020
	 */
	public function test_providers_folder_rules() {
		$n = 0;
		foreach ( $this->files() as $rel => $src ) {
			if ( 0 !== strpos( $rel, 'app/Advisor/Providers/' ) ) {
				continue;
			}
			++$n;
			$this->assertDoesNotMatchRegularExpression( '/\bwp_remote_|\bcurl_|\bfsockopen|\berror_log\(|\bvendor\/|Anthropic\\\\|OpenAI\\\\|Google\\\\Cloud/', $src, $rel );
			$this->assertDoesNotMatchRegularExpression( '/CoreBridge|DPWAP\\\\Main\b/', $src, $rel );
			$this->assertDoesNotMatchRegularExpression( '/\bsleep\s*\(/', $src, $rel );
		}
		$this->assertGreaterThan( 20, $n );
		foreach ( $this->files() as $rel => $src ) {
			if ( 'app/Advisor/Providers/Provider_Registry.php' === $rel ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/new\s+[A-Za-z_\\\\]*_Provider\s*\(/', $src, $rel . ' constructs a provider outside the registry' );
		}
	}

	/**
	 * WP-07: adapters and the AI connection controller.
	 *
	 * @covers-req AIP-003
	 * @covers-req AIP-004
	 * @covers-req AIP-160
	 * @covers-req NFR-026
	 * @covers-req TST-024
	 */
	public function test_adapter_and_connection_rules() {
		$files    = $this->files();
		$adapters = array( 'app/Advisor/Providers/Anthropic_Provider.php', 'app/Advisor/Providers/OpenAI_Provider.php', 'app/Advisor/Providers/Http_Adapter.php' );
		foreach ( array_merge( $adapters, array( 'app/Advisor/Rest/AiConnectionsController.php' ) ) as $rel ) {
			$this->assertArrayHasKey( $rel, $files );
			$this->assertDoesNotMatchRegularExpression( '/\bwp_remote_|\bcurl_|\bfsockopen|\berror_log\(|\bvendor\/|CoreBridge|DPWAP\\\\Main\b|Anthropic\\\\|OpenAI\\\\/', $files[ $rel ], $rel );
		}
		foreach ( $adapters as $rel ) {
			$this->assertDoesNotMatchRegularExpression( '/[\'"](tools|tool_choice|previous_response_id|stream|conversation|background|citations|temperature_)[\'"]/', $files[ $rel ], $rel );
		}
		// The key is read (Secret_Store::get) only by the adapter base (and Secret_Store itself).
		foreach ( $files as $rel => $src ) {
			if ( in_array( $rel, array( 'app/Advisor/Providers/Http_Adapter.php', 'app/Advisor/Support/Secret_Store.php', 'app/Advisor/Google/Service_Account_Source.php' ), true ) ) { // WP-09: the google:sa credential is read only there.
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/secrets->get\(|Secret_Store\(\s*\)\)?->get\(|->get\(\s*[\'"]provider:/', $src, $rel );
		}
		$this->assertMatchesRegularExpression( '/secrets->get\(\s*\'provider:\'/', $files['app/Advisor/Providers/Http_Adapter.php'] );
	}

	/**
	 * WP-08: remaining adapters, batch, hosted seam.
	 *
	 * @covers-req AIP-160
	 * @covers-req NFR-026
	 * @covers-req TST-024
	 * @covers-req AIP-020
	 */
	public function test_wp08_adapter_rules() {
		$files = $this->files();
		$new   = array(
			'app/Advisor/Providers/Gemini_Provider.php',
			'app/Advisor/Providers/OpenAI_Compatible_Provider.php',
			'app/Advisor/Providers/WP_Client_Provider.php',
			'app/Advisor/Providers/Hosted_Provider.php',
			'app/Advisor/Providers/Batch/Anthropic_Batch.php',
		);
		foreach ( $new as $rel ) {
			$this->assertArrayHasKey( $rel, $files );
			$this->assertDoesNotMatchRegularExpression( '/\bwp_remote_|\bcurl_|\bfsockopen|\berror_log\(|\bvendor\/|CoreBridge|DPWAP\\\\Main\b|use WordPress\\\\AiClient/', $files[ $rel ], $rel );
			$this->assertDoesNotMatchRegularExpression( '/[\'"](tools|tool_choice|previous_response_id|stream|conversation|background|citations)[\'"]/', $files[ $rel ], $rel );
		}
		foreach ( $files as $rel => $src ) {
			if ( 0 !== strpos( $rel, 'app/Advisor/' ) ) {
				continue;
			}
			// AIP-160: the WP client never enables web search, tools, files, history or abilities.
			$this->assertDoesNotMatchRegularExpression( '/using_web_search|using_function_declarations|with_file\b|with_history|using_abilities/', $src, $rel );
		}
		foreach ( $files as $rel => $src ) {
			if ( 0 === strpos( $rel, 'app/Advisor/Providers/' ) ) {
				$this->assertDoesNotMatchRegularExpression( '/[?&]key=/', $src, $rel . ' builds a key query string' );
			}
		}
		// Hosted makes no network call in v1.
		$this->assertDoesNotMatchRegularExpression( '/transport->send|->send\(/', $files['app/Advisor/Providers/Hosted_Provider.php'] );
		// WP client: no Http\Client, consent asserted in the adapter.
		$this->assertMatchesRegularExpression( '/ConsentGate::assert\(/', $files['app/Advisor/Providers/WP_Client_Provider.php'] );
		$this->assertDoesNotMatchRegularExpression( '/transport->send/', $files['app/Advisor/Providers/WP_Client_Provider.php'] );
	}

	/**
	 * WP-09: Google sources and their controller.
	 *
	 * @covers-req GOO-005
	 * @covers-req GOO-010
	 * @covers-req NFR-020
	 */
	public function test_google_folder_rules() {
		$files = $this->files();
		$n     = 0;
		foreach ( $files as $rel => $src ) {
			if ( 0 !== strpos( $rel, 'app/Advisor/Google/' ) && 'app/Advisor/Rest/GoogleConnectionsController.php' !== $rel ) {
				continue;
			}
			++$n;
			$this->assertDoesNotMatchRegularExpression( '/\bwp_remote_|\bcurl_|\bfsockopen|file_get_contents\(\s*[\'"]http|\berror_log\(|\bvendor\/|DPWAP\\\\Main\b|get_option\(\s*[\'"]googlesitekit|Google\\\\Site_Kit|\bu?sleep\s*\(|firebase|\beval\s*\(/', $src, $rel );
			$this->assertDoesNotMatchRegularExpression( '/app\/Plugins|app\/Themes/', $src, $rel );
			if ( 'app/Advisor/Google/Download_Counts.php' !== $rel ) {
				$this->assertStringNotContainsString( 'CoreBridge', $src, $rel . ' (only Download_Counts may use CoreBridge)' );
			}
		}
		$this->assertGreaterThanOrEqual( 15, $n );
		foreach ( $files as $rel => $src ) {
			if ( in_array( $rel, array( 'app/Advisor/Google/Service_Account_Source.php', 'app/Advisor/Support/Secret_Store.php', 'app/Advisor/Providers/Http_Adapter.php' ), true ) ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/->get\(\s*(self::SECRET_ID|[\'"]google:sa[\'"]|Service_Account_Source::SECRET_ID)/', $src, $rel );
		}
	}

	/**
	 * WP-10: fetch, mapping, pruning and signals stay offline and repository-bound; detector
	 * class names only in Signals/ and the Registry (TST-188 free part).
	 *
	 * @covers-req PIP-223
	 * @covers-req TST-188
	 * @covers-req NFR-020
	 */
	public function test_wp10_rules() {
		$files = $this->files();
		$n     = 0;
		foreach ( $files as $rel => $src ) {
			if ( ! preg_match( '#^app/Advisor/(Analytics/|Signals/|Pipeline/|Storage/Pruner\.php$|Google/(Fetch_Job|Query_Filter|Page_Mapper)\.php$)#', $rel ) ) {
				continue;
			}
			++$n;
			$this->assertDoesNotMatchRegularExpression( '/\bwp_remote_|\bcurl_|\bu?sleep\s*\(|\berror_log\(|DPWAP\\\\Main\b|CoreBridge|\$wpdb\b/', $src, $rel );
		}
		$this->assertGreaterThanOrEqual( 20, $n );
		$names = '/\b(Striking_Distance|Ctr_Gap|Zero_Click|New_Query_Cluster|Orphan_Thin|Search_Gap|Download_Demand)\b/';
		foreach ( $files as $rel => $src ) {
			if ( 0 === strpos( $rel, 'app/Advisor/Signals/' ) || 'app/Advisor/Pipeline/Detectors/Registry.php' === $rel ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( $names, $src, $rel );
			if ( false !== strpos( $rel, '__premium_only' ) ) {
				$this->assertContains( $rel, self::PREMIUM_FILES, $rel );
			}
		}
	}

	/**
	 * WP-11: licensing stays offline, SDK-free and standalone; plan checks only in Licensing/ (LIC-004).
	 *
	 * @covers-req LIC-004
	 * @covers-req LIC-039
	 * @covers-req LIC-051
	 */
	public function test_wp11_licensing_rules() {
		$files = $this->files();
		$n     = 0;
		foreach ( $files as $rel => $src ) {
			if ( 0 !== strpos( $rel, 'app/Advisor/Licensing/' ) ) {
				continue;
			}
			++$n;
			// WP-20a: the SDK bootstrap, the client and the refresh listener are the only files that load or read the SDK.
			$sdk_files = array( 'app/Advisor/Licensing/Freemius.php', 'app/Advisor/Licensing/FreemiusSdk.php', 'app/Advisor/Licensing/FreemiusClient.php', 'app/Advisor/Licensing/Refresh.php', 'app/Advisor/Licensing/Premium_Gate.php' );
			$sdk_rule  = in_array( $rel, $sdk_files, true ) ? '' : 'fs_dynamic_init|freemius\/start\.php|bbai_fs\(|';
			$this->assertDoesNotMatchRegularExpression( '/wp_remote_|curl_|' . $sdk_rule . 'is_plan\(|dpwap_is_pro_active|dpwap_pro_license|CoreBridge|eventprime|\$wpdb|download.plugin/i', $src, $rel );
			if ( ! in_array( $rel, array_merge( $sdk_files, array( 'app/Advisor/Licensing/FreemiusSource.php', 'app/Advisor/Licensing/LicenseClient.php', 'app/Advisor/Licensing/plans.php' ) ), true ) ) {
				$this->assertStringNotContainsString( 'Freemius', $src, $rel );
			}
			$this->assertStringNotContainsString( 'Filter_Source', $src, $rel );
			$this->assertStringNotContainsString( 'bbai_entitlement_sources', $src, $rel );
		}
		$this->assertGreaterThanOrEqual( 12, $n );
		$plans = $files['app/Advisor/Licensing/plans.php'];
		$this->assertStringContainsString( 'return array(', $plans );
		$this->assertDoesNotMatchRegularExpression( '/\bfunction\b|\bclass\b|\bnew\s|add_(action|filter)|apply_filters|update_option/', $plans );
		$root = dirname( __DIR__, 3 );
		$this->assertFalse( is_dir( $root . '/app/Advisor/Licensing/Bridges' ), 'no bridges (D-088)' );
		foreach ( $files as $rel => $src ) {
			if ( false !== strpos( $rel, '__premium_only' ) ) {
				$this->assertContains( $rel, self::PREMIUM_FILES, $rel );
			}
			if ( preg_match( '#^app/Advisor/(Licensing|Contracts)/#', $rel ) ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/[=!]==?\s*[\'"](plus|pro|agency)[\'"]|[\'"](plus|pro|agency)[\'"]\s*[=!]==?|plan_key\(\)\s*[=!]==?/', $src, $rel . ' compares plan keys outside Entitlements' );
		}
	}

	/**
	 * WP-12: Jobs/ and Triggers/ make no network call, never sleep or spawn cron, use no $wpdb and
	 * no transient locks; $wpdb->options only in LockRepository and the Uninstaller.
	 *
	 * @covers-req JOB-130
	 * @covers-req JOB-160
	 */
	public function test_wp12_jobs_rules() {
		$n = 0;
		foreach ( $this->files() as $rel => $src ) {
			if ( preg_match( '#^app/Advisor/(Jobs|Triggers)/#', $rel ) ) {
				++$n;
				$this->assertDoesNotMatchRegularExpression( '/wp_remote_|curl_|spawn_cron\(|\bsleep\(|usleep\(|error_log\(|\$wpdb|set_transient\(|[\'"](free|plus|pro|agency)[\'"]\s*[=!]==/', $src, $rel );
			}
			if ( false !== strpos( $src, 'wpdb->options' ) ) {
				$this->assertContains( $rel, array( 'app/Advisor/Storage/Repository/LockRepository.php', 'app/Advisor/Uninstaller.php' ), $rel );
			}
		}
		$this->assertGreaterThanOrEqual( 20, $n );
		$this->assertStringNotContainsString( 'delete_option', $this->files()['app/Advisor/Providers/Budget_Lock.php'] );
	}

	/**
	 * WP-13a: Pipeline/ never renders blocks, runs shortcodes, fetches embeds, calls the network,
	 * queries the database directly, logs with error_log, sleeps or compares plan keys.
	 *
	 * @covers-req PIP-210
	 * @covers-req TST-170
	 */
	public function test_wp13a_pipeline_rules() {
		$n   = 0;
		$all = '';
		foreach ( $this->files() as $rel => $src ) {
			$all .= $src;
			if ( 0 === strpos( $rel, 'app/Advisor/Pipeline/' ) ) {
				++$n;
				$this->assertDoesNotMatchRegularExpression( '/render_block\(|do_shortcode\(|do_blocks\(|[\'"]the_content[\'"]|wp_oembed_get|WP_oEmbed|wp_remote_|curl_|\$wpdb|error_log\(|\bsleep\(|usleep\(|[\'"](free|plus|pro|agency)[\'"]\s*[=!]==/', $src, $rel );
			}
		}
		$this->assertGreaterThanOrEqual( 25, $n );
		$this->assertSame( 1, substr_count( $all, 'wp_remote_request(' ) );
	}

	/**
	 * WP-13b: the voice controller and pipeline CLI follow the Pipeline/ rules; the candidate
	 * builder never names a detector class (it only talks to the registry).
	 *
	 * @covers-req PIP-060
	 * @covers-req TST-170
	 */
	public function test_wp13b_rules() {
		$files = $this->files();
		foreach ( array( 'app/Advisor/Rest/VoiceController.php', 'app/Advisor/Cli/Pipeline_Commands.php' ) as $rel ) {
			$this->assertArrayHasKey( $rel, $files );
			$this->assertDoesNotMatchRegularExpression( '/render_block\(|do_shortcode\(|[\'"]the_content[\'"]|wp_remote_|curl_|\$wpdb|error_log\(|\bsleep\(|[\'"](free|plus|pro|agency)[\'"]\s*[=!]==/', $files[ $rel ], $rel );
		}
		$builder = $files['app/Advisor/Pipeline/Candidate_Builder.php'];
		$seen    = 0;
		foreach ( glob( dirname( __DIR__, 3 ) . '/app/Advisor/Signals/Detectors/*.php' ) as $file ) {
			$class = basename( $file, '.php' );
			if ( in_array( $class, array( 'Registry', 'Detector', 'Detector_Context' ), true ) ) {
				continue;
			}
			++$seen;
			$this->assertStringNotContainsString( $class, $builder, 'Candidate_Builder names ' . $class );
		}
		$this->assertGreaterThanOrEqual( 7, $seen );
	}

	/**
	 * WP-14: generation never writes posts or post meta (the proposed post lives in the suggestion
	 * row), never builds an href from model text, and the new stage files exist.
	 *
	 * @covers-req PIP-110
	 * @covers-req PIP-141
	 * @covers-req TST-170
	 */
	public function test_wp14_generation_rules() {
		$files = $this->files();
		$own   = array( 'Html_To_Blocks', 'Op_Applier_Preview', 'Number_Guard', 'Link_Target_Builder', 'Edit_Validator', 'Post_Blocks', 'Generation_Inputs', 'Archetype_Picker', 'Forbidden_Patterns', 'Newpost_Assembler', 'Verify_Checks', 'Verify_Router', 'Reasoning_Composer', 'Stages/Edit_Stage', 'Stages/Execute_Stage', 'Stages/Outline_Stage', 'Stages/Section_Stage', 'Stages/Verify_Stage', 'Stages/Finalize_Stage' );
		foreach ( $own as $name ) {
			$rel = 'app/Advisor/Pipeline/' . $name . '.php';
			$this->assertArrayHasKey( $rel, $files );
			$this->assertDoesNotMatchRegularExpression( '/wp_insert_post\(|wp_update_post\(|update_post_meta\(|add_post_meta\(|delete_post_meta\(|base64_decode\(/', $files[ $rel ], $rel );
		}
		$this->assertArrayHasKey( 'app/Advisor/Pipeline/Data/banned-phrases.php', $files );
	}

	/**
	 * @covers-req SUG-082
	 * @covers-req SUG-052
	 */
	public function test_wp15a_suggestion_rules() {
		$files = $this->files();
		$own   = array( 'Suggestions/Suggestion', 'Suggestions/SuggestionStateMachine', 'Suggestions/ReasoningSchema', 'Suggestions/Stale_Watcher', 'Suggestions/Upkeep_Tasks', 'Ops/OpSchema', 'Ops/BlockHasher', 'Ops/BlockLocator', 'Ops/OpExecutor', 'Discards/DiscardService' );
		foreach ( $own as $name ) {
			$rel = 'app/Advisor/' . $name . '.php';
			$this->assertArrayHasKey( $rel, $files );
		}
		foreach ( $files as $rel => $src ) {
			if ( 1 !== preg_match( '#^app/Advisor/(Suggestions|Ops|Discards)/#', $rel ) ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/\b(wp_update_post|wp_insert_post|update_post_meta|add_post_meta|delete_post_meta|wp_restore_post_revision|wp_save_post_revision)\s*\(/', $src, $rel );
			$this->assertDoesNotMatchRegularExpression( '/\b(render_block|do_shortcode|do_blocks|wp_oembed_get|error_log|eval|unserialize)\s*\(|the_content|\$wpdb|wp_remote_|curl_/', $src, $rel );
			$this->assertDoesNotMatchRegularExpression( "/'(free|plus|pro|agency)'/", $src, $rel );
			$this->assertDoesNotMatchRegularExpression( '/dpwap|DPWAP|AIAdvisor/', $src, $rel );
		}
		// Only writer of suggestions.status: the state machine (plus WP-14's initial insert).
		foreach ( $files as $rel => $src ) {
			if ( 'app/Advisor/Suggestions/SuggestionStateMachine.php' === $rel || 'app/Advisor/Storage/Repository/SuggestionRepository.php' === $rel ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/(suggestions|repo|s\[\'suggestions\'\])\s*(\)|->)?\s*->\s*transition\s*\(/', $src, $rel );
			$this->assertDoesNotMatchRegularExpression( '/->set_fields\s*\([^;]*[\'"]status[\'"]/', $src, $rel );
		}
		$this->assertMatchesRegularExpression( '/->insert\( \$(row|one) \)/', $files['app/Advisor/Pipeline/Stages/Finalize_Stage.php'] ); // WP-16d: one or two rows per item.
		$this->assertMatchesRegularExpression( '/\$this->repo->transition\(/', $files['app/Advisor/Suggestions/SuggestionStateMachine.php'] );
	}

	public function test_wp15b_apply_rules() {
		$files = $this->files();
		foreach ( array( 'Apply/ApplyService', 'Apply/UndoService', 'Apply/PostLockGuard', 'Apply/RevisionGuard', 'Jobs/RegenerateJob' ) as $name ) {
			$this->assertArrayHasKey( 'app/Advisor/' . $name . '.php', $files );
		}
		$writers = array( 'app/Advisor/Apply/ApplyService.php', 'app/Advisor/Apply/UndoService.php' );
		foreach ( $files as $rel => $src ) {
			if ( 0 === strpos( $rel, 'app/Advisor/Apply/' ) ) {
				if ( 'app/Advisor/Apply/NewPostCreator.php' !== $rel ) { // WP-16a: the one draft creator.
					$this->assertDoesNotMatchRegularExpression( '/\bwp_insert_post\s*\(/', $src, $rel );
				}
				$this->assertDoesNotMatchRegularExpression( '/\b(render_block|do_shortcode|do_blocks|wp_oembed_get|error_log|eval|unserialize|kses_remove_filters)\s*\(|the_content|\$wpdb|wp_remote_|curl_/', $src, $rel );
				$this->assertDoesNotMatchRegularExpression( "/'publish'/", $src, $rel );
				preg_match_all( '/wp_update_post\((.*?)\btrue\s*\)/s', $src, $calls );
				foreach ( $calls[1] as $call ) {
					$this->assertDoesNotMatchRegularExpression( "/'(post_status|post_author|post_date|post_date_gmt|post_name)'/", $call, $rel ); // SUG-055, D-013.
				}
				$this->assertDoesNotMatchRegularExpression( "/'(free|plus|pro|agency)'|can\(\s*'apply'/", $src, $rel );
				$this->assertDoesNotMatchRegularExpression( '/dpwap|DPWAP|AIAdvisor/', $src, $rel );
			}
			if ( 1 === preg_match( '#^app/Advisor/(Jobs|Pipeline|Triggers|Cli)/#', $rel ) ) {
				$this->assertDoesNotMatchRegularExpression( '/ApplyService|UndoService/', $src, $rel );
			}
			if ( ! in_array( $rel, $writers, true ) && 1 === preg_match( '#^app/Advisor/(Apply|Suggestions|Ops|Discards|Jobs/RegenerateJob)#', $rel ) ) {
				$this->assertDoesNotMatchRegularExpression( '/\b(wp_update_post|wp_restore_post_revision|wp_save_post_revision|update_post_meta)\s*\(/', $src, $rel );
			}
		}
		$this->assertStringContainsString( "ALLOWED_NEW_STATUSES = array( 'draft' )", $files['app/Advisor/Apply/ApplyService.php'] );
		$this->assertSame( 2, preg_match_all( '/wp_update_post\(/', $files['app/Advisor/Apply/ApplyService.php'] ) );
	}

	/**
	 * @covers-req SUG-060
	 * @covers-req SUG-120
	 * @covers-req SUG-140
	 * @covers-req SUG-143
	 */
	public function test_wp16a_new_post_rules() {
		$files = $this->files();
		foreach ( array( 'Apply/NewPostCreator', 'Authoring/AuthorResolver', 'Authoring/DisclosureMeta', 'Authoring/DisclosureFilter', 'Images/ImageBrief' ) as $name ) {
			$this->assertArrayHasKey( 'app/Advisor/' . $name . '.php', $files );
		}
		$inserters = array();
		foreach ( $files as $rel => $src ) {
			if ( 0 !== strpos( $rel, 'app/Advisor/' ) ) {
				continue;
			}
			// WP-QA-b: the guarded demo seed (local environment AND BBAI_DEMO only) creates its own demo posts.
			if ( preg_match( '/\bwp_insert_post\s*\(/', $src ) && 'app/Advisor/Cli/DemoCommand.php' !== $rel ) {
				$inserters[] = $rel;
			}
			$this->assertDoesNotMatchRegularExpression( '/\b(wp_insert_user|wp_create_user|register_new_user)\s*\(|\badd_role\s*\(|->set_role\s*\(|->add_cap\s*\(/', $src, $rel );
			if ( 1 === preg_match( '#^app/Advisor/(Apply|Authoring|Images)/#', $rel ) ) {
				$this->assertDoesNotMatchRegularExpression( '/media_handle_sideload|media_sideload_image|download_url\s*\(|_thumbnail_id|<svg|<canvas/', $src, $rel );
				$this->assertDoesNotMatchRegularExpression( "/'post_status'\s*=>\s*'publish'|'(free|plus|pro|agency)'|dpwap|DPWAP/", $src, $rel );
				$this->assertDoesNotMatchRegularExpression( '/\$wpdb|wp_remote_|error_log\s*\(|\beval\s*\(|unserialize\s*\(/', $src, $rel );
			}
			if ( 1 === preg_match( '#^app/Advisor/(Jobs|Pipeline|Triggers|Cli)/#', $rel ) ) {
				$this->assertDoesNotMatchRegularExpression( '/NewPostCreator/', $src, $rel );
			}
		}
		$this->assertSame( array( 'app/Advisor/Apply/NewPostCreator.php' ), $inserters );
		$this->assertSame( 1, preg_match_all( '/wp_insert_post\(/', $files['app/Advisor/Apply/NewPostCreator.php'] ) );
		$this->assertStringContainsString( 'ApplyService::ALLOWED_NEW_STATUSES[0]', $files['app/Advisor/Apply/NewPostCreator.php'] );
		$this->assertDoesNotMatchRegularExpression( "/'post_author'/", $files['app/Advisor/Apply/ApplyService.php'] ); // Edits never touch the author.
		$this->assertDoesNotMatchRegularExpression( "/'post_author'/", $files['app/Advisor/Apply/UndoService.php'] );
	}

	/**
	 * @covers-req SUG-110
	 * @covers-req SUG-112
	 * @covers-req TST-034
	 */
	public function test_wp16b_seo_rules() {
		$files = $this->files();
		foreach ( array( 'Seo/SeoRegistry', 'Seo/YoastAdapter', 'Seo/RankMathAdapter', 'Seo/AioseoAdapter', 'Seo/SeopressAdapter', 'Seo/NullAdapter', 'Seo/OpExecutors', 'Images/AltTextOp' ) as $name ) {
			$this->assertArrayHasKey( 'app/Advisor/' . $name . '.php', $files );
		}
		foreach ( $files as $rel => $src ) {
			$own = 0 === strpos( $rel, 'app/Advisor/Seo/' ) || 'app/Advisor/Images/AltTextOp.php' === $rel;
			if ( ! $own ) {
				$this->assertDoesNotMatchRegularExpression( '/_yoast_wpseo_(title|metadesc|focuskw)|rank_math_(title|description|focus)|_seopress_|_wp_attachment_image_alt/', $src, $rel );
			} else {
				$this->assertDoesNotMatchRegularExpression( "/\\\$wpdb|post_status'|post_author'|post_date'|post_name'|'(free|plus|pro|agency)'|dpwap|DPWAP|wp_remote_|error_log\\s*\\(/", $src, $rel );
			}
			if ( 1 === preg_match( '#^app/Advisor/(Jobs|Triggers)/#', $rel ) ) {
				$this->assertDoesNotMatchRegularExpression( '/Seo\\\\|AltTextOp/', $src, $rel );
			}
			if ( 1 === preg_match( '#^app/Advisor/Cli/#', $rel ) ) {
				// WP-QA-b: the guarded demo seed may store its fake key; it still never applies ops.
				$rx = 'app/Advisor/Cli/DemoCommand.php' === $rel ? '/OpExecutors|AltTextOp/' : '/->set\\(|OpExecutors|AltTextOp/';
				$this->assertDoesNotMatchRegularExpression( $rx, $src, $rel ); // Read-only status only.
			}
		}
	}

	public function test_wp16c_outcome_cache_history_rules() {
		$files = $this->files();
		foreach ( array( 'Outcomes/OutcomeMeasurer', 'Outcomes/OutcomeSummary', 'Cache/CachePurger', 'Suggestions/HistoryQuery' ) as $name ) {
			$this->assertArrayHasKey( 'app/Advisor/' . $name . '.php', $files );
		}
		foreach ( $files as $rel => $src ) {
			$own = 1 === preg_match( '#^app/Advisor/(Outcomes|Cache)/#', $rel ) || 'app/Advisor/Suggestions/HistoryQuery.php' === $rel;
			if ( $own ) {
				// No AI call, no post writes, no direct SQL, no plan-name checks (SUG-170/172/175).
				$this->assertDoesNotMatchRegularExpression( "/Provider|Router|Ledger|wp_update_post|wp_insert_post|update_post_meta|wp_remote_|\\\$wpdb|'(free|plus|pro|agency)'|dpwap|DPWAP/", $src, $rel );
			}
			if ( 1 === preg_match( '#^app/Advisor/(Apply|Pipeline)/#', $rel ) ) {
				$this->assertDoesNotMatchRegularExpression( '/rocket_clean_post|w3tc_flush_post|wpsc_delete_post_cache|litespeed_purge_post/', $src, $rel ); // Purgers live in Cache/ only.
			}
		}
	}

	public function test_wp16d_builder_woo_sensitive_rules() {
		$files = $this->files();
		foreach ( array( 'Ops/PostTypeRules', 'Suggestions/SensitiveTopicRules', 'Apply/ApplyRateNote', 'Pipeline/Builder_Task_Converter' ) as $name ) {
			$this->assertArrayHasKey( 'app/Advisor/' . $name . '.php', $files );
		}
		$lists = 0;
		foreach ( $files as $rel => $src ) {
			// Builder layout meta and WooCommerce product meta are never written (SUG-173/174).
			$this->assertDoesNotMatchRegularExpression( "/(update_post_meta|add_post_meta|delete_post_meta)\\s*\\([^;]*(_elementor_|_et_pb_|_fl_builder_|_bricks_|ct_builder_|'_price'|'_regular_price'|'_sale_price'|'_sku'|'_stock'|_product_attributes)/", $src, $rel );
			$this->assertDoesNotMatchRegularExpression( "/post_type'\\s*=>\\s*'product'/", $src, $rel ); // No product is created.
			$lists += preg_match_all( "/array\\( 'replace_block', 'insert_after', 'delete_block', 'add_internal_link' \\)/", $src );
			if ( 1 === preg_match( '#^app/Advisor/(Ops/PostTypeRules|Suggestions/SensitiveTopicRules|Apply/ApplyRateNote)\\.php$#', $rel ) ) {
				$this->assertDoesNotMatchRegularExpression( "/'(free|plus|pro|agency)'|dpwap|DPWAP|wp_update_post|wp_insert_post|update_post_meta|\\\$wpdb|wp_remote_/", $src, $rel );
			}
		}
		$this->assertSame( 1, $lists, 'The content op list lives in PostTypeRules only.' );
		$this->assertStringContainsString( 'PostTypeRules::allows', $files['app/Advisor/Ops/OpSchema.php'] );
		$this->assertStringContainsString( 'PostTypeRules::allows', $files['app/Advisor/Apply/ApplyService.php'] );
		$this->assertStringContainsString( 'PostTypeRules::filter_payload', $files['app/Advisor/Pipeline/Stages/Finalize_Stage.php'] );
		$this->assertStringContainsString( 'SensitiveTopicRules::new_post_allowed', $files['app/Advisor/Apply/NewPostCreator.php'] );
		$this->assertStringContainsString( 'SensitiveTopicRules::new_post_allowed', $files['app/Advisor/Pipeline/Stages/Plan_Stage.php'] );
	}

	/**
	 * WP-17a: REST never writes posts, meta or SQL itself, never trusts a body post_id, every
	 * permission check goes through Rest\Permissions / BaseController::guard().
	 *
	 * @covers-req JOB-300
	 * @covers-req JOB-402
	 * @covers-req JOB-415
	 */
	public function test_wp17b_runs_settings_status_rules() {
		$files = $this->files();
		$new   = array( 'app/Advisor/Rest/RunsController.php', 'app/Advisor/Rest/SettingsController.php', 'app/Advisor/Rest/Settings_Schema.php', 'app/Advisor/Rest/StatusController.php', 'app/Advisor/Jobs/Run_Control.php' );
		foreach ( $new as $rel ) {
			$this->assertArrayHasKey( $rel, $files );
			$src = $files[ $rel ];
			// No network, no provider call, no publish path, no secret option read, no old names.
			$this->assertDoesNotMatchRegularExpression( '/wp_remote_|wp_safe_remote_|->get\(\s*\'providers\'\s*\)|->send\(|wp_publish_post|wp_insert_post|wp_update_post|PROVIDER_KEYS|GOOGLE_SA\b|GOOGLE_RELAY|\$wpdb|__return_true|dpwap|DPWAP|AIAdvisor/', $src, $rel );
		}
		// Run_Control: status changes only through RunRepository::transition() and the existing action.
		$ctl = $files['app/Advisor/Jobs/Run_Control.php'];
		$this->assertStringContainsString( '$this->runs->transition(', $ctl );
		$this->assertStringContainsString( "do_action( 'bbai_run_status_changed'", $ctl );
		$this->assertDoesNotMatchRegularExpression( '/delete|->purge\(/i', (string) preg_replace( '/\/\*.*?\*\/|\/\/[^\n]*/s', '', $ctl ) );
		foreach ( array( 'RunsController', 'SettingsController', 'StatusController' ) as $c ) {
			$this->assertStringContainsString( "array( Rest\\{$c}::class, 'register_routes' )", $files['app/Advisor/Bootstrap.php'], $c );
		}
	}

	/**
	 * WP-17c: log, diagnostics, report and discard routes never write files, never call out,
	 * and CSV cells use the one escaper (HistoryQuery::csv_cell).
	 *
	 * @covers-req LOG-080
	 * @covers-req SUG-175
	 */
	public function test_wp17c_logs_reports_rules() {
		$files = $this->files();
		$new   = array( 'app/Advisor/Rest/LogsController.php', 'app/Advisor/Rest/DiagnosticsController.php', 'app/Advisor/Rest/ReportsController.php', 'app/Advisor/Rest/DiscardsController.php', 'app/Advisor/Suggestions/ExportQuery.php', 'app/Advisor/Quarantine/QuarantineService.php' );
		foreach ( $new as $rel ) {
			$this->assertArrayHasKey( $rel, $files );
			$this->assertDoesNotMatchRegularExpression( '/file_put_contents|fopen\(|fwrite\(|tmpfile\(|tempnam\(|wp_upload_bits|WP_Filesystem|wp_remote_|wp_safe_remote_|\$wpdb|__return_true|dpwap|DPWAP|AIAdvisor/', $files[ $rel ], $rel );
		}
		$export = $files['app/Advisor/Suggestions/ExportQuery.php'];
		$this->assertStringContainsString( "array( HistoryQuery::class, 'csv_cell' )", $export );
		$this->assertStringNotContainsString( '""', $export, 'no second CSV escaper' );
		$this->assertStringContainsString( 'self::BOM', $files['app/Advisor/Rest/ReportsController.php'] );
		foreach ( array( 'LogsController', 'DiagnosticsController', 'ReportsController', 'DiscardsController' ) as $c ) {
			$this->assertStringContainsString( "array( Rest\\{$c}::class, 'register_routes' )", $files['app/Advisor/Bootstrap.php'], $c );
		}
	}

	public function test_wp17a_rest_rules() {
		$files = $this->files();
		foreach ( array( 'BaseController', 'Permissions', 'Schema', 'SuggestionsController' ) as $name ) {
			$this->assertArrayHasKey( 'app/Advisor/Rest/' . $name . '.php', $files );
		}
		foreach ( $files as $rel => $src ) {
			if ( 0 !== strpos( $rel, 'app/Advisor/Rest/' ) ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/\b(wp_update_post|wp_insert_post|update_post_meta|add_post_meta|delete_post_meta|wp_delete_post|wp_restore_post_revision)\s*\(|\$wpdb|__return_true|dpwap|DPWAP|AIAdvisor|wp_remote_/', $src, $rel );
			$this->assertDoesNotMatchRegularExpression( '/X-WP-Nonce[^\n]*wp_verify_nonce|wp_verify_nonce[^\n]*X-WP-Nonce/', 'app/Advisor/Rest/Permissions.php' === $rel ? '' : $src, $rel ); // One cookie check.
			$this->assertDoesNotMatchRegularExpression( "/\\\$(body|params)\[\s*'post_id'\s*\]/", $src, $rel ); // JOB-415.
		}
		$ctl = $files['app/Advisor/Rest/SuggestionsController.php'];
		$this->assertStringContainsString( 'Permissions::review_post( $row )', $ctl );
		$this->assertStringContainsString( "'rest_request_before_callbacks', array( Rest\\BaseController::class, 'permission_first' )", $files['app/Advisor/Bootstrap.php'] );
		$this->assertDoesNotMatchRegularExpression( '/bulk[_-]?accept|bulk[_-]?apply/i', $ctl ); // D-032.
	}

	public function test_wp17d_abilities_rules() {
		$files = $this->files();
		$abs   = array();
		foreach ( $files as $rel => $src ) {
			if ( 0 === strpos( $rel, 'app/Advisor/Abilities/' ) ) {
				$abs[ $rel ] = $src;
			}
		}
		$this->assertSame( array( 'app/Advisor/Abilities/Ability_Schemas.php', 'app/Advisor/Abilities/Registrar.php' ), array_keys( $abs ) );
		foreach ( $abs as $rel => $src ) {
			$this->assertDoesNotMatchRegularExpression( '/wp_update_post|wp_insert_post|update_post_meta|delete_|rest_do_request|\$wpdb|required_capabilities|destructive\'\s*=>\s*true|wp_remote_|dpwap|DPWAP|AIAdvisor/', $src, $rel );
		}
		$this->assertStringContainsString( 'Abilities\\Registrar::hook();', $files['app/Advisor/Bootstrap.php'] );
		// D-120: the text-key deny-list runs on write and when building the bundle.
		$this->assertStringContainsString( 'TextKeys::strip( $context )', $files['app/Advisor/Logging/Logger.php'] );
		$this->assertStringContainsString( "TextKeys::strip( \$r['context'] )", $files['app/Advisor/Diagnostics/BundleBuilder.php'] );
	}

	public function test_wp17e_notification_rules() {
		$files = $this->files();
		$new   = array( 'app/Advisor/Notifications/Types.php', 'app/Advisor/Notifications/NoticeService.php', 'app/Advisor/Notifications/Center.php', 'app/Advisor/Rest/NoticesController.php' );
		foreach ( $new as $rel ) {
			$this->assertArrayHasKey( $rel, $files );
			$this->assertDoesNotMatchRegularExpression( '/wp_mail|\$wpdb|wp_remote_|wp_safe_remote_|post_content|wp_update_post|wp_insert_post|__return_true|dpwap|DPWAP|AIAdvisor|X-DPWAP/', $files[ $rel ], $rel );
		}
		$this->assertDoesNotMatchRegularExpression( '/emailed_gmt/', $files['app/Advisor/Notifications/NoticeService.php'] . $files['app/Advisor/Notifications/Center.php'], 'email is WP-17f' );
		$this->assertStringContainsString( "do_action( 'bbai_notice_created', \$stored )", $files['app/Advisor/Notifications/NoticeService.php'] );
		$this->assertStringContainsString( "wp_validate_redirect(", $files['app/Advisor/Notifications/NoticeService.php'] );
		$this->assertStringContainsString( "'X-BBAI-Unread'", $files['app/Advisor/Rest/NoticesController.php'] );
		$this->assertStringContainsString( "array( Rest\\NoticesController::class, 'register_routes' )", $files['app/Advisor/Bootstrap.php'] );
		$this->assertStringContainsString( 'Notifications\\Center::register();', $files['app/Advisor/Bootstrap.php'] );
	}

	public function test_wp17f_email_rules() {
		$files = $this->files();
		$new   = array( 'app/Advisor/Notifications/Mailer.php', 'app/Advisor/Notifications/Email/Recipients.php', 'app/Advisor/Notifications/Email/DigestBuilder.php', 'app/Advisor/Notifications/Email/CriticalMailer.php', 'app/Advisor/Notifications/Email/Scheduler.php', 'app/Advisor/Rest/NotificationPrefsController.php', 'app/Advisor/Templates/digest.txt.php', 'app/Advisor/Templates/critical.txt.php', 'app/Advisor/Templates/test.txt.php' );
		foreach ( $new as $rel ) {
			$this->assertArrayHasKey( $rel, $files, $rel );
			$this->assertDoesNotMatchRegularExpression( '/\$wpdb|wp_remote_|wp_safe_remote_|post_content|reasoning|wp_update_post|wp_insert_post|__return_true|admin_email|<img|http:\/\/|dpwap|DPWAP|AIAdvisor|AI Content Automator/', $files[ $rel ], $rel );
		}
		foreach ( $files as $rel => $src ) {
			if ( 'app/Advisor/Notifications/Mailer.php' !== $rel ) {
				$this->assertDoesNotMatchRegularExpression( '/\bwp_mail\s*\(/', $src, $rel . ': only Mailer calls wp_mail' );
			}
		}
		$this->assertStringContainsString( "remove_filter( 'wp_mail_content_type'", $files['app/Advisor/Notifications/Mailer.php'] );
		$this->assertStringContainsString( "'bbai_email_enabled'", $files['app/Advisor/Notifications/Mailer.php'] );
		$this->assertStringContainsString( 'Notifications\\Email\\Scheduler::register();', $files['app/Advisor/Bootstrap.php'] );
		$this->assertStringContainsString( "array( Rest\\NotificationPrefsController::class, 'register_routes' )", $files['app/Advisor/Bootstrap.php'] );
	}

	public function test_wp18a_admin_rules() {
		$files = $this->files();
		$root  = dirname( __DIR__, 3 );
		foreach ( array( 'Menu', 'Assets', 'PageFrame', 'AdminBar', 'Redirects' ) as $name ) {
			$rel = 'app/Advisor/Admin/' . $name . '.php';
			$this->assertArrayHasKey( $rel, $files, $rel );
			$this->assertDoesNotMatchRegularExpression( '/\$wpdb|wp_remote_|wp_safe_remote_|wp_create_nonce|admin_notices|localStorage|fonts\.googleapis|cdn\.|unpkg|jsdelivr|dpwap|DPWAP|AIAdvisor|AI Automator|AI Content Automator/', $files[ $rel ], $rel );
		}
		$this->assertStringContainsString( 'Admin\\Menu::register();', $files['app/Advisor/Bootstrap.php'] );
		$this->assertStringContainsString( "'rtl', 'replace'", $files['app/Advisor/Admin/Assets.php'] );
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/app/Advisor/assets/src', \FilesystemIterator::SKIP_DOTS ) );
		$n  = 0;
		foreach ( $it as $f ) {
			if ( 'js' !== $f->getExtension() || false !== strpos( $f->getPathname(), '/test/' ) ) {
				continue;
			}
			++$n;
			$src = (string) file_get_contents( $f->getPathname() );
			$this->assertDoesNotMatchRegularExpression( '/localStorage|sessionStorage|\bfetch\s*\(|XMLHttpRequest|https?:\/\/|dpwap|DPWAP|AIAdvisor|AI Automator|AI Content Automator/', $src, $f->getPathname() );
		}
		$this->assertGreaterThan( 10, $n );
	}

	public function test_wp18b_setup_rules() {
		$root  = dirname( __DIR__, 3 ) . '/app/Advisor/assets/src/';
		$read  = static function ( string $rel ) use ( $root ): string {
			return (string) file_get_contents( $root . $rel );
		};
		$tasks = array( 'TaskConsent', 'TaskGoogle', 'TaskAi', 'TaskVoice', 'TaskBudget', 'TaskEstimate', 'TaskFinish' );
		foreach ( $tasks as $t ) {
			$this->assertFileExists( $root . 'screens/setup/tasks/' . $t . '.js', $t );
		}
		// Secrets stay in component state: the store never names a key or service-account field.
		$this->assertDoesNotMatchRegularExpression( '/api_key|private_key|\bjson\b/', $read( 'store/index.js' ) );
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . 'screens/setup', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( 'js' !== $f->getExtension() || false !== strpos( $f->getPathname(), '/test/' ) ) {
				continue;
			}
			$src = (string) file_get_contents( $f->getPathname() );
			if ( 'TaskAi.js' !== $f->getFilename() ) {
				$this->assertStringNotContainsString( 'api_key', $src, $f->getPathname() );
			}
			$this->assertDoesNotMatchRegularExpression( '/console\.|dangerouslySetInnerHTML/', $src, $f->getPathname() );
		}
		$ai = $read( 'screens/setup/tasks/TaskAi.js' );
		$this->assertStringContainsString( 'type="password"', $ai );
		$this->assertStringContainsString( "setKey( '' );", $ai );
		$list = $read( 'screens/setup/Checklist.js' );
		foreach ( array( 'aria-expanded', 'aria-controls', 'aria-describedby', 'role="region"', 'aria-live="polite"' ) as $needle ) {
			$this->assertStringContainsString( $needle, $list, $needle );
		}
		$this->assertStringContainsString( "BANNER_SCREENS = [ 'review', 'settings', 'logs' ]", $read( 'shell/Shell.js' ) );
	}

	public function test_wp18d_settings_rules() {
		$root = dirname( __DIR__, 3 ) . '/app/Advisor/assets/src/screens/settings/';
		$ids  = array( 'conn', 'budget', 'trig', 'auth', 'voice', 'rules', 'notifications', 'plan', 'tours' );
		$reg  = (string) file_get_contents( $root . 'sections/index.js' );
		foreach ( $ids as $id ) {
			$this->assertStringContainsString( "id: '" . $id . "'", $reg, $id );
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( 'js' !== $f->getExtension() || false !== strpos( $f->getPathname(), '/test/' ) ) {
				continue;
			}
			$src = (string) file_get_contents( $f->getPathname() );
			// No email addresses from user lists, no raw HTML, no console, no browser storage.
			$this->assertDoesNotMatchRegularExpression( '/user_email|localStorage|sessionStorage|console\.|dangerouslySetInnerHTML/', $src, $f->getPathname() );
			if ( 'Connections.js' !== $f->getFilename() ) {
				$this->assertStringNotContainsString( 'api_key', $src, $f->getPathname() );
			}
			if ( false !== strpos( $src, '/wp/v2/users' ) ) {
				$this->assertStringContainsString( 'context=view', $src, $f->getPathname() );
			}
		}
		$frame = (string) file_get_contents( $root . 'Settings.js' );
		foreach ( array( 'beforeunload', 'aria-labelledby', 'last_section' ) as $needle ) {
			$this->assertStringContainsString( $needle, $frame, $needle );
		}
		$this->assertStringContainsString( 'role="region"', (string) file_get_contents( $root . 'SaveBar.js' ) );
		$this->assertStringContainsString( 'aria-orientation="vertical"', (string) file_get_contents( $root . 'SidebarNav.js' ) );
	}

	public function test_wp19a_review_rules() {
		$root = dirname( __DIR__, 3 ) . '/app/Advisor/assets/src/screens/review/';
		foreach ( array( 'Screen', 'Workspace', 'Toolbar', 'QueuePanel', 'ListView', 'BulkDiscardDialog', 'ShortcutDialog', 'useShortcuts', 'util' ) as $name ) {
			$this->assertFileExists( $root . $name . '.js', $name );
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( 'js' !== $f->getExtension() || false !== strpos( $f->getPathname(), '/test/' ) ) {
				continue;
			}
			$src = (string) file_get_contents( $f->getPathname() );
			// No bulk accept (D-032), no raw HTML, no browser storage, no raw fetch. WP-19c: the single
			// apply call lives only in decisions.js (test_wp19c_review_rules).
			$apply = 'decisions.js' === $f->getFilename() ? '' : '|\/apply';
			$this->assertDoesNotMatchRegularExpression( '/bulk-accept|bulk_accept|Accept selected|\/accept' . $apply . '|dangerouslySetInnerHTML|localStorage|sessionStorage|[^.]fetch\(/', $src, $f->getPathname() );
		}
		$dialog = (string) file_get_contents( $root . 'BulkDiscardDialog.js' );
		$this->assertStringContainsString( "CONFIRM_WORD = 'DISCARD'", $dialog );
		$this->assertStringContainsString( 'role="listbox"', (string) file_get_contents( $root . 'QueuePanel.js' ) );
	}

	/**
	 * WP-19b: suggestion detail renders model markup only through the safe renderer; no image
	 * source from markup; the AI refine tab is not rendered (D-038).
	 */
	public function test_wp19b_review_rules() {
		$root = dirname( __DIR__, 3 ) . '/app/Advisor/assets/src/';
		foreach ( array( 'Canvas', 'ChangeCard', 'BlockDiff', 'safeMarkup', 'wordDiff', 'Sidebar', 'Evidence', 'NeedsInput', 'NewPostPreview' ) as $name ) {
			$this->assertFileExists( $root . 'screens/review/' . $name . '.js', $name );
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( 'js' !== $f->getExtension() ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/dangerouslySetInnerHTML|\.innerHTML\s*=/', (string) file_get_contents( $f->getPathname() ), $f->getPathname() );
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . 'screens/review/', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( 'js' !== $f->getExtension() || false !== strpos( $f->getPathname(), '/test/' ) ) {
				continue;
			}
			$src = (string) file_get_contents( $f->getPathname() );
			$this->assertDoesNotMatchRegularExpression( '/console\.(log|info|debug)|\bsrc\s*[:=]|<img\b|\'AI refine\'/', $src, $f->getPathname() );
		}
		$safe = (string) file_get_contents( $root . 'screens/review/safeMarkup.js' );
		$this->assertStringContainsString( 'DOMParser', $safe );
		$this->assertStringContainsString( "'bbai-safe__img'", $safe );
	}

	/**
	 * WP-19c: the undo token never reaches the store, apply always sends base_hash, task-done
	 * only {done:true}, no "Clear all discards" control (no REST route).
	 */
	public function test_wp19c_review_rules() {
		$root = dirname( __DIR__, 3 ) . '/app/Advisor/assets/src/';
		foreach ( array( 'DecisionBar', 'ApplyDialog', 'DiscardMenu', 'RegeneratePopover', 'ManualTask', 'UndoApplied', 'decisions' ) as $name ) {
			$this->assertFileExists( $root . 'screens/review/' . $name . '.js', $name );
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( 'js' !== $f->getExtension() || false !== strpos( $f->getPathname(), '/test/' ) ) {
				continue;
			}
			$src = (string) file_get_contents( $f->getPathname() );
			$this->assertDoesNotMatchRegularExpression( '/undo_token[^\n]*(dispatch|setReview|setArgs|DETAIL_PATCH)|(dispatch|setReview|setArgs)\([^\n]*token/', $src, $f->getPathname() );
			$this->assertDoesNotMatchRegularExpression( '/Clear all discards/i', $src, $f->getPathname() );
			if ( false !== strpos( $src, '/apply`' ) ) {
				$this->assertMatchesRegularExpression( '/base_hash: baseHash/', $src, $f->getPathname() );
			}
		}
		$dec = (string) file_get_contents( $root . 'screens/review/decisions.js' );
		$this->assertSame( 1, preg_match_all( '/\/apply`/', $dec ) );
		$this->assertMatchesRegularExpression( '/if \( ! baseHash \)/', $dec );
		$this->assertSame( 1, preg_match_all( '/task-done/', $dec ) );
		$this->assertMatchesRegularExpression( '/task-done`, \{ done: true \}/', $dec );
		$bar = (string) file_get_contents( $root . 'screens/review/DecisionBar.js' );
		$this->assertMatchesRegularExpression( '/useState\( null \);/', $bar );
		$this->assertStringContainsString( 'token: String( d.undo_token )', $bar );
	}

	public function test_wp19d_rules() {
		$root = dirname( __DIR__, 3 ) . '/app/Advisor/';
		foreach ( array( 'ReviewNav', 'Results', 'History', 'ExportButton' ) as $name ) {
			$this->assertFileExists( $root . 'assets/src/screens/review/' . $name . '.js', $name );
		}
		foreach ( glob( $root . 'assets/src/screens/review/*.js' ) as $f ) {
			$this->assertDoesNotMatchRegularExpression( '/caused|thanks to|because of/i', (string) file_get_contents( $f ), $f );
		}
		$exp = (string) file_get_contents( $root . 'assets/src/screens/review/ExportButton.js' );
		$this->assertDoesNotMatchRegularExpression( '/dispatch|setSlice|SLICE_DONE|STORE_NAME/', $exp, 'export body never enters the store' );
		$this->assertStringContainsString( 'saveBlob( blob, filename )', $exp );
		$status = (string) file_get_contents( $root . 'Rest/StatusController.php' );
		preg_match( '/function insights_data\(\).*?\n\t}\n/s', $status, $m );
		$this->assertNotEmpty( $m );
		$this->assertStringNotContainsString( 'PostRef', $m[0], 'titles never go into the shared insights cache' );
	}

	/**
	 * WP-19e: tours use `data-bbai-tour` only, keep no browser storage, and every target id in
	 * a tour definition exists in some screen file.
	 */
	/**
	 * WP-20c: the Plans UI. Plan and upgrade copy lives only in the Plans section, the plan meter and the
	 * shared plan table files; no control is disabled for a plan reason; no plan name or plan id is written in
	 * JS (labels come from the resolver); the trial wording lives in one PHP place the owner can edit.
	 *
	 * @covers-req LIC-004
	 * @covers-req LIC-090
	 * @covers-req LIC-091
	 * @covers-req AC-11-G
	 */
	public function test_wp20c_upsell_rules() {
		$src   = dirname( __DIR__, 3 ) . '/app/Advisor/assets/src';
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $src, \FilesystemIterator::SKIP_DOTS ) );
		$files = array();
		foreach ( $it as $f ) {
			$rel = substr( $f->getPathname(), strlen( $src ) + 1 );
			if ( 'js' === $f->getExtension() && false === strpos( $rel, '/test/' ) && 'jest-setup.js' !== $rel ) {
				$files[ $rel ] = (string) preg_replace( array( '#/\*.*?\*/#s', '#^\s*//.*$#m' ), '', (string) file_get_contents( $f->getPathname() ) );
			}
		}
		$this->assertNotEmpty( $files );
		// The only files that may carry plan and upgrade copy (the scan allow-list needs no entry: none holds a scanned word).
		$allowed = array( 'shell/plans/PlanSummary.js', 'shell/plans/PlansTable.js', 'shell/plans/util.js', 'screens/settings/sections/Plan.js' );
		$copy    = '/Compare plans|higher plan raises|Check licence again|See plan options|free 14-day|Manage account/';
		foreach ( $files as $rel => $code ) {
			if ( ! in_array( $rel, $allowed, true ) ) {
				$this->assertDoesNotMatchRegularExpression( $copy, $code, $rel . ' carries plan or upgrade copy' );
			}
			if ( 'screens/setup/Checklist.js' !== $rel ) { // The one scan allow-list line: "unlock once Google and an AI service are connected" (not a plan prompt).
				$this->assertDoesNotMatchRegularExpression( '/upgrade to unlock|upgrade now|go pro|unlock/i', $code, $rel . ' (scan words)' );
			}
			$this->assertDoesNotMatchRegularExpression( '/[\'"](?:Plus|Pro|Agency)[\'"]/', $code, $rel . ' writes a plan name' );
			$this->assertDoesNotMatchRegularExpression( '/[=!]==?\s*[\'"](?:plus|pro|agency)[\'"]|\b(?:86342|86347|86349|86351)\b/', $code, $rel . ' branches on a plan or holds a plan id' );
			$this->assertDoesNotMatchRegularExpression( '/disabled\s*=\s*\{[^}]*(?:plan|trial|premium|upgrade|entitle|licen[cs]e)/i', $code, $rel . ' disables a control for a plan reason' );
			$this->assertDoesNotMatchRegularExpression( '/localStorage|sessionStorage|dangerouslySetInnerHTML/', $code, $rel );
		}
		foreach ( array( 'shell/plans/PlanSummary.js', 'shell/plans/PlansTable.js', 'screens/settings/sections/Plan.js' ) as $rel ) {
			$this->assertDoesNotMatchRegularExpression( '/\bdisabled\b/', $files[ $rel ], $rel . ' has no disabled control' );
		}
		// Trial wording: one PHP place (owner approval pending), sent only when the SDK says the trial is available.
		$root = dirname( __DIR__, 3 ) . '/app/Advisor';
		$php  = $this->files();
		foreach ( $php as $rel => $code ) {
			if ( 'app/Advisor/Rest/StatusController.php' !== $rel ) {
				$this->assertStringNotContainsString( 'Start the free 14-day Pro trial', $code, $rel );
			}
		}
		$ctl = $php['app/Advisor/Rest/StatusController.php'];
		$this->assertStringContainsString( 'OWNER APPROVAL NEEDED', $ctl );
		$this->assertStringContainsString( "\$avail ? __( 'Start the free 14-day Pro trial'", $ctl );
		$this->assertFalse( \BuddyBot\Advisor\Licensing\Plans_Payload::PRICES_APPROVED, 'display prices stay off until the owner approves them' );
		$this->assertFalse( \BuddyBot\Advisor\Licensing\Plans_Payload::TRIAL_APPROVED, 'trial wording stays off until Manvir approves it' );
		$this->assertStringContainsString( '$approved && null !== $client', $ctl );
		$this->assertFileExists( $root . '/Licensing/Plans_Payload.php' );
	}

	/**
	 * WP-20b: the premium split. Premium files exist only under the suffix and register only through the
	 * capability registry; shared code never names a premium class; the single guarded call lives in
	 * Licensing\Premium_Gate; the premium files hold no network call of their own and no upsell text.
	 *
	 * @covers-req LIC-036
	 * @covers-req LIC-038
	 * @covers-req PIP-223
	 */
	public function test_wp20b_premium_rules() {
		$root  = dirname( __DIR__, 3 );
		$files = $this->files();
		foreach ( self::PREMIUM_FILES as $rel ) {
			$this->assertArrayHasKey( $rel, $files, $rel . ' exists' );
		}
		$suffixed = array_keys( array_filter( $files, static fn( $rel ) => false !== strpos( $rel, '__premium_only' ), ARRAY_FILTER_USE_KEY ) );
		sort( $suffixed );
		$expected = self::PREMIUM_FILES;
		sort( $expected );
		$this->assertSame( $expected, $suffixed, 'the premium file list is closed' );

		$names = '/\b(Multi_Provider_Router|Content_Decay|Cannibalisation|Yoy|Webhook_Notifier|Client_Digest)\b/';
		foreach ( $files as $rel => $src ) {
			if ( in_array( $rel, self::PREMIUM_FILES, true ) ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( $names, $src, $rel . ' names a premium class' );
			if ( 'app/Advisor/Licensing/Premium_Gate.php' !== $rel ) {
				$this->assertStringNotContainsString( '__premium_only', $src, $rel );
				$this->assertStringNotContainsString( 'Premium_Loader', $src, $rel );
			}
		}
		// The gate: one guarded block, nothing else names a premium path.
		$gate = $files['app/Advisor/Licensing/Premium_Gate.php'];
		$this->assertSame( 1, preg_match_all( '/if \( bbai_fs\(\)->can_use_premium_code__premium_only\(\) \) \{/', $gate ) );
		$this->assertSame( 1, substr_count( $files['app/Advisor/Bootstrap.php'], 'Licensing\\Premium_Gate::load();' ) );

		// Every feature the loader registers is a plans.php feature key; each registers through the registry.
		$plans  = require $root . '/app/Advisor/Licensing/plans.php';
		$loader = $files['app/Advisor/Premium/Loader__premium_only.php'];
		$this->assertSame( 4, substr_count( $loader, '$registry->register(' ), 'router, webhook, digest and the detector loop' );
		foreach ( array( 'multi_provider', 'webhook_notifications', 'client_reports', 'detector.content_decay', 'detector.cannibalisation', 'detector.yoy' ) as $id ) {
			$this->assertArrayHasKey( $id, $plans['plans']['agency']['features'], $id );
			$this->assertStringContainsString( "'" . $id . "'", $loader, $id );
			$this->assertFalse( $plans['plans']['free']['features'][ $id ], $id . ' is off on free' );
		}
		foreach ( self::PREMIUM_FILES as $rel ) {
			$src = $files[ $rel ];
			$this->assertDoesNotMatchRegularExpression( '/\b(wp_remote_\w+|curl_\w+|wp_mail)\s*\(/', $src, $rel . ' has no network or mail call of its own' );
			$this->assertDoesNotMatchRegularExpression( '/upgrade to unlock|upgrade now|go pro|unlock/i', $src, $rel . ' has no upsell text' );
			$this->assertDoesNotMatchRegularExpression( '/sk_[A-Za-z0-9_]{8,}|api_token|secret_key|8634[2-9]|86351/', $src, $rel );
			if ( 'app/Advisor/Premium/Loader__premium_only.php' !== $rel ) {
				$this->assertDoesNotMatchRegularExpression( '/\badd_(action|filter)\s*\(/', $src, $rel . ' registers through the loader and the registry only' );
			}
		}
		$this->assertStringContainsString( "'service' => 'webhook'", $files['app/Advisor/Notifications/Webhook_Notifier__premium_only.php'] );
		$this->assertStringContainsString( '->request(', $files['app/Advisor/Notifications/Webhook_Notifier__premium_only.php'] );
		// The scripts exist and the harness runs the free step.
		foreach ( array( 'bin/check-free-build.sh', 'bin/scan-free-zip.sh', 'bin/lib/strip-premium.php', 'bin/lib/scan-free.php' ) as $script ) {
			$this->assertFileExists( $root . '/' . $script );
		}
		$this->assertStringContainsString( 'record free ', (string) file_get_contents( $root . '/bin/harness.sh' ) );
	}

	/**
	 * WP-20a: the SDK accessor only in the Licensing SDK files, no plan IDs, no secret, no paying/plan
	 * checks outside FreemiusClient, SDK version pinned, no email from Licensing.
	 *
	 * @covers-req LIC-032
	 * @covers-req LIC-033
	 * @covers-req LIC-039
	 * @covers-req NFR-038
	 */
	public function test_wp20a_freemius_rules() {
		$root  = dirname( __DIR__, 3 );
		$files = $this->files();
		$this->assertArrayNotHasKey( 'app/Advisor/Licensing/freemius/start.php', $files, 'vendored SDK skipped by the grep walk' );
		$this->assertFileExists( $root . '/app/Advisor/Licensing/freemius/start.php' );
		$this->assertStringContainsString( "\$this_sdk_version = '2.13.5';", file_get_contents( $root . '/app/Advisor/Licensing/freemius/start.php' ) );
		$this->assertFileDoesNotExist( $root . '/app/Advisor/Licensing/freemius/README.md' );
		$callers = array( 'app/Advisor/Licensing/Freemius.php', 'app/Advisor/Licensing/FreemiusClient.php', 'app/Advisor/Licensing/Refresh.php', 'app/Advisor/Licensing/Premium_Gate.php' ); // WP-20b: the gate holds the one premium-suffix call.
		foreach ( $files as $rel => $src ) {
			if ( ! in_array( $rel, $callers, true ) ) {
				$this->assertDoesNotMatchRegularExpression( '/\bbbai_fs\s*\(/', $src, $rel . ' calls the SDK accessor' );
			}
			if ( 'app/Advisor/Licensing/FreemiusClient.php' !== $rel ) {
				$this->assertDoesNotMatchRegularExpression( '/is_plan\(|is_paying\(/', $src, $rel );
			}
			if ( ! in_array( $rel, array( 'app/Advisor/Licensing/FreemiusClient.php', 'app/Advisor/Licensing/Premium_Gate.php' ), true ) ) {
				$this->assertDoesNotMatchRegularExpression( '/can_use_premium_code__premium_only/', $src, $rel );
			}
			$this->assertDoesNotMatchRegularExpression( '/8634[2-9]|86351/', $src, $rel . ' plan id' );
			$this->assertDoesNotMatchRegularExpression( '/sk_[A-Za-z0-9]{24,}|secret_key|api_token/', $src, $rel . ' secret' );
			if ( 0 === strpos( $rel, 'app/Advisor/Licensing/' ) ) {
				$this->assertStringNotContainsString( 'wp_mail', $src, $rel );
				$this->assertDoesNotMatchRegularExpression( '/dpwap|AIAdvisor|AI Automator|The automator/i', $src, $rel );
			}
		}
		$sdk = $files['app/Advisor/Licensing/FreemiusSdk.php'];
		$this->assertStringContainsString( "PRODUCT_ID  = '48886'", $sdk );
		$this->assertMatchesRegularExpression( "/PUBLIC_KEY  = 'pk_[A-Za-z0-9]+'/", $sdk );
		$this->assertStringContainsString( "'premium_suffix'      => 'Premium'", $sdk );
		$this->assertStringNotContainsString( "'Pro'", $sdk );
		$this->assertStringContainsString( 'Your trial has ended. BuddyBot continues with the free plan.', $files['app/Advisor/Support/ErrorCatalogue.php'] );
		$this->assertSame( 1, substr_count( $files['app/Advisor/Bootstrap.php'], "\t\tLicensing\\FreemiusSdk::init();\n" ) );
	}

	public function test_wp19e_tour_rules() {
		$src     = dirname( __DIR__, 3 ) . '/app/Advisor/assets/src/';
		$sources = array();
		$it      = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $src, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			$path = $file->getPathname();
			if ( '.js' !== substr( $path, -3 ) || false !== strpos( $path, '/test/' ) ) {
				continue;
			}
			$sources[ $path ] = (string) file_get_contents( $path );
		}
		$this->assertNotEmpty( $sources );
		$targets = array();
		foreach ( $sources as $path => $code ) {
			$this->assertStringNotContainsString( 'data-dpwap-tour', $code, $path );
			if ( preg_match( '#/(shell/(Tour|useTour)|screens/[a-z]+/tour)\.js$#', $path ) ) {
				$this->assertDoesNotMatchRegularExpression( '/localStorage|sessionStorage|document\.cookie/', $code, $path );
			}
			if ( preg_match( '#/screens/[a-z]+/tour\.js$#', $path ) ) {
				preg_match_all( "/target: '([a-z-]+)'/", $code, $m );
				$targets = array_merge( $targets, $m[1] );
			}
		}
		$this->assertCount( 22, array_unique( $targets ), 'targets of the seven tours (SRS 09 section 8)' );
		foreach ( array_unique( $targets ) as $target ) {
			$found = false;
			foreach ( $sources as $path => $code ) {
				if ( preg_match( '#/tour\.js$#', $path ) || false === strpos( $code, 'data-bbai-tour' ) ) {
					continue;
				}
				if ( false !== strpos( $code, '"' . $target . '"' ) || false !== strpos( $code, "'" . $target . "'" ) ) {
					$found = true;
					break;
				}
			}
			$this->assertTrue( $found, 'tour target present in a screen: ' . $target );
		}
	}

	/**
	 * WP-QA-b: the demo seed is guarded (local/development AND BBAI_DEMO), writes no raw SQL and
	 * the visual runner seeds only through the shots site's wp-cli helper.
	 */
	public function test_wpqab_demo_seed_guard() {
		$root = dirname( __DIR__, 3 );
		$src  = (string) file_get_contents( $root . '/app/Advisor/Cli/DemoCommand.php' );
		$this->assertStringContainsString( "defined( 'BBAI_DEMO' )", $src );
		$this->assertStringContainsString( "array( 'local', 'development' )", $src );
		$this->assertDoesNotMatchRegularExpression( '/\$wpdb|wp_remote_|wp_mail\s*\(|ApplyService|OpExecutor/', $src );
		$this->assertSame( 2, substr_count( $src, '$why = self::refusal();' ), 'seed and clear both refuse first' );
		$runner = (string) file_get_contents( $root . '/tests/visual/shots.mjs' );
		$this->assertStringContainsString( 'wpshots bbai demo seed', $runner );
		$this->assertStringNotContainsString( 'wpbb', $runner );
	}

	/**
	 * WP-QA-a: the visual QA runner (tests/visual) never ships, holds no credentials and
	 * keeps the screenshot site's login outside the plugin.
	 */
	/**
	 * WP-QA-d5: accent blues only as tokens in shell.scss (follow the admin colour scheme).
	 */
	public function test_wpqad5_no_hardcoded_accent() {
		$src  = dirname( __DIR__, 3 ) . '/app/Advisor/assets/src';
		$hits = array();
		$it   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $src, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			$path = $f->getPathname();
			if ( ! preg_match( '/\.(js|scss)$/', $path ) || false !== strpos( $path, '/test/' ) ) {
				continue;
			}
			foreach ( file( $path ) as $n => $line ) {
				if ( preg_match( '/#(2271b1|135e96|0a4b78|3858e9|2145e6|f0f6fc|f0f6ff|c5d9ed)\b|rgba\(\s*34,\s*113,\s*177/i', $line ) && false === strpos( $line, '--bbai-accent' ) ) {
					$hits[] = substr( $path, strlen( $src ) + 1 ) . ':' . ( $n + 1 );
				}
			}
		}
		$this->assertSame( array(), $hits, 'Hard-coded accent colour; use var(--bbai-accent*)' );
	}

	public function test_wpqaa_visual_runner_not_shipped() {
		$root  = dirname( __DIR__, 3 );
		$lines = array_map( 'trim', file( $root . '/.distignore' ) );
		$this->assertTrue( (bool) array_intersect( array( 'tests', '/tests', 'tests/', 'tests/visual' ), $lines ), '.distignore excludes tests/visual' );
		$files = glob( $root . '/tests/visual/*' );
		$this->assertNotEmpty( $files );
		foreach ( $files as $file ) {
			$src = (string) file_get_contents( $file );
			$this->assertDoesNotMatchRegularExpression( '/(password|passwd)\s*[=:]\s*[\'"]?[A-Za-z0-9]{8,}/i', $src, 'no inline password: ' . basename( $file ) );
			$this->assertStringNotContainsString( 'buddybot_dev', $src, 'runner never targets the dev DB: ' . basename( $file ) );
		}
		$runner = (string) file_get_contents( $root . '/tests/visual/shots.mjs' );
		$this->assertStringContainsString( 'shots-login.txt', $runner );
		$this->assertStringContainsString( 'route.abort()', $runner, 'no external network' );
		$this->assertStringContainsString( 'caffeinate -dimsu', (string) file_get_contents( $root . '/tests/visual/run.sh' ) );
	}

	/**
	 * WP-QA-copy (part a): wording guard for Setup, Overview and the tours. Retired words and the
	 * old button names must not return (D-163).
	 */
	public function test_wpqacopy_a_setup_overview_tours_wording() {
		$src   = dirname( __DIR__, 3 ) . '/app/Advisor/assets/src';
		$files = array_merge(
			glob( $src . '/screens/setup/*.js' ),
			glob( $src . '/screens/setup/tasks/*.js' ),
			glob( $src . '/screens/overview/*.js' ),
			glob( $src . '/screens/*/tour.js' ),
			array( $src . '/shell/RunProgress.js', $src . '/shell/ResumeBanner.js' )
		);
		$this->assertNotEmpty( $files );
		$banned = '/What happens next:|Save this step|Cancel run|Cancel this run|first analysis|Run first analysis|the automator|AI Content Automator|\bideas?\b|robot login|Monthly cap|in five stages/i';
		foreach ( $files as $file ) {
			$code = (string) preg_replace( '#/\*.*?\*/#s', '', (string) file_get_contents( $file ) ); // Strings only: comments may name the old wording.
			$this->assertDoesNotMatchRegularExpression( $banned, $code, basename( dirname( $file ) ) . '/' . basename( $file ) );
		}
	}

	/**
	 * WP-QA-copy part b: Settings, Connections, Budget and the shell keep the approved wording.
	 */
	public function test_wpqacopy_b_settings_shell_wording() {
		$src   = dirname( __DIR__, 3 ) . '/app/Advisor/assets/src';
		$files = array_merge(
			glob( $src . '/screens/settings/*.js' ),
			glob( $src . '/screens/settings/sections/*.js' ),
			array( $src . '/shell/ErrorBoundary.js', $src . '/shell/SessionExpired.js', $src . '/shell/PostLink.js', $src . '/api/client.js' )
		);
		$this->assertNotEmpty( $files );
		$banned = '/\bideas?\b|the automator|We could not|Per run \(|Dry-run estimate|walkthrough|fake people|Economy quality|Save email settings|formatted \(HTML\)|Per (day|month) \(US|in scope/i';
		foreach ( $files as $file ) {
			$code = (string) preg_replace( array( '#/\*.*?\*/#s', '#^\s*//.*$#m' ), '', (string) file_get_contents( $file ) ); // Strings only: comments may name the old wording.
			$this->assertDoesNotMatchRegularExpression( $banned, $code, basename( dirname( $file ) ) . '/' . basename( $file ) );
		}
	}

	/**
	 * WP-QA-copy part c1: Review, Results, History and Logs keep the agreed wording (D-163, D-168).
	 */
	public function test_wpqacopy_c1_review_results_history_logs_wording() {
		$src   = dirname( __DIR__, 3 ) . '/app/Advisor/assets/src';
		$files = array_merge(
			glob( $src . '/screens/review/*.js' ),
			glob( $src . '/screens/logs/*.js' ),
			array( $src . '/store/detail.js' )
		);
		$this->assertNotEmpty( $files );
		$banned = '/Discarded idea|Discard this idea|different ideas|new ideas|first ideas|Idea discarded|Discarded ideas|a different idea|the automator|We could not|We have no|We never|We do not|in queue|Finished with problems|\'Finished\'|\'Stopped\'|measured change|Change kind|Newest measured|Oldest measured|real numbers|no monthly cap|at most %2|Show me where/i';
		foreach ( $files as $file ) {
			$code = (string) preg_replace( array( '#/\*.*?\*/#s', '#^\s*//.*$#m' ), '', (string) file_get_contents( $file ) ); // Strings only: comments may name the old wording.
			$this->assertDoesNotMatchRegularExpression( $banned, $code, basename( dirname( $file ) ) . '/' . basename( $file ) );
		}
	}

	/**
	 * WP-QA-copy part c2: no "automator" wording in any user-facing string (PHP or JS), the notification
	 * and email wording, and the repair button name. The older Licensing-only ban (above) missed the
	 * ErrorCatalogue because it only walks app/Advisor/Licensing. Identifiers such as `automator_apply`
	 * (a dirty-reason value) are not user-facing and stay; comments are stripped first.
	 */
	public function test_wpqacopy_c2_no_automator_and_notification_wording() {
		$root = dirname( __DIR__, 3 ) . '/app/Advisor';
		$it   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		$seen = 0;
		foreach ( $it as $file ) {
			$path = $file->getPathname();
			$ext  = pathinfo( $path, PATHINFO_EXTENSION );
			if ( ! in_array( $ext, array( 'php', 'js' ), true ) || false !== strpos( $path, '/freemius/' ) || false !== strpos( $path, '/build/' ) || false !== strpos( $path, '/test/' ) || false !== strpos( $path, '/node_modules/' ) ) {
				continue;
			}
			$raw  = (string) file_get_contents( $path );
			$code = 'php' === $ext ? '' : (string) preg_replace( array( '#/\*.*?\*/#s', '#^\s*//.*$#m' ), '', $raw );
			if ( 'php' === $ext ) {
				foreach ( token_get_all( $raw ) as $tok ) {
					if ( is_array( $tok ) && in_array( $tok[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
						continue;
					}
					$code .= is_array( $tok ) ? $tok[1] : $tok;
				}
			}
			$rel = substr( $path, strlen( $root ) + 1 );
			$this->assertDoesNotMatchRegularExpression( '/(?<!\w)automator(?!\w)|AI Content Automator/i', $code, $rel . ' says automator' );
			++$seen;
		}
		$this->assertGreaterThan( 100, $seen );

		$notes = array(
			$root . '/Templates/critical.txt.php',
			$root . '/Templates/digest.txt.php',
			$root . '/Templates/test.txt.php',
			$root . '/Notifications/Types.php',
			$root . '/Notifications/Mailer.php',
			$root . '/Support/ErrorCatalogue.php',
			$root . '/assets/src/screens/notices/NoticeDrawer.js',
			$root . '/assets/src/screens/notices/NoticeList.js',
			$root . '/assets/src/screens/notices/NoticeItem.js',
			$root . '/assets/src/screens/logs/util.js',
		);
		$banned = '/Hello %s|WHAT HAPPENED|WHAT YOU CAN DO|NEW SUGGESTIONS READY|REVIEW THEM|STILL WAITING|THINGS ONLY YOU CAN DO|OTHER UPDATES|This mail was sent|We will not send|finished a check of|Show me where|Show me how|Manual steps|Rebuild tables|Open health tab|Open the running check|\bWe (could|will|are|cannot)\b|\bOur Google\b|Please /';
		foreach ( $notes as $file ) {
			$code = (string) preg_replace( array( '#/\*.*?\*/#s', '#^\s*//.*$#m' ), '', (string) file_get_contents( $file ) );
			$this->assertDoesNotMatchRegularExpression( $banned, $code, basename( $file ) );
		}
	}
	/**
	 * WP-21b: `wp bbai` output says BuddyBot (H-19); the webhook address is read only through the
	 * Secret_Store (H-51); the CLI opportunity lists use the REST plan gate and name no premium class.
	 */
	public function test_wp21b_rules() {
		$files = $this->files();
		foreach ( glob( dirname( __DIR__, 3 ) . '/app/Advisor/Cli/*.php' ) as $path ) {
			$rel = 'app/Advisor/Cli/' . basename( $path );
			$this->assertArrayHasKey( $rel, $files );
			$code = '';
			foreach ( token_get_all( $files[ $rel ] ) as $tok ) {
				if ( is_array( $tok ) && in_array( $tok[0], array( T_COMMENT, T_DOC_COMMENT, T_USE, T_NAMESPACE ), true ) ) {
					continue;
				}
				$code .= is_array( $tok ) ? $tok[1] : $tok;
			}
			$code = (string) preg_replace( '/\\\\?BuddyBot\\\\Advisor\\\\[A-Za-z_\\\\]+/', '', $code );
			$this->assertDoesNotMatchRegularExpression( '/automator|AI Content|Content Advisor|AI Advisor|\bAdvisor\b/i', $code, $rel . ' uses old product wording' );
			$this->assertDoesNotMatchRegularExpression( '/__premium_only|Content_Decay|Cannibalisation/', $files[ $rel ], $rel . ' names premium code' );
		}
		$this->assertStringContainsString( "'BuddyBot schema installed (version %d).'", $files['app/Advisor/Cli/Commands.php'] );
		$this->assertStringContainsString( 'StatusController::gate_lists( Candidate_Builder::instant(', $files['app/Advisor/Cli/Pipeline_Commands.php'] );
		$this->assertDoesNotMatchRegularExpression( '/Candidate_Builder::instant\(/', preg_replace( '/StatusController::gate_lists\( Candidate_Builder::instant\(/', '', $files['app/Advisor/Cli/Pipeline_Commands.php'] ), 'the CLI never prints the ungated lists' );

		$premium = file_get_contents( dirname( __DIR__, 3 ) . '/app/Advisor/Notifications/Webhook_Notifier__premium_only.php' );
		$this->assertDoesNotMatchRegularExpression( '/Settings::get\(|get_option\(\s*Options::SETTINGS/', $premium, 'the webhook address is read through the Secret_Store only' );
		$this->assertStringContainsString( "get( 'notify:webhook' )", $premium );
	}

	/**
	 * WP-21c: the plans table scrolls in its own wrapper and keeps words whole; the webhook field names no
	 * premium class and only the settings payload decides whether it shows; the runner has the word-broken check.
	 */
	public function test_wp21c_rules() {
		$root = dirname( __DIR__, 3 ) . '/app/Advisor/assets/src';
		$css  = (string) file_get_contents( $root . '/shell/plans/plans.scss' );
		$this->assertStringContainsString( '.bbai-plans-table-wrap', $css );
		$this->assertStringContainsString( 'overflow-x: auto', $css );
		$this->assertStringContainsString( 'word-break: keep-all', $css );
		$this->assertStringContainsString( 'overflow-wrap: normal', $css );
		$table = (string) file_get_contents( $root . '/shell/plans/PlansTable.js' );
		$this->assertStringContainsString( 'bbai-plans-table-wrap', $table );

		$field = (string) file_get_contents( $root . '/screens/settings/sections/WebhookField.js' );
		$this->assertStringContainsString( 'type="url"', $field );
		$this->assertStringContainsString( 'autoComplete="off"', $field );
		$this->assertDoesNotMatchRegularExpression( '/__premium_only|Premium_Loader|Webhook_Notifier|localStorage|sessionStorage|dangerouslySetInnerHTML/', $field );
		$notifications = (string) file_get_contents( $root . '/screens/settings/sections/Notifications.js' );
		$this->assertStringContainsString( 'WEBHOOK_KEY in settings', $notifications, 'shown only when the settings schema carries the key' );
		$this->assertStringContainsString( 'secrets &&', $notifications );

		$schema = (string) file_get_contents( dirname( __DIR__, 3 ) . '/app/Advisor/Rest/Settings_Schema.php' );
		$this->assertStringContainsString( 'current_user_can( Capabilities::SECRETS ) ? $hint : \'\' !== $hint', $schema );
		$runner = (string) file_get_contents( dirname( __DIR__, 3 ) . '/tests/visual/shots.mjs' );
		$this->assertStringContainsString( "check: 'word-broken'", $runner );
	}

	/**
	 * WP-21d group 1: the 1.x leftovers class only unschedules a cron hook; it never deletes or drops old
	 * data, and the upgrade notice has the plain wording (no "we", no "please", no em dash).
	 */
	public function test_wp21d_legacy_rules() {
		$root = dirname( __DIR__, 3 ) . '/app/Advisor';
		$code = (string) file_get_contents( $root . '/Support/Legacy_1x.php' );
		$this->assertDoesNotMatchRegularExpression( '/delete_option|delete_site_option|DROP |DELETE FROM|TRUNCATE|\$wpdb|delete_metadata|wp_clear_scheduled_hook/', $code, 'old data is read-only' );
		$this->assertStringContainsString( 'wp_unschedule_hook', $code );
		$this->assertStringContainsString( "'buddybot_delete_expired_chats'", $code );
		$boot = (string) file_get_contents( $root . '/Bootstrap.php' );
		$this->assertStringContainsString( "array( Support\\Legacy_1x::class, 'unschedule' )", $boot );
		$notice = (string) file_get_contents( $root . '/assets/src/shell/LegacyNotice.js' );
		$this->assertDoesNotMatchRegularExpression( '/\bwe\b|\bWe\b|[Pp]lease|\x{2014}|!\s*[\'"]|localStorage|sessionStorage/u', $notice );
		$this->assertStringContainsString( 'legacy_notice', $notice );
	}

	/**
	 * WP-21d group 6: third-party list ships, the boot script is hex escaped, the gate notice is reason specific.
	 */
	public function test_wp21d_small_items() {
		$root = dirname( __DIR__, 3 );
		$tp   = (string) file_get_contents( $root . '/THIRD-PARTY.txt' );
		$this->assertStringContainsString( 'Freemius WordPress SDK', $tp );
		$this->assertStringContainsString( '2.13.5', $tp );
		$this->assertStringContainsString( 'GPL-3.0', $tp );
		$this->assertStringContainsString( 'THIRD-PARTY.txt', (string) file_get_contents( $root . '/readme.txt' ) );
		$this->assertDoesNotMatchRegularExpression( '/^\/?THIRD-PARTY/m', (string) file_get_contents( $root . '/.distignore' ), 'THIRD-PARTY.txt ships' );
		$assets = (string) file_get_contents( $root . '/app/Advisor/Admin/Assets.php' );
		$this->assertStringContainsString( 'JSON_HEX_TAG | JSON_HEX_AMP', $assets );
		$this->assertDoesNotMatchRegularExpression( '/wp_json_encode\( self::boot\(/', $assets, 'the boot object only goes out through boot_script()' );
		$loader = (string) file_get_contents( $root . '/app/Advisor/Loader.php' );
		$this->assertStringContainsString( 'gate_message( self::gate_reason()', $loader );
	}

	/**
	 * WP-21d group 2 (F-04): every entry point hooked at load re-checks the kill switch at run time.
	 */
	public function test_wp21d_kill_switch_rechecks() {
		$root  = dirname( __DIR__, 3 ) . '/app/Advisor/';
		$guard = array(
			'Triggers/PostHooks.php'            => array( 'on_transition', 'on_updated', 'on_delete', 'on_trashed', 'on_untrashed' ),
			'Suggestions/Stale_Watcher.php'     => array( 'on_updated' ),
			'Notifications/Center.php'          => array( 'on_run_completed', 'on_run_status', 'on_budget_paused', 'on_circuit_opened', 'on_circuit_closed', 'on_suggestion_ready', 'on_suggestion_status', 'on_quarantined' ),
			'Notifications/Email/Scheduler.php' => array( 'ensure', 'on_tick', 'on_critical' ),
			'Google/Search_Logger.php'          => array( 'on_template_redirect', 'record' ),
			'Jobs/Cron.php'                     => array( 'on_tick', 'on_daily', 'on_dirty', 'admin_upkeep' ),
			'Jobs/Piggyback.php'                => array( 'maybe_register' ),
			'Google/Page_Mapper.php'            => array( 'on_post_updated', 'on_delete_post', 'on_recheck', 'on_set_object_terms' ),
			'Authoring/DisclosureFilter.php'    => array( 'filter' ),
			'Storage/Migrator.php'              => array( 'maybe_upgrade' ),
		);
		foreach ( $guard as $rel => $functions ) {
			$src = (string) file_get_contents( $root . $rel );
			foreach ( $functions as $fn ) {
				$this->assertMatchesRegularExpression( '/function ' . $fn . '\([^{]*\{\n\s*if \( ! Loader::is_enabled\(\) \)/', $src, $rel . '::' . $fn . ' re-checks Loader::is_enabled() first' );
			}
		}
		$this->assertStringContainsString( 'Loader::is_enabled()', (string) file_get_contents( $root . 'Notifications/Mailer.php' ) );
		$loader = (string) file_get_contents( $root . 'Loader.php' );
		$this->assertMatchesRegularExpression( '/function boot\(\) \{[^}]*self::is_enabled\(\)/s', $loader );
		$boot = (string) file_get_contents( $root . 'Bootstrap.php' );
		$this->assertStringNotContainsString( '\\WP_CLI::add_command( \'bbai ', $boot, 'commands register through cli_command() so each gets the kill switch hook' );
	}
}
