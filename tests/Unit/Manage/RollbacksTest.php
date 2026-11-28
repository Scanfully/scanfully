<?php
/**
 * Manage rollback action unit tests: an older version of an installed plugin
 * or theme put in place, from wordpress.org and from an upload, with
 * WordPress's upgrader faked and its temporary backup on disk.
 *
 * @package Scanfully\Tests\Unit\Manage
 */

namespace Scanfully\Tests\Unit\Manage;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Scanfully\Manage\Backups;
use Scanfully\Manage\JobFailed;
use Scanfully\Manage\JobRun;
use Scanfully\Manage\OwnUpdate;
use Scanfully\Manage\Package;
use Scanfully\Manage\RollbackUpgrade;
use Scanfully\Manage\Rollbacks;
use Scanfully\Manage\TempBackup;

/**
 * @covers \Scanfully\Manage\Rollbacks
 * @covers \Scanfully\Manage\TempBackup
 * @covers \Scanfully\Manage\WordPressOrg
 * @covers \Scanfully\Manage\OwnUpdate
 * @covers \Scanfully\Manage\Action
 * @covers \Scanfully\Manage\RollbackUpgrade
 * @covers \Scanfully\Manage\Backups
 */
final class RollbacksTest extends SiteTestCase {

	private const PLUGIN = 'classic-editor/classic-editor.php';

	private const FATAL = [
		'state' => 'fatal',
		'error' => [
			'message' => 'Uncaught Error: Call to undefined function gone()',
			'file'    => 'wp-content/plugins/classic-editor/classic-editor.php',
			'line'    => 9,
		],
	];

	/**
	 * The answers of the site checks, in turn; ok when none is left.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $checks = [];

	/**
	 * How many site checks ran.
	 *
	 * @var int
	 */
	private int $checked = 0;

	/**
	 * Whether the test made the upgrade-temp-backup folder.
	 *
	 * @var bool
	 */
	private bool $made_backup_root = false;

	/**
	 * The bytes the upload download serves.
	 *
	 * @var string
	 */
	private string $body = '';

	/**
	 * The downloads: URL and arguments.
	 *
	 * @var array<int, array{0: string, 1: array}>
	 */
	private array $downloads = [];

	/**
	 * The temporary files made.
	 *
	 * @var string[]
	 */
	private array $temp_files = [];

	/**
	 * The folders move_dir() moved: from, to, and whether the site was in
	 * maintenance mode then.
	 *
	 * @var array<int, array{0: string, 1: string, 2: bool}>
	 */
	private array $moves = [];

	/**
	 * Whether the maintenance file was there at each site check.
	 *
	 * @var bool[]
	 */
	private array $checked_in_maintenance = [];

	/**
	 * The calls of activate_plugin(): file, network-wide, silent.
	 *
	 * @var array<int, array{0: string, 1: bool, 2: bool}>
	 */
	private array $activations = [];

