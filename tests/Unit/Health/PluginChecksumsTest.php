<?php
/**
 * Plugin checksum unit tests: the files of real plugin folders compared with
 * wordpress.org's checksum lists, the re-check signal, the time budget,
 * links, and the clean-up.
 *
 * @package Scanfully\Tests\Unit\Health
 */

namespace Scanfully\Tests\Unit\Health;

use Brain\Monkey\Functions;
use Scanfully\Health\PluginChecksums;
use Scanfully\Manage\Inventory as ManageInventory;
use Scanfully\Tests\Unit\Manage\SiteTestCase;

/**
 * @covers \Scanfully\Health\PluginChecksums
 */
final class PluginChecksumsTest extends SiteTestCase {

	private const START = 1800000000.0;

	/**
	 * The installed plugins' headers, by file.
	 *
	 * @var array<string, array<string, string>>
	 */
	private array $installed = [];

	/**
	 * The network options (on a single site, options that are not autoloaded).
	 *
	 * @var array<string, mixed>
	 */
	private array $site_options = [];

	/**
	 * The transients.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = [];

	/**
	 * What wordpress.org answers, by URL: a status and a body. Unlisted: 404.
	 *
	 * @var array<string, array{0: int, 1: string}>
	 */
	private array $answers = [];

	/**
	 * The requests sent: URL and arguments.
	 *
	 * @var array<int, array{0: string, 1: array<string, mixed>}>
	 */
	private array $requests = [];

	/**
	 * Seconds each request takes on the test clock.
	 *
	 * @var float
	 */
	private float $request_takes = 0.0;

	/**
	 * The test clock.
	 *
	 * @var float
	 */
	private float $clock = self::START;

	/**
	 * Whether the site blocks requests to wordpress.org.
	 *
	 * @var bool
	 */
	private bool $blocked = false;

	/**
	 * The update_plugins site transient.
	 *
	 * @var object
	 */
	private $updates;

	/**
	 * The calls of as_unschedule_all_actions() and as_schedule_recurring_action().
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $as_calls = [];

	/**
	 * Links the test made, removed before the folders.
	 *
	 * @var string[]
	 */
	private array $links = [];

	/**
	 * Files the test made unreadable.
	 *
	 * @var string[]
	 */
	private array $locked = [];

