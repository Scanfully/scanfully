<?php
/**
 * Token revoke unit tests.
 *
 * @package Scanfully\Tests\Unit\Connect
 */

namespace Scanfully\Tests\Unit\Connect;

use Brain\Monkey\Functions;
use Scanfully\Connect\Controller;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \Scanfully\Connect\Controller::revoke_tokens
 * @covers \Scanfully\Connect\Controller::report_deactivated
 * @covers \Scanfully\Connect\OAuth::revoke
 */
final class RevokeTokensTest extends TestCase {

	/**
	 * Stored options, keyed by option name.
	 *
	 * @var array<string, string>
	 */
	private array $options = [];

	/**
	 * The signed-in user.
	 *
	 * @var object
	 */
	private object $user;

	/**
	 * The requests sent, as [ url, args ] pairs, by record_requests().
	 *
	 * @var array<int, array{string, array<string, mixed>}>
	 */
	private array $posts = [];

	protected function setUp(): void {
		parent::setUp();
		$this->options = [];
		$this->user    = (object) [
			'ID'           => 7,
			'display_name' => 'Jane',
			'first_name'   => 'Jane',
			'last_name'    => 'Doe',
		];
		Functions\when( 'get_option' )->alias( fn( string $name ) => array_key_exists( $name, $this->options ) ? $this->options[ $name ] : false );
		Functions\when( 'wp_get_current_user' )->alias( fn() => $this->user );
		Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded in unit tests.
		Functions\when( 'is_email' )->alias( static fn( $value ) => false !== filter_var( $value, FILTER_VALIDATE_EMAIL ) ? $value : false );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $resp ) => $resp instanceof \WP_Error ? '' : $resp['response']['code'] );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		$this->posts = [];
	}

	/**
	 * Record every request, and answer it by the end of its URL: a status, or
	 * null for a request that fails. Unlisted: 204.
	 *
	 * @param array<string, int|null> $answers The answers.
	 *
	 * @return void
	 */
	private function record_requests( array $answers ): void {
		Functions\when( 'wp_remote_post' )->alias(
			function ( string $url, array $args ) use ( $answers ) {
				$this->posts[] = [ $url, $args ];
				foreach ( $answers as $end => $code ) {
					if ( substr( $url, -strlen( $end ) ) === $end ) {
						return null === $code ? new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) : [ 'response' => [ 'code' => $code ] ];
					}
				}
				return [ 'response' => [ 'code' => 204 ] ];
			}
		);
	}

	/**
	 * A connected site with both tokens.
	 *
	 * @return array<string, string>
	 */
	private function connected(): array {
		return [
			'scanfully_connect_is_connected'  => 'yes',
			'scanfully_connect_site_id'       => 'site-123',
			'scanfully_connect_access_token'  => 'access-abc',
			'scanfully_connect_refresh_token' => 'refresh-xyz',
		];
	}

	/**
	 * The URLs of the recorded requests.
	 *
	 * @return string[]
	 */
	private function urls(): array {
		return array_map( static fn( array $post ): string => $post[0], $this->posts );
	}

	/**
	 * Expect one request to a connect route of site-123, with the body.
	 *
	 * @param string $route The connect route.
	 * @param array  $body  The body it must send.
	 *
	 * @return void
	 */
	private function expect_request( string $route, array $body ): void {
		Functions\expect( 'wp_remote_post' )
			->once()
			->with(
				'https://api.scanfully.com/v1/sites/site-123/connect/' . $route,
				\Mockery::on(
					static function ( array $args ) use ( $body ): bool {
						return 'Bearer access-abc' === $args['headers']['Authorization']
							&& 'application/json' === $args['headers']['Content-Type']
							&& json_decode( $args['body'], true ) === $body
							&& $args['timeout'] <= 5
							&& true === $args['sslverify'];
					}
				)
			)
			->andReturn( [ 'response' => [ 'code' => 204 ] ] );
	}

	public function test_it_revokes_the_tokens_of_a_connected_site(): void {
		$this->options = [
			'scanfully_connect_site_id'      => 'site-123',
			'scanfully_connect_access_token' => 'access-abc',
		];
		$this->expect_request(
			'revoke',
			[
				'reason' => 'disconnected',
				'by'     => 'Jane',
			]
		);

		Controller::revoke_tokens();
		$this->addToAssertionCount( 1 );
	}

	public function test_a_deactivation_is_reported_with_who_did_it(): void {
		$this->options = [
			'scanfully_connect_site_id'      => 'site-123',
			'scanfully_connect_access_token' => 'access-abc',
		];
		$this->expect_request( 'deactivated', [ 'by' => 'Jane' ] );

		Controller::report_deactivated();
		$this->addToAssertionCount( 1 );
	}

	public function test_no_email_address_leaves_the_site(): void {
		$this->options            = [
			'scanfully_connect_site_id'      => 'site-123',
			'scanfully_connect_access_token' => 'access-abc',
		];
		$this->user->display_name = 'jane@scanfully.com';
		$this->expect_request( 'deactivated', [ 'by' => 'Jane Doe' ] );

		Controller::report_deactivated();
		$this->addToAssertionCount( 1 );
	}

	public function test_a_deactivation_without_a_connection_sends_nothing(): void {
		Functions\expect( 'wp_remote_post' )->never();

		Controller::report_deactivated();
		$this->addToAssertionCount( 1 );
	}

	/**
	 * @dataProvider provide_incomplete_connections
	 *
	 * @param array<string, string> $options Stored options.
	 */
	public function test_nothing_is_sent_without_a_site_id_and_access_token( array $options ): void {
		$this->options = $options;

		Functions\expect( 'wp_remote_post' )->never();

		Controller::revoke_tokens();
		$this->addToAssertionCount( 1 );
	}

	/**
	 * @return array<string, array{array<string, string>}>
	 */
	public function provide_incomplete_connections(): array {
		return [
			'not connected'   => [ [] ],
			'no access token' => [ [ 'scanfully_connect_site_id' => 'site-123' ] ],
			'no site id'      => [ [ 'scanfully_connect_access_token' => 'access-abc' ] ],
		];
	}

	public function test_an_error_response_is_ignored(): void {
		$this->options = [
			'scanfully_connect_site_id'      => 'site-123',
			'scanfully_connect_access_token' => 'access-abc',
		];

		Functions\when( 'wp_remote_post' )->justReturn( [ 'response' => [ 'code' => 500 ] ] );

		Controller::revoke_tokens();
		$this->addToAssertionCount( 1 );
	}

	/**
	 * @dataProvider provide_unconfirmed_revokes
	 *
	 * @param int|null $answer What connect/revoke answers: a status, or null when the request fails.
	 */
	public function test_an_unconfirmed_revoke_falls_back_to_the_refresh_token( ?int $answer ): void {
		$this->options = $this->connected();
		$this->record_requests(
			[
				'/connect/revoke' => $answer,
				'/oauth/revoke'   => 200,
			]
		);

		$this->assertTrue( Controller::revoke_tokens() );

		$this->assertSame(
			[
				'https://api.scanfully.com/v1/sites/site-123/connect/revoke',
				'https://api.scanfully.com/oauth/revoke',
			],
			$this->urls()
		);
		$args = $this->posts[1][1];
		$this->assertSame( 'application/x-www-form-urlencoded', $args['headers']['Content-Type'] );
		$this->assertSame(
			[
				'token'           => 'refresh-xyz',
				'token_type_hint' => 'refresh_token',
				'client_id'       => 'wordpress-plugin',
			],
			$args['body']
		);
		$this->assertArrayNotHasKey( 'Authorization', $args['headers'], 'the token is in the form' );
		$this->assertLessThanOrEqual( 5, $args['timeout'] );
		$this->assertTrue( $args['sslverify'] );
	}

	/**
	 * @return array<string, array{int|null}>
	 */
	public function provide_unconfirmed_revokes(): array {
		return [
			'expired access token' => [ 401 ],
			'server error'         => [ 500 ],
			'request failed'       => [ null ],
		];
	}

	public function test_a_confirmed_revoke_needs_no_refresh_token_revoke(): void {
		$this->options = $this->connected();
		$this->record_requests( [ '/connect/revoke' => 204 ] );

		$this->assertTrue( Controller::revoke_tokens() );
		$this->assertSame( [ 'https://api.scanfully.com/v1/sites/site-123/connect/revoke' ], $this->urls() );
	}

	/**
	 * @dataProvider provide_unconfirmed_revokes
	 *
	 * @param int|null $answer What the OAuth server answers: a status, or null when the request fails.
	 */
	public function test_a_revoke_neither_route_confirms_reports_false( ?int $answer ): void {
		$this->options = $this->connected();
		$this->record_requests(
			[
				'/connect/revoke' => 401,
				'/oauth/revoke'   => $answer,
			]
		);

		$this->assertFalse( Controller::revoke_tokens() );
		$this->assertCount( 2, $this->posts );
	}

	public function test_a_refresh_token_alone_is_revoked_at_the_oauth_server(): void {
		$this->options = [ 'scanfully_connect_refresh_token' => 'refresh-xyz' ];
		$this->record_requests( [ '/oauth/revoke' => 200 ] );

		$this->assertTrue( Controller::revoke_tokens() );
		$this->assertSame( [ 'https://api.scanfully.com/oauth/revoke' ], $this->urls() );
	}

	public function test_the_oauth_server_follows_the_api_address(): void {
		$this->options = $this->connected();
		$this->record_requests( [ '/connect/revoke' => 401 ] );
		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => 'scanfully_api_url' === $hook ? 'http://api.scanfully.test:8080/v1' : $value );

		Controller::revoke_tokens();

		$this->assertSame( 'http://api.scanfully.test:8080/oauth/revoke', $this->urls()[1] ?? '' );
	}

	public function test_a_deactivation_never_revokes(): void {
		$this->options = $this->connected();
		$this->record_requests( [ '/connect/deactivated' => 401 ] );

		Controller::report_deactivated();

		$this->assertSame( [ 'https://api.scanfully.com/v1/sites/site-123/connect/deactivated' ], $this->urls(), 'the tokens stay for when the plugin is activated again' );
	}

	public function test_a_copy_of_the_site_reports_no_deactivation(): void {
		$this->options = $this->connected() + [
			'home'                      => 'https://staging.scanfully.com',
			'scanfully_connect_address' => hash( 'sha256', 'scanfully.com' ),
		];
		$this->record_requests( [] );

		Controller::report_deactivated();
		$this->assertSame( [], $this->posts, 'the connection is the original site\'s' );

		$this->options['home'] = 'https://scanfully.com';
		Controller::report_deactivated();
		$this->assertSame( [ 'https://api.scanfully.com/v1/sites/site-123/connect/deactivated' ], $this->urls(), 'the site itself' );
	}
}
