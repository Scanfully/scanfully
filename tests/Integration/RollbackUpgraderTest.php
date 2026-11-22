<?php
/**
 * Rollback upgrader integration tests: WordPress's real plugin upgrader puts
 * an older package of an installed plugin in place, reports it as an update,
 * refuses a package of another folder or version before anything moves, and
 * leaves nothing in wp-content/upgrade.
 *
 * Runs under a real WordPress runtime (wp-env, WordPress 6.3 or later) and
 * skips otherwise.
 *
 * @package Scanfully\Tests\Integration
 */

namespace Scanfully\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Scanfully\Manage\JobRun;
use Scanfully\Manage\PluginRollbackUpgrader;
use Scanfully\Manage\TempBackup;
use Scanfully\Manage\UpgraderSkin;

/**
 * The plugin rollback upgrader.
 */
final class RollbackUpgraderTest extends TestCase {

	private const SLUG = 'scanfully-rollback-fixture';

	private const FILE = self::SLUG . '/' . self::SLUG . '.php';

	/**
	 * The ZIP files the test made.
	 *
	 * @var string[]
	 */
	private array $zips = [];

	/**
	 * The update events fired: old version and version.
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private array $updated = [];

	protected function setUp(): void {
		parent::setUp();

		if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'add_action' ) || ! defined( 'WP_PLUGIN_DIR' ) ) {
			$this->markTestSkipped( 'WordPress runtime not available. Run this suite under wp-env.' );
		}
		if ( version_compare( (string) $GLOBALS['wp_version'], '6.3', '<' ) ) {
			$this->markTestSkipped( 'Rollbacks need WordPress 6.3 or later.' );
		}
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		WP_Filesystem();

		$this->write( '2.0.0' );
		add_action( 'scanfully_plugin_updated', [ $this, 'record_update' ] );
	}

	protected function tearDown(): void {
		remove_action( 'scanfully_plugin_updated', [ $this, 'record_update' ] );
		global $wp_filesystem;
		if ( is_object( $wp_filesystem ) ) {
			$wp_filesystem->delete( WP_PLUGIN_DIR . '/' . self::SLUG, true );
			TempBackup::remove( 'plugins', self::SLUG );
		}
		foreach ( $this->zips as $zip ) {
			if ( is_file( $zip ) ) {
				unlink( $zip );
			}
		}
		parent::tearDown();
	}

	/**
	 * Keep an update event.
	 *
	 * @param array<string, string> $data The event data.
	 */
	public function record_update( $data ): void {
		$this->updated[] = [ (string) ( $data['old_version'] ?? '' ), (string) ( $data['version'] ?? '' ) ];
	}

	/**
	 * Put the fixture plugin on disk at a version.
	 *
	 * @param string $version The version.
	 */
	private function write( string $version ): void {
		wp_mkdir_p( WP_PLUGIN_DIR . '/' . self::SLUG );
		file_put_contents( WP_PLUGIN_DIR . '/' . self::FILE, $this->source( $version ) );
		wp_clean_plugins_cache( false );
	}

	/**
	 * The fixture plugin's main file at a version.
	 *
	 * @param string $version The version.
	 *
	 * @return string
	 */
	private function source( string $version ): string {
		return "<?php\n/**\n * Plugin Name: Scanfully Rollback Fixture\n * Version: $version\n */\n";
	}

	/**
	 * A ZIP of the fixture plugin.
	 *
	 * @param string $folder  The folder in the ZIP.
	 * @param string $version The version.
	 *
	 * @return string The file.
	 */
	private function zip( string $folder, string $version ): string {
		$file = wp_tempnam( 'scanfully-rollback-fixture.zip' );
		$zip  = new \ZipArchive();
		$zip->open( $file, \ZipArchive::OVERWRITE );
		$zip->addFromString( $folder . '/' . self::SLUG . '.php', $this->source( $version ) );
		$zip->close();
		$this->zips[] = $file;
		return $file;
	}

	/**
	 * The version of the fixture plugin on disk.
	 *
	 * @return string
	 */
	private function version(): string {
		return (string) get_file_data( WP_PLUGIN_DIR . '/' . self::FILE, [ 'Version' => 'Version' ] )['Version'];
	}

	/**
	 * What wp-content/upgrade holds.
	 *
	 * @return string[]
	 */
	private function upgrade_folder(): array {
		$dir = WP_CONTENT_DIR . '/upgrade';
		return is_dir( $dir ) ? array_values( array_diff( (array) scandir( $dir ), [ '.', '..' ] ) ) : [];
	}

	private function upgrader(): PluginRollbackUpgrader {
		return new PluginRollbackUpgrader( new UpgraderSkin( new JobRun( 'b2b2b2b2-2222-4222-8222-222222222222' ) ) );
	}

	public function test_an_older_package_is_put_in_place_as_an_update(): void {
		$result = $this->upgrader()->rollback( self::FILE, $this->zip( self::SLUG, '1.0.0' ), [ 'version' => '1.0.0' ] );

		$this->assertTrue( $result );
		$this->assertSame( '1.0.0', $this->version() );
		$this->assertSame( [ [ '2.0.0', '1.0.0' ] ], $this->updated, 'the update event names the lower version' );
		$this->assertTrue( TempBackup::exists( 'plugins', self::SLUG ), 'WordPress keeps its copy until the request ends' );
		$this->assertNull( TempBackup::remove( 'plugins', self::SLUG ) );
		$this->assertFalse( TempBackup::exists( 'plugins', self::SLUG ) );
		$this->assertSame( [], $this->upgrade_folder(), 'nothing unpacked stays in wp-content/upgrade' );
	}

	public function test_a_package_of_another_folder_changes_nothing(): void {
		$result = $this->upgrader()->rollback( self::FILE, $this->zip( 'another-folder', '1.0.0' ), [ 'version' => '1.0.0' ] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'package_other_folder', $result->get_error_code() );
		$this->assertSame( '2.0.0', $this->version() );
		$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/another-folder' );
		$this->assertSame( [], $this->upgrade_folder(), 'the refused package is not left unpacked' );
		$this->assertSame( [], $this->updated );
	}

	public function test_a_package_of_another_version_changes_nothing(): void {
		$result = $this->upgrader()->rollback( self::FILE, $this->zip( self::SLUG, '1.5.0' ), [ 'version' => '1.0.0' ] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'package_other_version', $result->get_error_code() );
		$this->assertSame( '2.0.0', $this->version() );
		$this->assertSame( [], $this->upgrade_folder() );
	}

	public function test_wordpress_s_temporary_copy_goes_back_in_place(): void {
		$this->assertTrue( $this->upgrader()->rollback( self::FILE, $this->zip( self::SLUG, '1.0.0' ), [ 'version' => '1.0.0' ] ) );

		$this->assertNull( TempBackup::restore( 'plugins', self::SLUG, WP_PLUGIN_DIR ) );

		$this->assertSame( '2.0.0', $this->version() );
		$this->assertFalse( TempBackup::exists( 'plugins', self::SLUG ) );
	}
}
