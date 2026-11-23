<?php
/**
 * Manage maintenance mode unit tests: when a replace of a plugin or theme
 * turns WordPress's maintenance mode on and off.
 *
 * @package Scanfully\Tests\Unit\Manage
 */

namespace Scanfully\Tests\Unit\Manage;

use Brain\Monkey\Functions;
use Scanfully\Manage\Heartbeat;
use Scanfully\Manage\JobRun;
use Scanfully\Manage\Maintenance;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \Scanfully\Manage\Maintenance
 * @covers \Scanfully\Manage\JobRun
 * @covers \Scanfully\Manage\Heartbeat
 */
final class MaintenanceTest extends TestCase {

	use UpgraderHooks;

	private const JOB = 'c3c3c3c3-3333-4333-8333-333333333333';

	private const PLUGIN = 'woocommerce/woocommerce.php';

	/**
	 * A folder for the maintenance file.
	 *
	 * @var string
	 */
	private string $tmp;

	/**
	 * Active plugins, by file.
	 *
	 * @var array<string, bool>
	 */
	private array $active = [ self::PLUGIN => true ];

	/**
	 * The site's theme and its parent.
	 *
	 * @var array{0: string, 1: string}
	 */
	private array $site_theme = [ 'storefront-child', 'storefront' ];

	/**
	 * The time the clock answers.
	 *
	 * @var float
	 */
	private float $now = 1000.0;

