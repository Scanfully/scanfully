<?php
/**
 * The signed request class file.
 *
 * @package Scanfully
 */

namespace Scanfully\Sync;

use Scanfully\Main;

/**
 * Checks a request Scanfully signed for this site: a short JWT (RS256) that
 * names Scanfully (iss), this site and no other (aud), the action (sub) and
 * the scopes of the site's connection, checked against the public keys
 * Scanfully publishes. Neither side keeps a shared secret: the plugin needs
 * no token of its own to tell Scanfully's requests from anyone else's.
 *
 * The keys are cached for KEYS_TTL and fetched again before that for a key
 * id the cache does not have, at most once per REFETCH_WAIT whatever is
 * sent, so a key Scanfully stops publishing is dropped within the hour and
 * a new one is found within minutes.
 */
class SignedRequest {

	/**
	 * Where Scanfully publishes its public keys, on the OAuth server's host.
	 */
	public const KEYS_PATH = '/.well-known/scanfully-plugin-keys.json';

	/**
	 * Transient caching the public keys, by key id, as PEM.
	 */
	private const KEYS_TRANSIENT = 'scanfully_plugin_keys';

	/**
	 * Seconds the cached keys are trusted before the next signed request
	 * fetches them again: a key Scanfully stops publishing (a rotation, a
	 * key taken out of use) is no longer trusted after this. Each fetch is
	 * still bound by the refetch marker, so no request can make the plugin
	 * fetch more often than once per REFETCH_WAIT.
	 */
	public const KEYS_TTL = HOUR_IN_SECONDS;

	/**
	 * Prefix of the rows of the options table that burn the jti of a signed
	 * request: one row per request, named after the SHA-256 of its jti and
	 * holding the last second the request could pass the expiry check.
	 */
	public const BURN_PREFIX = 'scanfully_jti_';

	/**
	 * Transient set when the keys are fetched for a key id the cache does
	 * not have, before the fetch and whether it works or not, so an unknown
	 * id or an unreachable key set costs one fetch per few minutes at most.
	 */
	private const REFETCH_TRANSIENT = 'scanfully_plugin_keys_refetched';

	/**
	 * Transient set while the last fetch of the key set failed (no answer,
	 * or not a key set), for as long as no new fetch is tried.
	 */
	private const FETCH_FAILED_TRANSIENT = 'scanfully_plugin_keys_fetch_failed';

	/**
	 * Whether the last token checked could not be checked because the key
	 * set could not be fetched, as opposed to a key id the fetched set does
	 * not have.
	 *
	 * @var bool
	 */
	private static bool $keys_unavailable = false;

	/**
	 * Whether the last token checked names a key id that Scanfully's key set,
	 * as cached or fetched within the last few minutes, does not have. During
	 * a key rotation the set can come from a server that does not publish the
	 * new key yet, and the next fetch is minutes away: a job waits for it
	 * instead of failing for good.
	 *
	 * @var bool
	 */
	private static bool $key_unknown = false;

	/**
	 * Seconds between two fetches of the key set.
	 */
	private const REFETCH_WAIT = 5 * MINUTE_IN_SECONDS;

	/**
	 * Seconds of clock difference the times of a request may have.
	 */
	public const LEEWAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * Whether a bearer token has the form of a signed request: three
	 * base64url parts, the first a JSON object.
	 *
	 * @param string $token The bearer token.
	 *
	 * @return bool
	 */
	public static function looks_signed( string $token ): bool {
		return 0 === strpos( $token, 'eyJ' ) && 2 === substr_count( $token, '.' );
	}

	/**
	 * Check a signed request for this site and action.
	 *
	 * @param string   $token   The bearer token.
	 * @param string   $site_id The site's Scanfully id.
	 * @param string   $action  The action the route takes, such as sync.
	 * @param string   $scope   The scope the action needs.
	 * @param int|null $now     The time to check against.
	 *
	 * @return bool
	 */
	public static function verify( string $token, string $site_id, string $action, string $scope, ?int $now = null ): bool {
		$now    = $now ?? time();
		$claims = '' === $site_id ? null : self::claims( $token );
		if ( null === $claims ) {
			return false;
		}

		$scopes = isset( $claims['scope'] ) && is_string( $claims['scope'] ) ? explode( ' ', $claims['scope'] ) : [];
		if ( ( $claims['iss'] ?? '' ) !== Main::get_oauth_url()
			|| ! self::names_only( $claims['aud'] ?? null, $site_id )
			|| ( $claims['sub'] ?? '' ) !== $action
			|| ! in_array( $scope, $scopes, true )
			|| ! isset( $claims['exp'] ) || ! is_numeric( $claims['exp'] ) || (int) $claims['exp'] < $now - self::LEEWAY
			|| ( isset( $claims['nbf'] ) && is_numeric( $claims['nbf'] ) && (int) $claims['nbf'] > $now + self::LEEWAY )
			|| ! isset( $claims['jti'] ) || ! is_string( $claims['jti'] ) || '' === $claims['jti'] ) {
			return false;
		}

		// each request once: a copy of it, seen in a log, does nothing.
		return self::burn( $claims['jti'], (int) $claims['exp'] + self::LEEWAY, $now );
	}

