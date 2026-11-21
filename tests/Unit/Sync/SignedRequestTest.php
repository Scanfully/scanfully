<?php
/**
 * Signed request unit tests.
 *
 * @package Scanfully\Tests\Unit\Sync
 */

namespace Scanfully\Tests\Unit\Sync;

use Brain\Monkey\Functions;
use Scanfully\Sync\SignedRequest;
use Scanfully\Tests\Unit\Manage\FakeWpdb;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \Scanfully\Sync\SignedRequest
 */
final class SignedRequestTest extends TestCase {

	private const ISSUER = 'https://api.scanfully.com';
	private const SITE   = 'site-1';

	/**
	 * The signing key: a resource on PHP 7, an object on PHP 8.
	 *
	 * @var mixed
	 */
	private static $key;

	/**
	 * The next signing key, which a rotation publishes: a resource on PHP 7,
	 * an object on PHP 8.
	 *
	 * @var mixed
	 */
	private static $next_key;

	/**
	 * The published key set.
	 *
	 * @var string
	 */
	private static string $jwks;

	/**
	 * The key set after a rotation: the next key only.
	 *
	 * @var string
	 */
	private static string $rotated_jwks;

	/**
	 * The key set the keys endpoint answers.
	 *
	 * @var string
	 */
	private string $published = '';

	/**
	 * In-memory transients.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = [];

	/**
	 * The expiration each transient was last set with.
	 *
	 * @var array<string, int>
	 */
	private array $expirations = [];

	/**
	 * The options table, for the burned jti.
	 *
	 * @var FakeWpdb
	 */
	private FakeWpdb $db;

	/**
	 * How often the key set was fetched.
	 *
	 * @var int
	 */
	private int $fetches = 0;

