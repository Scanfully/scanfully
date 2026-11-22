<?php
/**
 * Manage backup unit tests: encrypted backups of plugins and themes on the
 * site, packed and encrypted for real (ZipArchive and libsodium) in a fixture
 * wp-content folder.
 *
 * @package Scanfully\Tests\Unit\Manage
 */

namespace Scanfully\Tests\Unit\Manage;

use Brain\Monkey\Functions;
use Scanfully\Manage\Backups;
use Scanfully\Manage\Heartbeat;
use Scanfully\Manage\JobFailed;
use Scanfully\Manage\JobRun;
use Scanfully\Manage\RunLock;
use Scanfully\Options\Controller as OptionsController;

/**
 * @covers \Scanfully\Manage\Backups
 * @requires extension sodium
 * @requires extension zip
 */
final class BackupsTest extends SiteTestCase {

	/**
	 * What the fixture plugin's main file holds: a line no ciphertext may show.
	 */
	private const SOURCE = "<?php\n/**\n * Plugin Name: Acme Pro\n * Version: %s\n */\nfunction acme_pro_custom_edit_marker() { return 'edited by hand'; }\n";

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpdb'] = new FakeWpdb();
		$this->write_acme( '1.0.0' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * Put the fixture premium plugin on disk: its main file, a file in a
	 * subfolder and an empty folder.
	 *
	 * @param string $version The version.
	 */
	private function write_acme( string $version ): void {
		$this->write_plugin( 'acme-pro', $version );
		file_put_contents( WP_PLUGIN_DIR . '/acme-pro/acme-pro.php', sprintf( self::SOURCE, $version ) );
		if ( ! is_dir( WP_PLUGIN_DIR . '/acme-pro/includes' ) ) {
			mkdir( WP_PLUGIN_DIR . '/acme-pro/includes' );
			mkdir( WP_PLUGIN_DIR . '/acme-pro/languages' );
		}
		file_put_contents( WP_PLUGIN_DIR . '/acme-pro/includes/helpers.php', "<?php\n// Helpers of version $version.\n" );
	}

	/**
	 * The version of the fixture plugin on disk.
	 *
	 * @return callable
	 */
	private function on_disk(): callable {
		return static function (): string {
			$file = WP_PLUGIN_DIR . '/acme-pro/acme-pro.php';
			return is_file( $file ) && preg_match( '/Version: (\S+)/', (string) file_get_contents( $file ), $m ) ? $m[1] : '';
		};
	}

	/**
	 * Back the fixture plugin up.
	 *
	 * @param JobRun|null $run The run; the test's when null.
	 *
	 * @return array
	 */
	private function keep( ?JobRun $run = null ): array {
		$version = ( $this->on_disk() )();
		return Backups::keep( 'plugin', 'acme-pro', $version, WP_PLUGIN_DIR . '/acme-pro', $run ?? $this->run, $this->on_disk() );
	}

	/**
	 * Back the fixture plugin up in a job of its own that updates it to
	 * another version, and end that job.
	 *
	 * @param string $next The version the job puts in place.
	 *
	 * @return array
	 */
	private function update_to( string $next ): array {
		$run    = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		$result = $this->keep( $run );
		$this->write_acme( $next );
		$run->clean();
		return $result;
	}

	/**
	 * The folder of the backups.
	 *
	 * @return string
	 */
	private function folder(): string {
		return WP_CONTENT_DIR . '/' . Backups::DIR . '/' . $this->index()['folder'];
	}

	/**
	 * The index as stored.
	 *
	 * @return array
	 */
	private function index(): array {
		return $this->site_options[ Backups::INDEX_OPTION ] ?? [
			'folder'  => '',
			'backups' => [],
		];
	}

	/**
	 * The names in a folder, sorted.
	 *
	 * @param string $dir The folder.
	 *
	 * @return string[]
	 */
	private static function names( string $dir ): array {
		$names = array_values( array_diff( (array) scandir( $dir ), [ '.', '..' ] ) );
		sort( $names );
		return $names;
	}

	/**
	 * A run whose heartbeat calls a function after its first beat.
	 *
	 * @param callable $on_beat Called on every later beat.
	 *
	 * @return JobRun
	 */
	private function run_beating( callable $on_beat ): JobRun {
		$started = false;
		$beat    = new Heartbeat(
			static function () use ( &$started, $on_beat ): bool {
				if ( $started ) {
					$on_beat();
				}
				$started = true;
				return true;
			},
			0
		);
		$beat->start();
		$run = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		$run->set_heartbeat( $beat );
		return $run;
	}

	/**
	 * Decrypt the fixture plugin's backup and give the ZIP's entries and
	 * contents, by name.
	 *
	 * @param string $version The version.
	 * @param JobRun $run     The run.
	 *
	 * @return array{0: string, 1: array<string, string>}
	 */
	private function restored( string $version, JobRun $run ): array {
		$zip     = Backups::restore( 'plugin', 'acme-pro', $version, $run );
		$archive = new \ZipArchive();
		$this->assertTrue( $archive->open( $zip ) );
		$entries = [];
		for ( $i = 0; $i < $archive->count(); $i++ ) {
			$name             = (string) $archive->getNameIndex( $i );
			$entries[ $name ] = (string) $archive->getFromIndex( $i );
		}
		$archive->close();
		ksort( $entries );
		return [ $zip, $entries ];
	}

	public function test_a_plugin_is_packed_and_encrypted_before_a_job_replaces_it(): void {
		$result = $this->keep();

		$this->assertTrue( $result['kept'] );
		$this->assertSame( '1.0.0', $result['version'], 'the result names the version backed up' );
		$this->assertGreaterThan( 0, $result['size'] );
		$this->assertSame( gmdate( 'c', $this->index()['backups'][0]['until'] ), $result['until'] );

		$expected = [ '.htaccess', 'index.php', $this->index()['folder'], 'web.config' ];
		sort( $expected );
		$this->assertSame( $expected, self::names( WP_CONTENT_DIR . '/' . Backups::DIR ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $this->index()['folder'] );
		$files = self::names( $this->folder() );
		$this->assertCount( 4, $files, 'the guard files and one backup: no plaintext ZIP, no loose file' );
		$bin = array_values( array_diff( $files, [ '.htaccess', 'index.php', 'web.config' ] ) )[0];
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}\.bin$/', $bin );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $this->folder() . '/.htaccess' ) );
		$this->assertStringContainsString( 'accessType="Deny"', (string) file_get_contents( $this->folder() . '/web.config' ) );

		$bytes = (string) file_get_contents( $this->folder() . '/' . $bin );
		$this->assertStringStartsNotWith( 'PK', $bytes, 'not a ZIP' );
		$this->assertStringStartsWith( 'SFBK', $bytes );
		$this->assertStringNotContainsString( 'acme_pro_custom_edit_marker', $bytes, 'none of the plugin\'s source' );
		$this->assertStringNotContainsString( '<?php', $bytes );
		$this->assertStringNotContainsString( 'acme-pro', $bytes );

		$entry = $this->index()['backups'][0];
		$this->assertSame( [ 'kind', 'slug', 'version', 'size', 'created', 'until', 'sha256', 'file' ], array_keys( $entry ) );
		$this->assertSame( [ 'plugin', 'acme-pro', '1.0.0', $bin ], [ $entry['kind'], $entry['slug'], $entry['version'], $entry['file'] ] );
		$this->assertSame( filesize( $this->folder() . '/' . $bin ), $entry['size'] );
		$this->assertSame( Backups::KEEP, $entry['until'] - $entry['created'], 'kept 14 days' );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $entry['sha256'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $this->site_options[ Backups::KEY_OPTION ], 'a random key in a site option' );
		$this->assertStringContainsString( 'Scanfully kept an encrypted backup of version 1.0.0 of the plugin on the site until', implode( ' ', $this->run->log_lines() ) );
	}

	public function test_the_backup_decrypts_to_the_exact_folder_with_custom_edits(): void {
		$this->keep();
		$this->write_acme( '1.1.0' );

		[ $zip, $entries ] = $this->restored( '1.0.0', $this->run );

		$this->assertSame( $this->folder(), dirname( $zip ), 'decrypted next to the backup, never in a folder the web server serves' );
		$this->assertSame( [ 'acme-pro/', 'acme-pro/acme-pro.php', 'acme-pro/includes/', 'acme-pro/includes/helpers.php', 'acme-pro/languages/' ], array_keys( $entries ), 'one top folder, as WordPress packages are' );
		$this->assertSame( sprintf( self::SOURCE, '1.0.0' ), $entries['acme-pro/acme-pro.php'] );
		$this->assertSame( "<?php\n// Helpers of version 1.0.0.\n", $entries['acme-pro/includes/helpers.php'] );
		$this->assertStringContainsString( 'decrypted the backup of version 1.0.0 of the plugin', implode( ' ', $this->run->log_lines() ) );

		$this->run->clean();
		$this->assertFileDoesNotExist( $zip, 'the decrypted ZIP goes when the job ends' );
	}

	public function test_large_folders_are_encrypted_in_chunks(): void {
		Backups::$chunk = 1024;
		file_put_contents( WP_PLUGIN_DIR . '/acme-pro/assets.bin', random_bytes( 20000 ) );
		$this->keep();
		$entry = $this->index()['backups'][0];

		$chunks = (int) ceil( ( $entry['size'] - 9 - SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES ) / ( 1024 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES ) );
		$this->assertGreaterThan( 15, $chunks, 'many chunks, never the whole file at once' );

		[ , $entries ] = $this->restored( '1.0.0', $this->run );
		$this->assertSame( (string) file_get_contents( WP_PLUGIN_DIR . '/acme-pro/assets.bin' ), $entries['acme-pro/assets.bin'] );
	}

	public function test_symbolic_links_stay_out_of_the_backup(): void {
		symlink( WP_PLUGIN_DIR . '/acme-pro/includes/helpers.php', WP_PLUGIN_DIR . '/acme-pro/linked.php' );

		$this->keep();
		[ , $entries ] = $this->restored( '1.0.0', $this->run );

		$this->assertArrayNotHasKey( 'acme-pro/linked.php', $entries );
	}

	public function test_a_wordpress_org_plugin_is_backed_up_too_without_asking_wordpress_org(): void {
		$this->wporg = function () {
			$this->fail( 'wordpress.org is not asked whether to keep a backup' );
		};

		$this->assertTrue( $this->keep()['kept'] );
	}

	/**
	 * @dataProvider provide_missing_extensions
	 *
	 * @param string $missing The extension PHP lacks.
	 * @param string $reason  The reason in the result.
	 * @param string $line    The log line's end.
	 */
	public function test_without_native_sodium_or_zip_archive_nothing_is_kept_and_the_job_goes_on( string $missing, string $reason, string $line ): void {
		Backups::$extensions = static fn( string $name ): bool => $name !== $missing;

		$result = $this->keep();

		$this->assertSame(
			[
				'kept'    => false,
				'version' => '1.0.0',
				'reason'  => $reason,
			],
			$result
		);
		$this->assertContains( 'Scanfully kept no backup of version 1.0.0 of the plugin: ' . $line . '.', $this->run->log_lines() );
		$this->assertDirectoryDoesNotExist( WP_CONTENT_DIR . '/' . Backups::DIR );
		$this->assertArrayNotHasKey( Backups::KEY_OPTION, $this->site_options );
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public function provide_missing_extensions(): array {
		return [
			'sodium'     => [ 'sodium', 'no_sodium', 'the site\'s PHP has no sodium extension to encrypt it with' ],
			'ZipArchive' => [ 'zip', 'no_zip', 'the site\'s PHP has no ZipArchive to pack it with' ],
		];
	}

	public function test_a_folder_over_150_mb_is_not_kept(): void {
		// A sparse file: 151 MB on paper, nothing on the disk.
		$handle = fopen( WP_PLUGIN_DIR . '/acme-pro/huge.bin', 'w' );
		ftruncate( $handle, Backups::MAX_ITEM + 1 );
		fclose( $handle );

		$result = $this->keep();

		$this->assertSame( 'too_large', $result['reason'] );
		$this->assertContains( 'Scanfully kept no backup of version 1.0.0 of the plugin: its folder holds more than 150 MB.', $this->run->log_lines() );
		$this->assertDirectoryDoesNotExist( WP_CONTENT_DIR . '/' . Backups::DIR );
	}

	public function test_less_than_1_gb_free_keeps_nothing(): void {
		Backups::$free_space = static fn(): float => 900.0 * 1024 * 1024;

		$this->assertSame( 'low_disk', $this->keep()['reason'] );
		$this->assertContains( 'Scanfully kept no backup of version 1.0.0 of the plugin: the disk has less than 1 GB free.', $this->run->log_lines() );
	}

	public function test_a_folder_that_cannot_be_written_keeps_nothing(): void {
		Functions\when( 'wp_is_writable' )->justReturn( false );

		$this->assertSame( 'not_writable', $this->keep()['reason'] );
		$this->assertDirectoryDoesNotExist( WP_CONTENT_DIR . '/' . Backups::DIR );
	}

	public function test_a_single_file_plugin_or_a_linked_folder_is_not_backed_up(): void {
		$single = Backups::keep( 'plugin', '.', '1.0', WP_PLUGIN_DIR . '/.', $this->run, $this->on_disk() );
		symlink( WP_PLUGIN_DIR . '/acme-pro', WP_PLUGIN_DIR . '/acme-linked' );
		try {
			$linked = Backups::keep( 'plugin', 'acme-linked', '1.0', WP_PLUGIN_DIR . '/acme-linked', $this->run, $this->on_disk() );
		} finally {
			unlink( WP_PLUGIN_DIR . '/acme-linked' );
		}

		$this->assertSame( 'not_supported', $single['reason'] );
		$this->assertSame( 'not_supported', $linked['reason'] );
	}

	public function test_a_failure_while_encrypting_leaves_no_plaintext_zip_and_no_backup_file(): void {
		$folder = '';
		$run    = $this->run_beating(
			function () use ( &$folder ): void {
				$folder = $this->folder();
				// Both files are there: the plaintext ZIP is being encrypted.
				if ( [] !== glob( $folder . '/*.part' ) && [] !== glob( $folder . '/*.bin' ) ) {
					throw new \RuntimeException( 'the connection to Scanfully dropped' );
				}
			}
		);

		$result = $this->keep( $run );

		$this->assertSame( 'failed', $result['reason'] );
		$this->assertStringContainsString( 'packing or encrypting it failed: the connection to Scanfully dropped', implode( ' ', $run->log_lines() ) );
		$this->assertSame( [ '.htaccess', 'index.php', 'web.config' ], self::names( $folder ), 'no plaintext ZIP and no unfinished backup' );
		$this->assertSame( [], $this->index()['backups'] );
	}

	public function test_a_php_fatal_while_packing_still_removes_the_plaintext_zip(): void {
		$run = $this->run_beating(
			function () use ( &$run ): void {
				if ( [] !== glob( $this->folder() . '/*.part' ) ) {
					// PHP stops here: only the run's clean-up on the way out runs.
					$run->clean();
					throw new \RuntimeException( 'stopped' );
				}
			}
		);
		file_put_contents( WP_PLUGIN_DIR . '/acme-pro/second.php', '<?php' );
		Backups::$chunk = 1024;

		$this->keep( $run );

		$this->assertSame( [ '.htaccess', 'index.php', 'web.config' ], self::names( $this->folder() ) );
	}

	public function test_the_oldest_backups_of_other_software_go_when_the_total_would_pass_500_mb(): void {
		$this->update_to( '1.1.0' );
		$own = $this->index()['backups'][0];
		$this->seed(
			[
				[ 'old-plugin', 300 * 1024 * 1024, time() - 300 ],
				[ 'newer-plugin', Backups::MAX_TOTAL - 300 * 1024 * 1024 - 10, time() - 100 ],
			]
		);

		$result = $this->keep();

		$this->assertTrue( $result['kept'] );
		$slugs = array_map( static fn( array $e ): string => $e['slug'] . ' ' . $e['version'], $this->index()['backups'] );
		$this->assertSame( [ 'newer-plugin 1.0', 'acme-pro 1.0.0', 'acme-pro 1.1.0' ], $slugs, 'the oldest other backup went; this plugin\'s own settle when the job ends' );
		$this->assertContains( 'Scanfully removed the oldest backup on the site, of version 1.0 of the plugin "old-plugin", to keep the backups within 500 MB.', $this->run->log_lines() );
		$this->assertFileExists( $this->folder() . '/' . $own['file'] );
		$this->assertCount( 3 + 3, self::names( $this->folder() ), 'the old backup\'s file went too' );
	}

	public function test_a_new_backup_that_does_not_fit_beside_one_a_rollback_reads_is_skipped(): void {
		// A rollback reads the backup of another plugin.
		$this->write_plugin( 'other-plugin', '2.0' );
		Backups::keep( 'plugin', 'other-plugin', '2.0', WP_PLUGIN_DIR . '/other-plugin', $this->run, static fn(): string => '3.0' );
		$this->run->clean();
		$index                          = $this->index();
		$index['backups'][0]['size']    = Backups::MAX_TOTAL - 10;
		$this->site_options[ Backups::INDEX_OPTION ] = $index;
		$run = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		Backups::restore( 'plugin', 'other-plugin', '2.0', $run );

		$result = $this->keep( $run );

		$this->assertSame( 'cap', $result['reason'] );
		$this->assertContains( 'Scanfully kept no backup of version 1.0.0 of the plugin: it does not fit in the 500 MB the backups on the site may take.', $run->log_lines() );
		$this->assertSame( [ 'other-plugin' ], array_column( $this->index()['backups'], 'slug' ), 'the backup the rollback reads stays' );
		$this->assertCount( 3 + 2, self::names( $this->folder() ), 'its file and the decrypted ZIP; the new backup\'s file went' );
	}

	public function test_a_backup_with_a_wrong_key_fails_as_package(): void {
		$this->keep();
		$this->site_options[ Backups::KEY_OPTION ] = bin2hex( random_bytes( 32 ) );

		$e = $this->failure( fn() => Backups::restore( 'plugin', 'acme-pro', '1.0.0', $this->run ) );

		$this->assertSame( 'package', $e->error_class() );
		$this->assertStringContainsString( 'could not be decrypted (it does not decrypt with the site\'s key)', $e->getMessage() );
		$this->assertCount( 4, self::names( $this->folder() ), 'no decrypted ZIP left' );
	}

	/**
	 * @dataProvider provide_changed_files
	 *
	 * @param string $change How the file changed.
	 */
	public function test_a_changed_backup_file_fails_as_package( string $change ): void {
		Backups::$chunk = 1024;
		file_put_contents( WP_PLUGIN_DIR . '/acme-pro/assets.bin', random_bytes( 5000 ) );
		$this->keep();
		$file  = $this->folder() . '/' . $this->index()['backups'][0]['file'];
		$bytes = (string) file_get_contents( $file );
		switch ( $change ) {
			case 'flipped':
				$bytes[ (int) ( strlen( $bytes ) / 2 ) ] = chr( ord( $bytes[ (int) ( strlen( $bytes ) / 2 ) ] ) ^ 1 );
				break;
			case 'cut short':
				$bytes = substr( $bytes, 0, 9 + 24 + 2 * ( 1024 + 17 ) );
				break;
			case 'longer':
				$bytes .= 'more';
				break;
			case 'not a backup':
				$bytes = 'PK' . substr( $bytes, 2 );
				break;
		}
		file_put_contents( $file, $bytes );

		$e = $this->failure( fn() => Backups::restore( 'plugin', 'acme-pro', '1.0.0', $this->run ) );

		$this->assertSame( 'package', $e->error_class(), $change );
		$this->assertCount( 4, self::names( $this->folder() ), 'no decrypted ZIP left' );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function provide_changed_files(): array {
		return [
			'a byte flipped' => [ 'flipped' ],
			'cut short'      => [ 'cut short' ],
			'bytes added'    => [ 'longer' ],
			'not a backup'   => [ 'not a backup' ],
		];
	}

	public function test_a_backup_that_does_not_match_its_checksum_fails_as_package(): void {
		$this->keep();
		$index                             = $this->index();
		$index['backups'][0]['sha256']     = str_repeat( 'a', 64 );
		$this->site_options[ Backups::INDEX_OPTION ] = $index;

		$e = $this->failure( fn() => Backups::restore( 'plugin', 'acme-pro', '1.0.0', $this->run ) );

		$this->assertSame( 'package', $e->error_class() );
		$this->assertStringContainsString( 'does not match the SHA-256', $e->getMessage() );
		$this->assertCount( 4, self::names( $this->folder() ) );
	}

	public function test_a_missing_expired_or_deleted_backup_is_not_available(): void {
		$none = $this->failure( fn() => Backups::restore( 'plugin', 'acme-pro', '1.0.0', $this->run ) );

		$this->keep();
		$other = $this->failure( fn() => Backups::restore( 'plugin', 'acme-pro', '0.9.0', $this->run ) );

		$index                         = $this->index();
		$index['backups'][0]['until']  = time() - 1;
		$this->site_options[ Backups::INDEX_OPTION ] = $index;
		$expired = $this->failure( fn() => Backups::restore( 'plugin', 'acme-pro', '1.0.0', $this->run ) );

		$index['backups'][0]['until'] = time() + 60;
		$this->site_options[ Backups::INDEX_OPTION ] = $index;
		unlink( $this->folder() . '/' . $index['backups'][0]['file'] );
		$gone = $this->failure( fn() => Backups::restore( 'plugin', 'acme-pro', '1.0.0', $this->run ) );

		foreach ( [ $none, $other, $expired, $gone ] as $e ) {
			$this->assertSame( 'not_available', $e->error_class() );
		}
		$this->assertStringContainsString( 'expired on', $expired->getMessage() );
		$this->assertStringContainsString( 'is gone from the site', $gone->getMessage() );
	}

	public function test_without_native_sodium_a_backup_cannot_be_decrypted(): void {
		$this->keep();
		Backups::$extensions = static fn( string $name ): bool => 'sodium' !== $name;

		$this->assertSame( 'not_supported', $this->failure( fn() => Backups::restore( 'plugin', 'acme-pro', '1.0.0', $this->run ) )->error_class() );
	}

	public function test_after_a_successful_update_the_new_backup_replaces_the_one_before(): void {
		$this->keep();
		$this->write_acme( '1.1.0' );
		$this->run->clean();

		$run = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		$this->keep( $run );
		$this->write_acme( '1.2.0' );
		$run->clean();

		$this->assertSame( [ '1.1.0' ], array_column( $this->index()['backups'], 'version' ) );
		$this->assertContains( 'Scanfully removed the backup of version 1.0.0 of the plugin: the backup of version 1.1.0 replaced it.', $run->log_lines() );
		$this->assertCount( 4, self::names( $this->folder() ), 'one backup file' );
	}

	public function test_after_a_failed_update_the_backup_before_it_stays(): void {
		$this->keep();
		$this->write_acme( '1.1.0' );
		$this->run->clean();

		$run = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		$this->assertTrue( $this->keep( $run )['kept'] );
		// The update failed: 1.1.0 is still in place.
		$run->clean();

		$this->assertSame( [ '1.0.0' ], array_column( $this->index()['backups'], 'version' ) );
		$this->assertContains( 'Scanfully removed the backup of version 1.1.0 of the plugin: that version is in place.', $run->log_lines() );
	}

	/**
	 * Run what a rollback of the fixture plugin does with backups before it
	 * replaces the plugin: no backup of the version on disk.
	 *
	 * @param JobRun $run The run.
	 *
	 * @return array The result's backup field.
	 */
	private function rollback_skips( JobRun $run ): array {
		return Backups::skip_rollback( 'plugin', 'acme-pro', ( $this->on_disk() )(), $run, $this->on_disk() );
	}

	public function test_a_rollback_keeps_no_backup_of_the_newer_version_it_replaces(): void {
		$this->assertSame(
			[
				'kept'    => false,
				'version' => '1.0.0',
				'reason'  => 'rollback',
			],
			$this->rollback_skips( $this->run )
		);
		$this->assertContains( 'Scanfully kept no backup of version 1.0.0 of the plugin: a rollback keeps no backup of the newer version it replaces, as rollbacks only go to older versions.', $this->run->log_lines() );
		$this->assertDirectoryDoesNotExist( WP_CONTENT_DIR . '/' . Backups::DIR );
	}

	public function test_a_rollback_never_loses_the_backup_it_reads_before_it_succeeded(): void {
		$this->keep();
		$this->write_acme( '1.1.0' );
		$this->run->clean();

		// The rollback reads the backup of 1.0.0, and fails: 1.1.0 is in
		// place, and the backup stays for another try.
		$failed = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		Backups::restore( 'plugin', 'acme-pro', '1.0.0', $failed );
		$this->rollback_skips( $failed );
		$failed->clean();
		$this->assertSame( [ '1.0.0' ], array_column( $this->index()['backups'], 'version' ) );

		// Files that say 1.0.0 are not enough: the rollback did not succeed.
		$partly = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		Backups::restore( 'plugin', 'acme-pro', '1.0.0', $partly );
		$this->rollback_skips( $partly );
		$this->write_acme( '1.0.0' );
		$partly->clean();
		$this->assertSame( [ '1.0.0' ], array_column( $this->index()['backups'], 'version' ), 'it stays' );
		$this->write_acme( '1.1.0' );

		$done = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		Backups::restore( 'plugin', 'acme-pro', '1.0.0', $done );
		$this->rollback_skips( $done );
		$this->write_acme( '1.0.0' );
		Backups::rolled_back( 'plugin', 'acme-pro' );
		$done->clean();

		$this->assertSame( [], $this->index()['backups'], 'the copy rolled back to is in place' );
		$this->assertContains( 'Scanfully removed the backup of version 1.0.0 of the plugin: that version is in place.', $done->log_lines() );
		$this->assertCount( 3, self::names( $this->folder() ), 'the guard files only, no decrypted ZIP' );
	}

	public function test_nothing_goes_while_the_plugin_is_not_on_disk(): void {
		$this->keep();
		$this->write_acme( '1.1.0' );
		$this->run->clean();

		// PHP stopped while WordPress had moved the folder away.
		$run = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		Backups::restore( 'plugin', 'acme-pro', '1.0.0', $run );
		$this->rollback_skips( $run );
		$this->remove( WP_PLUGIN_DIR . '/acme-pro' );
		Backups::rolled_back( 'plugin', 'acme-pro' );
		$run->clean();

		$this->assertSame( [ '1.0.0' ], array_column( $this->index()['backups'], 'version' ) );
	}

	public function test_expired_backups_go_before_a_new_one_unless_a_rollback_reads_them(): void {
		$this->write_plugin( 'other-plugin', '2.0' );
		Backups::keep( 'plugin', 'other-plugin', '2.0', WP_PLUGIN_DIR . '/other-plugin', $this->run, static fn(): string => '3.0' );
		$this->run->clean();
		// A rollback reads it, and it expires meanwhile.
		$reading = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		Backups::restore( 'plugin', 'other-plugin', '2.0', $reading );
		$index                        = $this->index();
		$index['backups'][0]['until'] = time() - 1;
		$this->site_options[ Backups::INDEX_OPTION ] = $index;

		$this->keep( $reading );
		$this->assertSame( [ 'other-plugin', 'acme-pro' ], array_column( $this->index()['backups'], 'slug' ), 'the backup a rollback reads stays' );
		$reading->clean();

		$this->write_acme( '1.1.0' );
		$this->keep();

		$this->assertSame( [ 'acme-pro 1.1.0' ], array_map( static fn( array $e ): string => $e['slug'] . ' ' . $e['version'], $this->index()['backups'] ), 'the expired backup went' );
		$this->assertFileDoesNotExist( $this->folder() . '/' . $index['backups'][0]['file'] );
	}

	public function test_files_a_cut_off_job_left_go_with_the_next_backup(): void {
		$this->update_to( '1.1.0' );
		touch( $this->folder() . '/' . str_repeat( 'b', 32 ) . '.part' );
		touch( $this->folder() . '/' . str_repeat( 'c', 64 ) . '.bin' );
		mkdir( WP_CONTENT_DIR . '/' . Backups::DIR . '/' . str_repeat( 'd', 32 ) );

		$this->keep();

		$this->assertCount( 5, self::names( $this->folder() ), 'the guard files and the two backups only' );
		$this->assertDirectoryDoesNotExist( WP_CONTENT_DIR . '/' . Backups::DIR . '/' . str_repeat( 'd', 32 ) );
	}

	public function test_the_daily_clean_up_removes_expired_backups_and_old_leftovers(): void {
		$this->update_to( '1.1.0' );
		$this->write_plugin( 'other-plugin', '2.0' );
		$run = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		Backups::keep( 'plugin', 'other-plugin', '2.0', WP_PLUGIN_DIR . '/other-plugin', $run, static fn(): string => '3.0' );
		$run->clean();
		$index                        = $this->index();
		$index['backups'][0]['until'] = time() - 1;
		$this->site_options[ Backups::INDEX_OPTION ] = $index;
		$old   = $this->folder() . '/' . str_repeat( 'e', 32 ) . '.part';
		$fresh = $this->folder() . '/' . str_repeat( 'f', 32 ) . '.part';
		touch( $old, time() - 2 * HOUR_IN_SECONDS );
		touch( $fresh );
		Functions\when( 'is_multisite' )->justReturn( false );

		Backups::cleanup();

		$this->assertSame( [ 'other-plugin' ], array_column( $this->index()['backups'], 'slug' ) );
		$this->assertFileDoesNotExist( $this->folder() . '/' . $index['backups'][0]['file'] );
		$this->assertFileDoesNotExist( $old );
		$this->assertFileExists( $fresh, 'it may belong to a job that runs now' );
		$this->assertFileExists( $this->folder() . '/' . $index['backups'][1]['file'] );
		$this->assertFileExists( $this->folder() . '/.htaccess' );
	}

	public function test_the_daily_clean_up_waits_while_a_job_runs_and_runs_on_a_network_s_main_site_only(): void {
		$this->update_to( '1.1.0' );
		$index                        = $this->index();
		$index['backups'][0]['until'] = time() - 1;
		$this->site_options[ Backups::INDEX_OPTION ] = $index;
		Functions\when( 'is_multisite' )->justReturn( false );

		RunLock::take( 'c3c3c3c3-3333-4333-8333-333333333333', time() + 600, time() );
		Backups::cleanup();
		$this->assertCount( 1, $this->index()['backups'], 'a job runs' );
		RunLock::release( 'c3c3c3c3-3333-4333-8333-333333333333' );

		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_main_site' )->justReturn( false );
		Backups::cleanup();
		$this->assertCount( 1, $this->index()['backups'], 'another site of the network' );

		Functions\when( 'is_main_site' )->justReturn( true );
		Backups::cleanup();
		$this->assertSame( [], $this->index()['backups'] );
	}

	public function test_deactivating_removes_the_folder_the_index_and_the_key(): void {
		$this->keep();

		Backups::deactivated( false );

		$this->assertDirectoryDoesNotExist( WP_CONTENT_DIR . '/' . Backups::DIR );
		$this->assertArrayNotHasKey( Backups::INDEX_OPTION, $this->site_options );
		$this->assertArrayNotHasKey( Backups::KEY_OPTION, $this->site_options );
	}

	public function test_on_a_network_only_deactivating_for_the_whole_network_removes_them(): void {
		$this->keep();
		Functions\when( 'is_multisite' )->justReturn( true );

		Backups::deactivated( false );
		$this->assertDirectoryExists( WP_CONTENT_DIR . '/' . Backups::DIR, 'one site of the network' );
		$this->assertArrayHasKey( Backups::KEY_OPTION, $this->site_options );

		Backups::deactivated( true );
		$this->assertDirectoryDoesNotExist( WP_CONTENT_DIR . '/' . Backups::DIR );
		$this->assertArrayNotHasKey( Backups::KEY_OPTION, $this->site_options );
	}

	public function test_disconnecting_removes_them_unless_it_is_a_site_of_a_network_connected_on_its_own(): void {
		$this->keep();
		Backups::disconnected();
		$this->assertDirectoryDoesNotExist( WP_CONTENT_DIR . '/' . Backups::DIR, 'a single site' );
		$this->assertArrayNotHasKey( Backups::KEY_OPTION, $this->site_options );

		$this->keep();
		Functions\when( 'is_multisite' )->justReturn( true );
		Backups::disconnected();
		$this->assertArrayHasKey( Backups::KEY_OPTION, $this->site_options, 'a site connected on its own runs no jobs and keeps none' );

		OptionsController::with_scope( true, [ Backups::class, 'disconnected' ] );
		$this->assertDirectoryDoesNotExist( WP_CONTENT_DIR . '/' . Backups::DIR, 'the network\'s connection' );
		$this->assertArrayNotHasKey( Backups::INDEX_OPTION, $this->site_options );
	}

	public function test_disconnecting_is_hooked(): void {
		\Brain\Monkey\Actions\expectAdded( 'scanfully_options_cleared' )->zeroOrMoreTimes();
		\Brain\Monkey\Actions\expectAdded( 'rest_api_init' )->zeroOrMoreTimes();

		\Scanfully\Manage\Controller::setup();

		$this->assertNotFalse( has_action( 'scanfully_options_cleared', [ Backups::class, 'disconnected' ] ) );
	}

	public function test_the_site_data_lists_the_backups_without_key_file_or_content(): void {
		$this->update_to( '1.1.0' );
		$this->write_plugin( 'gone-plugin', '1.0' );
		$run = new JobRun( self::JOB, null, $this->tmp . '/.maintenance' );
		Backups::keep( 'plugin', 'gone-plugin', '1.0', WP_PLUGIN_DIR . '/gone-plugin', $run, static fn(): string => '2.0' );
		$run->clean();
		unlink( $this->folder() . '/' . $this->index()['backups'][1]['file'] );

		$report = Backups::report();

		$entry = $this->index()['backups'][0];
		$this->assertSame(
			[
				[
					'kind'    => 'plugin',
					'slug'    => 'acme-pro',
					'version' => '1.0.0',
					'size'    => $entry['size'],
					'created' => gmdate( 'c', $entry['created'] ),
					'until'   => gmdate( 'c', $entry['until'] ),
				],
			],
			$report,
			'a backup whose file is gone is not listed'
		);
		$json = (string) json_encode( $report );
		$this->assertStringNotContainsString( $this->site_options[ Backups::KEY_OPTION ], $json );
		$this->assertStringNotContainsString( $entry['file'], $json );
		$this->assertStringNotContainsString( $entry['sha256'], $json );
		$this->assertStringNotContainsString( $this->index()['folder'], $json );

		$index                        = $this->index();
		$index['backups'][0]['until'] = time() - 1;
		$this->site_options[ Backups::INDEX_OPTION ] = $index;
		$this->assertSame( [], Backups::report(), 'an expired backup is not listed' );
	}

	public function test_a_site_of_a_network_connected_on_its_own_lists_none(): void {
		$this->keep();
		Functions\when( 'is_multisite' )->justReturn( true );

		$this->assertSame( [], Backups::report() );
		$this->assertCount( 1, OptionsController::with_scope( true, [ Backups::class, 'report' ] ), 'the network\'s connection does' );
	}

	public function test_the_capability_says_whether_backups_can_be_kept_and_why_not(): void {
		$this->assertSame(
			[
				'available' => true,
				'reason'    => null,
			],
			Backups::capability()
		);

		Backups::$extensions = static fn( string $name ): bool => 'sodium' !== $name;
		$this->assertSame( 'no_sodium', Backups::capability()['reason'] );
		Backups::$extensions = static fn( string $name ): bool => 'zip' !== $name;
		$this->assertSame( 'no_zip', Backups::capability()['reason'] );
		Backups::$extensions = null;
		Functions\when( 'wp_is_writable' )->justReturn( false );
		$this->assertSame(
			[
				'available' => false,
				'reason'    => 'not_writable',
			],
			Backups::capability()
		);
		Functions\when( 'is_multisite' )->justReturn( true );
		$this->assertSame( 'monitoring_only', Backups::capability()['reason'] );
	}

	public function test_the_key_is_made_once_and_kept(): void {
		$this->keep();
		$key = $this->site_options[ Backups::KEY_OPTION ];
		$this->write_acme( '1.1.0' );
		$this->keep();

		$this->assertSame( $key, $this->site_options[ Backups::KEY_OPTION ] );
		$this->assertSame( [ Backups::KEY_OPTION ], $this->added, 'added, never overwritten' );
	}

	public function test_a_key_that_is_not_valid_keeps_nothing(): void {
		$this->site_options[ Backups::KEY_OPTION ] = 'not a key';

		$result = $this->keep();

		$this->assertSame( 'failed', $result['reason'] );
		$this->assertStringContainsString( 'the key of the backups on the site is not valid', implode( ' ', $this->run->log_lines() ) );
		$this->assertSame( 'not a key', $this->site_options[ Backups::KEY_OPTION ] );
	}

	/**
	 * Note backups of other plugins, with files of a few bytes.
	 *
	 * @param array<int, array{0: string, 1: int, 2: int}> $backups Slug, size and when made.
	 */
	private function seed( array $backups ): void {
		$index = $this->index();
		foreach ( $backups as [ $slug, $size, $created ] ) {
			$file = bin2hex( random_bytes( 32 ) ) . '.bin';
			file_put_contents( $this->folder() . '/' . $file, 'x' );
			array_unshift(
				$index['backups'],
				[
					'kind'    => 'plugin',
					'slug'    => $slug,
					'version' => '1.0',
					'size'    => $size,
					'created' => $created,
					'until'   => $created + Backups::KEEP,
					'sha256'  => str_repeat( '0', 64 ),
					'file'    => $file,
				]
			);
		}
		$this->site_options[ Backups::INDEX_OPTION ] = $index;
	}
}
