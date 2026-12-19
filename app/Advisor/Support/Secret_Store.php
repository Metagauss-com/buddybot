<?php
/**
 * Encrypted secret storage with wp-config overrides and key rotation (SRS 05 AIP-070..079, SRS 12 NFR-012..017).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only reader and writer of the secret options (AIP acceptance grep rule).
 *
 * Secret ids: provider:anthropic, provider:openai, provider:gemini, provider:compat (stored in
 * Options::PROVIDER_KEYS[ <provider> ]), google:sa (Options::GOOGLE_SA), google:relay
 * (Options::GOOGLE_RELAY). Every option is written autoload no (NFR-012, DAT-074).
 *
 * Constant overrides (A-04-2; both spellings honoured, AIP-074 first):
 * - provider:<p>: BBAI_<P>_KEY, then BBAI_KEY_<P> (e.g. BBAI_ANTHROPIC_KEY, BBAI_KEY_ANTHROPIC).
 * - google:sa: BBAI_GOOGLE_SA_JSON (JSON string), then the file constants BBAI_GOOGLE_SA_FILE and
 *   BBAI_GOOGLE_SERVICE_ACCOUNT_FILE (read only when readable and at most 16 KB).
 * - google:relay: none.
 *
 * Key rotation (A-04-3, D-067):
 * 1. Salts or BBAI_SECRET_KEY changed with no help: stored secrets become 'unreadable' (AIP-075);
 *    the admin re-enters them; nothing is sent, nothing deleted, no fatal.
 * 2. Planned pepper rotation: set the new BBAI_SECRET_KEY, keep the old one as
 *    BBAI_SECRET_KEY_PREVIOUS; get() re-encrypts on a successful fallback read (lazy), or run
 *    `wp bbai secrets rotate --yes`; then remove BBAI_SECRET_KEY_PREVIOUS.
 * 3. WordPress salt rotation has no previous mechanism: case 1.
 * 4. Host gains sodium: rotate() re-encrypts openssl envelopes with sodium.
 */
final class Secret_Store {

	public const MAX_LENGTH      = 512;
	public const MAX_JSON_LENGTH = 16384;
	public const MAX_URL_LENGTH  = 600;
	public const PROVIDERS       = array( 'anthropic', 'openai', 'gemini', 'compat' );
	public const IDS             = array( 'provider:anthropic', 'provider:openai', 'provider:gemini', 'provider:compat', 'google:sa', 'google:relay', 'notify:webhook' );
	public const KEY_PREFIXES    = array(
		'anthropic' => 'sk-ant-',
		'openai'    => 'sk-',
		'gemini'    => 'AIza',
	);

	/**
	 * Redactor that learns every plaintext read.
	 *
	 * @var Redactor|null
	 */
	private ?Redactor $redactor;

	/**
	 * Constructor.
	 *
	 * @param Redactor|null $redactor Redactor.
	 */
	public function __construct( ?Redactor $redactor = null ) {
		$this->redactor = $redactor;
	}

