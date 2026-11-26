<?php
/**
 * Manage job run unit tests: the site is left clean whatever happens, and
 * the update events a job causes carry its id.
 *
 * @package Scanfully\Tests\Unit\Manage
 */

namespace Scanfully\Tests\Unit\Manage;

use Brain\Monkey\Functions;
use Scanfully\Manage\Failure;
use Scanfully\Manage\JobRun;
use Scanfully\Manage\RunLock;
use Scanfully\Manage\UpgraderSkin;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \Scanfully\Manage\JobRun
 * @covers \Scanfully\Manage\Failure
 * @covers \Scanfully\Manage\RunLock
 * @covers \Scanfully\Manage\UpgraderSkin
 */
final class JobRunTest extends TestCase {

	private const JOB = 'a1a1a1a1-1111-4111-8111-111111111111';

	/**
	 * A folder standing in for the WordPress folder.
	 *
	 * @var string
	 */
	private string $root;

	protected function setUp(): void {
		parent::setUp();
		$this->root      = sys_get_temp_dir() . '/scanfully-jobrun-' . uniqid( '', true );
		$GLOBALS['wpdb'] = new FakeWpdb();
		mkdir( $this->root );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		);
		Functions\when( 'wp_generate_uuid4' )->alias( fn() => 'e1e1e1e1-1111-4111-8111-' . bin2hex( random_bytes( 6 ) ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		$maintenance = $this->root . '/.maintenance';
		if ( is_dir( $maintenance ) ) {
			rmdir( $maintenance );
		} elseif ( is_file( $maintenance ) ) {
			unlink( $maintenance );
		}
		rmdir( $this->root );
		parent::tearDown();
	}

	private function run_for( ?callable $on_stop = null ): JobRun {
		return new JobRun( self::JOB, $on_stop, $this->root . '/.maintenance' );
	}

	public function test_a_maintenance_file_the_job_caused_is_removed(): void {
		$run = $this->run_for();
		file_put_contents( $this->root . '/.maintenance', '<?php $upgrading = 1;' );

		$this->assertNull( $run->clean() );
		$this->assertFileDoesNotExist( $this->root . '/.maintenance' );
		$this->assertStringContainsString( 'removed the maintenance file', implode( ' ', $run->log_lines() ) );
	}

	public function test_a_maintenance_file_that_was_there_before_is_left(): void {
		file_put_contents( $this->root . '/.maintenance', '<?php $upgrading = 1;' );
		$run = $this->run_for();

		$this->assertNull( $run->clean() );
		$this->assertFileExists( $this->root . '/.maintenance', 'someone else\'s maintenance' );
	}

	public function test_a_maintenance_file_that_cannot_be_removed_is_the_problem_reported(): void {
		$run = $this->run_for();
		mkdir( $this->root . '/.maintenance' ); // Exists, and no file delete removes it.

		$problem = $run->clean();

		$this->assertSame( 'maintenance', $problem['class'] ?? '' );
		$this->assertNull( $run->clean(), 'the clean-up runs once' );
	}

	public function test_clean_up_tasks_run_once_and_the_first_problem_is_reported(): void {
		$run   = $this->run_for();
		$calls = 0;
		$run->on_exit(
			function () use ( &$calls ): array {
				++$calls;
				return [
					'class'   => 'fatal',
					'message' => 'The plugin could not be switched on again.',
				];
			}
		);
		$run->on_exit(
			static function (): void {
				throw new \RuntimeException( 'second task' );
			}
		);

		$this->assertSame( 'fatal', $run->clean()['class'] ?? '' );
		$run->release();
		$this->assertSame( 1, $calls );
	}

	public function test_php_stopping_mid_job_cleans_up_reports_and_releases_the_lock(): void {
		$stopped = [];
		$run     = $this->run_for(
			function ( string $class, string $message ) use ( &$stopped ): void {
				$stopped = [ $class, $message ];
			}
		);
		RunLock::take( self::JOB, time() + 600, time() );
		$switched_on = false;
		$run->on_exit(
			function () use ( &$switched_on ): ?array {
				$switched_on = true;
				return null;
			}
		);
		file_put_contents( $this->root . '/.maintenance', '<?php $upgrading = 1;' );

		$run->shutdown();

		$this->assertSame( 'fatal', $stopped[0] ?? '' );
		$this->assertStringContainsString( 'PHP stopped while the job ran', $stopped[1] ?? '' );
		$this->assertTrue( $switched_on, 'the plugin the upgrader switched off is switched on again' );
		$this->assertFileDoesNotExist( $this->root . '/.maintenance' );
		$this->assertNull( RunLock::holder( time() ), 'the lock is released' );

		$stopped = [];
		$run->shutdown();
		$this->assertSame( [], $stopped, 'a released run does nothing on shutdown' );
	}

	public function test_a_run_that_ended_does_nothing_on_shutdown(): void {
		$called = false;
		$run    = $this->run_for(
			function () use ( &$called ): void {
				$called = true;
			}
		);
		$run->release();
		$run->shutdown();

		$this->assertFalse( $called );
	}

	public function test_the_update_events_the_job_causes_carry_its_id(): void {
		$run = $this->run_for();

		$tagged = $run->tag_event( [ 'slug' => 'akismet/akismet.php' ], 'PluginUpdate' );
		$this->assertSame( self::JOB, $tagged['manage_job_id'] );
		$this->assertSame( [ $tagged['activity_id'] ], $run->activity_ids() );

		$this->assertSame( [ 'title' => 'Hello' ], $run->tag_event( [ 'title' => 'Hello' ], 'PostSaved' ), 'other events stay as they are' );
		$failed = $run->tag_event( [ 'slug' => 'twentytwentyfour' ], 'ThemeUpdateFailed' );
		$this->assertSame( self::JOB, $failed['manage_job_id'] );
		$this->assertCount( 2, $run->activity_ids() );

		$run->release();
		$this->assertSame( [ 'version' => '6.9.3' ], $run->tag_event( [ 'version' => '6.9.3' ], 'CoreUpdate' ), 'nothing after the run' );
	}

	public function test_the_install_toggle_switch_and_delete_events_the_job_causes_carry_its_id(): void {
		$run = $this->run_for();

		foreach ( [ 'PluginInstalled', 'ThemeInstalled', 'PluginActivate', 'PluginDeactivate', 'PluginDeleted', 'ThemeDeleted', 'ThemeSwitched' ] as $type ) {
			$this->assertSame( self::JOB, $run->tag_event( [ 'slug' => 'x' ], $type )['manage_job_id'] ?? null, $type );
		}
		$this->assertCount( 7, $run->activity_ids() );
	}

	/**
	 * @dataProvider provide_wordpress_errors
	 *
	 * @param string $code    The WP_Error code.
	 * @param string $message Its message and detail.
	 * @param string $class   The error class.
	 */
	public function test_wordpress_errors_map_to_the_api_classes( string $code, string $message, string $class ): void {
		$this->assertSame( $class, Failure::class_of( $code, $message ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function provide_wordpress_errors(): array {
		return [
			'credentials needed'    => [ 'fs_unavailable', 'Could not access filesystem.', 'filesystem' ],
			'no plugins folder'     => [ 'fs_no_plugins_dir', 'Unable to locate WordPress plugin directory.', 'filesystem' ],
			'copy failed'           => [ 'copy_failed_copy_dir', 'Could not copy file.', 'filesystem' ],
			'disk full'             => [ 'disk_full_unzip_file', 'Could not copy files. You may have run out of disk space.', 'filesystem' ],
			'mkdir'                 => [ 'mkdir_failed_ziparchive', 'Could not create directory.', 'filesystem' ],
			'not found'             => [ 'download_failed', 'Download failed. Not Found', 'package' ],
			'license'               => [ 'download_failed', 'Download failed. Unauthorized', 'license' ],
			'forbidden'             => [ 'download_failed', 'Download failed. Forbidden', 'license' ],
			'no package'            => [ 'no_package', 'Update package not available.', 'license' ],
			'timeout'               => [ 'download_failed', 'Download failed. cURL error 28: Operation timed out after 300000 milliseconds', 'timeout' ],
			'bad zip'               => [ 'incompatible_archive', 'The package could not be installed. PCLZIP_ERR_BAD_FORMAT', 'package' ],
			'no plugin in the zip'  => [ 'incompatible_archive_no_plugins', 'No valid plugins were found.', 'package' ],
			'requires php'          => [ 'incompatible_php_required_version', 'The PHP version on your server is 7.4, however the uploaded plugin requires 8.1.', 'not_supported' ],
			'core php'              => [ 'php_not_compatible', 'The update cannot be installed because WordPress 7.1 requires PHP version 7.4 or higher.', 'not_supported' ],
			'core lock'             => [ 'locked', 'Another update is currently in progress.', 'other' ],
			'up to date'            => [ 'up_to_date', 'The plugin is at the latest version.', 'not_available' ],
			'anything else'         => [ 'something_new', 'Something new went wrong.', 'other' ],
		];
	}

	public function test_held_heartbeats_send_one_once_they_go_again(): void {
		$sent = 0;
		$beat = new \Scanfully\Manage\Heartbeat(
			static function () use ( &$sent ): bool {
				++$sent;
				return true;
			},
			0
		);
		$beat->start();
		$sent = 0;
		$run  = $this->run_for();
		$run->set_heartbeat( $beat );

		$run->hold_beats( true );
		$run->beat( true );
		$run->beat();
		$this->assertSame( 0, $sent, 'none while held' );
		$run->hold_beats( false );
		$this->assertSame( 1, $sent, 'one for those asked for meanwhile' );
		$run->hold_beats( true );
		$run->hold_beats( false );
		$this->assertSame( 1, $sent, 'none when none was asked for' );
		$run->beat();
		$this->assertSame( 2, $sent );
	}

	public function test_text_posted_loses_url_secrets_and_server_paths(): void {
		$clean = Failure::clean( 'Downloading update from <span class="code">https://user:pass@updates.scanfully.com/download/pro.zip?license_key=SECRET&site=x#frag</span>&#8230; ' . ABSPATH . 'wp-content/upgrade/pro.tmp' );

		$this->assertStringNotContainsString( 'SECRET', $clean );
		$this->assertStringNotContainsString( 'pass', $clean );
		$this->assertStringNotContainsString( 'frag', $clean );
		$this->assertStringNotContainsString( ABSPATH, $clean );
		$this->assertStringContainsString( 'https://updates.scanfully.com/…/pro.zip', $clean, 'scheme, host and the last path segment only' );
		$this->assertStringContainsString( 'wp-content/upgrade/pro.tmp', $clean );
	}

	public function test_a_url_keeps_only_its_scheme_host_and_last_segment(): void {
		$this->assertSame( 'get https://vendor.scanfully.com/…/plugin.zip', Failure::clean( 'get https://user:secret@vendor.scanfully.com/dl/LICENSE-KEY-123/plugin.zip?x=1' ) );
		$this->assertSame( 'get https://vendor.scanfully.com:8443/plugin.zip', Failure::clean( 'get https://vendor.scanfully.com:8443/plugin.zip#frag' ) );
		$this->assertSame( 'get https://vendor.scanfully.com', Failure::clean( 'get https://admin:pw@vendor.scanfully.com' ) );
	}

	public function test_the_log_keeps_the_last_lines_cleaned_and_cut(): void {
		$lines = [ 'Downloading update from https://downloads.wordpress.org/plugin/akismet.5.3.1.zip?key=abc&#8230;', '', 42, str_repeat( 'y', 500 ) ];

		$log = Failure::log( $lines );

		$this->assertSame( 'Downloading update from https://downloads.wordpress.org/…/akismet.5.3.1.zip…', $log[0], 'the query string goes, the ellipsis after it stays' );
		$this->assertSame( 'from https://downloads.wordpress.org/…/classic-editor.1.7.0.zip… done', Failure::clean( 'from https://downloads.wordpress.org/plugin/classic-editor.1.7.0.zip&#8230; done' ), 'an ellipsis right after a URL is not part of it' );
		$this->assertCount( 2, $log );
		$this->assertSame( 300, mb_strlen( $log[1] ) );
		$this->assertCount( 3, Failure::log( array_fill( 0, 10, 'line' ), 3 ) );
	}

	public function test_the_log_has_the_run_s_lines_and_the_upgrader_s_messages_in_the_order_they_came(): void {
		$run               = $this->run_for();
		$skin              = new UpgraderSkin( $run );
		$upgrader          = new \WP_Upgrader();
		$upgrader->strings = [
			'unpack_package'  => 'Unpacking the update&#8230;',
			'maintenance_end' => 'Disabling Maintenance mode&#8230;',
		];
		$skin->upgrader    = $upgrader;

		$this->assertFalse( $run->saw_upgrader() );
		$run->log( 'Scanfully kept no backup of version 1.0.0 of the plugin.' );
		$skin->feedback( 'unpack_package' );
		$skin->feedback( '' );
		$skin->feedback( [ 'no', 'message' ] );
		$skin->feedback( new \WP_Error( 'copy_failed', 'Could not copy file.' ) );
		$run->log( 'Scanfully switched the plugin on again after the update, as it was active before.' );
		$skin->feedback( 'maintenance_end' );
		$skin->step_feedback( 'Upgrading database&#8230;' );
		$run->log( 'The site showed WordPress\'s maintenance page for less than a second while the files were replaced.' );

		$this->assertTrue( $run->saw_upgrader() );
		$this->assertSame(
			[
				'Scanfully kept no backup of version 1.0.0 of the plugin.',
				'Unpacking the update…',
				'Could not copy file.',
				'Scanfully switched the plugin on again after the update, as it was active before.',
				'Disabling Maintenance mode…',
				'Upgrading database…',
				'The site showed WordPress\'s maintenance page for less than a second while the files were replaced.',
			],
			$run->ordered_log(),
			'only the messages the skin kept, as it kept them'
		);
		$this->assertCount( 4, $skin->messages() );
		$this->assertCount( 3, $run->log_lines(), 'the run\'s own lines, as before' );
	}

	public function test_the_ordered_log_keeps_as_many_lines_of_each_kind_as_before(): void {
		$run = $this->run_for();
		for ( $i = 1; $i <= 70; $i++ ) {
			$run->upgrader_line( 'Upgrader line ' . $i );
			$run->log( 'Run line ' . $i );
		}
		$run->upgrader_line( '   ' );

		$log = $run->ordered_log();

		$this->assertCount( 2 * Failure::LOG_LINES, $log, 'the last lines of each, as when they were side by side' );
		$this->assertSame( [ 'Upgrader line 11', 'Run line 11', 'Upgrader line 12' ], array_slice( $log, 0, 3 ) );
		$this->assertSame( 'Run line 70', end( $log ) );
	}
}