	/**
	 * The status the keys endpoint answers.
	 *
	 * @var int
	 */
	private int $keys_status = 200;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::$key  = openssl_pkey_new(
			[
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			]
		);
		self::$next_key     = openssl_pkey_new(
			[
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			]
		);
		$next               = openssl_pkey_get_details( self::$next_key );
		self::$rotated_jwks = (string) json_encode(
			[
				'keys' => [
					[
						'kty' => 'RSA',
						'use' => 'sig',
						'alg' => 'RS256',
						'kid' => 'key-2',
						'n'   => self::b64url( $next['rsa']['n'] ),
						'e'   => self::b64url( $next['rsa']['e'] ),
					],
				],
			]
		);
		$details    = openssl_pkey_get_details( self::$key );
		self::$jwks = (string) json_encode(
			[
				'keys' => [
					[
						'kty' => 'RSA',
						'use' => 'sig',
						'alg' => 'RS256',
						'kid' => 'key-1',
						'n'   => self::b64url( $details['rsa']['n'] ),
						'e'   => self::b64url( $details['rsa']['e'] ),
					],
				],
			]
		);
	}

	protected function setUp(): void {
		parent::setUp();
		$this->db        = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$this->published = self::$jwks;
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value, int $expiration = 0 ) {
				$this->transients[ $key ]  = $value;
				$this->expirations[ $key ] = $expiration;
				return true;
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_get' )->alias(
			function ( string $url ) {
				$this->assertSame( self::ISSUER . SignedRequest::KEYS_PATH, $url );
				++$this->fetches;
				return [ 'body' => $this->published ];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( fn() => $this->keys_status );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $resp ) => $resp['body'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private static function b64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * A request signed as the API signs it, with claims changed.
	 *
	 * @param array<string, mixed> $claims Claims to change.
	 * @param string               $kid    The key id.
	 * @param mixed                $key    The key to sign with; the first key when null.
	 */
	private function signed( array $claims = [], string $kid = 'key-1', $key = null ): string {
		$now     = time();
		$header  = self::b64url(
			(string) json_encode(
				[
					'alg' => 'RS256',
					'typ' => 'JWT',
					'kid' => $kid,
				]
			)
		);
		$payload = self::b64url(
			(string) json_encode(
				array_merge(
					[
						'iss'   => self::ISSUER,
						'sub'   => 'sync',
						'aud'   => [ self::SITE ],
						'iat'   => $now,
						'nbf'   => $now - 60,
						'exp'   => $now + 300,
						'jti'   => bin2hex( random_bytes( 8 ) ),
						'scope' => 'wordpress:read',
					],
					$claims
				)
			)
		);
		openssl_sign( $header . '.' . $payload, $signature, $key ?? self::$key, OPENSSL_ALGO_SHA256 );

		return $header . '.' . $payload . '.' . self::b64url( $signature );
	}

	private function verify( string $token ): bool {
		return SignedRequest::verify( $token, self::SITE, 'sync', 'wordpress:read' );
	}

	public function test_a_request_scanfully_signed_for_the_site_passes_once(): void {
		$token = $this->signed();
		$this->assertTrue( SignedRequest::looks_signed( $token ) );
		$this->assertTrue( $this->verify( $token ) );
		$this->assertFalse( $this->verify( $token ), 'a replayed request' );
		$this->assertTrue( $this->verify( $this->signed() ) );
		$this->assertSame( 1, $this->fetches, 'the key set is cached' );
	}

	public function test_a_request_for_another_site_action_or_scope_fails(): void {
		$this->assertFalse( $this->verify( $this->signed( [ 'aud' => [ 'site-2' ] ] ) ) );
		$this->assertFalse( $this->verify( $this->signed( [ 'sub' => 'login' ] ) ) );
		$this->assertFalse( $this->verify( $this->signed( [ 'scope' => 'wordpress:update' ] ) ) );
		$this->assertFalse( $this->verify( $this->signed( [ 'iss' => 'https://evil.scanfully.dev' ] ) ) );
		$this->assertTrue( $this->verify( $this->signed( [ 'aud' => self::SITE ] ) ), 'a single audience' );
	}

	public function test_a_request_must_name_this_site_as_its_only_audience(): void {
		$this->assertFalse( $this->verify( $this->signed( [ 'aud' => [ self::SITE, 'site-2' ] ] ) ), 'this site and another' );
		$this->assertFalse( $this->verify( $this->signed( [ 'aud' => [ 'site-2', self::SITE ] ] ) ), 'another site and this one' );
		$this->assertFalse( $this->verify( $this->signed( [ 'aud' => [ self::SITE, self::SITE ] ] ) ), 'this site twice' );
		$this->assertFalse( $this->verify( $this->signed( [ 'aud' => [] ] ) ), 'no site' );
		$this->assertFalse( $this->verify( $this->signed( [ 'aud' => null ] ) ), 'no audience' );
		$this->assertFalse( $this->verify( $this->signed( [ 'aud' => [ 'x' => self::SITE ] ] ) ), 'an object' );
		$this->assertTrue( $this->verify( $this->signed( [ 'aud' => [ self::SITE ] ] ) ), 'a list of this site alone' );
		$this->assertFalse( SignedRequest::verify( $this->signed( [ 'aud' => '' ] ), '', 'sync', 'wordpress:read' ), 'a site without an id' );
		$this->assertFalse( SignedRequest::names_only( '', '' ) );
	}

	public function test_times_allow_some_clock_skew_only(): void {
		$this->assertTrue( $this->verify( $this->signed( [ 'exp' => time() - 60 ] ) ) );
		$this->assertFalse( $this->verify( $this->signed( [ 'exp' => time() - SignedRequest::LEEWAY - 60 ] ) ) );
		$this->assertFalse( $this->verify( $this->signed( [ 'nbf' => time() + SignedRequest::LEEWAY + 60 ] ) ) );
		$this->assertFalse( $this->verify( $this->signed( [ 'jti' => '' ] ) ) );
	}

	public function test_a_forged_or_tampered_request_fails(): void {
		$token = $this->signed();
		[ $header, $payload, $signature ] = explode( '.', $token );
		$other = self::b64url(
			(string) json_encode(
				[
					'iss' => self::ISSUER,
					'sub' => 'sync',
					'aud' => self::SITE,
					'exp' => time() + 60,
					'jti' => 'x',
					'scope' => 'wordpress:read',
				]
			)
		);
		$this->assertFalse( $this->verify( $header . '.' . $other . '.' . $signature ), 'another payload' );
		$none = self::b64url(
			(string) json_encode(
				[
					'alg' => 'none',
					'kid' => 'key-1',
				]
			)
		);
		$this->assertFalse( $this->verify( $none . '.' . $payload . '.' ), 'alg none' );
		$this->assertFalse( $this->verify( 'not.a.token' ) );
	}

	public function test_an_unknown_key_is_fetched_again_a_few_minutes_apart(): void {
		$this->assertTrue( $this->verify( $this->signed() ) );
		$this->assertFalse( $this->verify( $this->signed( [], 'key-2' ) ) );
		$this->assertFalse( $this->verify( $this->signed( [], 'key-3' ) ) );
		$this->assertSame( 1, $this->fetches, 'one fetch, then the refetch waits' );
	}

	public function test_a_key_set_that_cannot_be_fetched_is_tried_once_per_few_minutes(): void {
		$this->keys_status = 503;
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertFalse( $this->verify( $this->signed( [], 'forged-' . $i ) ), 'a forged request with an unknown key id' );
		}
		$this->assertFalse( $this->verify( $this->signed() ), 'a real request while the key set is unreachable' );
		$this->assertSame( 1, $this->fetches, 'one failed fetch, then the refetch waits' );

		// The wait ends and the key set answers again.
		unset( $this->transients['scanfully_plugin_keys_refetched'] );
		$this->keys_status = 200;
		$this->assertTrue( $this->verify( $this->signed() ) );
		$this->assertSame( 2, $this->fetches );
	}

	public function test_the_jti_is_burned_in_one_atomic_insert_past_the_object_cache(): void {
		$token  = $this->signed( [ 'jti' => 'jti-in-clear' ] );
		$claims = json_decode( base64_decode( strtr( explode( '.', $token )[1], '-_', '+/' ) ), true );

		$this->assertTrue( $this->verify( $token ) );

		$row = SignedRequest::BURN_PREFIX . hash( 'sha256', 'jti-in-clear' );
		$this->assertSame( (string) ( $claims['exp'] + SignedRequest::LEEWAY ), $this->db->rows[ $row ] ?? null, 'kept until the request can no longer pass' );
		$this->assertStringNotContainsString( 'jti-in-clear', implode( ' ', array_keys( $this->db->rows ) ) );
		$this->assertSame( [], preg_grep( '/jti/', array_keys( $this->transients ) ), 'no transient, which an object cache may drop' );
	}

	public function test_two_copies_of_a_request_at_once_pass_once(): void {
		// The other copy's insert lands between this one's checks and its
		// own insert: the database refuses the second row, whatever was read.
		$token = $this->signed( [ 'jti' => 'raced' ] );
		$this->db->add( SignedRequest::BURN_PREFIX . hash( 'sha256', 'raced' ), (string) ( time() + 600 ) );

		$this->assertFalse( $this->verify( $token ), 'the copy that lost the insert' );
	}

	public function test_a_jti_stays_burned_for_as_long_as_its_request_could_pass(): void {
		$now   = time();
		$token = $this->signed(
			[
				'jti' => 'kept',
				'exp' => $now + 300,
			]
		);
		$this->assertTrue( SignedRequest::verify( $token, self::SITE, 'sync', 'wordpress:read', $now ) );

		// Another request burns its jti at the last second the first one
		// passes the expiry check: the first one's row stays.
		$this->assertTrue( SignedRequest::verify( $this->signed(), self::SITE, 'sync', 'wordpress:read', $now + 300 + SignedRequest::LEEWAY ) );
		$this->assertFalse( SignedRequest::verify( $token, self::SITE, 'sync', 'wordpress:read', $now + 300 + SignedRequest::LEEWAY ), 'still burned' );
	}

	public function test_a_new_burn_removes_the_burns_that_expired(): void {
		$expired = SignedRequest::BURN_PREFIX . hash( 'sha256', 'old' );
		$live    = SignedRequest::BURN_PREFIX . hash( 'sha256', 'recent' );
		$this->db->add( $expired, (string) ( time() - 1 ) );
		$this->db->add( $live, (string) ( time() + 60 ) );
		$this->db->add( 'scanfully_other_option', '0' );

		$this->assertTrue( $this->verify( $this->signed() ) );

		$this->assertArrayNotHasKey( $expired, $this->db->rows );
		$this->assertArrayHasKey( $live, $this->db->rows );
		$this->assertArrayHasKey( 'scanfully_other_option', $this->db->rows, 'only burns are removed' );
		$this->assertCount( 3, $this->db->rows );
	}

	public function test_the_key_set_is_cached_for_an_hour(): void {
		$this->assertTrue( $this->verify( $this->signed() ) );

		$this->assertSame( HOUR_IN_SECONDS, SignedRequest::KEYS_TTL );
		$this->assertSame( SignedRequest::KEYS_TTL, $this->expirations['scanfully_plugin_keys'] ?? null );
	}

	public function test_a_key_scanfully_stopped_publishing_is_trusted_no_longer_than_the_cache(): void {
		$this->assertTrue( $this->verify( $this->signed() ) );
		$this->published = self::$rotated_jwks;

		$this->assertTrue( $this->verify( $this->signed() ), 'the cached key, within the hour' );
		$this->assertSame( 1, $this->fetches );

		// The hour has passed: the next request fetches the set again.
		unset( $this->transients['scanfully_plugin_keys'], $this->transients['scanfully_plugin_keys_refetched'] );
		$this->assertFalse( $this->verify( $this->signed() ), 'the key that is gone' );
		$this->assertTrue( $this->verify( $this->signed( [], 'key-2', self::$next_key ) ), 'the new key' );
		$this->assertSame( 2, $this->fetches );
	}

	public function test_a_new_key_replaces_the_cached_set_at_once(): void {
		$this->assertTrue( $this->verify( $this->signed() ) );
		$this->published = self::$rotated_jwks;
		unset( $this->transients['scanfully_plugin_keys_refetched'] );

		$this->assertTrue( $this->verify( $this->signed( [], 'key-2', self::$next_key ) ), 'an unknown kid fetches the set' );
		$this->assertFalse( $this->verify( $this->signed() ), 'the set fetched no longer holds the old key' );
		$this->assertSame( 2, $this->fetches );
	}

	public function test_an_expired_cache_still_fetches_at_most_once_per_few_minutes(): void {
		$this->keys_status = 503;
		$this->assertFalse( $this->verify( $this->signed() ) );
		unset( $this->transients['scanfully_plugin_keys'] );
		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertFalse( $this->verify( $this->signed( [], 'forged-' . $i ) ) );
			$this->assertFalse( $this->verify( $this->signed() ) );
		}

		$this->assertSame( 1, $this->fetches );
	}

	public function test_the_key_set_becomes_pem_keys(): void {
		$keys = SignedRequest::parse_keys( self::$jwks );
		$this->assertArrayHasKey( 'key-1', $keys );
		$this->assertNotFalse( openssl_pkey_get_public( $keys['key-1'] ) );
		$this->assertNull( SignedRequest::parse_keys( 'not json' ) );
	}
}
