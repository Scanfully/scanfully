<?php
/**
 * Manage update action unit tests, with WordPress's upgraders faked: a
 * plugin, a theme, WordPress itself and the translations.
 *
 * @package Scanfully\Tests\Unit\Manage
 */

namespace Scanfully\Tests\Unit\Manage;

use Brain\Monkey\Functions;
use Scanfully\Manage\Backups;
use Scanfully\Manage\Inventory;
use Scanfully\Manage\JobFailed;
use Scanfully\Manage\JobRun;
use Scanfully\Manage\Maintenance;
use Scanfully\Manage\OwnUpdate;
use Scanfully\Manage\Runner;
use Scanfully\Manage\UpdateGuard;
use Scanfully\Manage\Updates;
use Scanfully\Manage\UpgraderSkin;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \Scanfully\Manage\Updates
 * @covers \Scanfully\Manage\OwnUpdate
 * @covers \Scanfully\Manage\UpdateGuard
 * @covers \Scanfully\Manage\UpgraderSkin
 * @covers \Scanfully\Manage\Inventory
 * @covers \Scanfully\Manage\Failure
 * @covers \Scanfully\Manage\JobFailed
 */
final class UpdatesTest extends TestCase {

	use UpgraderHooks;

	private const JOB = 'a1a1a1a1-1111-4111-8111-111111111111';

	/**
	 * Whether the test made the wp-content folder under the test root.
	 *
	 * @var bool
	 */
	private bool $made_content = false;

	/**
	 * A folder for the theme root and the version file.
	 *
	 * @var string
	 */
	private string $tmp;

	/**
	 * The update_plugins, update_themes transients.
	 *
	 * @var array<string, object>
	 */
	private array $transients = [];

	/**
	 * Active plugins, by file.
	 *
	 * @var array<string, bool>
	 */
	private array $active = [];

	/**
	 * Plugins activate_plugin() was called for.
	 *
	 * @var string[]
	 */
	private array $activated = [];

	/**
	 * The language packs WordPress offers.
	 *
	 * @var array<int, object>
	 */
	private array $language_updates = [];

	/**
	 * The core offers.
	 *
	 * @var array<int, object>
	 */
	private array $core_offers = [];

	/**
	 * Update checks run, by kind.
	 *
	 * @var string[]
	 */
	private array $refreshed = [];

	/**
	 * Whether WordPress may change files.
	 *
	 * @var bool
	 */
	private bool $file_mods = true;

	/**
	 * What the fake upgrader does: takes the kind, the skin and the argument.
	 *
	 * @var callable
	 */
	private $upgrade;

	/**
	 * The upgrader calls: kind and argument.
	 *
	 * @var \ArrayObject<int, array{0: string, 1: mixed}>
	 */
	private \ArrayObject $upgrades;

	/**
	 * Network options, by name.
	 *
	 * @var array<string, mixed>
	 */
	private array $site_options = [];

	/**
	 * The site's theme and its parent: get_stylesheet() and get_template().
	 *
	 * @var array{0: string, 1: string}
	 */
	private array $site_theme = [ 'twentyfive', 'twentyfive' ];

	/**
	 * The autoloader of a test's fixture classes.
	 *
	 * @var callable|null
	 */
	private $loader = null;

