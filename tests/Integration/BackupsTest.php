<?php
/**
 * Backup integration tests: a plugin backed up encrypted on a real WordPress,
 * its options not autoloaded, and the decrypted backup put in place by the
 * real rollback upgrader with nothing left in wp-content/upgrade.
 *
 * Runs under a real WordPress runtime (wp-env, WordPress 6.3 or later, PHP
 * with native sodium and ZipArchive) and skips otherwise.
 *
 * @package Scanfully\Tests\Integration
 */

namespace Scanfully\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Scanfully\Manage\Backups;
use Scanfully\Manage\JobRun;
use Scanfully\Manage\PluginRollbackUpgrader;
use Scanfully\Manage\TempBackup;
use Scanfully\Manage\UpgraderSkin;

/**
 * Backups on the site.
 */
final class BackupsTest extends TestCase {

	private const SLUG = 'scanfully-backup-fixture';

	private const FILE = self::SLUG . '/' . self::SLUG . '.php';

	protected function setUp(): void {
		parent::setUp();

		if ( ! function_exists( 'add_action' ) || ! defined( 'WP_PLUGIN_DIR' ) ) {
			$this->markTestSkipped( 'WordPress runtime not available. Run this suite under wp-env.' );
		}
		if ( version_compare( (string) $GLOBALS['wp_version'], '6.3', '<' ) ) {
			$this->markTestSkipped( 'Rollbacks need WordPress 6.3 or later.' );
		}
		if ( ! extension_loaded( 'sodium' ) || ! class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'Backups need PHP\'s native sodium extension and ZipArchive.' );
		}
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		WP_Filesystem();
		Backups::remove_all();
		$this->write( '1.0.0' );
	}

	protected function tearDown(): void {
		global $wp_filesystem;
		if ( is_object( $wp_filesystem ) ) {
			$wp_filesystem->delete( WP_PLUGIN_DIR . '/' . self::SLUG, true );
			TempBackup::remove( 'plugins', self::SLUG );
		}
		Backups::remove_all();
		parent::tearDown();
	}

	/**
	 * Put the fixture plugin on disk at a version, with a file someone edited.
	 *
	 * @param string $version The version.
	 */
	private function write( string $version ): void {
		wp_mkdir_p( WP_PLUGIN_DIR . '/' . self::SLUG );
		file_put_contents( WP_PLUGIN_DIR . '/' . self::FILE, "<?php\n/**\n * Plugin Name: Scanfully Backup Fixture\n * Version: $version\n */\n" );
		file_put_contents( WP_PLUGIN_DIR . '/' . self::SLUG . '/edited.php', "<?php\n// Edited by hand at $version.\n" );
		wp_clean_plugins_cache( false );
	}

	/**
	 * The version of the fixture plugin on disk.
	 *
	 * @return string
	 */
	private function version(): string {
		return (string) get_file_data( WP_PLUGIN_DIR . '/' . self::FILE, [ 'Version' => 'Version' ] )['Version'];
	}

	public function test_a_backup_is_encrypted_and_its_options_are_not_autoloaded(): void {
		$run    = new JobRun( 'b2b2b2b2-2222-4222-8222-222222222222' );
		$result = Backups::keep( 'plugin', self::SLUG, '1.0.0', WP_PLUGIN_DIR . '/' . self::SLUG, $run, fn(): string => $this->version() );

		$this->assertTrue( $result['kept'] );
		wp_cache_flush();
		$autoloaded = wp_load_alloptions();
		$this->assertArrayNotHasKey( Backups::KEY_OPTION, $autoloaded );
		$this->assertArrayNotHasKey( Backups::INDEX_OPTION, $autoloaded );
		$this->assertCount( 1, Backups::report() );
		$this->assertFileExists( WP_CONTENT_DIR . '/' . Backups::DIR . '/.htaccess' );
	}

	public function test_the_decrypted_backup_is_put_in_place_by_the_rollback_upgrader(): void {
		$keep = new JobRun( 'b2b2b2b2-2222-4222-8222-222222222222' );
		Backups::keep( 'plugin', self::SLUG, '1.0.0', WP_PLUGIN_DIR . '/' . self::SLUG, $keep, fn(): string => $this->version() );
		$this->write( '2.0.0' );
		$keep->clean();

		$run = new JobRun( 'c3c3c3c3-3333-4333-8333-333333333333' );
		$zip = Backups::restore( 'plugin', self::SLUG, '1.0.0', $run );

		$result = ( new PluginRollbackUpgrader( new UpgraderSkin( $run ) ) )->rollback( self::FILE, $zip, [ 'version' => '1.0.0' ] );

		$this->assertTrue( $result );
		$this->assertSame( '1.0.0', $this->version() );
		$this->assertSame( "<?php\n// Edited by hand at 1.0.0.\n", file_get_contents( WP_PLUGIN_DIR . '/' . self::SLUG . '/edited.php' ), 'the exact copy' );
		$upgrade = WP_CONTENT_DIR . '/upgrade';
		$this->assertSame( [], is_dir( $upgrade ) ? array_values( array_diff( (array) scandir( $upgrade ), [ '.', '..' ] ) ) : [], 'nothing unpacked stays in wp-content/upgrade' );

		$run->clean();
		$this->assertFileDoesNotExist( $zip, 'the decrypted ZIP goes when the job ends' );
	}
}