	/**
	 * Encrypts and stores a secret.
	 *
	 * @param string $id    Secret id.
	 * @param string $value Plaintext.
	 * @return Secret_Result
	 */
	public function set( string $id, string $value ): Secret_Result {
		if ( ! in_array( $id, self::IDS, true ) ) {
			return new Secret_Result( false, 'unknown_id', __( 'Unknown secret.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
		}
		$value = trim( $value );
		if ( '' === $value ) {
			return new Secret_Result( false, 'empty', __( 'The value is empty.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
		}
		$max = 0 === strpos( $id, 'provider:' ) ? self::MAX_LENGTH : ( 'notify:webhook' === $id ? self::MAX_URL_LENGTH : self::MAX_JSON_LENGTH );
		if ( strlen( $value ) > $max ) {
			return new Secret_Result( false, 'too_long', __( 'The value is too long.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
		}
		if ( $this->constant_defined( $id ) ) {
			return new Secret_Result( false, 'constant', __( 'This secret is set in wp-config.php and can\'t be changed here.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
		}
		if ( '' === Encryption::available_method() ) {
			return new Secret_Result( false, 'cannot_encrypt', __( 'This server can\'t encrypt secrets (no sodium or OpenSSL). Define the key in wp-config.php instead.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
		}
		try {
			$envelope = Encryption::encrypt( $value, $id );
		} catch ( Encryption_Unavailable $e ) {
			return new Secret_Result( false, 'cannot_encrypt', __( 'This server can\'t encrypt secrets (no sodium or OpenSSL). Define the key in wp-config.php instead.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
		}
		$this->write( $id, $envelope );
		return new Secret_Result( true, 'stored', __( 'Saved.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
	}

	/**
	 * Plaintext secret: constant override first, else the decrypted envelope; null when missing or unreadable.
	 *
	 * @param string $id Secret id.
	 * @return string|null
	 */
	public function get( string $id ): ?string {
		if ( ! in_array( $id, self::IDS, true ) ) {
			return null;
		}
		$plain = $this->constant_value( $id );
		if ( null === $plain && ! $this->constant_defined( $id ) ) {
			$envelope = $this->read( $id );
			if ( '' === $envelope ) {
				return null;
			}
			$info  = Encryption::decrypt_with_info( $envelope, $id );
			$plain = $info['plain'];
			if ( null !== $plain && $info['previous'] && '' !== Encryption::available_method() ) {
				$this->write( $id, Encryption::encrypt( $plain, $id ) ); // Lazy rotation.
			}
		}
		if ( null !== $plain ) {
			Redactor::add_secret( $plain );
		}
		return $plain;
	}

	/**
	 * Status without logging any value: constant | stored | unreadable | missing | cannot_encrypt.
	 *
	 * @param string $id Secret id.
	 * @return string
	 */
	public function status( string $id ): string {
		if ( $this->constant_defined( $id ) ) {
			return 'constant';
		}
		$envelope = $this->read( $id );
		if ( '' === $envelope ) {
			return '' === Encryption::available_method() ? 'cannot_encrypt' : 'missing';
		}
		return null === Encryption::decrypt( $envelope, $id ) ? 'unreadable' : 'stored';
	}

	/**
	 * Removes the stored envelope (AIP-077). Never calls a provider.
	 *
	 * @param string $id Secret id.
	 * @return void
	 */
	public function delete( string $id ): void {
		$option = self::option_for( $id );
		if ( '' === $option ) {
			return;
		}
		if ( Options::PROVIDER_KEYS === $option ) {
			$all = get_option( Options::PROVIDER_KEYS, array() );
			$all = is_array( $all ) ? $all : array();
			unset( $all[ substr( $id, 9 ) ] );
			if ( array() === $all ) {
				delete_option( Options::PROVIDER_KEYS );
				return;
			}
			update_option( Options::PROVIDER_KEYS, $all, false );
			return;
		}
		delete_option( $option );
	}

	/**
	 * Masked form for REST (NFR-004): known prefix (3 chars) + '...' + last 4; '' when missing.
	 *
	 * @param string $id Secret id.
	 * @return string
	 */
	public function masked( string $id ): string {
		$plain = $this->get( $id );
		if ( null === $plain || '' === $plain ) {
			return '';
		}
		if ( 'notify:webhook' === $id ) {
			// Host plus the last 4 characters of the path: enough to recognise it, never the token.
			$host = (string) wp_parse_url( $plain, PHP_URL_HOST );
			$path = rtrim( (string) wp_parse_url( $plain, PHP_URL_PATH ), '/' );
			return '' === $host ? '...' : $host . '/...' . substr( $path, -4 );
		}
		if ( 0 !== strpos( $id, 'provider:' ) ) {
			return '***';
		}
		if ( strlen( $plain ) < 12 ) {
			return '...';
		}
		$provider = substr( $id, 9 );
		$prefix   = isset( self::KEY_PREFIXES[ $provider ] ) && 0 === strpos( $plain, self::KEY_PREFIXES[ $provider ] ) ? substr( $plain, 0, 3 ) : '';
		return $prefix . '...' . substr( $plain, -4 );
	}

	/**
	 * Prefix sanity warning (AIP-078): '' or a translated warning. Never blocks.
	 *
	 * @param string $id    Secret id.
	 * @param string $value Value.
	 * @return string
	 */
	public function format_warning( string $id, string $value ): string {
		$provider = 0 === strpos( $id, 'provider:' ) ? substr( $id, 9 ) : '';
		if ( ! isset( self::KEY_PREFIXES[ $provider ] ) ) {
			return '';
		}
		if ( 0 === strpos( trim( $value ), self::KEY_PREFIXES[ $provider ] ) ) {
			return '';
		}
		/* translators: %s: expected key prefix, e.g. sk-ant-. */
		return sprintf( __( 'This doesn\'t look like a key for this provider. Keys usually start with %s. It wasn\'t checked further.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), self::KEY_PREFIXES[ $provider ] );
	}

	/**
	 * Moves a plaintext value that an earlier build kept inside `bbai_settings` into the encrypted
	 * store, then removes the plaintext (H-51). Runs on first read; keeps the plaintext when this
	 * server can't encrypt, so nothing is lost.
	 *
	 * @param string $id           Secret id.
	 * @param string $settings_key Key inside `bbai_settings`.
	 * @return void
	 */
	public function adopt_legacy( string $id, string $settings_key ): void {
		$set = get_option( Options::SETTINGS, array() );
		if ( ! is_array( $set ) || ! array_key_exists( $settings_key, $set ) ) {
			return;
		}
		$plain = is_string( $set[ $settings_key ] ) ? trim( $set[ $settings_key ] ) : '';
		if ( '' !== $plain && '' === $this->read( $id ) ) {
			if ( ! $this->set( $id, $plain )->ok ) {
				return;
			}
		}
		unset( $set[ $settings_key ] );
		update_option( Options::SETTINGS, $set, false );
	}

	/**
	 * Re-encrypts every readable stored secret with the current key and method.
	 *
	 * @return array<string,string> id => rotated | unreadable | constant | missing.
	 */
	public function rotate(): array {
		$out = array();
		foreach ( self::IDS as $id ) {
			if ( $this->constant_defined( $id ) ) {
				$out[ $id ] = 'constant';
				continue;
			}
			$envelope = $this->read( $id );
			if ( '' === $envelope ) {
				$out[ $id ] = 'missing';
				continue;
			}
			$plain = Encryption::decrypt_with_info( $envelope, $id )['plain'];
			if ( null === $plain || '' === Encryption::available_method() ) {
				$out[ $id ] = 'unreadable';
				continue;
			}
			$this->write( $id, Encryption::encrypt( $plain, $id ) );
			$out[ $id ] = 'rotated';
		}
		return $out;
	}

	/**
	 * Option name for an id, or ''.
	 *
	 * @param string $id Secret id.
	 * @return string
	 */
	public static function option_for( string $id ): string {
		if ( 0 === strpos( $id, 'provider:' ) && in_array( substr( $id, 9 ), self::PROVIDERS, true ) ) {
			return Options::PROVIDER_KEYS;
		}
		if ( 'google:sa' === $id ) {
			return Options::GOOGLE_SA;
		}
		if ( 'google:relay' === $id ) {
			return Options::GOOGLE_RELAY;
		}
		if ( 'notify:webhook' === $id ) {
			return Options::WEBHOOK_URL;
		}
		return '';
	}

	/**
	 * Constant names checked for an id, in order.
	 *
	 * @param string $id Secret id.
	 * @return array{value:string[],file:string[]}
	 */
	public static function constant_names( string $id ): array {
		if ( 0 === strpos( $id, 'provider:' ) && in_array( substr( $id, 9 ), self::PROVIDERS, true ) ) {
			$p = strtoupper( substr( $id, 9 ) );
			return array(
				'value' => array( 'BBAI_' . $p . '_KEY', 'BBAI_KEY_' . $p ),
				'file'  => array(),
			);
		}
		if ( 'google:sa' === $id ) {
			return array(
				'value' => array( 'BBAI_GOOGLE_SA_JSON' ),
				'file'  => array( 'BBAI_GOOGLE_SA_FILE', 'BBAI_GOOGLE_SERVICE_ACCOUNT_FILE' ),
			);
		}
		return array(
			'value' => array(),
			'file'  => array(),
		);
	}

	/**
	 * Whether a non-empty override constant is defined.
	 *
	 * @param string $id Secret id.
	 * @return bool
	 */
	private function constant_defined( string $id ): bool {
		$names = self::constant_names( $id );
		foreach ( array_merge( $names['value'], $names['file'] ) as $name ) {
			if ( defined( $name ) && is_string( constant( $name ) ) && '' !== trim( constant( $name ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Override value, or null.
	 *
	 * @param string $id Secret id.
	 * @return string|null
	 */
	private function constant_value( string $id ): ?string {
		$names = self::constant_names( $id );
		foreach ( $names['value'] as $name ) {
			if ( defined( $name ) && is_string( constant( $name ) ) && '' !== trim( constant( $name ) ) ) {
				return trim( constant( $name ) );
			}
		}
		foreach ( $names['file'] as $name ) {
			if ( ! defined( $name ) || ! is_string( constant( $name ) ) || '' === trim( constant( $name ) ) ) {
				continue;
			}
			$file = constant( $name );
			if ( ! is_file( $file ) || ! is_readable( $file ) || filesize( $file ) > self::MAX_JSON_LENGTH ) {
				return null;
			}
			$contents = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local wp-config-named service-account file, size-checked; never a URL.
			return false === $contents ? null : trim( $contents );
		}
		return null;
	}

	/**
	 * Stored envelope, or ''.
	 *
	 * @param string $id Secret id.
	 * @return string
	 */
	private function read( string $id ): string {
		$option = self::option_for( $id );
		if ( '' === $option ) {
			return '';
		}
		$stored = get_option( $option, '' );
		if ( Options::PROVIDER_KEYS === $option ) {
			$provider = substr( $id, 9 );
			$stored   = is_array( $stored ) && isset( $stored[ $provider ] ) ? $stored[ $provider ] : '';
		}
		return is_string( $stored ) ? $stored : '';
	}

	/**
	 * Writes an envelope, autoload no.
	 *
	 * @param string $id       Secret id.
	 * @param string $envelope Envelope.
	 * @return void
	 */
	private function write( string $id, string $envelope ): void {
		$option = self::option_for( $id );
		$value  = $envelope;
		$exists = false !== get_option( $option, false );
		if ( Options::PROVIDER_KEYS === $option ) {
			$all                     = $exists ? get_option( $option, array() ) : array();
			$all                     = is_array( $all ) ? $all : array();
			$all[ substr( $id, 9 ) ] = $envelope;
			$value                   = $all;
		}
		if ( $exists ) {
			update_option( $option, $value, false );
			return;
		}
		add_option( $option, $value, '', false );
	}
}