	protected function setUp(): void {
		parent::setUp();
		$this->updates           = (object) [
			'response'  => [],
			'no_update' => [],
		];
		PluginChecksums::$clock  = fn(): float => $this->clock;
		PluginChecksums::$budget = 5.0;

		Functions\when( 'get_plugins' )->alias( fn(): array => $this->installed );
		Functions\when( 'get_site_transient' )->alias( fn( string $name ) => 'update_plugins' === $name ? $this->updates : false );
		Functions\when( 'get_site_option' )->alias( fn( string $name, $fallback = false ) => $this->site_options[ $name ] ?? $fallback );
		Functions\when( 'update_site_option' )->alias(
			function ( string $name, $value ): bool {
				$this->site_options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_site_option' )->alias(
			function ( string $name ): bool {
				unset( $this->site_options[ $name ] );
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias( fn( string $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $name, $value ): bool {
				$this->transients[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( string $name ): bool {
				unset( $this->transients[ $name ] );
				return true;
			}
		);
		Functions\when( 'wp_remote_get' )->alias(
			function ( string $url, array $args ) {
				$this->requests[] = [ $url, $args ];
				$this->clock     += $this->request_takes;
				$answer           = $this->answers[ $url ] ?? [ 404, 'Not found' ];
				return 0 === $answer[0] ? new \WP_Error( 'http_request_failed', 'cURL error 28' ) : [
					'response' => [ 'code' => $answer[0] ],
					'body'     => $answer[1],
				];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $response ) => $response['response']['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $response ) => $response['body'] );
		Functions\when( '_wp_http_get_object' )->alias(
			fn() => new class( $this->blocked ) {
				/**
				 * Whether requests are blocked.
				 *
				 * @var bool
				 */
				private bool $blocked;

				/**
				 * Constructor.
				 *
				 * @param bool $blocked Whether requests are blocked.
				 */
				public function __construct( bool $blocked ) {
					$this->blocked = $blocked;
				}

				/**
				 * Whether a request is blocked.
				 *
				 * @param string $url The URL.
				 *
				 * @return bool
				 */
				public function block_request( string $url ): bool {
					unset( $url );
					return $this->blocked;
				}
			}
		);
		Functions\when( 'is_main_site' )->justReturn( true );
		Functions\when( 'as_unschedule_all_actions' )->alias(
			function ( ...$args ): void {
				$this->as_calls[] = array_merge( [ 'unschedule' ], $args );
			}
		);
	}

	protected function tearDown(): void {
		foreach ( $this->links as $link ) {
			if ( is_link( $link ) ) {
				unlink( $link );
			}
		}
		foreach ( $this->locked as $file ) {
			chmod( $file, 0644 );
		}
		PluginChecksums::$clock        = null;
		PluginChecksums::$budget       = 5.0;
		PluginChecksums::$plugin_limit = 20.0;
		parent::tearDown();
	}

	/**
	 * Put a plugin with files on disk and in the installed list.
	 *
	 * @param string                $slug    The folder.
	 * @param string                $version The version.
	 * @param array<string, string> $files   More files, by relative path.
	 * @param array<string, string> $headers More headers.
	 */
	private function install( string $slug, string $version, array $files = [], array $headers = [] ): void {
		$this->write_plugin( $slug, $version );
		foreach ( $files as $rel => $content ) {
			$this->put( $slug, $rel, $content );
		}
		$this->installed[ "$slug/$slug.php" ] = array_merge(
			[
				'Name'    => "Fixture $slug",
				'Version' => $version,
			],
			$headers
		);
	}

	/**
	 * Write a file of a plugin.
	 *
	 * @param string $slug    The folder.
	 * @param string $rel     The relative path.
	 * @param string $content The content.
	 */
	private function put( string $slug, string $rel, string $content ): void {
		$path = WP_PLUGIN_DIR . "/$slug/$rel";
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0777, true );
		}
		file_put_contents( $path, $content );
	}

	/**
	 * Let wordpress.org answer with a checksum list for a version.
	 *
	 * @param string                    $slug    The slug.
	 * @param string                    $version The version.
	 * @param array<string, array>|null $files   The checksums by path; null for the files on disk as they are.
	 */
	private function publish( string $slug, string $version, ?array $files = null ): void {
		$this->answers[ $this->url( $slug, $version ) ] = [
			200,
			(string) json_encode(
				[
					'plugin'  => $slug,
					'version' => $version,
					'source'  => [ "https://plugins.svn.wordpress.org/$slug/tags/$version/" ],
					'zip'     => [ "https://downloads.wordpress.org/plugins/$slug.$version.zip" ],
					'files'   => $files ?? $this->sums_on_disk( $slug ),
				]
			),
		];
	}

	/**
	 * The checksums of a plugin's files as they are on disk.
	 *
	 * @param string $slug The folder.
	 *
	 * @return array<string, array{md5: string, sha256: string}>
	 */
	private function sums_on_disk( string $slug ): array {
		$root  = WP_PLUGIN_DIR . "/$slug";
		$files = [];
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $items as $item ) {
			$files[ substr( $item->getPathname(), strlen( $root ) + 1 ) ] = self::sum( (string) file_get_contents( $item->getPathname() ) );
		}
		ksort( $files );

		return $files;
	}

	/**
	 * The checksums of a content, as wordpress.org lists them.
	 *
	 * @param string $content The content.
	 *
	 * @return array{md5: string, sha256: string}
	 */
	private static function sum( string $content ): array {
		return [
			'md5'    => md5( $content ),
			'sha256' => hash( 'sha256', $content ),
		];
	}

	/**
	 * The checksum list URL of a version.
	 *
	 * @param string $slug    The slug.
	 * @param string $version The version.
	 *
	 * @return string
	 */
	private function url( string $slug, string $version ): string {
		return "https://downloads.wordpress.org/plugin-checksums/$slug/$version.json";
	}

	/**
	 * The URLs requested.
	 *
	 * @return string[]
	 */
	private function urls(): array {
		return array_map( static fn( array $request ): string => $request[0], $this->requests );
	}

	/**
	 * The stored record of a plugin.
	 *
	 * @param string $slug The folder.
	 *
	 * @return array|null
	 */
	private function record( string $slug ): ?array {
		return $this->site_options[ PluginChecksums::OPTION ][ "$slug/$slug.php" ] ?? null;
	}

	public function test_changed_missing_and_added_files_are_counted(): void {
		$this->install(
			'fixture-one',
			'1.0.0',
			[
				'includes/a.php' => '<?php // a, changed on the site',
				'includes/b.php' => '<?php // b',
				'readme.txt'     => 'Stable tag: 1.0.1',
				'cache/log.txt'  => 'added on the site',
			]
		);
		$files = $this->sums_on_disk( 'fixture-one' );
		unset( $files['cache/log.txt'] );
		$files['includes/a.php']    = self::sum( '<?php // a' );
		$files['includes/gone.php'] = self::sum( '<?php // deleted on the site' );
		// The readme of the tag may change without a new version.
		$files['readme.txt'] = self::sum( 'Stable tag: 1.0.0' );
		$this->publish( 'fixture-one', '1.0.0', $files );

		PluginChecksums::check();

		$this->assertSame( [ $this->url( 'fixture-one', '1.0.0' ) ], $this->urls() );
		$args = $this->requests[0][1];
		$this->assertLessThanOrEqual( 10, $args['timeout'] );
		$this->assertSame( 0, $args['redirection'], 'HTTPS only: no redirect is followed' );
		$this->assertStringStartsWith( 'Scanfully/', $args['user-agent'], 'nothing about the site' );
		$this->assertSame(
			[
				'checked_at'    => gmdate( 'c', (int) self::START ),
				'version'       => '1.0.0',
				'changed'       => 1,
				'missing'       => 1,
				'added'         => 1,
				'changed_paths' => [ 'includes/a.php' ],
			],
			PluginChecksums::report( 'fixture-one/fixture-one.php', '1.0.0' )
		);
		$this->assertNull( PluginChecksums::report( 'fixture-one/fixture-one.php', '1.1.0' ), 'a check of another version is unknown' );
		$this->assertNull( PluginChecksums::report( 'other/other.php', '1.0.0' ), 'not checked' );
	}

	public function test_string_and_list_checksums_and_a_list_without_md5(): void {
		$this->install(
			'fixture-two',
			'2.0',
			[
				'a.php' => 'a',
				'b.php' => 'b',
				'c.php' => 'c',
				'd.php' => 'd',
				'e.php' => 'e',
			]
		);
		$files          = $this->sums_on_disk( 'fixture-two' );
		$files['a.php'] = [ 'md5' => md5( 'a' ) ];
		$files['b.php'] = [
			'md5'    => [ md5( 'old b' ), strtoupper( md5( 'b' ) ) ],
			'sha256' => [ hash( 'sha256', 'old b' ) ],
		];
		$files['c.php'] = [ 'md5' => [ md5( 'old c' ), md5( 'older c' ) ] ];
		$files['d.php'] = [ 'sha256' => hash( 'sha256', 'd' ) ];
		$files['e.php'] = [ 'sha256' => [ hash( 'sha256', 'old e' ) ] ];
		$this->publish( 'fixture-two', '2.0', $files );

		PluginChecksums::check();

		$report = PluginChecksums::report( 'fixture-two/fixture-two.php', '2.0' );
		$this->assertSame( [ 'c.php', 'e.php' ], $report['changed_paths'] );
		$this->assertSame( 2, $report['changed'] );
		$this->assertSame( 0, $report['missing'] );
		$this->assertSame( 0, $report['added'] );
	}

	public function test_at_most_ten_changed_paths_are_kept_in_order(): void {
		$files = [];
		for ( $i = 12; $i >= 1; $i-- ) {
			$files[ sprintf( 'src/file-%02d.php', $i ) ] = "edited $i";
		}
		$this->install( 'fixture-many', '3.1', $files );
		$sums = $this->sums_on_disk( 'fixture-many' );
		foreach ( array_keys( $files ) as $rel ) {
			$sums[ $rel ] = self::sum( 'original' );
		}
		$this->publish( 'fixture-many', '3.1', $sums );

		PluginChecksums::check();

		$report = PluginChecksums::report( 'fixture-many/fixture-many.php', '3.1' );
		$this->assertSame( 12, $report['changed'] );
		$this->assertSame(
			array_map( static fn( int $i ): string => sprintf( 'src/file-%02d.php', $i ), range( 1, 10 ) ),
			$report['changed_paths']
		);
	}

	public function test_a_version_wordpress_org_has_no_list_for_is_unknown_and_tried_again_after_a_week(): void {
		$this->install( 'premium-copy', '9.9' );

		PluginChecksums::check();
		$this->assertSame( [ $this->url( 'premium-copy', '9.9' ) ], $this->urls() );
		$this->assertNull( PluginChecksums::report( 'premium-copy/premium-copy.php', '9.9' ) );

		$this->clock += 6 * DAY_IN_SECONDS;
		PluginChecksums::check();
		$this->assertCount( 1, $this->requests, 'not asked again within the week' );

		$this->clock += DAY_IN_SECONDS + 1;
		PluginChecksums::check();
		$this->assertCount( 2, $this->requests );

		$this->install( 'premium-copy', '10.0' );
		PluginChecksums::check();
		$this->assertSame( $this->url( 'premium-copy', '10.0' ), $this->urls()[2], 'a new version is asked at once' );
	}

	public function test_a_failed_request_keeps_the_last_result_and_waits(): void {
		$this->install( 'fixture-flaky', '1.0' );
		$this->publish( 'fixture-flaky', '1.0' );
		$list = $this->answers[ $this->url( 'fixture-flaky', '1.0' ) ];
		PluginChecksums::check();
		$before = PluginChecksums::report( 'fixture-flaky/fixture-flaky.php', '1.0' );

		// The folder changes and the cached list expired; wordpress.org fails.
		$this->transients = [];
		$this->put( 'fixture-flaky', 'new.php', 'new' );
		$this->answers[ $this->url( 'fixture-flaky', '1.0' ) ] = [ 500, '' ];
		$this->clock += HOUR_IN_SECONDS;
		PluginChecksums::check();
		$this->assertCount( 2, $this->requests );
		$this->assertSame( $before, PluginChecksums::report( 'fixture-flaky/fixture-flaky.php', '1.0' ), 'the last result stays' );

		$this->answers[ $this->url( 'fixture-flaky', '1.0' ) ] = [ 0, '' ];
		$this->clock += HOUR_IN_SECONDS;
		PluginChecksums::check();
		$this->assertCount( 2, $this->requests, 'tried again only after six hours' );

		$this->answers[ $this->url( 'fixture-flaky', '1.0' ) ] = $list;
		$this->clock += 6 * HOUR_IN_SECONDS;
		PluginChecksums::check();
		$this->assertCount( 3, $this->requests );
		$this->assertSame( 1, PluginChecksums::report( 'fixture-flaky/fixture-flaky.php', '1.0' )['added'] );
	}

	public function test_single_file_plugins_and_other_update_servers_are_not_checked(): void {
		$this->install( 'premium', '2.0', [], [ 'UpdateURI' => 'https://updates.example.com/premium' ] );
		$this->install( 'opted-out', '1.0', [], [ 'UpdateURI' => 'false' ] );
		$this->install( 'vendor-updates', '1.0' );
		$this->install( 'on-wporg', '1.0', [], [ 'UpdateURI' => 'https://wordpress.org/plugins/on-wporg/' ] );
		$this->install( 'on-worg', '1.0', [], [ 'UpdateURI' => 'w.org/plugin/on-worg' ] );
		$this->install( 'in-check', '1.0' );
		$this->installed['hello.php'] = [
			'Name'    => 'Hello Dolly',
			'Version' => '1.7.2',
		];
		$this->updates->response['vendor-updates/vendor-updates.php'] = (object) [
			'id'          => 'vendor-updates/vendor-updates.php',
			'new_version' => '1.1',
		];
		$this->updates->no_update['in-check/in-check.php']            = [
			'id'          => 'w.org/plugins/in-check',
			'new_version' => '1.0',
		];

		PluginChecksums::check();

		$urls = $this->urls();
		sort( $urls );
		$this->assertSame(
			[
				$this->url( 'in-check', '1.0' ),
				$this->url( 'on-worg', '1.0' ),
				$this->url( 'on-wporg', '1.0' ),
			],
			$urls
		);
		$this->assertNull( $this->record( 'premium' ) );
		$this->assertArrayNotHasKey( 'hello.php', $this->site_options[ PluginChecksums::OPTION ] );
		$this->assertNull( PluginChecksums::slug( 'Upper-Case/plugin.php', [], null ), 'no folder name wordpress.org would use' );
		$this->assertNull( PluginChecksums::slug( 'a/b/c.php', [], null ) );
	}

	public function test_a_plugin_is_checked_again_only_when_its_version_or_folder_changes(): void {
		$this->install( 'fixture-watch', '1.0', [ 'lib/x.php' => 'x' ] );
		$this->publish( 'fixture-watch', '1.0' );

		PluginChecksums::check();
		$this->assertCount( 1, $this->requests );
		$this->assertCount( 1, $this->transients, 'the list is kept' );
		$first = PluginChecksums::report( 'fixture-watch/fixture-watch.php', '1.0' );
		$this->assertSame( 0, $first['changed'] );

		// Nothing changed: no request, no new comparison.
		$this->clock += HOUR_IN_SECONDS;
		PluginChecksums::check();
		$this->assertCount( 1, $this->requests );
		$this->assertSame( $first, PluginChecksums::report( 'fixture-watch/fixture-watch.php', '1.0' ) );
		$this->assertSame( (int) $this->clock, $this->record( 'fixture-watch' )['seen_at'] );

		// A file edited on the site: compared again with the kept list.
		$this->put( 'fixture-watch', 'lib/x.php', 'x, edited' );
		touch( WP_PLUGIN_DIR . '/fixture-watch/lib/x.php', (int) self::START + 99 );
		$this->clock += HOUR_IN_SECONDS;
		PluginChecksums::check();
		$this->assertCount( 1, $this->requests, 'the kept list is used' );
		$second = PluginChecksums::report( 'fixture-watch/fixture-watch.php', '1.0' );
		$this->assertSame( [ 'lib/x.php' ], $second['changed_paths'] );
		$this->assertSame( gmdate( 'c', (int) $this->clock ), $second['checked_at'] );

		// A new version: its own list.
		$this->install( 'fixture-watch', '1.1', [ 'lib/x.php' => 'x' ] );
		$this->publish( 'fixture-watch', '1.1' );
		$this->clock += HOUR_IN_SECONDS;
		PluginChecksums::check();
		$this->assertSame( $this->url( 'fixture-watch', '1.1' ), $this->urls()[1] );
		$this->assertSame( 0, PluginChecksums::report( 'fixture-watch/fixture-watch.php', '1.1' )['changed'] );
		$this->assertNull( PluginChecksums::report( 'fixture-watch/fixture-watch.php', '1.0' ) );

		// A plugin that is gone loses its record.
		unset( $this->installed['fixture-watch/fixture-watch.php'] );
		PluginChecksums::check();
		$this->assertSame( [], $this->site_options[ PluginChecksums::OPTION ] );
	}

	public function test_a_run_stops_starting_plugins_when_its_budget_is_spent(): void {
		foreach ( [ 'budget-a', 'budget-b', 'budget-c' ] as $slug ) {
			$this->install( $slug, '1.0' );
			$this->publish( $slug, '1.0' );
		}
		$this->request_takes = 3.0;

		PluginChecksums::check();
		$this->assertSame( [ $this->url( 'budget-a', '1.0' ), $this->url( 'budget-b', '1.0' ) ], $this->urls(), 'the third would start after 6 of 5 seconds' );
		$this->assertNull( $this->record( 'budget-c' ) );

		$this->clock += HOUR_IN_SECONDS;
		PluginChecksums::check();
		$this->assertSame( $this->url( 'budget-c', '1.0' ), $this->urls()[2], 'the plugin never looked at goes first' );
		$this->assertCount( 3, $this->requests );
		foreach ( [ 'budget-a', 'budget-b', 'budget-c' ] as $slug ) {
			$this->assertNotNull( PluginChecksums::report( "$slug/$slug.php", '1.0' ) );
		}
	}

	public function test_a_check_that_takes_too_long_stops_and_waits_a_day(): void {
		$files = [];
		for ( $i = 1; $i <= 6; $i++ ) {
			$files[ "f$i.php" ] = "f$i";
		}
		$this->install( 'fixture-slow', '1.0', $files );
		$this->publish( 'fixture-slow', '1.0' );
		PluginChecksums::$plugin_limit = 2.0;
		// Every look at the clock takes a second.
		PluginChecksums::$clock = function (): float {
			$this->clock += 1.0;
			return $this->clock;
		};

		PluginChecksums::check();
		$this->assertNull( PluginChecksums::report( 'fixture-slow/fixture-slow.php', '1.0' ) );
		$record = $this->record( 'fixture-slow' );
		$this->assertGreaterThan( $this->clock + HOUR_IN_SECONDS * 23, $record['retry_at'] );

		$this->clock += HOUR_IN_SECONDS;
		PluginChecksums::check();
		$this->assertSame( $record['retry_at'], $this->record( 'fixture-slow' )['retry_at'], 'not tried within the day' );
	}

	public function test_links_out_of_the_plugin_folder_are_not_followed(): void {
		if ( ! function_exists( 'symlink' ) || '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'No symbolic links here.' );
		}
		mkdir( $this->tmp . '/outside/dir', 0777, true );
		file_put_contents( $this->tmp . '/outside/secret.php', 'secret' );
		file_put_contents( $this->tmp . '/outside/dir/x.php', 'x' );
		file_put_contents( $this->tmp . '/outside/dir/y.php', 'y' );
		$this->install( 'fixture-links', '1.0', [ 'inc/real.php' => 'real' ] );
		$root = WP_PLUGIN_DIR . '/fixture-links';
		foreach (
			[
				'linked.php'  => $this->tmp . '/outside/secret.php',
				'linked-dir'  => $this->tmp . '/outside/dir',
				'alias.php'   => 'inc/real.php',
				'inc-alias'   => 'inc',
				'loop'        => '.',
				'unlisted'    => $this->tmp . '/outside/dir',
			] as $name => $target
		) {
			symlink( $target, "$root/$name" );
			$this->links[] = "$root/$name";
		}
		$sums                        = $this->sums_on_disk_without_links( 'fixture-links' );
		$sums['linked.php']          = self::sum( 'not the secret' );
		$sums['linked-dir/x.php']    = self::sum( 'not x' );
		$sums['alias.php']           = self::sum( 'not real' );
		$sums['inc-alias/real.php']  = self::sum( 'real' );
		$this->publish( 'fixture-links', '1.0', $sums );

		PluginChecksums::check();

		$report = PluginChecksums::report( 'fixture-links/fixture-links.php', '1.0' );
		$this->assertSame( [ 'alias.php' ], $report['changed_paths'], 'a link to a file inside the folder is read; one leading out is not' );
		$this->assertSame( 0, $report['missing'], 'what a link to a folder holds is not missing' );
		$this->assertSame( 0, $report['added'], 'nor added' );
	}

	/**
	 * The checksums of a plugin's real files, links left out.
	 *
	 * @param string $slug The folder.
	 *
	 * @return array<string, array{md5: string, sha256: string}>
	 */
	private function sums_on_disk_without_links( string $slug ): array {
		$root = WP_PLUGIN_DIR . "/$slug";
		return [
			"$slug.php"    => self::sum( (string) file_get_contents( "$root/$slug.php" ) ),
			'inc/real.php' => self::sum( 'real' ),
		];
	}

	public function test_an_unreadable_file_is_skipped(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Root reads every file.' );
		}
		$this->install(
			'fixture-locked',
			'1.0',
			[
				'locked.php' => 'locked',
				'open.php'   => 'open, edited',
			]
		);
		$sums               = $this->sums_on_disk( 'fixture-locked' );
		$sums['locked.php'] = self::sum( 'something else' );
		$sums['open.php']   = self::sum( 'open' );
		$this->publish( 'fixture-locked', '1.0', $sums );
		chmod( WP_PLUGIN_DIR . '/fixture-locked/locked.php', 0000 );
		$this->locked[] = WP_PLUGIN_DIR . '/fixture-locked/locked.php';

		PluginChecksums::check();

		$report = PluginChecksums::report( 'fixture-locked/fixture-locked.php', '1.0' );
		$this->assertSame( [ 'open.php' ], $report['changed_paths'] );
		$this->assertSame( 0, $report['missing'] );
	}

	public function test_nothing_is_requested_when_the_site_blocks_requests(): void {
		$this->install( 'fixture-blocked', '1.0' );
		$this->publish( 'fixture-blocked', '1.0' );
		$this->blocked = true;

		PluginChecksums::check();

		$this->assertSame( [], $this->requests );
		$this->assertNull( $this->record( 'fixture-blocked' ), 'tried again on the next run' );
	}

	public function test_a_list_that_leaves_the_folder_or_is_no_list_is_refused(): void {
		$this->assertNull( PluginChecksums::parse( '{"files":{"../wp-config.php":{"md5":"' . md5( 'x' ) . '"}}}' ) );
		$this->assertNull( PluginChecksums::parse( '{"files":{"/etc/passwd":{"md5":"' . md5( 'x' ) . '"}}}' ) );
		$this->assertNull( PluginChecksums::parse( '<html>Not found</html>' ) );
		$this->assertNull( PluginChecksums::parse( '{"files":{"a.php":{"md5":"nothex"}}}' ) );
		$this->assertSame( [ 'a.php' => [ md5( 'a' ) ] ], PluginChecksums::parse( '{"files":{"a.php":{"md5":"' . md5( 'a' ) . '","sha256":"' . hash( 'sha256', 'a' ) . '"}}}' ) );
	}

	public function test_the_results_and_the_job_go_when_the_plugin_is_deactivated(): void {
		$this->install( 'fixture-gone', '1.0' );
		$this->publish( 'fixture-gone', '1.0' );
		PluginChecksums::check();
		$this->assertNotSame( [], $this->transients );

		PluginChecksums::deactivated( false );

		$this->assertArrayNotHasKey( PluginChecksums::OPTION, $this->site_options );
		$this->assertSame( [], $this->transients, 'the kept lists go too' );
		$this->assertSame( [ [ 'unschedule', PluginChecksums::ACTION, [], 'scanfully' ] ], $this->as_calls );
	}

	public function test_a_network_keeps_its_results_when_one_site_deactivates_the_plugin(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_main_site' )->justReturn( false );
		$this->site_options[ PluginChecksums::OPTION ] = [ 'a/a.php' => [ 'version' => '1.0' ] ];

		PluginChecksums::deactivated( false );
		$this->assertArrayHasKey( PluginChecksums::OPTION, $this->site_options );

		PluginChecksums::deactivated( true );
		$this->assertArrayNotHasKey( PluginChecksums::OPTION, $this->site_options );
	}

	public function test_the_job_is_scheduled_hourly_on_a_connected_site_only(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
		Functions\when( 'as_schedule_recurring_action' )->alias(
			function ( ...$args ): void {
				$this->as_calls[] = array_merge( [ 'schedule' ], $args );
			}
		);

		PluginChecksums::maybe_schedule();
		$this->assertCount( 0, $this->as_calls, 'not connected' );

		$this->options['scanfully_connect_is_connected'] = 'yes';
		PluginChecksums::maybe_schedule();
		$this->assertCount( 1, $this->as_calls );
		$this->assertSame( [ HOUR_IN_SECONDS, PluginChecksums::ACTION, [], 'scanfully', true ], array_slice( $this->as_calls[0], 2 ) );

		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_main_site' )->justReturn( false );
		PluginChecksums::maybe_schedule();
		$this->assertCount( 1, $this->as_calls, 'a network checks from its main site' );
	}

	public function test_the_inventory_after_a_job_leaves_the_file_checks_out(): void {
		$inventory = ManageInventory::from_site_data(
			[
				'plugins' => [
					[
						'slug'  => 'fixture',
						'files' => [ 'changed' => 1 ],
					],
				],
			]
		);

		$this->assertSame( [ [ 'slug' => 'fixture' ] ], $inventory['plugins'] );
	}
}