	/**
	 * The update events the rollback reported itself: the data, tagged, and
	 * whether the site was in maintenance mode then.
	 *
	 * @var array<int, array{data: mixed, maintenance: bool}>
	 */
	private array $reported = [];

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'WP_CONTENT_DIR' ) ) {
			define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
		}
		$root                   = dirname( TempBackup::local( 'plugins', 'x' ), 2 );
		$this->made_backup_root = ! is_dir( $root );
		$GLOBALS['wp_filesystem'] = new FakeFilesystem();

		$this->write_plugin( 'classic-editor', '1.7.0' );
		$this->active[ self::PLUGIN ] = true;
		$this->write_theme( 'blocksy', '2.1.0' );

		Functions\when( 'trailingslashit' )->alias( static fn( string $path ): string => rtrim( $path, '/\\' ) . '/' );
		Functions\when( 'move_dir' )->alias(
			function ( string $from, string $to ): bool {
				$this->moves[] = [ $from, $to, $this->in_maintenance() ];
				if ( ! is_dir( dirname( $to ) ) ) {
					mkdir( dirname( $to ), 0777, true );
				}
				return rename( $from, $to );
			}
		);
		Functions\when( 'activate_plugin' )->alias(
			function ( string $file, string $redirect = '', bool $network = false, bool $silent = false ) {
				$this->activations[]   = [ $file, $network, $silent ];
				$this->active[ $file ] = true;
				return null;
			}
		);
		OwnUpdate::$scraper = function (): array {
			++$this->checked;
			$this->checked_in_maintenance[] = $this->in_maintenance();
			return array_shift( $this->checks ) ?? [ 'state' => 'ok' ];
		};

		$this->wporg = static function ( string $kind, array $args ) {
			if ( ! in_array( $args['slug'], [ 'classic-editor', 'blocksy' ], true ) ) {
				return new \WP_Error( $kind . 's_api_failed', ucfirst( $kind ) . ' not found.' );
			}
			$base = "https://downloads.wordpress.org/$kind/{$args['slug']}";
			return (object) [
				'slug'          => $args['slug'],
				'version'       => '1.7.0',
				'download_link' => "$base.1.7.0.zip",
				'versions'      => [
					'1.6.7' => "$base.1.6.7.zip",
					'1.7.0' => "$base.1.7.0.zip",
					'2.0.0' => "$base.2.0.0.zip",
					'trunk' => "$base.zip",
				],
			];
		};
		// As WordPress: the folder goes to the temporary backup, the
		// package's files take its place, and the update event fires.
		$this->rollback = function ( string $kind, string $item, string $package, FakeInstaller $upgrader, array $args ): bool {
			$this->replace( $kind, $item, (string) $args['version'] );
			$upgrader->skin->feedback( 'process_success' );
			return true;
		};

		// Uploads.
		Functions\when( 'wp_tempnam' )->alias(
			function (): string {
				$file = $this->tmp . '/upload-' . count( $this->temp_files ) . '.tmp';
				touch( $file );
				$this->temp_files[] = $file;
				return $file;
			}
		);
		Functions\when( 'wp_remote_get' )->alias(
			function ( string $url, array $args ) {
				$this->downloads[] = [ $url, $args ];
				file_put_contents( $args['filename'], $this->body );
				return [ 'response' => [ 'code' => 200 ] ];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $response ) => $response['response']['code'] ?? '' );
		Package::$pause = static function (): void {};
	}

	protected function tearDown(): void {
		OwnUpdate::$scraper = null;
		Package::$pause     = null;
		unset( $GLOBALS['wp_filesystem'] );
		$root = dirname( TempBackup::local( 'plugins', 'x' ), 2 );
		if ( $this->made_backup_root ) {
			$this->remove( $root );
		} else {
			$this->remove( $root . '/plugins/classic-editor' );
			$this->remove( $root . '/plugins/other-plugin' );
			$this->remove( $root . '/themes/blocksy' );
		}
		parent::tearDown();
	}

	/**
	 * Do what WordPress's upgrader does with a package: move the folder to
	 * the temporary backup and put the package's files in its place, the
	 * plugin switched off for it, and fire the update event.
	 *
	 * @param string $kind    plugin_rollback or theme_rollback.
	 * @param string $item    The plugin file or stylesheet.
	 * @param string $version The version the package's files say.
	 */
	private function replace( string $kind, string $item, string $version ): void {
		$this->to_backup( $kind, $item );
		if ( 'plugin_rollback' === $kind ) {
			$this->active[ $item ] = false;
			$this->write_plugin( dirname( $item ), $version );
		} else {
			$this->write_theme( $item, $version );
		}
		$this->upgrader_files_in_place();
		$this->run->tag_event( [ 'slug' => $item ], 'plugin_rollback' === $kind ? 'PluginUpdate' : 'ThemeUpdate' );
	}

	/**
	 * Move a plugin's or theme's folder to WordPress's temporary backup, as
	 * WordPress's upgrader does once the package passed its checks.
	 *
	 * @param string $kind plugin_rollback or theme_rollback.
	 * @param string $item The plugin file or stylesheet.
	 */
	private function to_backup( string $kind, string $item ): void {
		$this->upgrader_moves_folder();
		[ $dir, $folder, $live ] = 'plugin_rollback' === $kind
			? [ 'plugins', dirname( $item ), WP_PLUGIN_DIR . '/' . dirname( $item ) ]
			: [ 'themes', $item, $this->tmp . '/themes/' . $item ];
		$backup = TempBackup::local( $dir, $folder );
		if ( ! is_dir( dirname( $backup ) ) ) {
			mkdir( dirname( $backup ), 0777, true );
		}
		rename( $live, $backup );
	}

	/**
	 * The parameters of a plugin rollback.
	 *
	 * @param array<string, mixed> $more More, or other, parameters.
	 *
	 * @return array<string, mixed>
	 */
	private function params( array $more = [] ): array {
		return $more + [
			'slug'            => 'classic-editor',
			'version'         => '1.6.7',
			'expected'        => '1.7.0',
			'source'          => 'wordpress.org',
			'auto_update_off' => false,
		];
	}

	/**
	 * The parameters of a theme rollback.
	 *
	 * @param array<string, mixed> $more More, or other, parameters.
	 *
	 * @return array<string, mixed>
	 */
	private function theme_params( array $more = [] ): array {
		return $more + [
			'stylesheet'      => 'blocksy',
			'version'         => '2.0.0',
			'expected'        => '2.1.0',
			'source'          => 'wordpress.org',
			'auto_update_off' => false,
		];
	}

	private function version_of( string $slug ): string {
		$file = WP_PLUGIN_DIR . "/$slug/$slug.php";
		return is_file( $file ) && preg_match( '/Version: (\S+)/', (string) file_get_contents( $file ), $m ) ? $m[1] : '';
	}

	private function theme_version_of( string $stylesheet ): string {
		$file = $this->tmp . "/themes/$stylesheet/style.css";
		return is_file( $file ) && preg_match( '/Version: (\S+)/', (string) file_get_contents( $file ), $m ) ? $m[1] : '';
	}

	/**
	 * Assert that no temporary copy of the job's plugin or theme is left and
	 * nothing is noted for a later clean-up.
	 *
	 * @param string $dir    plugins or themes.
	 * @param string $folder The folder.
	 */
	private function assertNoCopyLeft( string $dir, string $folder ): void {
		$this->assertDirectoryDoesNotExist( TempBackup::local( $dir, $folder ), 'no temporary copy of the replaced version stays on disk' );
		$this->assertArrayNotHasKey( Rollbacks::PENDING_OPTION, $this->site_options, 'nothing left to clean up later' );
	}

	public function test_an_active_plugin_is_rolled_back_from_wordpress_org_and_switched_on_again(): void {
		$result = Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertSame( [ [ 'plugin_rollback', self::PLUGIN, 'https://downloads.wordpress.org/plugin/classic-editor.1.6.7.zip', [ 'version' => '1.6.7' ] ] ], $this->rollbacks, 'the package of the exact version, through the rollback upgrader' );
		$this->assertSame( [], $this->installs, 'never an install' );
		$this->assertSame( '1.7.0', $result['previous_version'] );
		$this->assertSame( '1.6.7', $result['new_version'] );
		$this->assertSame( '1.6.7', $this->version_of( 'classic-editor' ) );
		$this->assertSame( 'classic-editor', $result['slug'] );
		$this->assertSame( 'downloads.wordpress.org', $result['source'] );
		$this->assertTrue( $result['active'] );
		$this->assertFalse( $result['auto_update_turned_off'] );
		$this->assertSame( [ [ self::PLUGIN, false, true ] ], $this->activations, 'switched on again, silently, as updates do' );
		$this->assertCount( 1, $result['activity_event_ids'], 'the update event carries the job id' );
		$this->assertSame( 2, $this->checked, 'the site is checked before and after' );
		$this->assertContains( 'The site loads with version 1.6.7 of the plugin.', $this->run->log_lines() );
		$this->assertNoCopyLeft( 'plugins', 'classic-editor' );
	}

	public function test_a_plugin_that_is_switched_off_is_not_checked_on_the_site(): void {
		$this->active = [];

		$result = Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertSame( '1.6.7', $result['new_version'] );
		$this->assertFalse( $result['active'] );
		$this->assertSame( 0, $this->checked, 'a plugin that does not run cannot stop the site' );
		$this->assertSame( [], $this->activations );
		$this->assertNoCopyLeft( 'plugins', 'classic-editor' );
	}

	public function test_a_plugin_at_the_version_asked_for_has_nothing_to_do(): void {
		$this->write_plugin( 'classic-editor', '1.6.7' );

		$result = Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertSame( [], $this->rollbacks );
		$this->assertSame( '1.6.7', $result['previous_version'] );
		$this->assertSame( '1.6.7', $result['new_version'] );
		$this->assertSame( [ 'The plugin is at version 1.6.7 already: nothing to do.' ], $result['log'] );
	}

	public function test_a_plugin_at_another_version_than_planned_is_left_alone(): void {
		$this->write_plugin( 'classic-editor', '1.7.1' );

		$e = $this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'not_available', $e->error_class() );
		$this->assertSame( 'The plugin is at version 1.7.1 now, not 1.7.0 as planned, so Scanfully did not roll it back.', $e->getMessage() );
		$this->assertSame( [], $this->rollbacks );
		$this->assertSame( '1.7.1', $e->result()['new_version'] );
	}

	public function test_a_version_that_is_not_older_is_refused(): void {
		$e = $this->failure( fn() => Rollbacks::plugin( $this->params( [ 'version' => '2.0.0' ] ), static function (): void {}, $this->run ) );

		$this->assertSame( 'not_available', $e->error_class() );
		$this->assertStringContainsString( 'Version 2.0.0 is not older than the installed 1.7.0', $e->getMessage() );
		$this->assertSame( [], $this->rollbacks );
	}

	public function test_versions_compare_as_releases(): void {
		$this->write_plugin( 'classic-editor', '1.7' );

		$result = Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertSame( '1.6.7', $result['new_version'], 'the site\'s 1.7 is the planned 1.7.0' );
	}

	public function test_a_version_wordpress_org_does_not_list_or_trunk_is_not_available(): void {
		foreach ( [ '1.5.0', 'trunk' ] as $version ) {
			$e = $this->failure( fn() => Rollbacks::plugin( $this->params( [ 'version' => $version ] ), static function (): void {}, $this->run ) );
			$this->assertSame( 'not_available', $e->error_class(), $version );
		}
		$this->assertSame( [], $this->rollbacks );
		$this->assertSame( '1.7.0', $this->version_of( 'classic-editor' ) );
	}

	public function test_a_wordpress_org_download_elsewhere_or_over_plain_http_is_refused(): void {
		$this->wporg = static fn() => (object) [
			'version'  => '1.7.0',
			'versions' => [ '1.6.7' => 'http://downloads.wordpress.org/plugin/classic-editor.1.6.7.zip' ],
		];
		$http        = $this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );
		$this->wporg = static fn() => (object) [
			'version'  => '1.7.0',
			'versions' => [ '1.6.7' => 'https://evil.test/classic-editor.zip' ],
		];
		$elsewhere   = $this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'package', $http->error_class() );
		$this->assertStringContainsString( 'over plain HTTP', $http->getMessage() );
		$this->assertSame( 'package', $elsewhere->error_class() );
		$this->assertStringContainsString( 'evil.test', $elsewhere->getMessage() );
		$this->assertArrayHasKey( 'inventory', $elsewhere->result(), 'a refused package still answers the inventory' );
		$this->assertSame( [], $this->rollbacks );
	}

	public function test_the_scanfully_plugin_is_never_rolled_back(): void {
		$this->write_plugin( 'scanfully', '2.0.0' );

		$e = $this->failure(
			fn() => Rollbacks::plugin(
				$this->params(
					[
						'slug' => 'scanfully',
						'expected' => '2.0.0',
					]
				),
				static function (): void {},
				$this->run
			)
		);

		$this->assertSame( 'not_supported', $e->error_class() );
		$this->assertSame( [], $this->rollbacks );
	}

	public function test_a_plugin_that_is_not_installed(): void {
		$e = $this->failure( fn() => Rollbacks::plugin( $this->params( [ 'slug' => 'gone' ] ), static function (): void {}, $this->run ) );

		$this->assertSame( 'not_installed', $e->error_class() );
		$this->assertSame( 'gone', $e->result()['slug'] );
	}

	/**
	 * Keep a backup of the plugin at a version, as an update job does before
	 * it replaces it, and end that job with the version after.
	 *
	 * @param string $version The version backed up.
	 * @param string $after   The version in place when the job ends.
	 */
	private function backed_up( string $version, string $after ): void {
		$this->write_plugin( 'classic-editor', $version );
		file_put_contents( WP_PLUGIN_DIR . '/classic-editor/custom.php', "<?php\n// Edited on this site, version $version.\n" );
		$run = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		Backups::keep( 'plugin', 'classic-editor', $version, WP_PLUGIN_DIR . '/classic-editor', $run, fn(): string => $this->version_of( 'classic-editor' ) );
		$this->write_plugin( 'classic-editor', $after );
		unlink( WP_PLUGIN_DIR . '/classic-editor/custom.php' );
		$run->clean();
	}

	/**
	 * The versions of the plugin's backups on the site.
	 *
	 * @return string[]
	 */
	private function backups(): array {
		return array_column( $this->site_options[ Backups::INDEX_OPTION ]['backups'] ?? [], 'version' );
	}

	/**
	 * @requires extension sodium
	 * @requires extension zip
	 */
	public function test_a_plugin_is_rolled_back_to_the_exact_copy_the_site_kept(): void {
		$this->backed_up( '1.6.7', '1.7.0' );
		$this->rollback = function ( string $kind, string $item, string $package, FakeInstaller $upgrader, array $args ): bool {
			// What WordPress unpacks: the decrypted ZIP of the copy kept.
			$zip = new \ZipArchive();
			$this->assertTrue( $zip->open( $package ) );
			$this->assertStringContainsString( 'Version: 1.6.7', (string) $zip->getFromName( 'classic-editor/classic-editor.php' ) );
			$this->assertSame( "<?php\n// Edited on this site, version 1.6.7.\n", $zip->getFromName( 'classic-editor/custom.php' ), 'with its custom edits' );
			$zip->close();
			$this->replace( $kind, $item, (string) $args['version'] );
			return true;
		};

		$result = Rollbacks::plugin( $this->params( [ 'source' => 'backup' ] ), static function (): void {}, $this->run );

		$package = $this->rollbacks[0][2];
		$this->assertMatchesRegularExpression( '#/scanfully-backups/[0-9a-f]{32}/[0-9a-f]{64}\.zip$#', $package, 'a temporary ZIP beside the backups, never in a folder the web server serves' );
		$this->assertFileDoesNotExist( $package, 'removed when the job ends' );
		$this->assertSame( 'backup', $result['source'] );
		$this->assertSame( '1.6.7', $result['new_version'] );
		$this->assertSame(
			[
				'kept'    => false,
				'version' => '1.7.0',
				'reason'  => 'rollback',
			],
			$result['backup'],
			'no backup of the newer version: no job could put it back'
		);
		$this->assertSame( [ '1.6.7' ], $this->backups(), 'the backup read stays while the job runs' );

		$this->run->clean();
		$this->assertSame( [], $this->backups(), 'the copy rolled back to is in place' );
		$folder = WP_CONTENT_DIR . '/scanfully-backups/' . $this->site_options[ Backups::INDEX_OPTION ]['folder'];
		$this->assertCount( 3, array_diff( (array) scandir( $folder ), [ '.', '..' ] ), 'the guard files only: no backup, no decrypted ZIP' );
	}

	/**
	 * @requires extension sodium
	 * @requires extension zip
	 */
	public function test_a_failed_rollback_from_a_backup_keeps_that_backup(): void {
		$this->backed_up( '1.6.7', '1.7.0' );
		$this->rollback = static fn() => new \WP_Error( 'incompatible_php_required_version', 'The package could not be installed.', 'The PHP version on your server is 7.4, however the uploaded plugin requires 8.1.' );

		$e = $this->failure( fn() => Rollbacks::plugin( $this->params( [ 'source' => 'backup' ] ), static function (): void {}, $this->run ) );
		$this->run->clean();

		$this->assertSame( 'not_supported', $e->error_class() );
		$this->assertFileDoesNotExist( $this->rollbacks[0][2] );
		$this->assertSame( '1.7.0', $this->version_of( 'classic-editor' ) );
		$this->assertSame( [ '1.6.7' ], $this->backups(), 'kept for another try' );
		$this->assertSame( '1.7.0', $e->result()['backup']['version'] );
	}

	public function test_a_rollback_from_a_backup_the_site_does_not_keep_is_not_available(): void {
		$e = $this->failure( fn() => Rollbacks::plugin( $this->params( [ 'source' => 'backup' ] ), static function (): void {}, $this->run ) );

		$this->assertSame( 'not_available', $e->error_class() );
		$this->assertSame( 'The site keeps no backup of version 1.6.7 of the plugin, so Scanfully did not roll it back from one.', $e->getMessage() );
		$this->assertSame( 'backup', $e->result()['source'] );
		$this->assertSame( [], $this->rollbacks );
		$this->assertSame( '1.7.0', $this->version_of( 'classic-editor' ) );
	}

	/**
	 * @requires extension sodium
	 * @requires extension zip
	 */
	public function test_a_rollback_from_a_changed_backup_fails_as_package_before_anything_changes(): void {
		$this->backed_up( '1.6.7', '1.7.0' );
		$index = $this->site_options[ Backups::INDEX_OPTION ];
		$file  = WP_CONTENT_DIR . '/scanfully-backups/' . $index['folder'] . '/' . $index['backups'][0]['file'];
		file_put_contents( $file, substr( (string) file_get_contents( $file ), 0, -1 ) . 'x' );

		$e = $this->failure( fn() => Rollbacks::plugin( $this->params( [ 'source' => 'backup' ] ), static function (): void {}, $this->run ) );

		$this->assertSame( 'package', $e->error_class() );
		$this->assertSame( [], $this->rollbacks );
		$this->assertSame( '1.7.0', $this->version_of( 'classic-editor' ) );
	}

	/**
	 * @requires extension sodium
	 * @requires extension zip
	 */
	public function test_a_theme_is_rolled_back_from_its_backup(): void {
		$this->write_theme( 'blocksy', '2.0.0' );
		$run = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		Backups::keep( 'theme', 'blocksy', '2.0.0', $this->tmp . '/themes/blocksy', $run, fn(): string => $this->theme_version_of( 'blocksy' ) );
		$this->write_theme( 'blocksy', '2.1.0' );
		$run->clean();

		$result = Rollbacks::theme( $this->theme_params( [ 'source' => 'backup' ] ), static function (): void {}, $this->run );

		$this->assertSame( 'backup', $result['source'] );
		$this->assertSame( '2.0.0', $result['new_version'] );
		$this->assertSame( '2.1.0', $result['backup']['version'] );
	}

	/**
	 * @requires extension sodium
	 * @requires extension zip
	 */
	public function test_a_rollback_from_wordpress_org_keeps_no_backup_and_an_old_backup_of_the_version_it_puts_back_goes(): void {
		$this->backed_up( '1.6.7', '1.7.0' );

		$result = Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertSame( 'downloads.wordpress.org', $result['source'] );
		$this->assertSame(
			[
				'kept'    => false,
				'version' => '1.7.0',
				'reason'  => 'rollback',
			],
			$result['backup']
		);
		$this->assertContains( 'Scanfully kept no backup of version 1.7.0 of the plugin: a rollback keeps no backup of the newer version it replaces, as rollbacks only go to older versions.', $this->run->log_lines() );
		$this->run->clean();
		$this->assertSame( [], $this->backups(), 'version 1.6.7 is live on disk again' );
	}

	/**
	 * @requires extension sodium
	 * @requires extension zip
	 */
	public function test_a_failed_rollback_from_wordpress_org_leaves_the_backups_as_they_were(): void {
		$this->backed_up( '1.6.7', '1.7.0' );
		$this->rollback = static fn() => new \WP_Error( 'incompatible_php_required_version', 'The package could not be installed.', 'The PHP version on your server is 7.4, however the uploaded plugin requires 8.1.' );

		$this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );
		$this->run->clean();

		$this->assertSame( [ '1.6.7' ], $this->backups() );
	}

	public function test_malformed_params_are_refused(): void {
		$cases = [
			'no source'               => $this->params( [ 'source' => '' ] ),
			'unknown source'          => $this->params( [ 'source' => 'github.com' ] ),
			'no expected version'     => $this->params( [ 'expected' => '' ] ),
			'auto update not a bool'  => $this->params( [ 'auto_update_off' => 'yes' ] ),
			'upload without checksum' => $this->params( [ 'source' => 'upload' ] ),
			'slug climbing out'       => $this->params( [ 'slug' => '../wp-config' ] ),
		];
		foreach ( $cases as $name => $params ) {
			$this->assertSame( 'other', $this->failure( fn() => Rollbacks::plugin( $params, static function (): void {}, $this->run ) )->error_class(), $name );
		}
		$this->assertSame( [], $this->rollbacks );
	}

	public function test_an_uploaded_zip_of_the_installed_folder_is_put_in_place_and_its_file_removed(): void {
		$this->body = self::zip( [ 'classic-editor/classic-editor.php' => "<?php\n/**\n * Plugin Name: Classic Editor\n * Version: 1.6.7\n */\n" ] );
		$this->run->set_package(
			[
				'url'    => 'https://api.scanfully.com/v1/manage/packages/' . self::JOB . '?token=SECRET',
				'sha256' => hash( 'sha256', $this->body ),
			]
		);

		$result = Rollbacks::plugin(
			$this->params(
				[
					'source' => 'upload',
					'sha256' => hash( 'sha256', $this->body ),
				]
			),
			static function (): void {},
			$this->run
		);

		$this->assertSame( 'https://api.scanfully.com/v1/manage/packages/' . self::JOB . '?token=SECRET', $this->downloads[0][0], 'downloaded once from the link the pull gave' );
		$this->assertCount( 1, $this->downloads );
		$this->assertSame( $this->temp_files[0], $this->rollbacks[0][2], 'the checked local file' );
		$this->assertFileDoesNotExist( $this->temp_files[0], 'the downloaded package is removed when the job ends' );
		$this->assertSame( 'upload', $result['source'] );
		$this->assertSame( '1.6.7', $result['new_version'] );
		$this->assertStringNotContainsString( 'SECRET', (string) json_encode( $result ) );
	}

	public function test_an_uploaded_zip_of_another_folder_is_refused_before_anything_changes(): void {
		$this->body = self::zip( [ 'classic-editor-pro/classic-editor.php' => "<?php\n/**\n * Version: 1.6.7\n */\n" ] );
		$this->run->set_package(
			[
				'url'    => 'https://api.scanfully.com/v1/manage/packages/' . self::JOB . '?token=t',
				'sha256' => hash( 'sha256', $this->body ),
			]
		);

		$e = $this->failure(
			fn() => Rollbacks::plugin(
				$this->params(
					[
						'source' => 'upload',
						'sha256' => hash( 'sha256', $this->body ),
					]
				),
				static function (): void {},
				$this->run
			)
		);

		$this->assertSame( 'package', $e->error_class() );
		$this->assertStringContainsString( '"classic-editor-pro", not "classic-editor"', $e->getMessage() );
		$this->assertSame( [], $this->rollbacks );
		$this->assertFileDoesNotExist( $this->temp_files[0] );
		$this->assertSame( '1.7.0', $this->version_of( 'classic-editor' ) );
		$this->assertSame( 'upload', $e->result()['source'] );
	}

	public function test_a_failed_replace_puts_the_version_before_back_at_once_and_switches_it_on(): void {
		$this->rollback = function ( string $kind, string $item ) {
			$this->active[ $item ] = false;
			$this->to_backup( $kind, $item );
			return new \WP_Error( 'copy_failed_copy_dir', 'Could not copy file.', ABSPATH . 'wp-content/plugins/classic-editor/classic-editor.php' );
		};

		$e = $this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'filesystem', $e->error_class() );
		$this->assertStringContainsString( 'Scanfully put version 1.7.0 back.', $e->getMessage() );
		$this->assertStringNotContainsString( ABSPATH, $e->getMessage() );
		$this->assertSame( '1.7.0', $this->version_of( 'classic-editor' ) );
		$this->assertSame( '1.7.0', $e->result()['new_version'] );
		$this->assertSame( [ [ self::PLUGIN, false, true ] ], $this->activations, 'the version before is complete again: switched on' );
		$this->assertTrue( $e->result()['active'] );
		$this->assertNoCopyLeft( 'plugins', 'classic-editor' );
	}

	public function test_a_package_that_needs_a_newer_php_changes_nothing(): void {
		$this->rollback = static fn() => new \WP_Error( 'incompatible_php_required_version', 'The package could not be installed.', 'The PHP version on your server is 7.4, however the uploaded plugin requires 8.1.' );

		$e = $this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'not_supported', $e->error_class() );
		$this->assertStringContainsString( 'requires 8.1', $e->getMessage() );
		$this->assertSame( '1.7.0', $this->version_of( 'classic-editor' ) );
		$this->assertStringNotContainsString( 'put version', $e->getMessage(), 'nothing to put back' );
		$this->assertNoCopyLeft( 'plugins', 'classic-editor' );
	}

	public function test_a_php_error_in_the_middle_of_the_replace_still_leaves_the_plugin_in_place(): void {
		$this->rollback = function ( string $kind, string $item ) {
			$this->to_backup( $kind, $item );
			throw new \Error( 'Allowed memory size exhausted' );
		};

		try {
			Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );
			$this->fail( 'The error went on.' );
		} catch ( \Error $e ) {
			$this->assertSame( 'Allowed memory size exhausted', $e->getMessage() );
		}

		$this->assertSame( '1.7.0', $this->version_of( 'classic-editor' ), 'WordPress\'s temporary copy went back' );
		$this->assertNoCopyLeft( 'plugins', 'classic-editor' );
	}

	public function test_a_rollback_whose_files_say_another_version_fails_as_package(): void {
		$this->rollback = function ( string $kind, string $item ): bool {
			$this->replace( $kind, $item, '1.6.5' );
			return true;
		};

		$e = $this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'package', $e->error_class() );
		$this->assertSame( [], $this->activations, 'files of an unknown version stay switched off' );
		$this->assertNoCopyLeft( 'plugins', 'classic-editor' );
	}

	public function test_an_older_version_that_stops_the_site_is_replaced_by_the_version_before(): void {
		$this->checks = [ [ 'state' => 'ok' ], self::FATAL, [ 'state' => 'ok' ] ];

		$e = $this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'fatal', $e->error_class() );
		$this->assertSame( 'Version 1.6.7 of the plugin stopped with a PHP error when the site loaded it: Uncaught Error: Call to undefined function gone() (in wp-content/plugins/classic-editor/classic-editor.php:9). Scanfully put version 1.7.0 back. The site loads again.', $e->getMessage() );
		$this->assertSame( '1.7.0', $this->version_of( 'classic-editor' ) );
		$this->assertSame( '1.7.0', $e->result()['new_version'], 'the result says what runs now' );
		$this->assertTrue( $e->result()['active'] );
		$this->assertSame( 3, $this->checked, 'before, after, and after putting it back' );
		$this->assertNoCopyLeft( 'plugins', 'classic-editor' );
	}

	/**
	 * Catch the update events the rollback itself reports (in reported),
	 * each tagged as the plugin's event system tags it while the job runs.
	 *
	 * @param string $action scanfully_plugin_updated or scanfully_theme_updated.
	 */
	private function catch_reports( string $action ): void {
		Actions\expectDone( $action )->zeroOrMoreTimes()->whenHappen(
			function ( array $data ) use ( $action ): void {
				$this->reported[] = [
					'data'        => $this->run->tag_event( $data, 'scanfully_plugin_updated' === $action ? 'PluginUpdate' : 'ThemeUpdate' ),
					'maintenance' => $this->in_maintenance(),
				];
			}
		);
	}

	public function test_the_version_put_back_after_a_php_error_is_reported_as_a_return_from_the_older_version(): void {
		$this->checks = [ [ 'state' => 'ok' ], self::FATAL, [ 'state' => 'ok' ] ];
		$this->catch_reports( 'scanfully_plugin_updated' );
		Filters\expectApplied( 'upgrader_install_package_result' )->never();

		$e = $this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'fatal', $e->error_class() );
		$this->assertCount( 1, $this->reported, 'one event more than the rollback\'s own: the return' );
		$data = $this->reported[0]['data'];
		$this->assertSame( '1.7.0', $data['version'], 'the version back in place, read from its files' );
		$this->assertSame( '1.6.7', $data['old_version'], 'the version that stopped the site' );
		$this->assertSame( self::PLUGIN, $data['slug'] );
		$this->assertTrue( $data['restored'] );
		$this->assertSame( self::JOB, $data['manage_job_id'], 'tagged with the job, as the rollback\'s own event' );
		$this->assertFalse( $this->reported[0]['maintenance'], 'reported once the site is out of maintenance mode' );
		$this->assertCount( 2, $e->result()['activity_event_ids'], 'the result lists the rollback and the return' );
		$this->assertSame( $data['activity_id'], $e->result()['activity_event_ids'][1], 'the return comes after the rollback' );
	}

	public function test_a_version_before_that_could_not_be_put_back_reports_no_return(): void {
		$this->checks = [ [ 'state' => 'ok' ], self::FATAL ];
		$this->catch_reports( 'scanfully_plugin_updated' );
		Functions\when( 'move_dir' )->justReturn( new \WP_Error( 'move_dir_failed', 'Could not move the folder.' ) );

		$e = $this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'fatal', $e->error_class() );
		$this->assertStringContainsString( 'Scanfully could not put version 1.7.0 back', $e->getMessage() );
		$this->assertCount( 0, $this->reported, 'the job\'s failure says it: no return to report' );
		$this->assertCount( 1, $e->result()['activity_event_ids'], 'only the rollback\'s own event' );
	}

	public function test_a_put_back_whose_files_say_another_version_reports_no_return(): void {
		$this->checks = [ [ 'state' => 'ok' ], self::FATAL, [ 'state' => 'ok' ] ];
		$this->catch_reports( 'scanfully_plugin_updated' );
		Functions\when( 'move_dir' )->alias(
			function ( string $from, string $to ): bool {
				rename( $from, $to );
				$this->write_plugin( 'classic-editor', '1.6.9' );
				return true;
			}
		);

		$e = $this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'fatal', $e->error_class() );
		$this->assertCount( 0, $this->reported, 'only a put-back that left the version before on disk is a return' );
	}

	public function test_a_site_that_was_broken_before_keeps_the_older_version(): void {
		$this->checks = [ self::FATAL ];

		$result = Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertSame( '1.6.7', $result['new_version'] );
		$this->assertStringContainsString( 'before the rollback too', implode( ' ', $this->run->log_lines() ) );
		$this->assertNoCopyLeft( 'plugins', 'classic-editor' );
	}

	public function test_a_network_active_plugin_is_switched_on_network_wide(): void {
		$network = true;
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_plugin_active_for_network' )->alias(
			function () use ( &$network ): bool {
				return $network;
			}
		);
		$this->rollback = function ( string $kind, string $item, string $package, FakeInstaller $upgrader, array $args ) use ( &$network ): bool {
			$network = false;
			$this->replace( $kind, $item, (string) $args['version'] );
			return true;
		};

		Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertSame( [ [ self::PLUGIN, true, true ] ], $this->activations );
	}

	public function test_automatic_updates_are_turned_off_for_the_plugin_when_asked(): void {
		$this->site_options['auto_update_plugins'] = [ 'akismet/akismet.php', self::PLUGIN ];

		$result = Rollbacks::plugin( $this->params( [ 'auto_update_off' => true ] ), static function (): void {}, $this->run );

		$this->assertTrue( $result['auto_update_turned_off'] );
		$this->assertSame( [ 'akismet/akismet.php' ], $this->site_options['auto_update_plugins'], 'only this plugin leaves the list' );
	}

	public function test_automatic_updates_stay_as_they_are_unless_asked_or_not_on(): void {
		$this->site_options['auto_update_plugins'] = [ self::PLUGIN ];
		$kept = Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );
		$this->assertFalse( $kept['auto_update_turned_off'] );
		$this->assertSame( [ self::PLUGIN ], $this->site_options['auto_update_plugins'] );

		$this->write_plugin( 'classic-editor', '1.7.0' );
		$this->site_options['auto_update_plugins'] = [ 'akismet/akismet.php' ];
		$off = Rollbacks::plugin( $this->params( [ 'auto_update_off' => true ] ), static function (): void {}, $this->run );
		$this->assertFalse( $off['auto_update_turned_off'], 'not on the list' );
		$this->assertSame( [ 'akismet/akismet.php' ], $this->site_options['auto_update_plugins'] );
	}

	public function test_automatic_updates_are_turned_off_when_the_version_is_in_place_already(): void {
		$this->write_plugin( 'classic-editor', '1.6.7' );
		$this->site_options['auto_update_plugins'] = [ self::PLUGIN ];

		$result = Rollbacks::plugin( $this->params( [ 'auto_update_off' => true ] ), static function (): void {}, $this->run );

		$this->assertSame( [], $this->rollbacks );
		$this->assertTrue( $result['auto_update_turned_off'] );
		$this->assertSame( [], $this->site_options['auto_update_plugins'] );
	}

	public function test_a_theme_in_use_is_rolled_back_and_checked(): void {
		$this->options['stylesheet'] = 'blocksy';
		$this->options['template']   = 'blocksy';
		$this->site_options['auto_update_themes'] = [ 'blocksy' ];

		$result = Rollbacks::theme( $this->theme_params( [ 'auto_update_off' => true ] ), static function (): void {}, $this->run );

		$this->assertSame( [ [ 'theme_rollback', 'blocksy', 'https://downloads.wordpress.org/theme/blocksy.2.0.0.zip', [ 'version' => '2.0.0' ] ] ], $this->rollbacks );
		$this->assertSame( '2.1.0', $result['previous_version'] );
		$this->assertSame( '2.0.0', $result['new_version'] );
		$this->assertSame( 'blocksy', $result['stylesheet'] );
		$this->assertTrue( $result['active'] );
		$this->assertTrue( $result['auto_update_turned_off'] );
		$this->assertSame( [], $this->site_options['auto_update_themes'] );
		$this->assertSame( 2, $this->checked );
		$this->assertCount( 1, $result['activity_event_ids'] );
		$this->assertNoCopyLeft( 'themes', 'blocksy' );
	}

	public function test_the_parent_of_the_theme_in_use_is_checked_and_another_theme_is_not(): void {
		$this->options['template'] = 'blocksy';
		Rollbacks::theme( $this->theme_params(), static function (): void {}, $this->run );
		$this->assertSame( 2, $this->checked, 'the parent of the theme in use' );

		$this->write_theme( 'blocksy', '2.1.0' );
		$this->options['template'] = 'twentyfive';
		$this->checked             = 0;
		$result                    = Rollbacks::theme( $this->theme_params(), static function (): void {}, $this->run );
		$this->assertSame( 0, $this->checked, 'a theme the site does not use' );
		$this->assertFalse( $result['active'] );
		$this->assertNoCopyLeft( 'themes', 'blocksy' );
	}

	public function test_an_older_theme_that_stops_the_site_is_replaced_by_the_version_before(): void {
		$this->options['stylesheet'] = 'blocksy';
		$this->checks                = [ [ 'state' => 'ok' ], self::FATAL ];

		$e = $this->failure( fn() => Rollbacks::theme( $this->theme_params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'fatal', $e->error_class() );
		$this->assertStringStartsWith( 'Version 2.0.0 of the theme stopped with a PHP error', $e->getMessage() );
		$this->assertSame( '2.1.0', $this->theme_version_of( 'blocksy' ) );
		$this->assertNoCopyLeft( 'themes', 'blocksy' );
	}

	public function test_the_theme_version_put_back_after_a_php_error_is_reported_as_a_return(): void {
		$this->options['stylesheet'] = 'blocksy';
		$this->checks                = [ [ 'state' => 'ok' ], self::FATAL ];
		$this->catch_reports( 'scanfully_theme_updated' );

		$e = $this->failure( fn() => Rollbacks::theme( $this->theme_params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'fatal', $e->error_class() );
		$this->assertCount( 1, $this->reported );
		$data = $this->reported[0]['data'];
		$this->assertSame( [ '2.1.0', '2.0.0', 'blocksy', true, self::JOB ], [ $data['version'], $data['old_version'], $data['slug'], $data['restored'], $data['manage_job_id'] ] );
		$this->assertCount( 2, $e->result()['activity_event_ids'] );
	}

	public function test_a_theme_version_before_that_could_not_be_put_back_reports_no_return(): void {
		$this->options['stylesheet'] = 'blocksy';
		$this->checks                = [ [ 'state' => 'ok' ], self::FATAL ];
		$this->catch_reports( 'scanfully_theme_updated' );
		Functions\when( 'move_dir' )->justReturn( new \WP_Error( 'move_dir_failed', 'Could not move the folder.' ) );

		$e = $this->failure( fn() => Rollbacks::theme( $this->theme_params(), static function (): void {}, $this->run ) );

		$this->assertStringContainsString( 'Scanfully could not put version 2.1.0 back', $e->getMessage() );
		$this->assertCount( 0, $this->reported );
	}

	public function test_a_failed_theme_replace_puts_the_version_before_back(): void {
		$this->rollback = function ( string $kind, string $item ) {
			$this->to_backup( $kind, $item );
			return new \WP_Error( 'copy_failed_copy_dir', 'Could not copy file.' );
		};

		$e = $this->failure( fn() => Rollbacks::theme( $this->theme_params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'filesystem', $e->error_class() );
		$this->assertSame( '2.1.0', $this->theme_version_of( 'blocksy' ) );
		$this->assertNoCopyLeft( 'themes', 'blocksy' );
	}

	public function test_a_theme_that_is_not_installed(): void {
		$e = $this->failure( fn() => Rollbacks::theme( $this->theme_params( [ 'stylesheet' => 'gone' ] ), static function (): void {}, $this->run ) );

		$this->assertSame( 'not_installed', $e->error_class() );
	}

	public function test_a_copy_an_earlier_rollback_left_behind_is_removed_by_the_next(): void {
		// A rollback whose PHP process was killed after the replace: the
		// plugin is in place, WordPress's copy of the version before is not
		// deleted, and the copy is noted.
		$this->write_plugin( 'other-plugin', '3.0.0' );
		$leftover = TempBackup::local( 'plugins', 'other-plugin' );
		mkdir( $leftover, 0777, true );
		file_put_contents( $leftover . '/other-plugin.php', "<?php\n/**\n * Version: 3.1.0\n */\n" );
		$this->site_options[ Rollbacks::PENDING_OPTION ] = [ 'plugins/other-plugin' ];

		Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertDirectoryDoesNotExist( $leftover );
		$this->assertSame( '3.0.0', $this->version_of( 'other-plugin' ), 'the plugin in place stays' );
		$this->assertNoCopyLeft( 'plugins', 'classic-editor' );
		$this->assertContains( 'An earlier rollback left WordPress\'s temporary copy of the plugin "other-plugin" behind.', $this->run->log_lines() );
	}

	public function test_a_copy_left_behind_of_a_plugin_that_is_gone_is_put_back(): void {
		$this->write_plugin( 'other-plugin', '3.0.0' );
		$this->to_backup( 'plugin_rollback', 'other-plugin/other-plugin.php' );
		$this->site_options[ Rollbacks::PENDING_OPTION ] = [ 'plugins/other-plugin', '../escape', 'plugins/../x' ];

		Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertSame( '3.0.0', $this->version_of( 'other-plugin' ), 'the only copy of it went back in place' );
		$this->assertDirectoryDoesNotExist( TempBackup::local( 'plugins', 'other-plugin' ) );
		$this->assertArrayNotHasKey( Rollbacks::PENDING_OPTION, $this->site_options, 'malformed entries are forgotten' );
	}

	public function test_the_copy_is_cleaned_up_on_the_way_out_after_a_fatal(): void {
		// PHP stopped right after WordPress moved the folder away: only the
		// run's clean-up on the way out runs.
		$this->rollback = function ( string $kind, string $item ): bool {
			$this->to_backup( $kind, $item );
			$this->run->clean();
			$this->assertSame( '1.7.0', $this->version_of( 'classic-editor' ), 'the clean-up put the copy back' );
			$this->to_backup( $kind, $item );
			$this->write_plugin( 'classic-editor', '1.6.7' );
			return true;
		};

		Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertNoCopyLeft( 'plugins', 'classic-editor' );
	}

	public function test_only_what_the_rollback_unpacked_leaves_the_upgrade_folder(): void {
		Functions\when( 'untrailingslashit' )->alias( static fn( string $path ): string => rtrim( $path, '/\\' ) );
		$upgrade      = rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/upgrade';
		$made_upgrade = ! is_dir( $upgrade );
		$entries      = [ 'there-before', 'classic-editor.1.6.7-AbC123', 'refused', 'akismet.5.3.1-XyZ987', 'classic-editor.1.6.7.1-QwErTy', 'scanfully-upload-AbCdEf', 'scanfully-upload-ZxCvBn' ];
		mkdir( $upgrade . '/there-before', 0777, true );

		try {
			$wordpress_org = new TrackingUpgrader();
			$before        = $wordpress_org->start( 'classic-editor', '1.6.7' );
			// The download unpacked under its own name, a folder the package
			// check saw, and what another update running at the same time
			// unpacked.
			foreach ( array_slice( $entries, 1 ) as $entry ) {
				mkdir( $upgrade . '/' . $entry . '/classic-editor', 0777, true );
			}
			$this->assertSame( $upgrade . '/refused/classic-editor/', $wordpress_org->check_rollback_package( $upgrade . '/refused/classic-editor/', $upgrade . '/refused' ) );
			$wordpress_org->end( $before, 'https://downloads.wordpress.org/plugin/classic-editor.1.6.7.zip' );

			$this->assertDirectoryDoesNotExist( $upgrade . '/classic-editor.1.6.7-AbC123', 'the download this run unpacked' );
			$this->assertDirectoryDoesNotExist( $upgrade . '/refused', 'the working folder the package check saw' );
			foreach ( [ 'there-before', 'akismet.5.3.1-XyZ987', 'classic-editor.1.6.7.1-QwErTy', 'scanfully-upload-AbCdEf' ] as $kept ) {
				$this->assertDirectoryExists( $upgrade . '/' . $kept, $kept . ' is not this run\'s' );
			}

			$upload = new TrackingUpgrader();
			$upload->end( $before, $this->tmp . '/scanfully-upload-AbCdEf.tmp' );
			$this->assertDirectoryDoesNotExist( $upgrade . '/scanfully-upload-AbCdEf', 'the uploaded package this run unpacked' );
			$this->assertDirectoryExists( $upgrade . '/scanfully-upload-ZxCvBn' );
			$this->assertDirectoryExists( $upgrade . '/akismet.5.3.1-XyZ987' );
		} finally {
			foreach ( $entries as $entry ) {
				$this->remove( $upgrade . '/' . $entry );
			}
			if ( $made_upgrade ) {
				$this->remove( $upgrade );
			}
		}
	}

	public function test_what_wordpress_unpacked_from_a_backup_leaves_the_upgrade_folder(): void {
		$upgrade      = rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/upgrade';
		$made_upgrade = ! is_dir( $upgrade );
		$name         = str_repeat( 'a1', 32 );
		$tracking     = new TrackingUpgrader();
		try {
			$before = $tracking->start( 'classic-editor', '1.6.7' );
			// WordPress unpacks a local ZIP to a folder named after it.
			mkdir( $upgrade . '/' . $name . '/classic-editor', 0777, true );
			$tracking->end( $before, WP_CONTENT_DIR . '/scanfully-backups/' . str_repeat( 'b', 32 ) . '/' . $name . '.zip' );

			$this->assertDirectoryDoesNotExist( $upgrade . '/' . $name, 'no unpacked old code stays behind' );
		} finally {
			$this->remove( $upgrade . '/' . $name );
			if ( $made_upgrade ) {
				$this->remove( $upgrade );
			}
		}
	}

	public function test_without_a_filesystem_nothing_changes(): void {
		$this->filesystem = false;

		$e = $this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'filesystem', $e->error_class() );
		$this->assertSame( [], $this->rollbacks );
	}

	/**
	 * Assert that the job switched maintenance mode as given and left no
	 * maintenance file behind.
	 *
	 * @param bool[] $calls   The maintenance_mode() calls, in turn.
	 * @param string $message What is checked.
	 */
	private function assertMaintenance( array $calls, string $message = '' ): void {
		$this->assertSame( $calls, $this->maintenance_calls, $message );
		$this->assertFalse( $this->in_maintenance(), 'no maintenance file is left' );
		$this->assertNotContains( true, $this->checked_in_maintenance, 'every site check sees the real home page' );
	}

	public function test_an_active_plugin_is_replaced_behind_the_maintenance_page(): void {
		$bulk           = null;
		$this->rollback = function ( string $kind, string $item, string $package, FakeInstaller $upgrader, array $args ) use ( &$bulk ): bool {
			$bulk = $upgrader->bulk;
			$this->replace( $kind, $item, (string) $args['version'] );
			return true;
		};

		Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertSame( [ true ], $this->maintenance_at_replace, 'on when WordPress moves the folder away' );
		$this->assertMaintenance( [ true, false ] );
		$this->assertTrue( $bulk, 'WordPress\'s upgrader leaves maintenance mode to the job, as in a bulk update' );
		$this->assertSame( 2, $this->checked );
		$this->assertContains( 'The site showed WordPress\'s maintenance page for less than a second while the files were replaced.', $this->run->log_lines() );
	}

	public function test_a_plugin_wordpress_switched_off_for_the_replace_is_on_again_before_maintenance_mode_ends(): void {
		$in_maintenance = null;
		Functions\when( 'activate_plugin' )->alias(
			function ( string $file ) use ( &$in_maintenance ) {
				$in_maintenance        = $this->in_maintenance();
				$this->active[ $file ] = true;
				return null;
			}
		);

		Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertTrue( $in_maintenance, 'no visitor gets the site without the plugin' );
		$this->assertMaintenance( [ true, false ], 'and off before the site check' );
	}

	public function test_a_plugin_that_stays_on_ends_maintenance_mode_as_soon_as_the_files_are_in_place(): void {
		$after_files    = null;
		$this->rollback = function ( string $kind, string $item, string $package, FakeInstaller $upgrader, array $args ) use ( &$after_files ): bool {
			// From WP-Cron WordPress leaves the plugin on for the replace.
			$this->to_backup( $kind, $item );
			$this->write_plugin( dirname( $item ), (string) $args['version'] );
			$this->upgrader_files_in_place();
			$after_files = $this->in_maintenance();
			return true;
		};

		Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertFalse( $after_files );
		$this->assertSame( [], $this->activations, 'it was on all along' );
		$this->assertMaintenance( [ true, false ] );
	}

	public function test_an_inactive_plugin_is_replaced_without_the_maintenance_page(): void {
		$this->active = [];

		Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertSame( [ false ], $this->maintenance_at_replace );
		$this->assertMaintenance( [], 'the site does not load it' );
		$this->assertStringNotContainsString( 'maintenance page', implode( ' ', $this->run->log_lines() ) );
	}

	public function test_on_a_network_every_plugin_is_replaced_behind_the_maintenance_page(): void {
		$this->active = [];
		Functions\when( 'is_multisite' )->justReturn( true );

		Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );

		$this->assertSame( [ true ], $this->maintenance_at_replace, 'a site of the network may use it' );
		$this->assertMaintenance( [ true, false ] );
	}

	public function test_the_theme_in_use_and_its_parent_are_replaced_behind_the_maintenance_page_and_another_theme_is_not(): void {
		$this->options['stylesheet'] = 'blocksy';
		$this->options['template']   = 'blocksy';
		Rollbacks::theme( $this->theme_params(), static function (): void {}, $this->run );
		$this->assertMaintenance( [ true, false ], 'the site\'s theme' );

		$this->write_theme( 'blocksy', '2.1.0' );
		$this->options['stylesheet'] = 'blocksy-child';
		$this->maintenance_calls     = [];
		Rollbacks::theme( $this->theme_params(), static function (): void {}, $this->run );
		$this->assertMaintenance( [ true, false ], 'the parent of the site\'s theme' );

		$this->write_theme( 'blocksy', '2.1.0' );
		$this->options['template'] = 'twentyfive';
		$this->maintenance_calls   = [];
		Rollbacks::theme( $this->theme_params(), static function (): void {}, $this->run );
		$this->assertMaintenance( [], 'a theme the site does not load' );
		$this->assertSame( [ true, true, false ], $this->maintenance_at_replace );
	}

	public function test_a_failed_replace_ends_maintenance_mode_once_the_version_before_is_back(): void {
		$this->rollback = function ( string $kind, string $item ) {
			$this->to_backup( $kind, $item );
			return new \WP_Error( 'copy_failed_copy_dir', 'Could not copy file.' );
		};

		$e = $this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );

		$this->assertSame( 'filesystem', $e->error_class() );
		$this->assertSame( '1.7.0', $this->version_of( 'classic-editor' ) );
		$put_back = array_values( array_filter( $this->moves, static fn( array $move ): bool => false !== strpos( $move[0], 'upgrade-temp-backup' ) ) );
		$this->assertCount( 1, $put_back );
		$this->assertTrue( $put_back[0][2], 'still on while the version before goes back' );
		$this->assertMaintenance( [ true, false ] );
		$this->assertContains( 'The site showed WordPress\'s maintenance page for less than a second while the files were replaced.', $this->run->log_lines() );
	}

	public function test_a_refused_package_never_turns_maintenance_mode_on(): void {
		$this->rollback = static fn() => new \WP_Error( 'incompatible_php_required_version', 'The package could not be installed.', 'The PHP version on your server is 7.4, however the uploaded plugin requires 8.1.' );

		$this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );

		$this->assertMaintenance( [] );
	}

	public function test_a_php_error_in_the_middle_of_the_replace_ends_maintenance_mode(): void {
		$this->rollback = function ( string $kind, string $item ) {
			$this->to_backup( $kind, $item );
			throw new \Error( 'Allowed memory size exhausted' );
		};

		try {
			Rollbacks::plugin( $this->params(), static function (): void {}, $this->run );
			$this->fail( 'The error went on.' );
		} catch ( \Error $e ) {
			$this->assertSame( 'Allowed memory size exhausted', $e->getMessage() );
		}

		$this->assertMaintenance( [ true, false ] );
	}

	public function test_putting_the_version_before_back_after_a_php_error_is_behind_the_maintenance_page_too(): void {
		$this->checks = [ [ 'state' => 'ok' ], self::FATAL, [ 'state' => 'ok' ] ];

		$this->failure( fn() => Rollbacks::plugin( $this->params(), static function (): void {}, $this->run ) );

		$this->assertSame( '1.7.0', $this->version_of( 'classic-editor' ) );
		$this->assertSame( 3, $this->checked );
		$this->assertMaintenance( [ true, false, true, false ], 'the replace, then putting the version before back' );
		$this->assertContains( 'The site showed WordPress\'s maintenance page for less than a second while the version before was put back.', $this->run->log_lines() );
	}

	public function test_a_maintenance_file_that_was_there_before_the_job_is_left_as_it_is(): void {
		file_put_contents( $this->maintenance_file(), '<?php $upgrading = 1234; ?>' );
		$run = new JobRun( self::JOB, null, $this->maintenance_file() );

		Rollbacks::plugin( $this->params(), static function (): void {}, $run );
		$run->clean();

		$this->assertSame( [], $this->maintenance_calls, 'never switched by the job' );
		$this->assertSame( '<?php $upgrading = 1234; ?>', (string) file_get_contents( $this->maintenance_file() ), 'someone else\'s file stays as it was' );
		unlink( $this->maintenance_file() );
	}

	/**
	 * A ZIP's bytes.
	 *
	 * @param array<string, string> $entries The entries, by name.
	 *
	 * @return string
	 */
	private static function zip( array $entries ): string {
		$file = tempnam( sys_get_temp_dir(), 'scanfully-zip' );
		$zip  = new \ZipArchive();
		$zip->open( $file, \ZipArchive::OVERWRITE );
		foreach ( $entries as $name => $content ) {
			$zip->addFromString( $name, $content );
		}
		$zip->close();
		$bytes = (string) file_get_contents( $file );
		unlink( $file );
		return $bytes;
	}
}

