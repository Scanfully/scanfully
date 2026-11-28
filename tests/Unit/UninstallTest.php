<?php
/**
 * Uninstall unit tests: what uninstall.php sends to the API.
 *
 * @package Scanfully\Tests\Unit
 */

namespace Scanfully\Tests\Unit;

use Brain\Monkey\Functions;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * Covers uninstall.php, which declares its functions and runs as soon as it
 * is loaded: every test runs in a process of its own.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 * @coversNothing
 */
final class UninstallTest extends TestCase {

	/**
	 * Each site's own options, by blog id.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $options = [];

	/**
	 * The network's options.
	 *
	 * @var array<string, mixed>
	 */
	private array $site_options = [];

	/**
	 * The requests sent: URL and arguments.
	 *
	 * @var array<int, array{string, array<string, mixed>}>
	 */
	private array $posts = [];

	/**
	 * What the API answers, by the end of the URL: a status, or null for a
	 * request that fails. Unlisted: 204.
	 *
	 * @var array<string, int|null>
	 */
	private array $answers = [];

	/**
	 * Whether WordPress runs as a network.
	 *
	 * @var bool
	 */
	private bool $multisite = false;

	/**
	 * The current site.
	 *
	 * @var int
	 */
	private int $blog = 1;

	/**
	 * The blog ids switch_to_blog() left, last first.
	 *
	 * @var int[]
	 */
	private array $switched = [];

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'scanfully/scanfully.php' );
		}
		if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
			// No must-use plugin to remove.
			define( 'WPMU_PLUGIN_DIR', sys_get_temp_dir() . '/scanfully-uninstall-test-' . getmypid() );
		}

		$this->options = [ 1 => [ 'home' => 'https://scanfully.com' ] ];

		Functions\when( 'is_multisite' )->alias( fn(): bool => $this->multisite );
		Functions\when( 'get_option' )->alias( fn( string $name, $fallback = false ) => $this->options[ $this->blog ][ $name ] ?? $fallback );
		Functions\when( 'delete_option' )->alias(
			function ( string $name ): bool {
				unset( $this->options[ $this->blog ][ $name ] );
				return true;
			}
		);
		Functions\when( 'get_blog_option' )->alias( fn( int $blog, string $name, $fallback = false ) => $this->options[ $blog ][ $name ] ?? $fallback );
		Functions\when( 'get_site_option' )->alias( fn( string $name, $fallback = false ) => $this->site_options[ $name ] ?? $fallback );
		Functions\when( 'delete_site_option' )->alias(
			function ( string $name ): bool {
				unset( $this->site_options[ $name ] );
				return true;
			}
		);
		Functions\when( 'get_current_network_id' )->justReturn( 1 );
		Functions\when( 'get_main_site_id' )->justReturn( 1 );
		Functions\when( 'get_sites' )->alias( fn(): array => array_keys( $this->options ) );
		Functions\when( 'switch_to_blog' )->alias(
			function ( int $blog ): bool {
				$this->switched[] = $this->blog;
				$this->blog       = $blog;
				return true;
			}
		);
		Functions\when( 'restore_current_blog' )->alias(
			function (): bool {
				$this->blog = (int) array_pop( $this->switched );
				return true;
			}
		);
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_get_current_user' )->justReturn(
			(object) [
				'display_name' => 'Jane',
				'first_name'   => 'Jane',
				'last_name'    => 'Doe',
			]
		);
		Functions\when( 'wp_remote_post' )->alias(
			function ( string $url, array $args ) {
				$this->posts[] = [ $url, $args ];
				foreach ( $this->answers as $end => $code ) {
					if ( substr( $url, -strlen( $end ) ) === $end ) {
						return null === $code ? new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) : [ 'response' => [ 'code' => $code ] ];
					}
				}
				return [ 'response' => [ 'code' => 204 ] ];
			}
		);
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				if ( is_file( $file ) || is_link( $file ) ) {
					unlink( $file );
				}
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $resp ) => $resp instanceof \WP_Error ? '' : $resp['response']['code'] );

		$GLOBALS['wpdb'] = new FakeUninstallDb(
			function ( string $sql ): array {
				if ( false !== strpos( $sql, 'sitemeta' ) ) {
					return array_values( array_filter( array_keys( $this->site_options ), static fn( string $name ): bool => 0 === strpos( $name, 'scanfully_connect_' ) ) );
				}
				return array_values( array_filter( array_keys( $this->options[ $this->blog ] ?? [] ), static fn( string $name ): bool => 0 === strpos( $name, 'scanfully_' ) ) );
			}
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * Delete the plugin.
	 *
	 * @return void
	 */
	private function uninstall(): void {
		require dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	/**
	 * Connect a site on its own, from an address.
	 *
	 * @param int    $blog    The blog id.
	 * @param string $address The address it was connected from, in the stored form.
	 *
	 * @return void
	 */
	private function connect( int $blog, string $address ): void {
		$this->options[ $blog ] = array_merge(
			$this->options[ $blog ] ?? [],
			[
				'scanfully_connect_is_connected'  => 'yes',
				'scanfully_connect_site_id'       => 'site-' . $blog,
				'scanfully_connect_access_token'  => 'sfy_sat_' . $blog,
				'scanfully_connect_refresh_token' => 'sfy_srt_' . $blog,
				'scanfully_connect_address'       => hash( 'sha256', $address ),
				'scanfully_connect_address_shown' => bin2hex( $address ),
			]
		);
	}

	/**
	 * The URLs of the requests sent.
	 *
	 * @return string[]
	 */
	private function urls(): array {
		return array_map( static fn( array $post ): string => $post[0], $this->posts );
	}

	/**
	 * The names of a site's Scanfully options that are left.
	 *
	 * @param int $blog The blog id.
	 *
	 * @return string[]
	 */
	private function left( int $blog ): array {
		return array_values( array_filter( array_keys( $this->options[ $blog ] ?? [] ), static fn( string $name ): bool => 0 === strpos( $name, 'scanfully_' ) ) );
	}

	public function test_the_site_revokes_its_tokens_and_forgets_them(): void {
		$this->connect( 1, 'scanfully.com' );

		$this->uninstall();

		$this->assertSame( [ 'https://api.scanfully.com/v1/sites/site-1/connect/revoke' ], $this->urls() );
		$args = $this->posts[0][1];
		$this->assertSame( 'Bearer sfy_sat_1', $args['headers']['Authorization'] );
		$this->assertSame(
			[
				'reason' => 'uninstalled',
				'by'     => 'Jane',
			],
			json_decode( $args['body'], true )
		);
		$this->assertSame( [], $this->left( 1 ) );
		$this->assertSame( 'https://scanfully.com', $this->options[1]['home'], 'only the plugin\'s own options go' );
	}

	public function test_a_copy_of_the_site_revokes_nothing_and_still_forgets_its_connection(): void {
		$this->connect( 1, 'scanfully.com' );
		$this->options[1]['home'] = 'https://staging.scanfully.com';

		$this->uninstall();

		$this->assertSame( [], $this->posts, 'the tokens are the original site\'s' );
		$this->assertSame( [], $this->left( 1 ), 'the copy forgets them' );
	}

	public function test_the_address_is_compared_as_the_plugin_stores_it(): void {
		// Another scheme, letter case and a trailing slash are the same site.
		$this->connect( 1, 'scanfully.com' );
		$this->options[1]['home'] = 'http://SCANFULLY.com/';

		$this->uninstall();
		$this->assertCount( 1, $this->posts );

		// Another port is another site.
		$this->posts = [];
		$this->connect( 1, 'scanfully.com' );
		$this->options[1]['home'] = 'https://scanfully.com:8080';
		scanfully_uninstall_site();
		$this->assertSame( [], $this->posts );
	}

	public function test_an_address_stored_before_2_0_is_compared_too(): void {
		$this->connect( 1, 'scanfully.com' );
		$this->options[1]['scanfully_connect_address'] = 'scanfully.com';
		$this->options[1]['home']                      = 'https://staging.scanfully.com';

		$this->uninstall();
		$this->assertSame( [], $this->posts, 'a copy' );

		$this->connect( 1, 'scanfully.com' );
		$this->options[1]['scanfully_connect_address'] = 'scanfully.com';
		$this->options[1]['home']                      = 'https://scanfully.com';
		scanfully_uninstall_site();
		$this->assertCount( 1, $this->posts, 'the site itself' );
	}

	public function test_a_connection_without_a_stored_address_revokes_as_before(): void {
		$this->connect( 1, 'scanfully.com' );
		unset( $this->options[1]['scanfully_connect_address'] );
		$this->options[1]['home'] = 'https://staging.scanfully.com';

		$this->uninstall();

		$this->assertSame( [ 'https://api.scanfully.com/v1/sites/site-1/connect/revoke' ], $this->urls() );
	}

	/**
	 * @dataProvider provide_unconfirmed_revokes
	 *
	 * @param int|null $answer What connect/revoke answers: a status, or null when the request fails.
	 */
	public function test_an_unconfirmed_revoke_falls_back_to_the_refresh_token( ?int $answer ): void {
		$this->connect( 1, 'scanfully.com' );
		$this->answers = [ '/connect/revoke' => $answer ];

		$this->uninstall();

		$this->assertSame(
			[
				'https://api.scanfully.com/v1/sites/site-1/connect/revoke',
				'https://api.scanfully.com/oauth/revoke',
			],
			$this->urls()
		);
		$args = $this->posts[1][1];
		$this->assertSame( 'application/x-www-form-urlencoded', $args['headers']['Content-Type'] );
		$this->assertSame(
			[
				'token'           => 'sfy_srt_1',
				'token_type_hint' => 'refresh_token',
				'client_id'       => 'wordpress-plugin',
			],
			$args['body']
		);
		$this->assertArrayNotHasKey( 'Authorization', $args['headers'] );
		$this->assertLessThanOrEqual( 5, $args['timeout'] );
		$this->assertSame( [], $this->left( 1 ), 'the tokens go whatever the answer' );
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

	public function test_the_tokens_go_when_neither_revoke_is_confirmed(): void {
		$this->connect( 1, 'scanfully.com' );
		$this->answers = [
			'/connect/revoke' => 401,
			'/oauth/revoke'   => null,
		];

		$this->uninstall();

		$this->assertCount( 2, $this->posts );
		$this->assertSame( [], $this->left( 1 ) );
	}

	public function test_a_copy_of_the_whole_network_revokes_nothing(): void {
		$this->multisite          = true;
		$this->options[1]['home'] = 'https://staging.network.test';
		$this->options[2]         = [ 'home' => 'https://staging.network.test/shop' ];
		$this->connect( 2, 'network.test/shop' );
		$this->site_options = [
			'scanfully_connect_is_connected'  => 'yes',
			'scanfully_connect_site_id'       => 'net-site',
			'scanfully_connect_access_token'  => 'sfy_sat_net',
			'scanfully_connect_refresh_token' => 'sfy_srt_net',
			'scanfully_connect_address'       => hash( 'sha256', 'network.test' ),
		];

		$this->uninstall();

		$this->assertSame( [], $this->posts, 'neither the network\'s connection nor a site\'s own' );
		$this->assertSame( [], $this->site_options, 'the network forgets its connection' );
		$this->assertSame( [], $this->left( 2 ) );
		$this->assertSame( 1, $this->blog );
	}

	public function test_a_site_forgets_its_plugin_file_checks(): void {
		$this->options[1]['scanfully_plugin_checksums'] = [ 'akismet/akismet.php' => [ 'version' => '5.3' ] ];

		$this->uninstall();

		$this->assertSame( [], $this->left( 1 ) );
	}

	public function test_a_network_forgets_its_plugin_file_checks(): void {
		$this->multisite          = true;
		$this->options[1]['home'] = 'https://network.test';
		$this->site_options       = [ 'scanfully_plugin_checksums' => [ 'akismet/akismet.php' => [ 'version' => '5.3' ] ] ];

		$this->uninstall();

		$this->assertSame( [], $this->site_options );
	}

	public function test_the_network_itself_revokes_its_connection_and_each_site_its_own(): void {
		$this->multisite          = true;
		$this->options[1]['home'] = 'https://network.test';
		$this->options[2]         = [ 'home' => 'https://network.test/shop' ];
		$this->connect( 2, 'network.test/shop' );
		$this->site_options = [
			'scanfully_connect_is_connected'  => 'yes',
			'scanfully_connect_site_id'       => 'net-site',
			'scanfully_connect_access_token'  => 'sfy_sat_net',
			'scanfully_connect_refresh_token' => 'sfy_srt_net',
			'scanfully_connect_address'       => hash( 'sha256', 'network.test' ),
			'scanfully_manage_rollback_backups' => [ 'plugins/classic-editor' ],
		];
		$this->answers      = [ '/sites/net-site/connect/revoke' => 401 ];

		$this->uninstall();

		$this->assertSame(
			[
				'https://api.scanfully.com/v1/sites/net-site/connect/revoke',
				'https://api.scanfully.com/oauth/revoke',
				'https://api.scanfully.com/v1/sites/site-2/connect/revoke',
			],
			$this->urls()
		);
		$this->assertSame( 'Bearer sfy_sat_net', $this->posts[0][1]['headers']['Authorization'] );
		$this->assertSame( 'sfy_srt_net', $this->posts[1][1]['body']['token'], 'the network\'s expired access token falls back to its refresh token' );
		$this->assertSame( 'Bearer sfy_sat_2', $this->posts[2][1]['headers']['Authorization'] );
		$this->assertSame( [], $this->site_options, 'the connection and the copies a rollback noted' );
		$this->assertSame( [], $this->left( 2 ) );
	}

	/**
	 * Put backups of plugins on disk, with their index and key.
	 *
	 * @return string The backups' folder.
	 */
	private function backups(): string {
		$base = WP_CONTENT_DIR . '/scanfully-backups';
		mkdir( $base . '/' . str_repeat( 'a', 32 ), 0777, true );
		file_put_contents( $base . '/.htaccess', 'Require all denied' );
		file_put_contents( $base . '/' . str_repeat( 'a', 32 ) . '/' . str_repeat( 'b', 64 ) . '.bin', 'ciphertext' );
		symlink( WP_CONTENT_DIR, $base . '/' . str_repeat( 'a', 32 ) . '/link' );
		$this->site_options['scanfully_manage_backups']    = [ 'folder' => str_repeat( 'a', 32 ) ];
		$this->site_options['scanfully_manage_backup_key'] = str_repeat( 'c', 64 );

		return $base;
	}

	public function test_the_backups_their_index_and_their_key_go(): void {
		$made = ! is_dir( WP_CONTENT_DIR );
		$base = $this->backups();
		try {
			$this->uninstall();

			$this->assertDirectoryDoesNotExist( $base );
			$this->assertDirectoryExists( WP_CONTENT_DIR, 'a link inside is removed, never followed' );
			$this->assertArrayNotHasKey( 'scanfully_manage_backups', $this->site_options );
			$this->assertArrayNotHasKey( 'scanfully_manage_backup_key', $this->site_options );
		} finally {
			if ( $made && is_dir( WP_CONTENT_DIR ) ) {
				rmdir( WP_CONTENT_DIR );
			}
		}
	}

	public function test_a_network_s_backups_go_once(): void {
		$this->multisite          = true;
		$this->options[1]['home'] = 'https://network.test';
		$this->options[2]         = [ 'home' => 'https://network.test/shop' ];
		$made                     = ! is_dir( WP_CONTENT_DIR );
		$base                     = $this->backups();
		try {
			$this->uninstall();

			$this->assertDirectoryDoesNotExist( $base );
			$this->assertSame( [], $this->site_options );
		} finally {
			if ( $made && is_dir( WP_CONTENT_DIR ) ) {
				rmdir( WP_CONTENT_DIR );
			}
		}
	}
}

/**
 * Just enough of wpdb for uninstall.php: no Action Scheduler tables, and the
 * plugin's option names from the test.
 */
final class FakeUninstallDb {

	/**
	 * The table prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';

	/**
	 * The options table.
	 *
	 * @var string
	 */
	public string $options = 'wp_options';

	/**
	 * The network options table.
	 *
	 * @var string
	 */
	public string $sitemeta = 'wp_sitemeta';

	/**
	 * Answers get_col() for a query.
	 *
	 * @var callable(string): array<int, string>
	 */
	private $col;

	/**
	 * @param callable $col Answers get_col() for a query: the column's values.
	 */
	public function __construct( callable $col ) {
		$this->col = $col;
	}

	/**
	 * @param string $query The query.
	 * @param mixed  ...$args Its values.
	 */
	public function prepare( string $query, ...$args ): string {
		return $query . ' ' . (string) json_encode( $args ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded in unit tests.
	}

	public function esc_like( string $text ): string {
		return $text;
	}

	/**
	 * No Action Scheduler tables.
	 *
	 * @return null
	 */
	public function get_var() {
		return null;
	}

	/**
	 * @return array<int, string>
	 */
	public function get_col( string $sql ): array {
		return ( $this->col )( $sql );
	}
}