	protected function setUp(): void {
		parent::setUp();
		$this->made_content = ! is_dir( ABSPATH . 'wp-content' );
		$this->tmp          = sys_get_temp_dir() . '/scanfully-updates-' . uniqid( '', true );
		mkdir( $this->tmp . '/themes', 0777, true );
		if ( ! is_dir( WP_PLUGIN_DIR ) ) {
			mkdir( WP_PLUGIN_DIR, 0777, true );
		}
		$this->write_plugin( 'hello-fixture', '1.0.0' );
		$this->write_theme( 'fixture-theme', '2.0' );
		$this->write_core( '7.1.3' );
		$GLOBALS['wpdb'] = new FakeWpdb();

		Updates::$version_file = $this->tmp . '/version.php';
		Inventory::$source     = fn(): array => [
			'data'    => [ 'wp_version' => '7.1.3' ],
			'plugins' => [
				[
					'slug'        => 'hello-fixture',
					'version'     => $this->plugin_version( 'hello-fixture' ),
					'active'      => $this->active['hello-fixture/hello-fixture.php'] ?? false,
					'description' => str_repeat( 'long text ', 50 ),
				],
			],
			'themes'       => [],
			'core'         => [ 'installed' => Updates::core_version() ],
			'translations' => [ 'available' => 0 ],
		];
		$this->upgrade         = static fn() => true;
		$this->upgrades        = new \ArrayObject();
		Updates::$upgraders    = function ( string $kind, UpgraderSkin $skin ) {
			return new FakeUpgrader( $kind, $skin, $this->upgrade, $this->upgrades, $this );
		};
		$this->keep_upgrader_hooks();
		Functions\when( 'get_stylesheet' )->alias( fn() => $this->site_theme[0] );
		Functions\when( 'get_template' )->alias( fn() => $this->site_theme[1] );

		Functions\when( 'wp_is_file_mod_allowed' )->alias( fn() => $this->file_mods );
		Functions\when( 'get_core_updates' )->alias( fn() => $this->core_offers );
		Functions\when( 'get_plugins' )->alias( [ $this, 'plugins' ] );
		Functions\when( 'request_filesystem_credentials' )->justReturn( true );
		Functions\when( 'delete_plugins' )->justReturn( true );
		Functions\when( 'delete_theme' )->justReturn( true );
		Functions\when( 'plugins_api' )->justReturn( null );
		Functions\when( 'themes_api' )->justReturn( null );
		Functions\when( 'wp_update_plugins' )->justReturn( null );
		Functions\when( 'wp_update_themes' )->justReturn( null );
		Functions\when( 'wp_version_check' )->alias(
			function (): void {
				$this->refreshed[] = 'core';
			}
		);
		Functions\when( 'wp_clean_plugins_cache' )->justReturn( null );
		Functions\when( 'wp_clean_themes_cache' )->justReturn( null );
		Functions\when( 'wp_raise_memory_limit' )->justReturn( '256M' );
		Functions\when( 'get_site_transient' )->alias( fn( string $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'get_file_data' )->alias(
			static function ( string $file ): array {
				preg_match( '/^[ \t\/*#@]*Version:(.*)$/mi', (string) file_get_contents( $file ), $match );
				return [ 'Version' => trim( $match[1] ?? '' ) ];
			}
		);
		Functions\when( 'is_plugin_active' )->alias( fn( string $file ) => $this->active[ $file ] ?? false );
		Functions\when( 'is_plugin_active_for_network' )->justReturn( false );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'activate_plugin' )->alias(
			function ( string $file ) {
				$this->activated[]     = $file;
				$this->active[ $file ] = true;
				return null;
			}
		);
		Functions\when( 'is_wp_error' )->alias( fn( $thing ) => $thing instanceof \WP_Error );
		Functions\when( 'get_filesystem_method' )->justReturn( 'direct' );
		Functions\when( 'get_theme_root' )->alias( fn() => $this->tmp . '/themes' );
		Functions\when( 'wp_get_translation_updates' )->alias( fn() => $this->language_updates );
		Functions\when( 'get_locale' )->justReturn( 'nl_NL' );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'plugin_basename' )->justReturn( 'scanfully/scanfully.php' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_generate_uuid4' )->alias( fn() => 'e1e1e1e1-1111-4111-8111-' . bin2hex( random_bytes( 6 ) ) );

		// The Scanfully plugin updating itself: the site checks pass and the
		// guard goes to a folder of the test.
		if ( ! defined( 'WP_CONTENT_DIR' ) ) {
			define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
		}
		mkdir( $this->tmp . '/mu' );
		UpdateGuard::$dir         = $this->tmp . '/mu';
		UpdateGuard::$on_shutdown = static function (): void {};
		OwnUpdate::$scraper       = static fn(): array => [ 'state' => 'ok' ];
		Functions\when( 'get_site_option' )->alias( fn( string $name, $default = false ) => $this->site_options[ $name ] ?? $default );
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
		Functions\when( 'add_site_option' )->alias(
			function ( string $name, $value ): bool {
				if ( array_key_exists( $name, $this->site_options ) ) {
					return false;
				}
				$this->site_options[ $name ] = $value;
				return true;
			}
		);
		// The disk of the fixtures may be fuller than a site's.
		Backups::$free_space = static fn(): float => 100.0 * 1024 * 1024 * 1024;
		// No WP-Cron run in progress while a replace has the maintenance page up.
		Maintenance::$cron_lock = static fn(): string => '';
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $dir ): bool => is_dir( $dir ) || mkdir( $dir, 0777, true ) );
		Functions\when( 'wp_is_writable' )->alias( 'is_writable' );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		);
	}

	protected function tearDown(): void {
		Updates::$upgraders    = null;
		Updates::$version_file = null;
		Inventory::$source     = null;
		OwnUpdate::$classes    = null;
		OwnUpdate::$scraper    = null;
		OwnUpdate::$restorer   = null;
		UpdateGuard::$dir      = null;
		UpdateGuard::$on_shutdown = null;
		Maintenance::$cron_lock   = null;
		Backups::remove_all();
		Backups::$free_space = null;
		Backups::$extensions = null;
		if ( null !== $this->loader ) {
			spl_autoload_unregister( $this->loader );
		}
		unset( $GLOBALS['wpdb'] );
		$this->remove( $this->made_content ? ABSPATH . 'wp-content' : WP_PLUGIN_DIR . '/hello-fixture' );
		$this->remove( $this->tmp );
		parent::tearDown();
	}

	/**
	 * Remove a folder and what is in it.
	 *
	 * @param string $dir The folder.
	 */
	private function remove( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $name ) {
			if ( '.' !== $name && '..' !== $name ) {
				$path = $dir . '/' . $name;
				is_dir( $path ) ? $this->remove( $path ) : unlink( $path );
			}
		}
		rmdir( $dir );
	}

	public function write_plugin( string $slug, string $version ): void {
		if ( ! is_dir( WP_PLUGIN_DIR . '/' . $slug ) ) {
			mkdir( WP_PLUGIN_DIR . '/' . $slug );
		}
		file_put_contents( WP_PLUGIN_DIR . "/$slug/$slug.php", "<?php\n/**\n * Plugin Name: Hello Fixture\n * Version: $version\n */\n" );
	}

	public function plugin_version( string $slug ): string {
		$file = WP_PLUGIN_DIR . "/$slug/$slug.php";
		return is_file( $file ) && preg_match( '/Version: (\S+)/', (string) file_get_contents( $file ), $m ) ? $m[1] : '';
	}

	public function write_theme( string $stylesheet, string $version ): void {
		if ( ! is_dir( $this->tmp . '/themes/' . $stylesheet ) ) {
			mkdir( $this->tmp . '/themes/' . $stylesheet );
		}
		file_put_contents( $this->tmp . "/themes/$stylesheet/style.css", "/*\nTheme Name: Fixture\nVersion: $version\n*/\n" );
	}

	public function write_core( string $version ): void {
		file_put_contents( $this->tmp . '/version.php', "<?php\n\$wp_version = '$version';\n" );
	}

	/**
	 * The installed plugins, as get_plugins() lists them.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function plugins(): array {
		return [ 'hello-fixture/hello-fixture.php' => [ 'Name' => 'Hello Fixture' ] ];
	}

	/**
	 * WordPress offers a plugin update.
	 *
	 * @param string $version The version.
	 * @param string $package The package URL.
	 */
	private function offer_plugin( string $version, string $package = 'https://downloads.wordpress.org/plugin/hello-fixture.zip' ): void {
		$this->transients['update_plugins'] = (object) [
			'response' => [
				'hello-fixture/hello-fixture.php' => (object) [
					'new_version' => $version,
					'package'     => $package,
				],
			],
		];
	}

	/**
	 * The maintenance file of the test's runs.
	 *
	 * @return string
	 */
	public function maintenance_file(): string {
		return $this->tmp . '/.maintenance';
	}

	private function job_run(): JobRun {
		return new JobRun( self::JOB, null, $this->maintenance_file() );
	}

	/**
	 * Run an action and give the JobFailed it threw.
	 *
	 * @param callable $action The action.
	 */
	private function failure( callable $action ): JobFailed {
		try {
			$action();
		} catch ( JobFailed $e ) {
			return $e;
		}
		$this->fail( 'The action did not fail.' );
	}

	public function test_a_plugin_is_updated_to_the_version_offered(): void {
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$run           = $this->job_run();
		$this->upgrade = function ( string $kind, UpgraderSkin $skin, $file ) use ( $run ): bool {
			// WordPress switches the plugin off outside of WP-Cron, as here.
			$this->active[ $file ] = false;
			$skin->feedback( 'downloading_package', 'https://downloads.wordpress.org/plugin/hello-fixture.zip?token=SECRET' );
			$skin->feedback( 'unpack_package' );
			$this->write_plugin( 'hello-fixture', '1.1.0' );
			$run->tag_event( [ 'slug' => $file ], 'PluginUpdate' );
			$skin->feedback( 'process_success' );
			return true;
		};

		$result = Updates::plugin(
			[
				'slug'           => 'hello-fixture',
				'target_version' => '1.1.0',
			],
			static function (): void {},
			$run
		);

		$this->assertSame( [ [ 'plugin', 'hello-fixture/hello-fixture.php' ] ], $this->upgrades->getArrayCopy() );
		$this->assertSame( '1.0.0', $result['previous_version'] );
		$this->assertSame( '1.1.0', $result['new_version'] );
		$this->assertIsInt( $result['duration_ms'] );
		$this->assertSame( [ 'hello-fixture/hello-fixture.php' ], $this->activated, 'switched on again, as it was active' );
		$this->assertTrue( $result['inventory']['plugins'][0]['active'], 'the inventory is read after the plugin is on again' );
		$this->assertSame( '1.1.0', $result['inventory']['plugins'][0]['version'] );
		$this->assertArrayNotHasKey( 'description', $result['inventory']['plugins'][0], 'long text stays out of the result' );
		$this->assertSame( [ 'installed' => '7.1.3' ], $result['inventory']['core'] );
		$this->assertSame( [ 'available' => 0 ], $result['inventory']['translations'] );
		$this->assertCount( 1, $result['activity_event_ids'] );
		$this->assertStringNotContainsString( 'SECRET', implode( ' ', $result['log'] ) );
		$this->assertSame( 'Downloading update from https://downloads.wordpress.org/…/hello-fixture.zip…', $result['log'][0] );
		$this->assertContains( 'Scanfully switched the plugin on again after the update, as it was active before.', $run->log_lines() );
	}

	/**
	 * @requires extension sodium
	 * @requires extension zip
	 */
	public function test_a_plugin_update_keeps_an_encrypted_backup_of_the_version_it_replaces(): void {
		$this->offer_plugin( '1.1.0' );
		$this->upgrade = function (): bool {
			$this->write_plugin( 'hello-fixture', '1.1.0' );
			return true;
		};
		$run = $this->job_run();

		$result = Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $run );
		$run->clean();

		$this->assertTrue( $result['backup']['kept'] );
		$this->assertSame( '1.0.0', $result['backup']['version'], 'the version the update replaced, from wordpress.org or not' );
		$index = $this->site_options[ Backups::INDEX_OPTION ];
		$this->assertSame( [ 'plugin', 'hello-fixture', '1.0.0' ], [ $index['backups'][0]['kind'], $index['backups'][0]['slug'], $index['backups'][0]['version'] ] );
		$this->assertStringContainsString( 'Scanfully kept an encrypted backup of version 1.0.0 of the plugin', implode( ' ', $result['log'] ?? [] ) . implode( ' ', $run->log_lines() ) );
	}

	/**
	 * @requires extension sodium
	 * @requires extension zip
	 */
	public function test_a_failed_update_still_says_which_version_it_backed_up(): void {
		$this->offer_plugin( '1.1.0' );
		$this->upgrade = static fn() => new \WP_Error( 'copy_failed', 'Could not copy file.' );
		$run           = $this->job_run();

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $run ) );
		$run->clean();

		$this->assertSame( '1.0.0', $e->result()['backup']['version'] );
		$this->assertSame( [], $this->site_options[ Backups::INDEX_OPTION ]['backups'], 'that version is still in place: no backup of it stays' );
	}

	/**
	 * @requires extension sodium
	 * @requires extension zip
	 */
	public function test_a_theme_update_keeps_a_backup_of_the_version_it_replaces(): void {
		$this->transients['update_themes'] = (object) [
			'response' => [
				'fixture-theme' => [
					'new_version' => '2.1',
					'package'     => 'https://downloads.wordpress.org/theme/fixture-theme.2.1.zip',
				],
			],
		];
		$this->upgrade = function (): bool {
			$this->write_theme( 'fixture-theme', '2.1' );
			return true;
		};

		$result = Updates::theme( [ 'stylesheet' => 'fixture-theme' ], static function (): void {}, $this->job_run() );

		$this->assertTrue( $result['backup']['kept'] );
		$this->assertSame( '2.0', $result['backup']['version'] );
	}

	public function test_an_update_goes_on_when_no_backup_can_be_kept(): void {
		Backups::$extensions = static fn( string $name ): bool => 'zip' !== $name;
		$this->offer_plugin( '1.1.0' );
		$this->upgrade = function (): bool {
			$this->write_plugin( 'hello-fixture', '1.1.0' );
			return true;
		};

		$result = Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() );

		$this->assertSame( '1.1.0', $result['new_version'] );
		$this->assertSame(
			[
				'kept'    => false,
				'version' => '1.0.0',
				'reason'  => 'no_zip',
			],
			$result['backup']
		);
	}

	public function test_a_plugin_with_no_target_takes_the_newest_version_offered(): void {
		$this->offer_plugin( '2.0.0' );
		$this->upgrade = function (): bool {
			$this->write_plugin( 'hello-fixture', '2.0.0' );
			return true;
		};

		$result = Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() );

		$this->assertSame( '2.0.0', $result['new_version'] );
		$this->assertSame( [], $this->activated, 'an inactive plugin stays inactive' );
	}

	public function test_a_version_already_installed_changes_nothing(): void {
		$result = Updates::plugin(
			[
				'slug'           => 'hello-fixture',
				'target_version' => '1.0.0',
			],
			static function (): void {},
			$this->job_run()
		);

		$this->assertSame( [], $this->upgrades->getArrayCopy() );
		$this->assertSame( '1.0.0', $result['new_version'] );
		$this->assertStringContainsString( 'nothing to do', $result['log'][0] );
	}

	public function test_a_version_wordpress_does_not_offer_is_not_available_and_no_url_is_guessed(): void {
		$this->offer_plugin( '1.1.0' );

		$e = $this->failure(
			fn() => Updates::plugin(
				[
					'slug'           => 'hello-fixture',
					'target_version' => '1.2.0',
				],
				static function (): void {},
				$this->job_run()
			)
		);

		$this->assertSame( 'not_available', $e->error_class() );
		$this->assertStringContainsString( 'offers 1.1.0', $e->getMessage() );
		$this->assertSame( [], $this->upgrades->getArrayCopy() );
		$this->assertSame( '1.0.0', $e->result()['previous_version'] );
	}

	public function test_no_offer_after_the_update_check_is_not_available(): void {
		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( 'not_available', $e->error_class(), 'never a success that hides a failed update check' );
		$this->assertSame( [], $this->upgrades->getArrayCopy() );
	}

	public function test_an_offer_without_a_package_needs_a_license(): void {
		$this->offer_plugin( '1.1.0', '' );

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( 'license', $e->error_class() );
		$this->assertSame( [], $this->upgrades->getArrayCopy() );
	}

	public function test_a_plugin_that_is_not_installed(): void {
		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'akismet' ], static function (): void {}, $this->job_run() ) );
		$this->assertSame( 'not_available', $e->error_class() );
	}

	public function test_scanfully_updates_itself_with_every_class_loaded_first(): void {
		Functions\when( 'plugin_basename' )->justReturn( 'hello-fixture/hello-fixture.php' );
		$namespace = 'ScanfullyUpdatesFixture\\F' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->tmp . '/classes' );
		file_put_contents( $this->tmp . '/classes/Late.php', "<?php\nnamespace $namespace;\nclass Late {}\n" );
		$root               = $this->tmp . '/classes';
		$this->loader       = static function ( string $name ) use ( $namespace, $root ): void {
			if ( $namespace . '\\Late' === $name ) {
				require $root . '/Late.php';
			}
		};
		OwnUpdate::$classes = [ $root, $namespace . '\\' ];
		spl_autoload_register( $this->loader );

		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$loaded_first                                    = null;
		$guarded_during                                  = null;
		$this->upgrade                                   = function ( string $kind, UpgraderSkin $skin, $file ) use ( $namespace, &$loaded_first, &$guarded_during ): bool {
			$loaded_first          = class_exists( $namespace . '\\Late', false );
			$guarded_during        = is_file( UpdateGuard::path() ) && isset( $this->site_options[ UpdateGuard::OPTION ] );
			$this->active[ $file ] = false;
			$this->write_plugin( 'hello-fixture', '1.1.0' );
			return true;
		};

		$run    = $this->job_run();
		$result = Updates::plugin(
			[
				'slug'           => 'hello-fixture',
				'target_version' => '1.1.0',
			],
			static function (): void {},
			$run
		);

		$this->assertTrue( $loaded_first, 'every class is loaded before the upgrader replaces the files' );
		$this->assertTrue( $guarded_during, 'the guard is in place while the files are replaced' );
		$this->assertSame( '1.0.0', $result['previous_version'] );
		$this->assertSame( '1.1.0', $result['new_version'] );
		$this->assertSame( [ 'hello-fixture/hello-fixture.php' ], $this->activated, 'switched on again, as it was active' );
		$this->assertFileDoesNotExist( UpdateGuard::path(), 'the guard goes after an update that stands' );
		$this->assertArrayNotHasKey( UpdateGuard::OPTION, $this->site_options );
		$this->assertContains( 'The site loads with the new version of Scanfully.', $run->log_lines() );
		$this->assertArrayNotHasKey( 'backup', $result, 'the Scanfully plugin itself is never backed up' );
		$this->assertArrayNotHasKey( Backups::INDEX_OPTION, $this->site_options );
	}

	public function test_scanfully_puts_the_version_before_back_when_the_new_one_stops_with_a_php_error(): void {
		Functions\when( 'plugin_basename' )->justReturn( 'hello-fixture/hello-fixture.php' );
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$checks              = [
			[ 'state' => 'ok' ],
			[
				'state' => 'fatal',
				'error' => [
					'message' => 'Uncaught Error: boom',
					'file'    => 'wp-content/plugins/hello-fixture/hello-fixture.php',
					'line'    => 7,
				],
			],
			[ 'state' => 'ok' ],
		];
		OwnUpdate::$scraper  = static function () use ( &$checks ): array {
			return array_shift( $checks );
		};
		OwnUpdate::$restorer = function ( string $file ): ?string {
			$this->write_plugin( 'hello-fixture', '1.0.0' );
			return null;
		};
		$this->upgrade       = function (): bool {
			$this->write_plugin( 'hello-fixture', '1.1.0' );
			return true;
		};

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( 'fatal', $e->error_class() );
		$this->assertStringContainsString( 'Version 1.1.0 of the Scanfully plugin stopped with a PHP error when the site loaded it: Uncaught Error: boom', $e->getMessage() );
		$this->assertStringContainsString( 'Scanfully put version 1.0.0 back. The site loads again.', $e->getMessage() );
		$this->assertSame( '1.0.0', $e->result()['new_version'], 'the result says what runs now' );
		$this->assertSame( [], $checks, 'checked before, after, and after the rollback' );
		$this->assertFileDoesNotExist( UpdateGuard::path(), 'settled: the guard goes' );
	}

	public function test_a_failed_self_update_that_left_the_plugin_off_keeps_the_guard(): void {
		Functions\when( 'plugin_basename' )->justReturn( 'hello-fixture/hello-fixture.php' );
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$this->upgrade = function ( string $kind, UpgraderSkin $skin, $file ) {
			// WordPress switched it off, moved it to its backup and failed:
			// it puts the backup back at the end of the request.
			$this->active[ $file ] = false;
			unlink( WP_PLUGIN_DIR . '/hello-fixture/hello-fixture.php' );
			return new \WP_Error( 'copy_failed_for_update_core_file', 'Could not copy file.' );
		};

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertStringEndsWith( 'Scanfully\'s update guard checks the plugin on the site within a few minutes.', $e->getMessage() );
		$this->assertFileExists( UpdateGuard::path() );
		$this->assertSame( 'hello-fixture/hello-fixture.php', $this->site_options[ UpdateGuard::OPTION ]['basename'] );
		$this->assertSame( '1.0.0', $this->site_options[ UpdateGuard::OPTION ]['previous'] );
	}

	public function test_a_failed_self_update_that_changed_nothing_removes_the_guard(): void {
		Functions\when( 'plugin_basename' )->justReturn( 'hello-fixture/hello-fixture.php' );
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$this->upgrade = static fn() => new \WP_Error( 'download_failed', 'Download failed.' );

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertStringNotContainsString( 'update guard', $e->getMessage() );
		$this->assertFileDoesNotExist( UpdateGuard::path() );
		$this->assertArrayNotHasKey( UpdateGuard::OPTION, $this->site_options );
	}

	public function test_scanfully_in_a_linked_folder_is_not_updated(): void {
		Functions\when( 'plugin_basename' )->justReturn( 'hello-fixture/hello-fixture.php' );
		$this->offer_plugin( '1.1.0' );
		rename( WP_PLUGIN_DIR . '/hello-fixture', $this->tmp . '/checkout' );
		symlink( $this->tmp . '/checkout', WP_PLUGIN_DIR . '/hello-fixture' );
		try {
			$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );
		} finally {
			unlink( WP_PLUGIN_DIR . '/hello-fixture' );
			rename( $this->tmp . '/checkout', WP_PLUGIN_DIR . '/hello-fixture' );
		}

		$this->assertSame( 'not_supported', $e->error_class() );
		$this->assertSame( [], $this->upgrades->getArrayCopy(), 'the upgrader never ran' );
		$this->assertSame( '1.0.0', $this->plugin_version( 'hello-fixture' ), 'the linked files are untouched' );
	}

	public function test_malformed_params_are_refused(): void {
		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => '../wp-config' ], static function (): void {}, $this->job_run() ) );
		$this->assertSame( 'other', $e->error_class() );

		$e = $this->failure( fn() => Updates::plugin( [], static function (): void {}, $this->job_run() ) );
		$this->assertStringContainsString( 'no slug', $e->getMessage() );
	}

	public function test_disallowed_file_mods_run_nothing(): void {
		$this->file_mods = false;
		$this->offer_plugin( '1.1.0' );

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( 'not_supported', $e->error_class() );
		$this->assertStringContainsString( 'DISALLOW_FILE_MODS', $e->getMessage() );
		$this->assertSame( [], $this->upgrades->getArrayCopy() );
	}

	/**
	 * @dataProvider provide_upgrader_failures
	 *
	 * @param mixed  $answer The upgrader's answer.
	 * @param string $method The filesystem method.
	 * @param string $class  The error class.
	 */
	public function test_an_upgrader_failure_maps_to_a_class( $answer, string $method, string $class ): void {
		Functions\when( 'get_filesystem_method' )->justReturn( $method );
		$this->offer_plugin( '1.1.0' );
		$this->upgrade = static fn() => $answer;

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( $class, $e->error_class() );
		$this->assertSame( '1.0.0', $e->result()['new_version'], 'the old version stays' );
		$this->assertArrayHasKey( 'inventory', $e->result() );
	}

	/**
	 * @return array<string, array{0: mixed, 1: string, 2: string}>
	 */
	public static function provide_upgrader_failures(): array {
		return [
			'license'         => [ new \WP_Error( 'download_failed', 'Download failed.', 'Unauthorized' ), 'direct', 'license' ],
			'not writable'    => [ new \WP_Error( 'mkdir_failed_destination', 'Could not create directory.' ), 'direct', 'filesystem' ],
			'ftp credentials' => [ null, 'ftpext', 'filesystem' ],
			'timeout'         => [ new \WP_Error( 'download_failed', 'Download failed.', 'cURL error 28: Operation timed out' ), 'direct', 'timeout' ],
			'no reason'       => [ false, 'direct', 'other' ],
		];
	}

	public function test_a_failed_update_that_removed_the_plugin_says_so(): void {
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$this->upgrade = function ( string $kind, UpgraderSkin $skin, $file ) {
			$this->active[ $file ] = false;
			unlink( WP_PLUGIN_DIR . '/hello-fixture/hello-fixture.php' );
			return new \WP_Error( 'copy_failed_copy_dir', 'Could not copy file.', ABSPATH . 'wp-content/plugins/hello-fixture/hello-fixture.php' );
		};

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( 'filesystem', $e->error_class() );
		$this->assertStringContainsString( 'files are missing', $e->getMessage() );
		$this->assertStringNotContainsString( ABSPATH, $e->getMessage() );
		$this->assertSame( [], $this->activated, 'nothing to switch on' );
		$this->assertSame( '', $e->result()['new_version'] );
	}

	public function test_a_plugin_that_cannot_be_switched_on_again_fails_the_job(): void {
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		Functions\when( 'activate_plugin' )->justReturn( new \WP_Error( 'plugin_wp_php_incompatible', 'This plugin requires a newer PHP version.' ) );
		$this->upgrade = function ( string $kind, UpgraderSkin $skin, $file ): bool {
			$this->active[ $file ] = false;
			$this->write_plugin( 'hello-fixture', '1.1.0' );
			return true;
		};

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( 'other', $e->error_class() );
		$this->assertStringContainsString( 'could not be switched on again', $e->getMessage() );
		$this->assertSame( '1.1.0', $e->result()['new_version'] );
	}

	public function test_a_failed_update_that_left_new_files_reports_the_error_and_leaves_the_plugin_off(): void {
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$this->upgrade = function ( string $kind, UpgraderSkin $skin, $file ) {
			$this->active[ $file ] = false;
			$this->write_plugin( 'hello-fixture', '1.1.0' );
			return new \WP_Error( 'remove_old_failed', 'Could not remove the old plugin.' );
		};

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( 'filesystem', $e->error_class(), 'the upgrader\'s error' );
		$this->assertStringContainsString( 'left it switched off', $e->getMessage() );
		$this->assertSame( [], $this->activated, 'not switched on after a failed upgrade with new files' );
	}

	public function test_a_failed_update_whose_rollback_put_the_old_files_back_switches_the_plugin_on(): void {
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$this->upgrade = function ( string $kind, UpgraderSkin $skin, $file ) {
			$this->active[ $file ] = false;
			return new \WP_Error( 'copy_failed_copy_dir', 'Could not copy file.' );
		};

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( 'filesystem', $e->error_class() );
		$this->assertSame( [ 'hello-fixture/hello-fixture.php' ], $this->activated, 'the old version is complete again' );
	}

	public function test_a_network_active_plugin_is_switched_on_network_wide(): void {
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$network = true;
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_plugin_active_for_network' )->alias(
			function () use ( &$network ) {
				return $network;
			}
		);
		$calls = [];
		Functions\when( 'activate_plugin' )->alias(
			function ( string $file, string $redirect, bool $network_wide, bool $silent ) use ( &$calls ) {
				$calls[] = [ $file, $network_wide, $silent ];
				return null;
			}
		);
		$this->upgrade = function ( string $kind, UpgraderSkin $skin, $file ) use ( &$network ): bool {
			$network               = false;
			$this->active[ $file ] = false;
			$this->write_plugin( 'hello-fixture', '1.1.0' );
			return true;
		};

		Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() );

		$this->assertSame( [ [ 'hello-fixture/hello-fixture.php', true, true ] ], $calls, 'network-wide and silent, as WordPress\'s update screen does' );
	}

	public function test_files_of_another_version_are_a_package_problem_and_stay_off(): void {
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$this->upgrade = function ( string $kind, UpgraderSkin $skin, $file ): bool {
			$this->active[ $file ] = false;
			$this->write_plugin( 'hello-fixture', '0.9.0-broken' );
			return true;
		};

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( 'package', $e->error_class() );
		$this->assertSame( [], $this->activated, 'not switched on with files of an unknown version' );
	}

	/**
	 * A version WordPress offers and the version the plugin's files say
	 * after the update, written differently for one release.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function one_release_written_two_ways(): array {
		return [
			'offer without the zero part' => [ '1.1', '1.1.0' ],
			'files without the zero part' => [ '1.1.0', '1.1' ],
			'offer with a v'              => [ 'v1.1', '1.1' ],
		];
	}

	/**
	 * @dataProvider one_release_written_two_ways
	 *
	 * @param string $offered The version offered.
	 * @param string $files   The version the files say after the update.
	 */
	public function test_an_active_plugin_whose_files_write_the_offered_version_another_way_is_switched_on_again( string $offered, string $files ): void {
		$this->offer_plugin( $offered );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$this->upgrade = function ( string $kind, UpgraderSkin $skin, $file ) use ( $files ): bool {
			$this->active[ $file ] = false;
			$this->write_plugin( 'hello-fixture', $files );
			return true;
		};

		$result = Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() );

		$this->assertSame( [ 'hello-fixture/hello-fixture.php' ], $this->activated, 'switched on again, as it was active' );
		$this->assertSame( $files, $result['new_version'] );
	}

	public function test_a_theme_whose_files_write_the_offered_version_another_way_is_updated(): void {
		$this->transients['update_themes'] = (object) [
			'response' => [
				'fixture-theme' => [
					'new_version' => '2.1.0',
					'package'     => 'https://downloads.wordpress.org/theme/fixture-theme.2.1.0.zip',
				],
			],
		];
		$this->upgrade = function (): bool {
			$this->write_theme( 'fixture-theme', '2.1' );
			return true;
		};

		$result = Updates::theme( [ 'stylesheet' => 'fixture-theme' ], static function (): void {}, $this->job_run() );

		$this->assertSame( '2.1', $result['new_version'] );
	}

	public function test_a_version_asked_for_that_the_files_write_another_way_changes_nothing(): void {
		$result = Updates::plugin(
			[
				'slug'           => 'hello-fixture',
				'target_version' => '1.0',
			],
			static function (): void {},
			$this->job_run()
		);

		$this->assertSame( [], $this->upgrades->getArrayCopy() );
		$this->assertSame( '1.0.0', $result['new_version'] );
		$this->assertStringContainsString( 'nothing to do', $result['log'][0] );
	}

	public function test_an_older_version_offered_is_never_installed(): void {
		$this->offer_plugin( '0.9.5' );
		$this->transients['update_themes'] = (object) [
			'response' => [
				'fixture-theme' => [
					'new_version' => '1.9',
					'package'     => 'https://example.com/fixture-theme-1.9.zip',
				],
			],
		];

		$plugin = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );
		$theme  = $this->failure( fn() => Updates::theme( [ 'stylesheet' => 'fixture-theme' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( 'not_available', $plugin->error_class() );
		$this->assertSame( 'WordPress offers version 0.9.5 of the plugin, older than the installed 1.0.0: Scanfully never installs an older version.', $plugin->getMessage() );
		$this->assertSame( '1.0.0', $plugin->result()['new_version'] );
		$this->assertSame( 'not_available', $theme->error_class() );
		$this->assertSame( 'WordPress offers version 1.9 of the theme, older than the installed 2.0: Scanfully never installs an older version.', $theme->getMessage() );
		$this->assertSame( [], $this->upgrades->getArrayCopy(), 'no upgrader ran' );
		$this->assertSame( '1.0.0', $this->plugin_version( 'hello-fixture' ) );
	}

	public function test_an_older_version_asked_for_is_never_installed(): void {
		$this->offer_plugin( '0.9.5' );

		$e = $this->failure(
			fn() => Updates::plugin(
				[
					'slug'           => 'hello-fixture',
					'target_version' => '0.9.5',
				],
				static function (): void {},
				$this->job_run()
			)
		);

		$this->assertSame( 'not_available', $e->error_class() );
		$this->assertSame( 'The plugin is at version 1.0.0, newer than 0.9.5: Scanfully never installs an older version.', $e->getMessage() );
		$this->assertSame( [], $this->upgrades->getArrayCopy() );

		$e = $this->failure(
			fn() => Updates::theme(
				[
					'stylesheet'     => 'fixture-theme',
					'target_version' => '1.0',
				],
				static function (): void {},
				$this->job_run()
			)
		);
		$this->assertSame( 'not_available', $e->error_class() );
		$this->assertSame( [], $this->upgrades->getArrayCopy() );
	}

	public function test_an_offer_of_the_installed_release_changes_nothing(): void {
		$this->offer_plugin( '1.0' );

		$result = Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() );

		$this->assertSame( [], $this->upgrades->getArrayCopy(), 'never reinstalled' );
		$this->assertSame( '1.0.0', $result['previous_version'] );
		$this->assertSame( '1.0.0', $result['new_version'] );
		$this->assertStringContainsString( 'nothing to do', $result['log'][0] );
	}

	public function test_a_release_is_installed_over_its_own_beta(): void {
		$this->write_plugin( 'hello-fixture', '1.0.0-beta2' );
		$this->offer_plugin( '1.0.0' );
		$this->upgrade = function (): bool {
			$this->write_plugin( 'hello-fixture', '1.0.0' );
			return true;
		};

		$result = Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() );

		$this->assertSame( '1.0.0', $result['new_version'], 'a release is newer than its beta' );
	}

	public function test_a_theme_is_updated(): void {
		$this->transients['update_themes'] = (object) [
			'response' => [
				'fixture-theme' => [
					'new_version' => '2.1',
					'package'     => 'https://downloads.wordpress.org/theme/fixture-theme.2.1.zip',
				],
			],
		];
		$this->upgrade = function (): bool {
			$this->write_theme( 'fixture-theme', '2.1' );
			return true;
		};

		$result = Updates::theme(
			[
				'stylesheet'     => 'fixture-theme',
				'target_version' => '2.1',
			],
			static function (): void {},
			$this->job_run()
		);

		$this->assertSame( [ [ 'theme', 'fixture-theme' ] ], $this->upgrades->getArrayCopy() );
		$this->assertSame( '2.0', $result['previous_version'] );
		$this->assertSame( '2.1', $result['new_version'] );

		$e = $this->failure( fn() => Updates::theme( [ 'stylesheet' => 'missing-theme' ], static function (): void {}, $this->job_run() ) );
		$this->assertSame( 'not_available', $e->error_class() );
	}

	/**
	 * WordPress offers an update of the fixture theme to 2.1, and the fake
	 * upgrader puts it in place as WordPress's would.
	 */
	private function offer_and_replace_theme(): void {
		$this->transients['update_themes'] = (object) [
			'response' => [
				'fixture-theme' => [
					'new_version' => '2.1',
					'package'     => 'https://downloads.wordpress.org/theme/fixture-theme.2.1.zip',
				],
			],
		];
		$this->upgrade = function (): bool {
			$this->upgrader_moves_folder();
			$this->write_theme( 'fixture-theme', '2.1' );
			$this->upgrader_files_in_place();
			return true;
		};
	}

	public function test_an_active_plugin_is_updated_behind_the_maintenance_page(): void {
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$upgraders                                       = [];
		$on_when_switched_on                             = null;
		Functions\when( 'activate_plugin' )->alias(
			function ( string $file ) use ( &$on_when_switched_on ) {
				$on_when_switched_on   = $this->in_maintenance();
				$this->active[ $file ] = true;
				return null;
			}
		);
		$this->upgrade = function ( string $kind, UpgraderSkin $skin, $file ): bool {
			// WordPress switches the plugin off outside of WP-Cron.
			$this->active[ $file ] = false;
			$this->upgrader_moves_folder();
			$this->write_plugin( 'hello-fixture', '1.1.0' );
			$this->upgrader_files_in_place();
			return true;
		};
		Updates::$upgraders = function ( string $kind, UpgraderSkin $skin ) use ( &$upgraders ) {
			$upgrader = new FakeUpgrader( $kind, $skin, $this->upgrade, $this->upgrades, $this );
			$upgraders[] = $upgrader;
			return $upgrader;
		};
		$run = $this->job_run();

		Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $run );

		$this->assertSame( [ true ], $this->maintenance_at_replace, 'on when WordPress moves the folder away' );
		$this->assertSame( [ true, false ], $this->maintenance_calls );
		$this->assertTrue( $on_when_switched_on, 'on until WordPress\'s switch-off is undone' );
		$this->assertFalse( $this->in_maintenance() );
		$this->assertTrue( $upgraders[0]->bulk, 'WordPress\'s upgrader leaves maintenance mode to the job' );
		$this->assertContains( 'The site showed WordPress\'s maintenance page for less than a second while the files were replaced.', $run->log_lines() );
	}

	public function test_the_log_of_an_update_is_in_the_order_things_happened(): void {
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;

		$this->upgrade = function ( string $kind, UpgraderSkin $skin, $file ): bool {
			$skin->feedback( 'downloading_package', 'https://downloads.wordpress.org/plugin/hello-fixture.zip' );
			$skin->feedback( 'unpack_package' );
			// WordPress switches the plugin off outside of WP-Cron.
			$this->active[ $file ] = false;
			$this->upgrader_moves_folder();
			$this->write_plugin( 'hello-fixture', '1.1.0' );
			$this->upgrader_files_in_place();
			$skin->feedback( 'process_success' );
			// WordPress's skin keeps no empty message.
			$skin->feedback( ' ' );
			return true;
		};

		$run    = $this->job_run();
		$result = Runner::run(
			[
				'id'     => self::JOB,
				'action' => 'update_plugin',
				'params' => [ 'slug' => 'hello-fixture' ],
			],
			static fn(): bool => true,
			null,
			null,
			$run
		);

		$this->assertSame( 'succeeded', $result['state'] );
		$log = $result['result']->log;
		$this->assertStringStartsWith( 'Scanfully kept ', (string) array_shift( $log ), 'the backup of the version before comes first' );
		$this->assertSame(
			[
				'Downloading update from https://downloads.wordpress.org/…/hello-fixture.zip…',
				'Unpacking the update…',
				'Enabling Maintenance mode…',
				'Plugin updated successfully.',
				'Scanfully switched the plugin on again after the update, as it was active before.',
				'Disabling Maintenance mode…',
				'The site showed WordPress\'s maintenance page for less than a second while the files were replaced.',
			],
			$log,
			'WordPress turns maintenance mode off after the job switched the plugin on again behind the page'
		);
	}

	public function test_an_active_plugin_updated_from_wp_cron_ends_maintenance_mode_as_soon_as_the_files_are_in_place(): void {
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$after_files                                     = null;
		$this->upgrade                                   = function () use ( &$after_files ): bool {
			// From WP-Cron WordPress leaves the plugin on for the update.
			$this->upgrader_moves_folder();
			$this->write_plugin( 'hello-fixture', '1.1.0' );
			$this->upgrader_files_in_place();
			$after_files = $this->in_maintenance();
			return true;
		};

		Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() );

		$this->assertSame( [ true ], $this->maintenance_at_replace );
		$this->assertFalse( $after_files );
		$this->assertSame( [], $this->activated );
		$this->assertSame( [ true, false ], $this->maintenance_calls );
	}

	public function test_an_inactive_plugin_is_updated_without_the_maintenance_page(): void {
		$this->offer_plugin( '1.1.0' );
		$this->upgrade = function (): bool {
			$this->upgrader_moves_folder();
			$this->write_plugin( 'hello-fixture', '1.1.0' );
			$this->upgrader_files_in_place();
			return true;
		};

		Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() );

		$this->assertSame( [ false ], $this->maintenance_at_replace );
		$this->assertSame( [], $this->maintenance_calls );
	}

	public function test_scanfully_checks_its_new_version_on_the_real_home_page(): void {
		Functions\when( 'plugin_basename' )->justReturn( 'hello-fixture/hello-fixture.php' );
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$checked_in_maintenance                          = [];
		OwnUpdate::$scraper                              = function () use ( &$checked_in_maintenance ): array {
			$checked_in_maintenance[] = $this->in_maintenance();
			return [ 'state' => 'ok' ];
		};
		$this->upgrade = function (): bool {
			$this->upgrader_moves_folder();
			$this->write_plugin( 'hello-fixture', '1.1.0' );
			$this->upgrader_files_in_place();
			return true;
		};

		Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() );

		$this->assertSame( [ true ], $this->maintenance_at_replace );
		$this->assertSame( [ false, false ], $checked_in_maintenance, 'checked before and after, never on the maintenance page' );
	}

	public function test_a_failed_update_of_an_active_plugin_ends_maintenance_mode(): void {
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$this->upgrade = function ( string $kind, UpgraderSkin $skin, $file ) {
			$this->upgrader_moves_folder();
			return new \WP_Error( 'copy_failed_copy_dir', 'Could not copy file.' );
		};

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( 'filesystem', $e->error_class() );
		$this->assertSame( [ true, false ], $this->maintenance_calls );
		$this->assertFalse( $this->in_maintenance() );
	}

	public function test_a_failed_update_without_an_error_says_why_and_not_that_maintenance_mode_ended(): void {
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$this->upgrade = function ( string $kind, UpgraderSkin $skin, $file ): bool {
			$this->upgrader_moves_folder();
			$skin->feedback( 'The destination folder could not be cleared.' );
			return false;
		};

		$e = $this->failure( fn() => Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( [ true, false ], $this->maintenance_calls, 'maintenance mode ended before the job read why' );
		$this->assertSame( 'The update did not complete: The destination folder could not be cleared.', $e->getMessage() );
	}

	public function test_a_php_error_in_the_middle_of_an_update_ends_maintenance_mode(): void {
		$this->offer_plugin( '1.1.0' );
		$this->active['hello-fixture/hello-fixture.php'] = true;
		$this->upgrade = function () {
			$this->upgrader_moves_folder();
			throw new \Error( 'Allowed memory size exhausted' );
		};

		try {
			Updates::plugin( [ 'slug' => 'hello-fixture' ], static function (): void {}, $this->job_run() );
			$this->fail( 'The error went on.' );
		} catch ( \Error $e ) {
			$this->assertSame( 'Allowed memory size exhausted', $e->getMessage() );
		}

		$this->assertSame( [ true, false ], $this->maintenance_calls );
		$this->assertFalse( $this->in_maintenance() );
	}

	public function test_the_theme_in_use_and_its_parent_are_updated_behind_the_maintenance_page_and_another_theme_is_not(): void {
		$this->site_theme = [ 'fixture-theme', 'fixture-theme' ];
		$this->offer_and_replace_theme();
		Updates::theme( [ 'stylesheet' => 'fixture-theme' ], static function (): void {}, $this->job_run() );
		$this->assertSame( [ true, false ], $this->maintenance_calls, 'the site\'s theme' );

		$this->write_theme( 'fixture-theme', '2.0' );
		$this->site_theme        = [ 'fixture-child', 'fixture-theme' ];
		$this->maintenance_calls = [];
		Updates::theme( [ 'stylesheet' => 'fixture-theme' ], static function (): void {}, $this->job_run() );
		$this->assertSame( [ true, false ], $this->maintenance_calls, 'the parent of the site\'s theme' );

		$this->write_theme( 'fixture-theme', '2.0' );
		$this->site_theme        = [ 'twentyfive', 'twentyfive' ];
		$this->maintenance_calls = [];
		Updates::theme( [ 'stylesheet' => 'fixture-theme' ], static function (): void {}, $this->job_run() );
		$this->assertSame( [], $this->maintenance_calls, 'a theme the site does not load' );

		$this->write_theme( 'fixture-theme', '2.0' );
		Functions\when( 'is_multisite' )->justReturn( true );
		Updates::theme( [ 'stylesheet' => 'fixture-theme' ], static function (): void {}, $this->job_run() );
		$this->assertSame( [ true, false ], $this->maintenance_calls, 'any theme on a network' );

		$this->assertSame( [ true, true, false, true ], $this->maintenance_at_replace );
		$this->assertFalse( $this->in_maintenance() );
	}

	public function test_a_failed_theme_update_ends_maintenance_mode(): void {
		$this->site_theme = [ 'fixture-theme', 'fixture-theme' ];
		$this->offer_and_replace_theme();
		$this->upgrade = function () {
			$this->upgrader_moves_folder();
			return new \WP_Error( 'copy_failed_copy_dir', 'Could not copy file.' );
		};

		$this->failure( fn() => Updates::theme( [ 'stylesheet' => 'fixture-theme' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( [ true, false ], $this->maintenance_calls );
		$this->assertFalse( $this->in_maintenance() );
	}

	public function test_a_core_update_leaves_maintenance_mode_to_wordpress(): void {
		$this->write_core( '7.1.3' );
		$this->core_offers = [ self::core_offer( '7.1.4' ) ];
		$this->upgrade     = function ( string $kind ) {
			$this->write_core( '7.1.4' );
			return '7.1.4';
		};

		Updates::core( [], static function (): void {}, $this->job_run() );

		$this->assertSame( [], $this->maintenance_calls, 'WordPress\'s core upgrader switches it itself' );
	}

	/**
	 * A core offer.
	 *
	 * @param string $version  The version.
	 * @param string $response The response type.
	 * @param string $locale   The language.
	 */
	private static function core_offer( string $version, string $response = 'upgrade', string $locale = 'en_US' ): object {
		return (object) [
			'response' => $response,
			'current'  => $version,
			'locale'   => $locale,
			'packages' => (object) [ 'full' => "https://downloads.wordpress.org/release/wordpress-$version.zip" ],
		];
	}

	public function test_the_core_offer_follows_the_target(): void {
		$offers = [
			self::core_offer( '7.2.1', 'upgrade' ),
			self::core_offer( '7.2.1', 'upgrade', 'nl_NL' ),
			self::core_offer( '7.1.4', 'autoupdate' ),
			self::core_offer( '7.3-beta1', 'development' ),
		];

		$latest = Updates::core_offer( $offers, 'latest', '7.1.3', 'nl_NL' );
		$this->assertSame( '7.2.1', $latest->current ?? '' );
		$this->assertSame( 'nl_NL', $latest->locale ?? '', 'the site\'s language first' );
		$this->assertSame( '7.1.4', Updates::core_offer( $offers, 'same_line', '7.1.3', 'nl_NL' )->current ?? '' );
		$this->assertSame( '7.1.4', Updates::core_offer( $offers, '7.1.4', '7.1.3', 'de_DE' )->current ?? '' );
		$this->assertSame( 'en_US', Updates::core_offer( $offers, '7.2.1', '7.1.3', 'de_DE' )->locale ?? '' );
		$this->assertNull( Updates::core_offer( $offers, '7.3-beta1', '7.1.3', 'nl_NL' ), 'never a development release' );
		$this->assertNull( Updates::core_offer( $offers, 'same_line', '7.0.5', 'nl_NL' ), 'nothing newer in 7.0' );
	}

	public function test_wordpress_is_updated_within_its_line(): void {
		$this->core_offers = [ self::core_offer( '7.1.4', 'autoupdate' ), self::core_offer( '7.2.0', 'upgrade' ) ];
		$run               = $this->job_run();
		$this->upgrade     = function ( string $kind, UpgraderSkin $skin, $offer ) use ( $run ): string {
			$skin->feedback( 'maintenance_start' );
			$this->write_core( (string) $offer->current );
			$run->tag_event( [ 'version' => $offer->current ], 'CoreUpdate' );
			$skin->feedback( 'maintenance_end' );
			return (string) $offer->current;
		};

		$result = Updates::core( [ 'target' => 'same_line' ], static function (): void {}, $run );

		$this->assertSame( '7.1.3', $result['previous_version'] );
		$this->assertSame( '7.1.4', $result['new_version'] );
		$this->assertSame( [ 'installed' => '7.1.4' ], $result['inventory']['core'], 'the inventory reads the new version file' );
		$this->assertCount( 1, $result['activity_event_ids'] );
	}

	public function test_a_wordpress_update_whose_version_file_writes_the_offer_another_way_is_done(): void {
		$this->core_offers = [ self::core_offer( '7.2.0', 'upgrade' ) ];
		$this->upgrade     = function (): string {
			$this->write_core( '7.2' );
			return '7.2.0';
		};

		$result = Updates::core( [ 'target' => 'latest' ], static function (): void {}, $this->job_run() );

		$this->assertSame( '7.2', $result['new_version'] );
	}

	public function test_wordpress_with_no_newer_release_in_its_line_is_not_available(): void {
		$this->core_offers = [ self::core_offer( '7.2.0', 'upgrade' ) ];

		$e = $this->failure( fn() => Updates::core( [ 'target' => 'same_line' ], static function (): void {}, $this->job_run() ) );
		$this->assertSame( 'not_available', $e->error_class() );
		$this->assertStringContainsString( '7.1', $e->getMessage() );

		$this->core_offers = [ self::core_offer( '7.1.3', 'latest' ) ];
		$result            = Updates::core( [], static function (): void {}, $this->job_run() );
		$this->assertSame( '7.1.3', $result['new_version'], 'latest when WordPress is the latest: nothing to do' );
		$this->assertSame( [], $this->upgrades->getArrayCopy() );
	}

	public function test_a_core_update_another_process_holds_the_lock_for(): void {
		$this->core_offers = [ self::core_offer( '7.2.0', 'upgrade' ) ];
		$this->upgrade     = static fn() => new \WP_Error( 'locked', 'Another update is currently in progress.' );

		$e = $this->failure( fn() => Updates::core( [ 'target' => 'latest' ], static function (): void {}, $this->job_run() ) );

		$this->assertSame( 'other', $e->error_class(), 'WordPress\'s own lock is not the site run lock' );
		$this->assertStringContainsString( 'Another update is currently in progress.', $e->getMessage() );
		$this->assertSame( '7.1.3', $e->result()['new_version'] );
	}

	public function test_the_translations_are_updated_and_each_pack_is_listed(): void {
		$this->language_updates = [
			(object) [
				'type'     => 'core',
				'slug'     => 'default',
				'language' => 'nl_NL',
				'version'  => '7.1.3',
			],
			(object) [
				'type'     => 'plugin',
				'slug'     => 'hello-fixture',
				'language' => 'nl_NL',
				'version'  => '1.0.0',
			],
		];
		$this->upgrade          = static fn() => [ [ 'source' => 'x' ], [ 'source' => 'y' ] ];

		$result = Updates::translations( [], static function (): void {}, $this->job_run() );

		$this->assertSame( 'translations', $this->upgrades[0][0] );
		$this->assertSame(
			[
				'type'     => 'plugin',
				'slug'     => 'hello-fixture',
				'language' => 'nl_NL',
				'version'  => '1.0.0',
				'updated'  => true,
			],
			$result['translations'][1]
		);

		$this->upgrade = static fn() => [ true, new \WP_Error( 'download_failed', 'Download failed.', 'Not Found' ) ];
		$e             = $this->failure( fn() => Updates::translations( [], static function (): void {}, $this->job_run() ) );
		$this->assertSame( 'package', $e->error_class() );
		$this->assertStringStartsWith( '1 of 2 language packs did not update.', $e->getMessage() );
		$this->assertFalse( $e->result()['translations'][1]['updated'] );
	}

	public function test_the_inventory_refills_update_data_an_upgrader_cleared(): void {
		$this->transients['update_plugins'] = (object) [ 'response' => [] ];
		$this->transients['update_themes']  = (object) [ 'response' => [] ];

		Inventory::collect();

		$this->assertSame( [ 'core' ], $this->refreshed, 'only the cleared core update data is fetched again' );
	}

	public function test_the_inventory_reads_core_from_the_version_file_after_a_core_update(): void {
		$this->write_core( '7.1.4' );
		Functions\when( 'get_site_option' )->alias( static fn( string $name, $fallback = false ) => $fallback );
		$this->transients['update_core'] = (object) [
			'updates' => [
				(object) [
					'response' => 'latest',
					'current'  => '7.1.4',
					'packages' => (object) [ 'full' => 'https://downloads.wordpress.org/release/wordpress-7.1.4.zip' ],
				],
			],
		];
		Inventory::$source = static fn(): array => [
			'plugins'      => [],
			'themes'       => [],
			'core'         => [ 'installed' => '7.1.3' ], // What the running code still knows.
			'translations' => [ 'available' => 0 ],
		];

		$core = Inventory::collect()['core'];

		$this->assertSame( '7.1.4', $core['installed'] ?? '' );
		$this->assertSame( '7.1.4', $core['latest'] ?? '' );
		$this->assertArrayHasKey( 'auto_update', $core, 'in the collector\'s shape' );
	}

	public function test_no_translation_updates_is_nothing_to_do(): void {
		$result = Updates::translations( [], static function (): void {}, $this->job_run() );

		$this->assertSame( [], $result['translations'] );
		$this->assertSame( [], $this->upgrades->getArrayCopy() );
	}

	public function test_the_skin_beats_at_once_at_long_steps_and_keeps_the_messages(): void {
		$sent  = 0;
		$clock = 1000;
		$beat  = new \Scanfully\Manage\Heartbeat(
			function () use ( &$sent ): bool {
				++$sent;
				return true;
			},
			30,
			function () use ( &$clock ): int {
				return $clock;
			}
		);
		$run   = $this->job_run();
		$run->set_heartbeat( $beat );
		$beat->start();
		$skin = new UpgraderSkin( $run );

		$clock += 5;
		$skin->feedback( 'downloading_package' );
		$skin->feedback( 'Some line' );
		$skin->feedback( 'unpack_package' );
		$clock += 5;
		$skin->feedback( 'installing_package' );
		$clock += 31;
		$skin->feedback( 'Another line' );

		$this->assertSame( 4, $sent, 'the start, a long step, not the next one within 5 seconds, the one after, one line when due' );
		$this->assertSame( 'Copying the required files…', $skin->step_feedback( 'Copying the required files…' ), 'the core update filter gets its message back' );
		$this->assertSame( 4, $sent, 'within 5 seconds of the last one' );
		$clock += 5;
		$skin->step_feedback( 'Upgrading database…' );
		$this->assertSame( 5, $sent, 'a core step beats at once' );
		$this->assertSame( [ 'downloading_package', 'Some line', 'unpack_package', 'installing_package', 'Another line', 'Copying the required files…', 'Upgrading database…' ], $skin->messages(), 'without an upgrader, the keys as they are' );
	}
}

/**
 * Stands in for WordPress's upgraders: calls the test's callable with the
 * kind, the skin and the argument, and records the call.
 */
final class FakeUpgrader {

	/**
	 * The kind.
	 *
	 * @var string
	 */
	private string $kind;

	/**
	 * The skin.
	 *
	 * @var UpgraderSkin
	 */
	private UpgraderSkin $skin;

	/**
	 * What to do.
	 *
	 * @var callable
	 */
	private $upgrade;

	/**
	 * The calls.
	 *
	 * @var \ArrayObject<int, array{0: string, 1: mixed}>
	 */
	private \ArrayObject $calls;

	/**
	 * The test, which keeps the maintenance file.
	 *
	 * @var UpdatesTest
	 */
	private UpdatesTest $test;

	/**
	 * Whether WordPress's upgrader leaves maintenance mode to the caller, as
	 * in a bulk update.
	 *
	 * @var bool
	 */
	public bool $bulk = false;

	/**
	 * Constructor.
	 *
	 * @param string       $kind    The kind.
	 * @param UpgraderSkin $skin    The skin.
	 * @param callable     $upgrade What to do.
	 * @param \ArrayObject $calls   The calls.
	 * @param UpdatesTest  $test    The test.
	 *
	 * @phpstan-param \ArrayObject<int, array{0: string, 1: mixed}> $calls
	 */
	public function __construct( string $kind, UpgraderSkin $skin, callable $upgrade, \ArrayObject $calls, UpdatesTest $test ) {
		$this->kind    = $kind;
		$this->skin    = $skin;
		$this->upgrade = $upgrade;
		$this->calls   = $calls;
		$this->test    = $test;
		// The upgrader's strings, as WordPress's skins read them.
		$upgrader          = new \WP_Upgrader();
		$upgrader->strings = [
			'downloading_package' => 'Downloading update from %s&#8230;',
			'unpack_package'      => 'Unpacking the update&#8230;',
			'maintenance_start'   => 'Enabling Maintenance mode&#8230;',
			'maintenance_end'     => 'Disabling Maintenance mode&#8230;',
			'process_success'     => 'Plugin updated successfully.',
		];
		$skin->upgrader    = $upgrader;
	}

	/**
	 * Upgrade one item.
	 *
	 * @param mixed $item The plugin file, theme stylesheet or core offer.
	 *
	 * @return mixed
	 */
	public function upgrade( $item ) {
		$this->calls[] = [ $this->kind, $item ];
		$result        = call_user_func( $this->upgrade, $this->kind, $this->skin, $item );
		if ( $result instanceof \WP_Error ) {
			$this->skin->set_result( $result );
		}
		return $result;
	}

	/**
	 * WordPress's maintenance switch, which tells the skin outside of
	 * WP-Cron, as WordPress's does.
	 *
	 * @param bool $enable Whether to turn it on.
	 *
	 * @return void
	 */
	public function maintenance_mode( bool $enable ): void {
		if ( $enable || $this->test->in_maintenance() ) {
			$this->skin->feedback( $enable ? 'maintenance_start' : 'maintenance_end' );
		}
		$this->test->maintenance_mode( $enable );
	}

	/**
	 * Upgrade the language packs.
	 *
	 * @param array $updates The packs.
	 *
	 * @return mixed
	 */
	public function bulk_upgrade( array $updates ) {
		$this->calls[] = [ $this->kind, $updates ];
		return call_user_func( $this->upgrade, $this->kind, $this->skin, $updates );
	}
}
