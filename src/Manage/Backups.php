<?php
/**
 * The Manage backups class file.
 *
 * @package Scanfully
 */

namespace Scanfully\Manage;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A JobFailed message is never printed: it is posted to the API as JSON, cleaned by Failure::clean(), and HTML escaping would garble it.
// phpcs:disable WordPress.WP.AlternativeFunctions -- The backups are local files PHP writes and reads itself, in streams (ZipArchive and libsodium need local paths): WordPress's filesystem may be FTP or SSH, which cannot do this.

/**
 * Encrypted backups of plugins and themes on the site, so a Scanfully Manage
 * rollback can bring back the exact folder a Manage update replaced, custom
 * changes to its files included.
 *
 * Before an update job replaces a plugin or theme, the version on disk is
 * packed into a ZIP under a random name and encrypted at once, in
 * chunks, with libsodium's secretstream (XChaCha20-Poly1305, authenticated);
 * the plaintext ZIP is deleted as soon as the encrypted file is complete, and
 * on every way out of the job. Old code is never left on disk as files the web
 * server could run or hand out: the folder holds only ciphertext, under
 * wp-content/scanfully-backups/<32 random hex>/<64 random hex>.bin, next to an
 * index.php and deny-all .htaccess and web.config files as extra layers. The
 * key is random per site and lives in a site option that is not autoloaded,
 * never in a file; the index of the backups (kind, slug, version, size, when
 * made, until when kept, SHA-256 of the plaintext ZIP and the file name) is a
 * site option too.
 *
 * One backup per plugin or theme, kept 14 days and replaced by the next
 * Manage change. The backups take at most 500 MB in all: the oldest go first
 * when a new one would pass that, never one a running job reads. A folder
 * over 150 MB, less than 1 GB free on the disk, or a PHP without its native
 * sodium extension or ZipArchive keeps no backup: the job notes why in its
 * log and goes on, as a backup never fails a job. The Scanfully plugin
 * itself, WordPress core and translations are never backed up, and a
 * rollback keeps no backup of the newer version it replaces: rollbacks only
 * go to older versions, so no job could put it back.
 *
 * A rollback from a backup decrypts it to a temporary ZIP next to it (never
 * in wp-content/upgrade, which WordPress empties before it unpacks a
 * package), checks the SHA-256 the index holds, and hands the ZIP to
 * WordPress's upgrader. When a job ends, of the backups of the plugin or
 * theme it changed the one of the version in place goes (it is live on disk)
 * and of the rest only the newest stays; a backup a rollback read stays
 * unless that rollback succeeded.
 *
 * Deactivating the plugin, disconnecting it from Scanfully and deleting it
 * remove the folder, the index and the key: backups are only of use through
 * Scanfully Manage.
 */
final class Backups {

	/**
	 * The site option of the key, as hex.
	 */
	public const KEY_OPTION = 'scanfully_manage_backup_key';

	/**
	 * The site option of the index: the folder's random name and the backups.
	 */
	public const INDEX_OPTION = 'scanfully_manage_backups';

	/**
	 * The folder in wp-content that holds the backups.
	 */
	public const DIR = 'scanfully-backups';

	/**
	 * How long a backup is kept.
	 */
	public const KEEP = 14 * DAY_IN_SECONDS;

	/**
	 * The most bytes of backup files on the site.
	 */
	public const MAX_TOTAL = 500 * 1024 * 1024;

	/**
	 * The largest folder backed up, in bytes.
	 */
	public const MAX_ITEM = 150 * 1024 * 1024;

	/**
	 * The fewest bytes free on the disk for a backup.
	 */
	public const MIN_FREE = 1024 * 1024 * 1024;

	/**
	 * Seconds after which the daily clean-up removes a file the index does
	 * not name: longer than any job runs.
	 */
	public const ORPHAN_AGE = HOUR_IN_SECONDS;

	/**
	 * Bytes of the ZIP encrypted as one chunk.
	 */
	public const CHUNK = 1024 * 1024;

	/**
	 * Why a backup was not kept: the plugin or theme is not in a folder of
	 * its own, the PHP has no native sodium or no ZipArchive, the folder
	 * cannot be written, the plugin's or theme's folder is over 150 MB, the
	 * backup alone would not fit in 500 MB, the disk has less than 1 GB free,
	 * packing or encrypting failed, or the job is a rollback, which keeps no
	 * backup of the newer version it replaces.
	 */
	public const REASONS = [ 'not_supported', 'no_sodium', 'no_zip', 'not_writable', 'too_large', 'cap', 'low_disk', 'failed', 'rollback' ];

	/**
	 * What the encrypted file starts with: a name and the format's version.
	 */
	private const MAGIC = "SFBK\x01";

	/**
	 * The smallest and largest chunk a file may name.
	 */
	private const CHUNK_RANGE = [ 1024, 8 * 1024 * 1024 ];

	/**
	 * The files in the folders that are not backups.
	 */
	private const GUARDS = [ 'index.php', '.htaccess', 'web.config' ];

	/**
	 * A plugin folder or theme stylesheet that is backed up.
	 */
	private const SLUG = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/';

	/**
	 * For tests: the bytes of the ZIP encrypted as one chunk. CHUNK when null.
	 *
	 * @var int|null
	 */
	public static $chunk = null;

	/**
	 * For tests: whether PHP has an extension, sodium or zip. Takes the name.
	 *
	 * @var callable|null
	 */
	public static $extensions = null;

	/**
	 * For tests: the bytes free on the disk of a folder. Takes the folder;
	 * disk_free_space() when null.
	 *
	 * @var callable|null
	 */
	public static $free_space = null;

	/**
	 * The files this process reads or writes in the folder now, by name: a
	 * backup a rollback reads, and a temporary ZIP. The clean-ups leave them.
	 *
	 * @var array<string, bool>
	 */
	private static array $in_use = [];

	/**
	 * The backups a rollback in this process read, by file name: they stay
	 * when the job ends unless the rollback said it succeeded.
	 *
	 * @var array<string, bool>
	 */
	private static array $read = [];

	/**
	 * The plugins and themes a rollback from a backup put in place in this
	 * process, as kind/slug.
	 *
	 * @var array<string, bool>
	 */
	private static array $rolled_back = [];