/**
 * The rollback upgraders' shared part, on its own: what they keep and clean
 * up around WordPress's run.
 */
final class TrackingUpgrader {

	use RollbackUpgrade;

	/**
	 * The upgrader's messages, by key.
	 *
	 * @var array<string, string>
	 */
	public $strings = [];

	/**
	 * Get ready for a rollback.
	 *
	 * @param string $folder  The folder the package must unpack to.
	 * @param string $version The version it must be.
	 *
	 * @return string[]|null
	 */
	public function start( string $folder, string $version ): ?array {
		return $this->start_rollback( $folder, $version );
	}

	/**
	 * Clean up after a rollback.
	 *
	 * @param string[]|null $before  The names in wp-content/upgrade before.
	 * @param string        $package The package.
	 */
	public function end( ?array $before, string $package ): void {
		$this->end_rollback( $before, $package );
	}

	/**
	 * The version of the package.
	 *
	 * @return string
	 */
	protected function rollback_package_version(): string {
		return '1.6.7';
	}

	/**
	 * What is rolled back.
	 *
	 * @return string
	 */
	protected function rollback_kind(): string {
		return 'plugin';
	}
}

/**
 * Stands in for WordPress's filesystem, writing directly.
 */
final class FakeFilesystem {

	/**
	 * The entries of a folder, by name; false when it is not there.
	 *
	 * @param string $path The folder.
	 *
	 * @return array<string, array<string, string>>|false
	 */
	public function dirlist( string $path ) {
		if ( ! is_dir( $path ) ) {
			return false;
		}
		$list = [];
		foreach ( array_diff( (array) scandir( $path ), [ '.', '..' ] ) as $name ) {
			$list[ (string) $name ] = [ 'name' => (string) $name ];
		}
		return $list;
	}