	/**
	 * Whether an audience names this site and nothing else: the site id as a
	 * string, or a list holding only it (not an object). Scanfully signs
	 * every token for one site; a token that names more than one is taken by
	 * none of them.
	 *
	 * @param mixed  $audience The aud claim.
	 * @param string $site_id  The site's Scanfully id.
	 *
	 * @return bool
	 */
	public static function names_only( $audience, string $site_id ): bool {
		if ( '' === $site_id ) {
			return false;
		}
		if ( is_string( $audience ) ) {
			return $audience === $site_id;
		}

		return [ $site_id ] === $audience;
	}

	/**
	 * Burn a signed request's jti on first sight. One INSERT IGNORE of a row
	 * named after the jti's hash, past the options cache, decides: of two
	 * requests with the same jti at the same moment only one inserts the
	 * row, so only one passes, and a row is never forgotten by an object
	 * cache while its request could still pass. A new burn removes the rows
	 * whose requests can no longer pass the expiry check.
	 *
	 * @param string $jti   The jti.
	 * @param int    $until The last second the request passes the expiry check.
	 * @param int    $now   The time.
	 *
	 * @return bool Whether the jti was not seen before and is burned now.
	 */
	private static function burn( string $jti, int $until, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An atomic first write must bypass the options cache.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )",
				self::BURN_PREFIX . hash( 'sha256', $jti ),
				(string) $until
			)
		);
		if ( 1 !== (int) $inserted ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Expired burns are removed by name prefix and value, which the options API can't do.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d", $wpdb->esc_like( self::BURN_PREFIX ) . '%', $now ) );

		return true;
	}

	/**
	 * The claims of a token Scanfully signed: an RS256 JWT whose signature
	 * checks out against one of Scanfully's published keys. Only the
	 * signature is checked here; what the claims must say is the caller's.
	 *
	 * @param string $token The token.
	 *
	 * @return array<string, mixed>|null The claims, or null when the token is not one Scanfully signed.
	 */
	public static function claims( string $token ): ?array {
		self::$keys_unavailable = false;
		self::$key_unknown      = false;
		$parts                  = explode( '.', $token );
		if ( 3 !== count( $parts ) || ! function_exists( 'openssl_verify' ) ) {
			return null;
		}
		$header    = json_decode( self::b64url_decode( $parts[0] ), true );
		$claims    = json_decode( self::b64url_decode( $parts[1] ), true );
		$signature = self::b64url_decode( $parts[2] );
		if ( ! is_array( $header ) || ! is_array( $claims ) || '' === $signature ) {
			return null;
		}
		if ( ( $header['alg'] ?? '' ) !== 'RS256' || ! isset( $header['kid'] ) || ! is_string( $header['kid'] ) ) {
			return null;
		}
		$pem = self::key( $header['kid'] );
		if ( null === $pem || 1 !== openssl_verify( $parts[0] . '.' . $parts[1], $signature, $pem, OPENSSL_ALGO_SHA256 ) ) {
			return null;
		}

		return $claims;
	}

	/**
	 * Whether the last token claims() checked could not be checked because
	 * Scanfully's key set could not be fetched (no answer, an error, or
	 * not a key set), now or at the last try a few minutes ago. A key id
	 * that a fetched key set does not have is not this: see key_unknown().
	 *
	 * @return bool
	 */
	public static function keys_unavailable(): bool {
		return self::$keys_unavailable;
	}

	/**
	 * Whether the last token claims() checked names a key id that a fetched
	 * key set does not have (the set was fetched now, or within the refetch
	 * wait, so no new fetch is tried yet). Such a token may be Scanfully's,
	 * signed with a key published after the set was fetched: a job waits for
	 * the next pull, as for an unavailable key set; a login or a poke is
	 * refused as not signed.
	 *
	 * @return bool
	 */
	public static function key_unknown(): bool {
		return self::$key_unknown;
	}

	/**
	 * The public key with the id, as PEM, from the cached key set, or from a
	 * fresh one when the cache does not have it or has expired (KEYS_TTL).
	 *
	 * @param string $kid The key id.
	 *
	 * @return string|null
	 */
	private static function key( string $kid ): ?string {
		$keys = get_transient( self::KEYS_TRANSIENT );
		if ( is_array( $keys ) && isset( $keys[ $kid ] ) ) {
			return $keys[ $kid ];
		}
		// One fetch per few minutes at most, whether it works or not: the
		// marker is set before the fetch, so a stream of requests with
		// unknown key ids (or an unreachable key set) costs no outbound
		// request each.
		if ( false !== get_transient( self::REFETCH_TRANSIENT ) ) {
			self::$keys_unavailable = false !== get_transient( self::FETCH_FAILED_TRANSIENT );
			self::$key_unknown      = ! self::$keys_unavailable;
			return null;
		}
		set_transient( self::REFETCH_TRANSIENT, 1, self::REFETCH_WAIT );
		$keys = self::fetch_keys();
		if ( null === $keys ) {
			set_transient( self::FETCH_FAILED_TRANSIENT, 1, self::REFETCH_WAIT );
			self::$keys_unavailable = true;
			return null;
		}
		delete_transient( self::FETCH_FAILED_TRANSIENT );
		set_transient( self::KEYS_TRANSIENT, $keys, self::KEYS_TTL );
		self::$key_unknown = ! isset( $keys[ $kid ] );

		return $keys[ $kid ] ?? null;
	}

	/**
	 * Fetch Scanfully's public keys.
	 *
	 * @return array<string, string>|null The keys by id, as PEM, or null when they could not be read.
	 */
	private static function fetch_keys(): ?array {
		$resp = wp_remote_get(
			Main::get_oauth_url() . self::KEYS_PATH,
			[
				'timeout'   => 5,
				'sslverify' => Main::get_sslverify(),
			]
		);
		if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
			return null;
		}

		return self::parse_keys( (string) wp_remote_retrieve_body( $resp ) );
	}

	/**
	 * The RSA signing keys of a JWK set, by id, as PEM; null when it is not
	 * a key set or holds no RSA key, which counts as a failed fetch, never as
	 * a set to cache.
	 *
	 * @param string $json The key set.
	 *
	 * @return array<string, string>|null
	 */
	public static function parse_keys( string $json ): ?array {
		$set = json_decode( $json, true );
		if ( ! is_array( $set ) || ! isset( $set['keys'] ) || ! is_array( $set['keys'] ) ) {
			return null;
		}
		$keys = [];
		foreach ( $set['keys'] as $jwk ) {
			if ( ! is_array( $jwk ) || ( $jwk['kty'] ?? '' ) !== 'RSA' || ! isset( $jwk['kid'], $jwk['n'], $jwk['e'] )
				|| ! is_string( $jwk['kid'] ) || ! is_string( $jwk['n'] ) || ! is_string( $jwk['e'] ) ) {
				continue;
			}
			$keys[ $jwk['kid'] ] = self::rsa_pem( self::b64url_decode( $jwk['n'] ), self::b64url_decode( $jwk['e'] ) );
		}

		return [] === $keys ? null : $keys;
	}

	/**
	 * A public key as PEM from its modulus and exponent (a SubjectPublicKeyInfo in DER).
	 *
	 * @param string $modulus  The modulus, big-endian bytes.
	 * @param string $exponent The exponent, big-endian bytes.
	 *
	 * @return string
	 */
	public static function rsa_pem( string $modulus, string $exponent ): string {
		$rsa       = self::der( 0x30, self::der_integer( $modulus ) . self::der_integer( $exponent ) );
		$algorithm = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00"; // rsaEncryption, no parameters.
		$spki      = self::der( 0x30, $algorithm . self::der( 0x03, "\x00" . $rsa ) );

		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $spki ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM is base64.
	}

	/**
	 * A DER integer: positive, so a leading 0 when the high bit is set.
	 *
	 * @param string $bytes Big-endian bytes.
	 *
	 * @return string
	 */
	private static function der_integer( string $bytes ): string {
		$bytes = ltrim( $bytes, "\x00" );
		if ( '' === $bytes || ord( $bytes[0] ) > 0x7f ) {
			$bytes = "\x00" . $bytes;
		}

		return self::der( 0x02, $bytes );
	}

	/**
	 * A DER element of a tag and its content.
	 *
	 * @param int    $tag     The tag.
	 * @param string $content The content.
	 *
	 * @return string
	 */
	private static function der( int $tag, string $content ): string {
		$length = strlen( $content );
		if ( $length < 0x80 ) {
			return chr( $tag ) . chr( $length ) . $content;
		}
		$encoded = ltrim( pack( 'N', $length ), "\x00" );

		return chr( $tag ) . chr( 0x80 | strlen( $encoded ) ) . $encoded . $content;
	}

	/**
	 * Decode base64url without padding.
	 *
	 * @param string $value The encoded value.
	 *
	 * @return string The bytes, or an empty string when it is not base64url.
	 */
	private static function b64url_decode( string $value ): string {
		$decoded = base64_decode( strtr( $value, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- JWTs are base64url.

		return false === $decoded ? '' : $decoded;
	}
}