	/**
	 * Keep a backup of a plugin or theme before a job replaces it. Never
	 * throws: a backup that cannot be kept is a line in the job's log.
	 *
	 * @param string   $kind      plugin or theme.
	 * @param string   $slug      The plugin's folder or the theme's stylesheet.
	 * @param string   $version   The version on disk.
	 * @param string   $path      The folder.
	 * @param JobRun   $run       The run.
	 * @param callable $installed Answers the version on disk at the end of the job, '' when it is gone.
	 *
	 * @return array{kept: bool, version: string, size?: int, until?: string, reason?: string} The result's backup field.
	 */
	public static function keep( string $kind, string $slug, string $version, string $path, JobRun $run, callable $installed ): array {
		$what   = 'plugin' === $kind ? 'plugin' : 'theme';
		$detail = '';
		if ( 1 === preg_match( self::SLUG, $slug ) ) {
			// Registered before the replace, so it runs after what puts the
			// replaced version back on the way out of a failed job.
			self::settle_on_exit( $kind, $slug, $run, $installed );
		}
		try {
			$reason = self::refused( $slug, $path );
			if ( null === $reason ) {
				$kept = self::make( $kind, $slug, $version, $path, $run );
				if ( isset( $kept['entry'] ) ) {
					$run->log( sprintf( 'Scanfully kept an encrypted backup of version %1$s of the %2$s on the site until %3$s, so the %2$s can be rolled back to exactly this copy.', $version, $what, gmdate( 'Y-m-d H:i', $kept['entry']['until'] ) . ' UTC' ) );

					return [
						'kept'    => true,
						'version' => $version,
						'size'    => $kept['entry']['size'],
						'until'   => gmdate( 'c', $kept['entry']['until'] ),
					];
				}
				$reason = $kept['reason'];
				$detail = $kept['detail'];
			}
		} catch ( \Throwable $e ) {
			$reason = 'failed';
			$detail = $e->getMessage();
		}
		$run->log( sprintf( 'Scanfully kept no backup of version %1$s of the %2$s: %3$s.', $version, $what, self::words( $reason, $what, $detail ) ) );

		return [
			'kept'    => false,
			'version' => $version,
			'reason'  => $reason,
		];
	}

	/**
	 * Keep no backup of a plugin or theme a rollback replaces with an older
	 * version: no job could put the newer version back. What the job leaves
	 * is settled when it ends, as after an update: a backup the rollback read
	 * goes once the rollback succeeded.
	 *
	 * @param string   $kind      plugin or theme.
	 * @param string   $slug      The plugin's folder or the theme's stylesheet.
	 * @param string   $version   The version on disk.
	 * @param JobRun   $run       The run.
	 * @param callable $installed Answers the version on disk at the end of the job, '' when it is gone.
	 *
	 * @return array{kept: bool, version: string, reason: string} The result's backup field.
	 */
	public static function skip_rollback( string $kind, string $slug, string $version, JobRun $run, callable $installed ): array {
		if ( 1 === preg_match( self::SLUG, $slug ) ) {
			self::settle_on_exit( $kind, $slug, $run, $installed );
		}
		$run->log( sprintf( 'Scanfully kept no backup of version %1$s of the %2$s: %3$s.', $version, 'plugin' === $kind ? 'plugin' : 'theme', self::words( 'rollback', $kind, '' ) ) );

		return [
			'kept'    => false,
			'version' => $version,
			'reason'  => 'rollback',
		];
	}

	/**
	 * Decrypt the backup of a version of a plugin or theme to a temporary ZIP
	 * for a rollback, and check it against its SHA-256. The ZIP is deleted
	 * when the job ends. The backup stays until then, and after it unless the
	 * rollback says it succeeded (rolled_back()).
	 *
	 * @param string $kind    plugin or theme.
	 * @param string $slug    The plugin's folder or the theme's stylesheet.
	 * @param string $version The version.
	 * @param JobRun $run     The run.
	 *
	 * @return string The temporary ZIP.
	 * @throws JobFailed When there is no such backup (not_available), or it cannot be decrypted or is not what was kept (package).
	 */
	public static function restore( string $kind, string $slug, string $version, JobRun $run ): string {
		$what  = 'plugin' === $kind ? 'plugin' : 'theme';
		$index = self::index();
		$entry = null;
		foreach ( $index['backups'] as $one ) {
			if ( $one['kind'] === $kind && $one['slug'] === $slug && Action::same_version( $one['version'], $version ) && ( null === $entry || $one['created'] >= $entry['created'] ) ) {
				$entry = $one;
			}
		}
		if ( null === $entry ) {
			throw new JobFailed( 'not_available', sprintf( 'The site keeps no backup of version %1$s of the %2$s, so Scanfully did not roll it back from one.', $version, $what ) );
		}
		if ( $entry['until'] <= time() ) {
			throw new JobFailed( 'not_available', sprintf( 'The backup of version %1$s of the %2$s on the site expired on %3$s, so Scanfully did not roll it back from it.', $version, $what, gmdate( 'Y-m-d H:i', $entry['until'] ) . ' UTC' ) );
		}
		$file = self::folder( $index ) . '/' . $entry['file'];
		clearstatcache( true, $file );
		if ( ! is_file( $file ) ) {
			throw new JobFailed( 'not_available', sprintf( 'The backup of version %1$s of the %2$s is gone from the site, so Scanfully did not roll it back from it.', $version, $what ) );
		}
		if ( ! self::has( 'sodium' ) ) {
			throw new JobFailed( 'not_supported', sprintf( 'The site\'s PHP has no sodium extension any more, so Scanfully cannot decrypt the backup of version %1$s of the %2$s.', $version, $what ) );
		}
		$key = self::key( false );
		if ( null === $key ) {
			throw new JobFailed( 'package', sprintf( 'The key of the backups on the site is missing or not valid, so the backup of version %1$s of the %2$s cannot be decrypted and nothing was rolled back.', $version, $what ) );
		}

		// The backup stays until the job ends, whatever the job keeps
		// meanwhile, and after it unless the rollback succeeded.
		self::$in_use[ $entry['file'] ] = true;
		self::$read[ $entry['file'] ]   = true;

		$zip                              = self::folder( $index ) . '/' . self::random( 32 ) . '.zip';
		$read                             = $entry['file'];
		self::$in_use[ basename( $zip ) ] = true;
		$run->on_exit(
			static function () use ( $zip, $read ): ?array {
				self::delete_temporary( $zip );
				unset( self::$in_use[ $read ] );
				return null;
			}
		);
		try {
			$sha256 = self::decrypt( $file, $zip, $key, $run );
		} catch ( \Throwable $e ) {
			self::delete_temporary( $zip );
			throw new JobFailed( 'package', sprintf( 'The backup of version %1$s of the %2$s could not be decrypted (%3$s), so nothing was rolled back.', $version, $what, Failure::clean( $e->getMessage() ) ) );
		} finally {
			if ( function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $key );
			}
		}
		if ( ! hash_equals( $entry['sha256'], $sha256 ) ) {
			self::delete_temporary( $zip );
			throw new JobFailed( 'package', sprintf( 'The decrypted backup of version %1$s of the %2$s does not match the SHA-256 Scanfully noted when it kept it, so nothing was rolled back.', $version, $what ) );
		}
		$run->log( sprintf( 'Scanfully decrypted the backup of version %1$s of the %2$s kept on %3$s and checked its SHA-256.', $version, $what, gmdate( 'Y-m-d H:i', $entry['created'] ) . ' UTC' ) );