	/**
	 * The wp-content folder, with a trailing slash.
	 *
	 * @return string
	 */
	public function wp_content_dir(): string {
		return rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/';
	}

	/**
	 * A folder as the filesystem names it.
	 *
	 * @param string $folder The folder.
	 *
	 * @return string
	 */
	public function find_folder( string $folder ): string {
		return rtrim( $folder, '/\\' ) . '/';
	}

	/**
	 * Whether a folder is there.
	 *
	 * @param string $path The path.
	 *
	 * @return bool
	 */
	public function is_dir( string $path ): bool {
		clearstatcache( true, $path );
		return is_dir( $path );
	}

	/**
	 * Whether a path is there.
	 *
	 * @param string $path The path.
	 *
	 * @return bool
	 */
	public function exists( string $path ): bool {
		clearstatcache( true, $path );
		return file_exists( $path );
	}

	/**
	 * Delete a path.
	 *
	 * @param string $path      The path.
	 * @param bool   $recursive Whether to delete a folder's contents.
	 *
	 * @return bool
	 */
	public function delete( string $path, bool $recursive = false ): bool {
		if ( is_file( $path ) ) {
			return unlink( $path );
		}
		if ( ! is_dir( $path ) ) {
			return false;
		}
		foreach ( (array) scandir( $path ) as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			if ( ! $recursive || ! $this->delete( $path . '/' . $name, true ) ) {
				return false;
			}
		}
		return rmdir( $path );
	}
}
