<?php
/**
 * Metagauss hosted AI service seam (SRS 05 AIP-150..153). Inert in v1.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registered only when wp-config defines DPWAP_AI_HOSTED_ENABLED true. Makes no network call in v1:
 * do_complete() always returns not_supported. Future contract (AIP-151, not built): POST /auth/token,
 * POST /complete, POST /estimate, GET /models, GET /usage, POST /batch, GET /batch/{id}; extra error
 * code dpwap_ai_credits_exhausted; ledger unit credit_micros (AIP-152); own consent entry (AIP-153).
 */
final class Hosted_Provider extends Provider_Base {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return Provider_Ids::HOSTED;
	}

	/**
	 * Label (service name, not translated).
	 *
	 * @return string
	 */
	public function label(): string {
		return 'Metagauss AI (not available)';
	}

	/**
	 * Both constants defined, enabled and an https URL.
	 *
	 * @return bool
	 */
	public function is_configured(): bool {
		if ( ! defined( 'DPWAP_AI_HOSTED_ENABLED' ) || true !== constant( 'DPWAP_AI_HOSTED_ENABLED' ) || ! defined( 'DPWAP_AI_HOSTED_URL' ) ) {
			return false;
		}
		$url = constant( 'DPWAP_AI_HOSTED_URL' );
		return is_string( $url ) && 0 === strpos( $url, 'https://' ) && false !== wp_parse_url( $url );
	}

	/**
	 * Capabilities from catalogue rows with provider "hosted" (none bundled -> zeros).
	 *
	 * @return Capabilities
	 */
	public function capabilities(): Capabilities {
		$ctx = 0;
		$out = 0;
		foreach ( $this->list_models() as $m ) {
			$ctx = max( $ctx, $m->context );
			$out = max( $out, $m->max_output );
		}
		return Capabilities::from_array(
			array(
				'json_schema'          => false,
				'tool_schema'          => false,
				'prompt_cache'         => false,
				'batch'                => false,
				'token_count_endpoint' => false,
				'max_context'          => $ctx,
				'max_output'           => $out,
				'pins_model'           => false,
			)
		);
	}

	/**
	 * Not configured in v1 unless the constants are set; no network either way.
	 *
	 * @return true|\WP_Error
	 */
	public function test_connection() {
		return Errors::make( $this->is_configured() ? Errors::NOT_SUPPORTED : Errors::NOT_CONFIGURED, $this->id() );
	}

	/**
	 * Catalogue row, else a synthetic unpriced entry so complete() reaches the not_supported stub.
	 *
	 * @param string       $tier    Tier.
	 * @param Request|null $request Request.
	 * @return Model_Info|null
	 */
	public function resolve_model( string $tier, ?Request $request = null ): ?Model_Info {
		$m = parent::resolve_model( $tier, $request );
		if ( null !== $m ) {
			return $m;
		}
		$m       = Model_Info::synthetic( $this->id(), 'hosted-default' );
		$m->unit = 'credit_micros';
		return $m;
	}

	/**
	 * No hosted service exists in v1.
	 *
	 * @param Request    $request Request.
	 * @param Model_Info $model   Model.
	 * @return \WP_Error
	 */
	protected function do_complete( Request $request, Model_Info $model ) {
		unset( $request, $model );
		return Errors::make( Errors::NOT_SUPPORTED, $this->id(), array( 'raw_code' => 'hosted_not_available' ) );
	}
}