		return $zip;
	}

	/**
	 * Note that a rollback put the version of a backup it read in place: the
	 * backup may go when the job ends (that version is live on disk now).
	 *
	 * @param string $kind plugin or theme.
	 * @param string $slug The plugin's folder or the theme's stylesheet.
	 *
	 * @return void
	 */
	public static function rolled_back( string $kind, string $slug ): void {
		self::$rolled_back[ $kind . '/' . $slug ] = true;
	}

	/**
	 * The backups for the site data: kind, slug, version, size in bytes, when
	 * made and until when kept. Never the key, a file name or content. None
	 * on a site of a multisite network connected for monitoring only, which
	 * runs no jobs.
	 *
	 * @return array<int, array{kind: string, slug: string, version: string, size: int, created: string, until: string}>
	 */
	public static function report(): array {
		try {
			if ( \Scanfully\Connect\Multisite::monitoring_only() ) {
				return [];
			}
			$index  = self::index();
			$folder = self::folder( $index );
			$now    = time();
			$out    = [];
			foreach ( $index['backups'] as $entry ) {
				if ( $entry['until'] <= $now || ! is_file( $folder . '/' . $entry['file'] ) ) {
					continue;
				}
				$out[] = [
					'kind'    => $entry['kind'],
					'slug'    => $entry['slug'],
					'version' => $entry['version'],
					'size'    => $entry['size'],
					'created' => gmdate( 'c', $entry['created'] ),
					'until'   => gmdate( 'c', $entry['until'] ),
				];
			}

			return $out;
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * Whether the site can keep backups, for the capabilities: and when not,
	 * why: monitoring_only (a site of a multisite network connected on its
	 * own), no_sodium, no_zip or not_writable.
	 *
	 * @return array{available: bool, reason: string|null}
	 */
	public static function capability(): array {
		$reason = null;
		if ( \Scanfully\Connect\Multisite::monitoring_only() ) {
			$reason = 'monitoring_only';
		} elseif ( ! self::has( 'sodium' ) ) {
			$reason = 'no_sodium';
		} elseif ( ! self::has( 'zip' ) ) {
			$reason = 'no_zip';
		} elseif ( ! self::writable() ) {
			$reason = 'not_writable';
		}

		return [
			'available' => null === $reason,
			'reason'    => $reason,
		];
	}

	/**
	 * The daily clean-up: remove expired backups, and files the index does
	 * not name that are over an hour old (a job that was cut off). On a
	 * multisite network only on the main site, which runs the network's
	 * jobs. Waits for another day while a job runs.
	 *
	 * @return void
	 */
	public static function cleanup(): void {
		if ( function_exists( 'is_multisite' ) && is_multisite() && ! is_main_site() ) {
			return;
		}
		$index = self::index();
		if ( [] === $index['backups'] && ! is_dir( self::base() ) ) {
			return;
		}
		if ( null !== RunLock::holder( time() ) ) {
			return;
		}
		if ( self::prune( $index, time() ) ) {
			self::save( $index );
		}
		self::sweep( $index, self::ORPHAN_AGE );
	}

	/**
	 * The plugin was deactivated: remove every backup, the index and the
	 * key. On a multisite network only when it was deactivated for the whole
	 * network, which holds them.
	 *
	 * @param bool $network_wide Whether it was deactivated for the whole network.
	 *
	 * @return void
	 */
	public static function deactivated( bool $network_wide ): void {
		if ( ! is_multisite() || $network_wide ) {
			self::remove_all();
		}
	}

	/**
	 * The connection to Scanfully was removed: remove every backup, the
	 * index and the key. On a multisite network only when it was the
	 * network's connection, which runs the jobs; a site connected on its own
	 * keeps none.
	 *
	 * @return void
	 */
	public static function disconnected(): void {
		if ( ! is_multisite() || \Scanfully\Options\Controller::network_scope() ) {
			self::remove_all();
		}
	}

	/**
	 * Remove the folder with every backup, the index and the key.
	 *
	 * @return void
	 */
	public static function remove_all(): void {
		self::remove_tree( self::base() );
		delete_site_option( self::INDEX_OPTION );
		delete_site_option( self::KEY_OPTION );
		self::$in_use      = [];
		self::$read        = [];
		self::$rolled_back = [];
	}

	/**
	 * Why a plugin or theme gets no backup before anything is packed, or
	 * null when it may.
	 *
	 * @param string $slug The plugin's folder or the theme's stylesheet.
	 * @param string $path The folder.
	 *
	 * @return string|null
	 */
	private static function refused( string $slug, string $path ): ?string {
		if ( 1 !== preg_match( self::SLUG, $slug ) || false !== strpos( $slug, '..' ) || basename( $path ) !== $slug || ! is_dir( $path ) || is_link( $path ) ) {
			return 'not_supported';
		}
		if ( ! self::has( 'sodium' ) ) {
			return 'no_sodium';
		}
		if ( ! self::has( 'zip' ) ) {
			return 'no_zip';
		}

		return null;
	}

	/**
	 * Pack, encrypt and note a backup.
	 *
	 * @param string $kind    plugin or theme.
	 * @param string $slug    The plugin's folder or the theme's stylesheet.
	 * @param string $version The version on disk.
	 * @param string $path    The folder.
	 * @param JobRun $run     The run.
	 *
	 * @return array{entry?: array{kind: string, slug: string, version: string, size: int, created: int, until: int, sha256: string, file: string}, reason: string, detail: string}
	 */
	private static function make( string $kind, string $slug, string $version, string $path, JobRun $run ): array {
		if ( null === self::folder_size( $path, self::MAX_ITEM ) ) {
			return self::not( 'too_large' );
		}
		$free = self::free_space( is_dir( self::base() ) ? self::base() : dirname( self::base() ) );
		if ( null !== $free && $free < self::MIN_FREE ) {
			return self::not( 'low_disk' );
		}
		$index   = self::index();
		$now     = time();
		$changed = self::prune( $index, $now );
		if ( ! self::writable() || ! self::ready( $index ) ) {
			return self::not( 'not_writable' );
		}
		if ( $changed ) {
			self::save( $index );
		}
		// One job at a time holds the site's run lock: what the index does not
		// name is left over from a job that was cut off.
		self::sweep( $index, 0 );
		$key = self::key( true );
		if ( null === $key ) {
			return self::not( 'failed', 'the key of the backups on the site is not valid' );
		}

		$folder = self::folder( $index );
		$plain  = $folder . '/' . self::random( 32 ) . '.part';
		$file   = self::random( 32 ) . '.bin';
		$bin    = $folder . '/' . $file;
		self::$in_use[ basename( $plain ) ] = true;
		self::$in_use[ $file ]              = true;
		// Also after a PHP fatal: no plaintext ZIP and no unfinished backup.
		$run->on_exit(
			static function () use ( $plain, $bin, $file ): ?array {
				self::delete_temporary( $plain );
				if ( ! self::indexed( $file ) ) {
					self::delete_temporary( $bin );
				}
				return null;
			}
		);
		try {
			self::pack( $path, $slug, $plain, $run );
			$sha256 = self::encrypt( $plain, $bin, $key, $run );
		} catch ( \Throwable $e ) {
			self::delete_temporary( $bin );
			return self::not( 'failed', $e->getMessage() );
		} finally {
			self::delete_temporary( $plain );
			if ( function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $key );
			}
		}
		clearstatcache( true, $bin );
		$size = (int) filesize( $bin );

		$index = self::index();
		if ( ! self::fit( $index, $kind, $slug, $size, $run ) ) {
			self::delete_temporary( $bin );
			return self::not( 'cap' );
		}
		$entry              = [
			'kind'    => $kind,
			'slug'    => $slug,
			'version' => $version,
			'size'    => $size,
			'created' => $now,
			'until'   => $now + self::KEEP,
			'sha256'  => $sha256,
			'file'    => $file,
		];
		$index['backups'][] = $entry;
		self::save( $index );
		unset( self::$in_use[ $file ] );

		return [
			'entry'  => $entry,
			'reason' => '',
			'detail' => '',
		];
	}

	/**
	 * A backup that was not kept.
	 *
	 * @param string $reason One of REASONS.
	 * @param string $detail What went wrong, for failed.
	 *
	 * @return array{reason: string, detail: string}
	 */
	private static function not( string $reason, string $detail = '' ): array {
		return [
			'reason' => $reason,
			'detail' => $detail,
		];
	}

	/**
	 * Make room for a new backup of a size within the 500 MB, removing the
	 * oldest backups of other plugins and themes first, never one this
	 * process reads. The backups of the same plugin or theme do not count:
	 * one of them stays when the job ends.
	 *
	 * @param array  $index The index; the backups removed leave it.
	 * @param string $kind  plugin or theme.
	 * @param string $slug  The plugin's folder or the theme's stylesheet.
	 * @param int    $size  The new backup's bytes.
	 * @param JobRun $run   The run.
	 *
	 * @return bool Whether it fits now.
	 */
	private static function fit( array &$index, string $kind, string $slug, int $size, JobRun $run ): bool {
		$others = [];
		$total  = 0;
		foreach ( $index['backups'] as $i => $entry ) {
			if ( $entry['kind'] === $kind && $entry['slug'] === $slug ) {
				continue;
			}
			$total += $entry['size'];
			if ( ! isset( self::$in_use[ $entry['file'] ] ) ) {
				$others[ $i ] = $entry;
			}
		}
		if ( $total + $size <= self::MAX_TOTAL ) {
			return true;
		}
		$room = $total;
		foreach ( $others as $entry ) {
			$room -= $entry['size'];
		}
		if ( $room + $size > self::MAX_TOTAL ) {
			// Not even without every backup that may go.
			return false;
		}
		uasort(
			$others,
			static function ( array $a, array $b ): int {
				return $a['created'] <=> $b['created'];
			}
		);
		foreach ( $others as $i => $entry ) {
			if ( $total + $size <= self::MAX_TOTAL ) {
				break;
			}
			self::delete_temporary( self::folder( $index ) . '/' . $entry['file'] );
			unset( $index['backups'][ $i ] );
			$total -= $entry['size'];
			$run->log( sprintf( 'Scanfully removed the oldest backup on the site, of version %1$s of the %2$s "%3$s", to keep the backups within %4$d MB.', $entry['version'], $entry['kind'], $entry['slug'], (int) ( self::MAX_TOTAL / 1024 / 1024 ) ) );
		}
		$index['backups'] = array_values( $index['backups'] );

		return true;
	}

	/**
	 * Settle the backups of a plugin or theme when the job ends, also after a
	 * PHP fatal.
	 *
	 * @param string   $kind      plugin or theme.
	 * @param string   $slug      The plugin's folder or the theme's stylesheet.
	 * @param JobRun   $run       The run.
	 * @param callable $installed Answers the version on disk then.
	 *
	 * @return void
	 */
	private static function settle_on_exit( string $kind, string $slug, JobRun $run, callable $installed ): void {
		$run->on_exit(
			static function () use ( $kind, $slug, $run, $installed ): ?array {
				self::settle( $kind, $slug, (string) $installed(), $run );
				return null;
			}
		);
	}

	/**
	 * One backup of a plugin or theme after a job: the backup of the version
	 * in place goes (it is live on disk), and of the rest only the newest
	 * stays. A backup a rollback read stays unless the rollback succeeded, so
	 * it is never lost before; and an update that failed leaves the backup
	 * that was there before it. While the plugin or theme is not on disk
	 * (PHP stopped in the middle of the replace) nothing goes.
	 *
	 * @param string $kind      plugin or theme.
	 * @param string $slug      The plugin's folder or the theme's stylesheet.
	 * @param string $installed The version on disk, '' when it is gone.
	 * @param JobRun $run       The run, for the log.
	 *
	 * @return void
	 */
	private static function settle( string $kind, string $slug, string $installed, JobRun $run ): void {
		$index = self::index();
		$done  = isset( self::$rolled_back[ $kind . '/' . $slug ] );
		unset( self::$rolled_back[ $kind . '/' . $slug ] );
		$mine = [];
		foreach ( $index['backups'] as $i => $entry ) {
			if ( $entry['kind'] !== $kind || $entry['slug'] !== $slug ) {
				continue;
			}
			$read = isset( self::$read[ $entry['file'] ] );
			unset( self::$in_use[ $entry['file'] ], self::$read[ $entry['file'] ] );
			if ( ! $read || $done ) {
				$mine[ $i ] = $entry;
			}
		}
		if ( '' === $installed ) {
			return;
		}
		$drop = [];
		$rest = [];
		foreach ( $mine as $i => $entry ) {
			if ( Action::same_version( $entry['version'], $installed ) ) {
				$drop[ $i ] = sprintf( 'Scanfully removed the backup of version %1$s of the %2$s: that version is in place.', $entry['version'], $kind );
			} else {
				$rest[ $i ] = $entry;
			}
		}
		$newest = null;
		foreach ( $rest as $i => $entry ) {
			if ( null === $newest || $entry['created'] >= $rest[ $newest ]['created'] ) {
				$newest = $i;
			}
		}
		foreach ( $rest as $i => $entry ) {
			if ( $i !== $newest ) {
				$drop[ $i ] = sprintf( 'Scanfully removed the backup of version %1$s of the %2$s: the backup of version %3$s replaced it.', $entry['version'], $kind, $rest[ $newest ]['version'] );
			}
		}
		if ( [] === $drop ) {
			return;
		}
		foreach ( $drop as $i => $line ) {
			self::delete_temporary( self::folder( $index ) . '/' . $mine[ $i ]['file'] );
			unset( $index['backups'][ $i ] );
			$run->log( $line );
		}
		self::save( $index );
	}

	/**
	 * Remove the expired backups from the index and the disk, except one this
	 * process reads.
	 *
	 * @param array $index The index.
	 * @param int   $now   The time.
	 *
	 * @return bool Whether the index changed.
	 */
	private static function prune( array &$index, int $now ): bool {
		$changed = false;
		foreach ( $index['backups'] as $i => $entry ) {
			if ( $entry['until'] <= $now && ! isset( self::$in_use[ $entry['file'] ] ) ) {
				self::delete_temporary( self::folder( $index ) . '/' . $entry['file'] );
				unset( $index['backups'][ $i ] );
				$changed = true;
			}
		}
		$index['backups'] = array_values( $index['backups'] );

		return $changed;
	}

	/**
	 * Remove what the index does not name from the backups' folder: files
	 * and folders a job left when it was cut off, and folders of an index
	 * that is gone. The guard files stay, and so does what this process
	 * uses.
	 *
	 * @param array $index   The index.
	 * @param int   $min_age Seconds since a file last changed before it goes; 0 for any.
	 *
	 * @return void
	 */
	private static function sweep( array $index, int $min_age ): void {
		$base = self::base();
		if ( ! is_dir( $base ) || is_link( $base ) ) {
			return;
		}
		$known = self::$in_use;
		foreach ( $index['backups'] as $entry ) {
			$known[ $entry['file'] ] = true;
		}
		foreach ( self::names( $base ) as $name ) {
			$path = $base . '/' . $name;
			if ( in_array( $name, self::GUARDS, true ) ) {
				continue;
			}
			if ( $name === $index['folder'] && is_dir( $path ) && ! is_link( $path ) ) {
				foreach ( self::names( $path ) as $inner ) {
					if ( ! in_array( $inner, self::GUARDS, true ) && ! isset( $known[ $inner ] ) && self::old( $path . '/' . $inner, $min_age ) ) {
						self::remove_tree( $path . '/' . $inner );
					}
				}
				continue;
			}
			if ( self::old( $path, $min_age ) ) {
				self::remove_tree( $path );
			}
		}
	}

	/**
	 * Whether a path last changed at least a number of seconds ago.
	 *
	 * @param string $path    The path.
	 * @param int    $min_age The seconds; 0 for any.
	 *
	 * @return bool
	 */
	private static function old( string $path, int $min_age ): bool {
		if ( $min_age <= 0 ) {
			return true;
		}
		$time = @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The file may be gone meanwhile.

		return false !== $time && $time <= time() - $min_age;
	}

	/**
	 * Pack a folder into a ZIP whose one top folder is the slug, as WordPress
	 * packages are. Symbolic links stay out. Beats the job's lease.
	 *
	 * @param string $source The folder.
	 * @param string $top    The ZIP's top folder.
	 * @param string $zip    The ZIP to write; it must not be there yet.
	 * @param JobRun $run    The run.
	 *
	 * @return void
	 * @throws \RuntimeException When the ZIP cannot be written.
	 */
	private static function pack( string $source, string $top, string $zip, JobRun $run ): void {
		$archive = new \ZipArchive();
		if ( true !== $archive->open( $zip, \ZipArchive::CREATE | \ZipArchive::EXCL ) ) {
			throw new \RuntimeException( 'the ZIP could not be made' );
		}
		$done = false;
		try {
			// PHP 8.0 and later: a heartbeat while close() packs the files.
			if ( version_compare( PHP_VERSION, '8.0', '>=' ) ) {
				call_user_func(
					[ $archive, 'registerProgressCallback' ],
					0.05,
					static function () use ( $run ): void {
						$run->beat();
					}
				);
			}
			$archive->addEmptyDir( $top );
			$cut = strlen( rtrim( $source, '/\\' ) ) + 1;
			foreach ( self::walk( $source ) as $item ) {
				$name = $top . '/' . str_replace( '\\', '/', substr( $item->getPathname(), $cut ) );
				if ( $item->isLink() ) {
					continue;
				}
				if ( $item->isDir() ) {
					$archive->addEmptyDir( $name );
					continue;
				}
				if ( ! $item->isReadable() || ! $archive->addFile( $item->getPathname(), $name ) ) {
					throw new \RuntimeException( sprintf( 'the file %s could not be read', substr( $name, strlen( $top ) + 1 ) ) );
				}
				$run->beat();
			}
			$done = true;
			if ( ! $archive->close() ) {
				throw new \RuntimeException( 'the ZIP could not be written' );
			}
		} finally {
			if ( ! $done ) {
				// Closing writes what was added: drop it first.
				$archive->unchangeAll();
				$archive->close();
			}
		}
		$run->beat( true );
	}

	/**
	 * Encrypt a file in chunks with libsodium's secretstream: the magic and
	 * the chunk size, the stream's header, then each chunk with its tag, the
	 * last one final. Beats the job's lease.
	 *
	 * @param string $plain  The file.
	 * @param string $cipher The encrypted file to write; it must not be there yet.
	 * @param string $key    The key.
	 * @param JobRun $run    The run.
	 *
	 * @return string The SHA-256 of the file, as hex.
	 * @throws \RuntimeException When it cannot be read or written.
	 */
	private static function encrypt( string $plain, string $cipher, string $key, JobRun $run ): string {
		clearstatcache( true, $plain );
		$size = is_file( $plain ) ? (int) filesize( $plain ) : 0;
		if ( $size <= 0 ) {
			throw new \RuntimeException( 'the ZIP is empty' );
		}
		$in  = fopen( $plain, 'rb' );
		$out = fopen( $cipher, 'xb' );
		if ( false === $in || false === $out ) {
			self::close( $in );
			self::close( $out );
			throw new \RuntimeException( 'the backup file could not be opened' );
		}
		try {
			$chunk             = self::chunk();
			[ $state, $header ] = sodium_crypto_secretstream_xchacha20poly1305_init_push( $key );
			self::write( $out, self::MAGIC . pack( 'N', $chunk ) . $header );
			$hash = hash_init( 'sha256' );
			$done = 0;
			while ( $done < $size ) {
				$data = self::read( $in, min( $chunk, $size - $done ) );
				if ( '' === $data ) {
					throw new \RuntimeException( 'the ZIP could not be read' );
				}
				$done += strlen( $data );
				hash_update( $hash, $data );
				$tag = $done >= $size ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
				self::write( $out, sodium_crypto_secretstream_xchacha20poly1305_push( $state, $data, '', $tag ) );
				$run->beat();
			}
			sodium_memzero( $state );

			return hash_final( $hash );
		} finally {
			self::close( $in );
			self::close( $out );
		}
	}

	/**
	 * Decrypt a file encrypt() wrote. Beats the job's lease.
	 *
	 * @param string $cipher The encrypted file.
	 * @param string $plain  The file to write; it must not be there yet.
	 * @param string $key    The key.
	 * @param JobRun $run    The run.
	 *
	 * @return string The SHA-256 of what it decrypted to, as hex.
	 * @throws \RuntimeException When it is not a backup, was changed, is cut short or the key does not fit.
	 */
	private static function decrypt( string $cipher, string $plain, string $key, JobRun $run ): string {
		$in  = fopen( $cipher, 'rb' );
		$out = fopen( $plain, 'xb' );
		if ( false === $in || false === $out ) {
			self::close( $in );
			self::close( $out );
			throw new \RuntimeException( 'the files could not be opened' );
		}
		try {
			$head_bytes = strlen( self::MAGIC ) + 4 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
			$head       = self::read( $in, $head_bytes );
			if ( strlen( $head ) !== $head_bytes || 0 !== strpos( $head, self::MAGIC ) ) {
				throw new \RuntimeException( 'it is not a backup Scanfully wrote' );
			}
			$chunk = (int) ( unpack( 'N', substr( $head, strlen( self::MAGIC ), 4 ) )[1] ?? 0 );
			if ( $chunk < self::CHUNK_RANGE[0] || $chunk > self::CHUNK_RANGE[1] ) {
				throw new \RuntimeException( 'it names a chunk size Scanfully does not write' );
			}
			$state = sodium_crypto_secretstream_xchacha20poly1305_init_pull( substr( $head, strlen( self::MAGIC ) + 4 ), $key );
			$hash  = hash_init( 'sha256' );
			$final = false;
			while ( ! $final ) {
				$data = self::read( $in, $chunk + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES );
				if ( '' === $data ) {
					throw new \RuntimeException( 'it is cut short' );
				}
				$opened = sodium_crypto_secretstream_xchacha20poly1305_pull( $state, $data );
				if ( ! is_array( $opened ) ) {
					throw new \RuntimeException( 'it does not decrypt with the site\'s key' );
				}
				[ $message, $tag ] = $opened;
				self::write( $out, $message );
				hash_update( $hash, $message );
				$final = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL === $tag;
				$run->beat();
			}
			if ( '' !== self::read( $in, 1 ) ) {
				throw new \RuntimeException( 'it goes on after its end' );
			}
			sodium_memzero( $state );

			return hash_final( $hash );
		} finally {
			self::close( $in );
			self::close( $out );
		}
	}

	/**
	 * Read a number of bytes, fewer only at the end of the file.
	 *
	 * @param resource $handle The file.
	 * @param int      $bytes  How many.
	 *
	 * @return string
	 * @throws \RuntimeException When it cannot be read.
	 */
	private static function read( $handle, int $bytes ): string {
		$data = '';
		$left = $bytes;
		while ( $left > 0 && ! feof( $handle ) ) {
			$part = fread( $handle, $left );
			if ( false === $part ) {
				throw new \RuntimeException( 'a file could not be read' );
			}
			if ( '' === $part ) {
				break;
			}
			$data .= $part;
			$left -= strlen( $part );
		}

		return $data;
	}

	/**
	 * Write all of a string.
	 *
	 * @param resource $handle The file.
	 * @param string   $data   The bytes.
	 *
	 * @return void
	 * @throws \RuntimeException When it cannot be written.
	 */
	private static function write( $handle, string $data ): void {
		$length = strlen( $data );
		$done   = 0;
		while ( $done < $length ) {
			$wrote = fwrite( $handle, 0 === $done ? $data : substr( $data, $done ) );
			if ( false === $wrote || 0 === $wrote ) {
				throw new \RuntimeException( 'the backup file could not be written (is the disk full?)' );
			}
			$done += $wrote;
		}
	}

	/**
	 * Close a file when it is open.
	 *
	 * @param resource|false $handle The file.
	 *
	 * @return void
	 */
	private static function close( $handle ): void {
		if ( is_resource( $handle ) ) {
			fclose( $handle );
		}
	}

	/**
	 * The bytes of the files in a folder, or null when they pass a limit.
	 * Symbolic links do not count: they are not packed.
	 *
	 * @param string $path  The folder.
	 * @param int    $limit The limit.
	 *
	 * @return int|null
	 */
	private static function folder_size( string $path, int $limit ): ?int {
		$total = 0;
		foreach ( self::walk( $path ) as $item ) {
			if ( $item->isLink() || ! $item->isFile() ) {
				continue;
			}
			$total += (int) $item->getSize();
			if ( $total > $limit ) {
				return null;
			}
		}

		return $total;
	}

	/**
	 * Every file and folder in a folder, folders before what they hold,
	 * never inside a linked folder.
	 *
	 * @param string $path The folder.
	 *
	 * @return \RecursiveIteratorIterator<\RecursiveDirectoryIterator>|\SplFileInfo[]
	 */
	private static function walk( string $path ): iterable {
		return new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);
	}

	/**
	 * The bytes free on the disk of a folder, or null when PHP cannot tell.
	 *
	 * @param string $dir The folder.
	 *
	 * @return float|null
	 */
	private static function free_space( string $dir ): ?float {
		if ( null !== self::$free_space ) {
			$free = call_user_func( self::$free_space, $dir );
		} else {
			$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Some hosts disable it or refuse the folder.
		}

		return is_numeric( $free ) ? (float) $free : null;
	}

	/**
	 * Whether PHP has what backups need: its native sodium extension (the
	 * pure PHP one WordPress brings is far too slow for files this size) or
	 * ZipArchive.
	 *
	 * @param string $what sodium or zip.
	 *
	 * @return bool
	 */
	private static function has( string $what ): bool {
		if ( null !== self::$extensions ) {
			return (bool) call_user_func( self::$extensions, $what );
		}
		if ( 'sodium' === $what ) {
			return extension_loaded( 'sodium' ) && function_exists( 'sodium_crypto_secretstream_xchacha20poly1305_init_push' );
		}

		return class_exists( 'ZipArchive' );
	}

	/**
	 * Whether the backups' folder can be written: it is writable, or when it
	 * is not there, wp-content is.
	 *
	 * @return bool
	 */
	private static function writable(): bool {
		$base = self::base();

		return is_dir( $base ) ? wp_is_writable( $base ) : wp_is_writable( dirname( $base ) );
	}

	/**
	 * Get the folders ready: a random name for the inner folder when the
	 * index has none, both folders made, and the guard files in each.
	 *
	 * @param array $index The index; gets the folder's name.
	 *
	 * @return bool Whether they are ready.
	 */
	private static function ready( array &$index ): bool {
		if ( '' === $index['folder'] ) {
			$index['folder'] = self::random( 16 );
			self::save( $index );
		}
		$base   = self::base();
		$folder = self::folder( $index );
		if ( is_link( $base ) || ! wp_mkdir_p( $folder ) ) {
			return false;
		}
		foreach ( [ $base, $folder ] as $dir ) {
			foreach ( self::guards() as $name => $content ) {
				if ( ! is_file( $dir . '/' . $name ) && false === file_put_contents( $dir . '/' . $name, $content ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * The guard files of a folder, by name: an empty index page, and rules
	 * that deny every request for Apache and IIS. The encryption is what
	 * keeps a backup safe where they are ignored (nginx).
	 *
	 * @return array<string, string>
	 */
	private static function guards(): array {
		return [
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "# Scanfully: encrypted backups, never served.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!-- Scanfully: encrypted backups, never served. -->\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<authorization>\n\t\t\t\t<remove users=\"*\" roles=\"\" verbs=\"\" />\n\t\t\t\t<add accessType=\"Deny\" users=\"*\" />\n\t\t\t</authorization>\n\t\t\t<requestFiltering>\n\t\t\t\t<fileExtensions allowUnlisted=\"false\" />\n\t\t\t</requestFiltering>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n",
		];
	}

	/**
	 * The key, made when asked for and there is none. Null when there is
	 * none, or it is not valid.
	 *
	 * @param bool $create Whether to make one when there is none.
	 *
	 * @return string|null The key's bytes.
	 */
	private static function key( bool $create ): ?string {
		$hex = get_site_option( self::KEY_OPTION, '' );
		if ( $create && ( ! is_string( $hex ) || '' === $hex ) ) {
			// Added, never updated: when two processes make one at once, the
			// first one stored is the key.
			add_site_option( self::KEY_OPTION, bin2hex( sodium_crypto_secretstream_xchacha20poly1305_keygen() ) );
			$hex = get_site_option( self::KEY_OPTION, '' );
		}
		if ( ! is_string( $hex ) || 1 !== preg_match( '/^[0-9a-f]{64}$/', $hex ) ) {
			return null;
		}

		return (string) hex2bin( $hex );
	}

	/**
	 * The index: the inner folder's name ('' when there is none yet) and the
	 * backups, each checked; one that is not valid is left out, and its file
	 * goes as a leftover.
	 *
	 * @return array{folder: string, backups: array<int, array{kind: string, slug: string, version: string, size: int, created: int, until: int, sha256: string, file: string}>}
	 */
	private static function index(): array {
		$stored = get_site_option( self::INDEX_OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];
		$folder = isset( $stored['folder'] ) && is_string( $stored['folder'] ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $stored['folder'] ) ? $stored['folder'] : '';
		$out    = [];
		foreach ( isset( $stored['backups'] ) && is_array( $stored['backups'] ) ? $stored['backups'] : [] as $entry ) {
			if ( ! is_array( $entry )
				|| ! in_array( $entry['kind'] ?? null, [ 'plugin', 'theme' ], true )
				|| ! is_string( $entry['slug'] ?? null ) || 1 !== preg_match( self::SLUG, $entry['slug'] ) || false !== strpos( $entry['slug'], '..' )
				|| ! is_string( $entry['version'] ?? null ) || '' === $entry['version']
				|| ! is_string( $entry['sha256'] ?? null ) || 1 !== preg_match( '/^[0-9a-f]{64}$/', $entry['sha256'] )
				|| ! is_string( $entry['file'] ?? null ) || 1 !== preg_match( '/^[0-9a-f]{64}\.bin$/', $entry['file'] )
				|| ! is_int( $entry['size'] ?? null ) || ! is_int( $entry['created'] ?? null ) || ! is_int( $entry['until'] ?? null ) ) {
				continue;
			}
			$out[] = [
				'kind'    => $entry['kind'],
				'slug'    => $entry['slug'],
				'version' => $entry['version'],
				'size'    => $entry['size'],
				'created' => $entry['created'],
				'until'   => $entry['until'],
				'sha256'  => $entry['sha256'],
				'file'    => $entry['file'],
			];
		}

		return [
			'folder'  => $folder,
			'backups' => '' === $folder ? [] : $out,
		];
	}

	/**
	 * Store the index.
	 *
	 * @param array $index The index.
	 *
	 * @return void
	 */
	private static function save( array $index ): void {
		update_site_option(
			self::INDEX_OPTION,
			[
				'folder'  => $index['folder'],
				'backups' => array_values( $index['backups'] ),
			]
		);
	}

	/**
	 * Whether the index names a file.
	 *
	 * @param string $file The file's name.
	 *
	 * @return bool
	 */
	private static function indexed( string $file ): bool {
		foreach ( self::index()['backups'] as $entry ) {
			if ( $entry['file'] === $file ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The folder that holds the backups' folder: wp-content/scanfully-backups.
	 *
	 * @return string
	 */
	private static function base(): string {
		return rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/' . self::DIR;
	}

	/**
	 * The folder of the backups.
	 *
	 * @param array $index The index.
	 *
	 * @return string
	 */
	private static function folder( array $index ): string {
		return self::base() . '/' . $index['folder'];
	}

	/**
	 * The bytes of the ZIP encrypted as one chunk.
	 *
	 * @return int
	 */
	private static function chunk(): int {
		$chunk = null === self::$chunk ? self::CHUNK : (int) self::$chunk;

		return max( self::CHUNK_RANGE[0], min( self::CHUNK_RANGE[1], $chunk ) );
	}

	/**
	 * Random bytes as hex.
	 *
	 * @param int $bytes How many bytes.
	 *
	 * @return string
	 */
	private static function random( int $bytes ): string {
		return bin2hex( random_bytes( $bytes ) );
	}

	/**
	 * Delete a file this process made or read, and forget it.
	 *
	 * @param string $path The file.
	 *
	 * @return void
	 */
	private static function delete_temporary( string $path ): void {
		unset( self::$in_use[ basename( $path ) ] );
		clearstatcache( true, $path );
		if ( is_file( $path ) || is_link( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * The names in a folder.
	 *
	 * @param string $dir The folder.
	 *
	 * @return string[]
	 */
	private static function names( string $dir ): array {
		$names = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- It may be gone meanwhile.

		return is_array( $names ) ? array_values( array_diff( array_map( 'strval', $names ), [ '.', '..' ] ) ) : [];
	}

	/**
	 * Remove a file or a folder with what it holds, never following a link.
	 *
	 * @param string $path The path.
	 *
	 * @return void
	 */
	private static function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			wp_delete_file( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( self::names( $path ) as $name ) {
			self::remove_tree( $path . '/' . $name );
		}
		@rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best effort: what stays is removed by the next clean-up.
	}

	/**
	 * Why a backup was not kept, in words for the job's log.
	 *
	 * @param string $reason One of REASONS.
	 * @param string $what   plugin or theme.
	 * @param string $detail What went wrong, for failed.
	 *
	 * @return string
	 */
	private static function words( string $reason, string $what, string $detail ): string {
		switch ( $reason ) {
			case 'not_supported':
				return sprintf( 'it is not in a folder of its own at the top of the %ss folder, so a rollback could not put it back', $what );
			case 'no_sodium':
				return 'the site\'s PHP has no sodium extension to encrypt it with';
			case 'no_zip':
				return 'the site\'s PHP has no ZipArchive to pack it with';
			case 'not_writable':
				return sprintf( 'Scanfully cannot write its backup folder, wp-content/%s', self::DIR );
			case 'too_large':
				return sprintf( 'its folder holds more than %d MB', (int) ( self::MAX_ITEM / 1024 / 1024 ) );
			case 'cap':
				return sprintf( 'it does not fit in the %d MB the backups on the site may take', (int) ( self::MAX_TOTAL / 1024 / 1024 ) );
			case 'low_disk':
				return sprintf( 'the disk has less than %d GB free', (int) ( self::MIN_FREE / 1024 / 1024 / 1024 ) );
			case 'rollback':
				return 'a rollback keeps no backup of the newer version it replaces, as rollbacks only go to older versions';
			default:
				return '' === $detail ? 'packing or encrypting it failed' : 'packing or encrypting it failed: ' . rtrim( Failure::clean( $detail ), '.' );
		}
	}
}