	protected function set_up(): void {
		parent::set_up();
		$this->tmp = sys_get_temp_dir() . '/scanfully-maintenance-' . uniqid( '', true );
		mkdir( $this->tmp );
		$this->keep_upgrader_hooks();
		Maintenance::$clock = fn(): float => $this->now;

		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'is_plugin_active' )->alias( fn( string $file ): bool => $this->active[ $file ] ?? false );
		Functions\when( 'get_stylesheet' )->alias( fn(): string => $this->site_theme[0] );
		Functions\when( 'get_template' )->alias( fn(): string => $this->site_theme[1] );
		Functions\when( 'is_wp_error' )->alias( static fn( $thing ): bool => $thing instanceof \WP_Error );
	}

	protected function tear_down(): void {
		Maintenance::$clock = null;
		if ( is_file( $this->maintenance_file() ) ) {
			unlink( $this->maintenance_file() );
		}
		rmdir( $this->tmp );
		parent::tear_down();
	}

	/**
	 * The maintenance file of the test's runs.
	 *
	 * @return string
	 */
	public function maintenance_file(): string {
		return $this->tmp . '/.maintenance';
	}

	/**
	 * A run, started now.
	 *
	 * @return JobRun
	 */
	private function job_run(): JobRun {
		return new JobRun( self::JOB, null, $this->maintenance_file() );
	}

	/**
	 * A fake upgrader with WordPress's maintenance switch.
	 *
	 * @return MaintenanceUpgrader
	 */
	private function upgrader(): MaintenanceUpgrader {
		return new MaintenanceUpgrader( $this );
	}

	/**
	 * Replace the files as WordPress's upgrader does, the given seconds
	 * after the folder moved away.
	 *
	 * @param Maintenance $maintenance The maintenance mode of the replace.
	 * @param float       $seconds     How long the replace takes.
	 */
	private function replace( Maintenance $maintenance, float $seconds = 0.2 ): void {
		$maintenance->watch( $this->upgrader() );
		$this->upgrader_moves_folder();
		$this->now += $seconds;
		$this->upgrader_files_in_place();
		$maintenance->end();
	}

	public function test_an_active_plugin_is_replaced_behind_the_maintenance_page(): void {
		$run         = $this->job_run();
		$maintenance = Maintenance::plugin( self::PLUGIN, $run );
		$upgrader    = $this->upgrader();
		$maintenance->watch( $upgrader );

		$this->assertTrue( $upgrader->bulk, 'WordPress\'s own switches stand down, as in a bulk update' );
		$this->assertSame( [], $this->maintenance_calls, 'nothing before WordPress starts the install' );
		$this->upgrader_moves_folder();
		$this->assertSame( [ true ], $this->maintenance_at_replace );
		$this->now += 3.4;
		$this->upgrader_files_in_place();
		$this->assertFalse( $this->in_maintenance(), 'off as soon as the files are in place' );
		$maintenance->end();

		$this->assertSame( [ true, false ], $this->maintenance_calls );
		$this->assertSame( [ 'The site showed WordPress\'s maintenance page for 3 seconds while the files were replaced.' ], $run->log_lines() );
	}

	public function test_an_inactive_plugin_needs_no_maintenance_page_except_on_a_network(): void {
		$run = $this->job_run();
		$this->replace( Maintenance::plugin( 'hello-dolly/hello.php', $run ) );
		$this->assertSame( [], $this->maintenance_calls, 'the site does not load it' );
		$this->assertSame( [], $run->log_lines() );

		Functions\when( 'is_multisite' )->justReturn( true );
		$this->replace( Maintenance::plugin( 'hello-dolly/hello.php', $run ) );
		$this->assertSame( [ true, false ], $this->maintenance_calls, 'a site of the network may load it' );
	}

	public function test_a_plugin_wordpress_switched_off_keeps_the_maintenance_page_until_the_job_ends_it(): void {
		$maintenance                  = Maintenance::plugin( self::PLUGIN, $this->job_run() );
		$this->active[ self::PLUGIN ] = false;
		$maintenance->watch( $this->upgrader() );

		$this->upgrader_moves_folder();
		$this->upgrader_files_in_place();
		$this->assertSame( [ true ], $this->maintenance_at_replace, 'decided before WordPress switched it off' );
		$this->assertTrue( $this->in_maintenance(), 'the site runs without the plugin until the job switches it on again' );
		$this->active[ self::PLUGIN ] = true;
		$maintenance->end();

		$this->assertSame( [ true, false ], $this->maintenance_calls );
	}

	public function test_an_inactive_plugin_on_a_network_ends_it_when_the_files_are_in_place(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		$maintenance = Maintenance::plugin( 'hello-dolly/hello.php', $this->job_run() );
		$maintenance->watch( $this->upgrader() );

		$this->upgrader_moves_folder();
		$this->upgrader_files_in_place();

		$this->assertFalse( $this->in_maintenance(), 'nothing was switched off' );
		$maintenance->end();
		$this->assertSame( [ true, false ], $this->maintenance_calls );
	}

	public function test_heartbeats_wait_while_the_maintenance_page_is_up(): void {
		$sent = [];
		$beat = new Heartbeat(
			function () use ( &$sent ): bool {
				$sent[] = $this->in_maintenance();
				return true;
			},
			0
		);
		$beat->start();
		$run         = $this->job_run();
		$maintenance = Maintenance::plugin( self::PLUGIN, $run );
		$run->set_heartbeat( $beat );
		$maintenance->watch( $this->upgrader() );
		$sent = [];

		$this->upgrader_moves_folder();
		$run->beat( true );
		$run->beat();
		$this->assertSame( [], $sent, 'held while the page is up' );
		$this->upgrader_files_in_place();
		$maintenance->end();
		$run->beat();

		$this->assertSame( [ false, false ], $sent, 'the one held goes once the site is up, then they go as before' );
	}

	public function test_the_theme_and_its_parent_are_replaced_behind_the_maintenance_page(): void {
		$this->replace( Maintenance::theme( 'storefront-child', $this->job_run() ) );
		$this->replace( Maintenance::theme( 'storefront', $this->job_run() ) );
		$this->replace( Maintenance::theme( 'twentyfive', $this->job_run() ) );
		$this->assertSame( [ true, false, true, false ], $this->maintenance_calls, 'the site\'s theme and its parent, not another theme' );

		Functions\when( 'is_multisite' )->justReturn( true );
		$this->replace( Maintenance::theme( 'twentyfive', $this->job_run() ) );
		$this->assertSame( [ true, false, true, false, true, false ], $this->maintenance_calls, 'any theme on a network' );
	}

	public function test_a_package_that_fails_its_checks_never_turns_it_on(): void {
		$maintenance = Maintenance::plugin( self::PLUGIN, $this->job_run() );
		$maintenance->watch( $this->upgrader() );

		$this->fire_upgrader_hook( 'upgrader_pre_install', true );
		$source = $this->fire_upgrader_hook( 'upgrader_source_selection', new \WP_Error( 'incompatible_archive_no_plugins', 'No valid plugins were found.' ) );
		$maintenance->end();

		$this->assertInstanceOf( \WP_Error::class, $source, 'the error goes on' );
		$this->assertSame( [], $this->maintenance_calls );
	}

	public function test_an_install_stopped_before_it_starts_never_turns_it_on(): void {
		$maintenance = Maintenance::plugin( self::PLUGIN, $this->job_run() );
		$maintenance->watch( $this->upgrader() );

		$response = $this->fire_upgrader_hook( 'upgrader_pre_install', new \WP_Error( 'bad_request', 'Invalid data provided.' ) );
		$this->fire_upgrader_hook( 'upgrader_source_selection', '/upgrade/package/' );
		$maintenance->end();

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( [], $this->maintenance_calls );
	}

	public function test_after_a_failed_replace_it_stays_on_until_the_job_ends_it(): void {
		$run         = $this->job_run();
		$maintenance = Maintenance::plugin( self::PLUGIN, $run );
		$maintenance->watch( $this->upgrader() );

		$this->upgrader_moves_folder();
		$this->fire_upgrader_hook( 'upgrader_post_install', new \WP_Error( 'copy_failed', 'Could not copy file.' ) );
		$this->assertTrue( $this->in_maintenance(), 'the version before is not back yet' );
		$this->now += 1.2;
		$maintenance->end();
		$maintenance->end();

		$this->assertSame( [ true, false ], $this->maintenance_calls, 'off once, however often the job ends it' );
		$this->assertSame( [ 'The site showed WordPress\'s maintenance page for 1 second while the files were replaced.' ], $run->log_lines() );
	}

	public function test_ending_it_stops_watching_the_upgrader(): void {
		$maintenance = Maintenance::plugin( self::PLUGIN, $this->job_run() );
		$maintenance->watch( $this->upgrader() );
		$maintenance->end();

		$this->upgrader_moves_folder();

		$this->assertSame( [], $this->maintenance_calls, 'a later install is not this job\'s replace' );
		$this->assertSame( [ false ], $this->maintenance_at_replace );
	}

	public function test_a_replace_outside_the_upgrader_runs_behind_the_maintenance_page_and_ends_it_when_it_throws(): void {
		$run         = $this->job_run();
		$maintenance = Maintenance::plugin( self::PLUGIN, $run );
		$maintenance->watch( $this->upgrader() );
		$maintenance->end();

		$answer = $maintenance->during(
			function (): ?string {
				$this->assertTrue( $this->in_maintenance() );
				return null;
			},
			'the version before was put back'
		);
		try {
			$maintenance->during(
				static function (): void {
					throw new \RuntimeException( 'disk full' );
				},
				'the version before was put back'
			);
			$this->fail( 'The exception went on.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'disk full', $e->getMessage() );
		}

		$this->assertNull( $answer, 'what the replace answers' );
		$this->assertSame( [ true, false, true, false ], $this->maintenance_calls );
		$this->assertFalse( $this->in_maintenance() );
		$this->assertSame( 'The site showed WordPress\'s maintenance page for less than a second while the version before was put back.', $run->log_lines()[0] );
	}

	public function test_a_maintenance_file_that_was_there_when_the_job_started_is_left_as_it_is(): void {
		file_put_contents( $this->maintenance_file(), '<?php $upgrading = 1234; ?>' );
		$run = $this->job_run();

		$this->replace( Maintenance::plugin( self::PLUGIN, $run ) );
		$run->clean();

		$this->assertSame( [], $this->maintenance_calls );
		$this->assertSame( '<?php $upgrading = 1234; ?>', (string) file_get_contents( $this->maintenance_file() ) );
		$this->assertSame( [], $run->log_lines() );
	}

	public function test_a_maintenance_file_someone_else_wrote_since_the_job_started_is_not_switched(): void {
		$run = $this->job_run();
		file_put_contents( $this->maintenance_file(), '<?php $upgrading = 1234; ?>' );

		$this->replace( Maintenance::plugin( self::PLUGIN, $run ) );

		$this->assertSame( [], $this->maintenance_calls );
		$this->assertSame( '<?php $upgrading = 1234; ?>', (string) file_get_contents( $this->maintenance_file() ) );
	}

	public function test_the_log_says_how_long_in_words(): void {
		$run = $this->job_run();
		foreach ( [ 0.4, 0.99, 1.0, 1.49, 1.5, 12.6 ] as $seconds ) {
			$this->replace( Maintenance::plugin( self::PLUGIN, $run ), $seconds );
		}

		$this->assertSame(
			[ 'less than a second', 'less than a second', '1 second', '1 second', '2 seconds', '13 seconds' ],
			array_map( static fn( string $line ): string => (string) preg_replace( '/^.* for (.*) while .*$/', '$1', $line ), $run->log_lines() )
		);
	}

	public function test_without_the_maintenance_switch_nothing_is_written(): void {
		$maintenance = Maintenance::plugin( self::PLUGIN, $this->job_run() );
		$maintenance->watch( new \stdClass() );

		$this->upgrader_moves_folder();
		$maintenance->end();

		$this->assertFalse( $this->in_maintenance() );
		$this->assertSame( [], $this->maintenance_calls );
	}
}

/**
 * Stands in for WordPress's upgrader: its bulk flag and maintenance switch.
 */
final class MaintenanceUpgrader {

	/**
	 * Whether the upgrader leaves maintenance mode to the caller.
	 *
	 * @var bool
	 */
	public bool $bulk = false;

	/**
	 * The test, which keeps the maintenance file.
	 *
	 * @var MaintenanceTest
	 */
	private MaintenanceTest $test;

	/**
	 * Constructor.
	 *
	 * @param MaintenanceTest $test The test.
	 */
	public function __construct( MaintenanceTest $test ) {
		$this->test = $test;
	}

	/**
	 * WordPress's maintenance switch.
	 *
	 * @param bool $enable Whether to turn it on.
	 *
	 * @return void
	 */
	public function maintenance_mode( bool $enable ): void {
		$this->test->maintenance_mode( $enable );
	}
}
