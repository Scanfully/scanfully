<?php
/**
 * The plugin checksums class file.
 *
 * @package Scanfully
 */

namespace Scanfully\Health;

use Scanfully\Connect;

/**
 * Whether the files of the installed plugins differ from wordpress.org's copy
 * of the same version, as `wp plugin verify-checksums` checks it: wordpress.org
 * publishes a checksum for every file of every plugin version. Per plugin the
 * check counts the changed files (a listed file with another checksum), the
 * missing ones (listed, not on disk) and the added ones (on disk, not
 * listed), and keeps the first changed paths. The site data sync reports it
 * per plugin (see report()), so Scanfully can warn before an update replaces
 * files someone changed on the site.
 *
 * The check runs in the background, from a recurring Action Scheduler job,
 * with a time budget per run: it looks at the plugins it looked at longest
 * ago first, and stops starting new ones when the budget is spent, so a site
 * with many plugins is covered over a few runs and no page load or sync
 * waits for it. A plugin is checked again only when its version or its
 * folder changed: the folder's fingerprint is the path, size and modification
 * time of every file in it, read without opening any file. The checksum list
 * of a version is kept for a week, so a changed folder is checked again
 * without a new download.
 *
 * Plugins that are a single file, plugins whose Update URI header or update
 * entry names another update server, and versions wordpress.org has no list
 * for (a premium plugin, a removed plugin) are unknown: nothing is reported.
 *
 * The results are a network option on a multisite network (plugins are the
 * network's), checked from the main site; on a single site an option that is
 * not autoloaded.
 */
final class PluginChecksums {

	/**
	 * Hook of the recurring Action Scheduler job.
	 */
	public const ACTION = 'scanfully_check_plugin_checksums';

	/**
	 * The option with the results, by plugin file.
	 */
	public const OPTION = 'scanfully_plugin_checksums';

	/**
	 * Prefix of the transients that keep a version's checksum list, followed
	 * by the MD5 of the slug and the version.
	 */
	public const CACHE_PREFIX = 'scanfully_checksums_';

	/**
	 * Where wordpress.org publishes the checksums of a plugin version.
	 */
	private const URL = 'https://downloads.wordpress.org/plugin-checksums/%s/%s.json';

	/**
	 * Seconds between runs.
	 */
	private const INTERVAL = HOUR_IN_SECONDS;

	/**
	 * Seconds a request to wordpress.org may take.
	 */
	private const TIMEOUT = 8;

	/**
	 * The largest checksum list read, in bytes (WooCommerce's is about 1 MB).
	 */
	private const MAX_BYTES = 8 * 1024 * 1024;

	/**
	 * The most files a plugin folder or a checksum list may hold; beyond it
	 * the plugin is unknown.
	 */
	private const MAX_FILES = 20000;

	/**
	 * Changed paths kept per plugin.
	 */
	private const PATHS_KEPT = 10;

	/**
	 * How long a checksum list is kept.
	 */
	private const CACHE_TTL = WEEK_IN_SECONDS;

	/**
	 * When a version with no list (wordpress.org answered 404, or the list or
	 * folder is too large) is tried again, unless its version changes.
	 */
	private const RETRY_UNKNOWN = WEEK_IN_SECONDS;

	/**
	 * When a plugin whose check took too long is tried again.
	 */
	private const RETRY_SLOW = DAY_IN_SECONDS;

	/**
	 * When a plugin whose list could not be fetched is tried again.
	 */
	private const RETRY_ERROR = 6 * HOUR_IN_SECONDS;

	/**
	 * Files at the plugin's root that wordpress.org lets authors change
	 * without a new version (as `wp plugin verify-checksums` ignores them
	 * unless --strict): never counted as changed.
	 */
	private const SOFT_FILES = [ 'readme.txt', 'readme.md' ];

	/**
	 * Seconds a run may spend before it starts no further plugin.
	 *
	 * @var float
	 */
	public static float $budget = 5.0;

	/**
	 * Seconds one plugin's check may take; a check that takes longer stops,
	 * and the plugin is unknown until it is tried again.
	 *
	 * @var float
	 */
	public static float $plugin_limit = 20.0;

	/**
	 * For tests: gives the time as a float of seconds. microtime() when null.
	 *
	 * @var callable|null
	 */
	public static $clock = null;

	/**
	 * Register the job.
	 *
	 * @return void
	 */
	public static function setup(): void {
		add_action( self::ACTION, [ self::class, 'run' ] );
		add_action( 'action_scheduler_init', [ self::class, 'maybe_schedule' ] );
		// The results only serve Scanfully: they go when the plugin is
		// deactivated (the job goes with every other Scanfully job).
		if ( defined( 'SCANFULLY_PLUGIN_FILE' ) ) {
			register_deactivation_hook( SCANFULLY_PLUGIN_FILE, [ self::class, 'deactivated' ] );
		}
	}

	/**
	 * Whether the checks run here: a connected single site, or the main site
	 * of a network (whose plugins are the network's).
	 *
	 * @return bool
	 */
	public static function applies(): bool {
		return ( ! is_multisite() || is_main_site() ) && Connect\Targets::reachable();
	}

	/**
	 * Keep the hourly job scheduled, where checking it is cheap enough:
	 * wp-admin, cron runs and WP-CLI.
	 *
	 * @return void
	 */
	public static function maybe_schedule(): void {
		if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! self::applies() ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::ACTION, [], 'scanfully' ) ) {
			as_schedule_recurring_action( time() + 5 * MINUTE_IN_SECONDS, self::INTERVAL, self::ACTION, [], 'scanfully', true );
		}
	}

	/**
	 * The job: check the plugins while the budget lasts.
	 *
	 * @return void
	 */
	public static function run(): void {
		if ( self::applies() ) {
			self::check();
		}
	}

	/**
	 * The result of a plugin for the site data sync: when it was checked,
	 * the version, the counts and up to 10 changed paths. Null when it is
	 * unknown: not checked yet, not on wordpress.org, or checked for another
	 * version than the installed one.
	 *
	 * @param string $plugin_path The plugin's file, relative to the plugins folder.
	 * @param string $version     The installed version.
	 *
	 * @return array{checked_at: string, version: string, changed: int, missing: int, added: int, changed_paths: string[]}|null
	 */
	public static function report( string $plugin_path, string $version ): ?array {
		$record = self::records()[ $plugin_path ] ?? null;
		if ( ! is_array( $record ) || ( $record['version'] ?? null ) !== $version || ! isset( $record['result'] ) || ! is_array( $record['result'] ) ) {
			return null;
		}
		$result = $record['result'];

		return [
			'checked_at'    => gmdate( 'c', (int) ( $result['checked_at'] ?? 0 ) ),
			'version'       => $version,
			'changed'       => (int) ( $result['changed'] ?? 0 ),
			'missing'       => (int) ( $result['missing'] ?? 0 ),
			'added'         => (int) ( $result['added'] ?? 0 ),
			'changed_paths' => array_values( array_map( 'strval', (array) ( $result['changed_paths'] ?? [] ) ) ),
		];
	}

	/**
	 * Check the installed plugins, the ones looked at longest ago first,
	 * until the budget is spent. The results are saved after each plugin
	 * that took a download or a comparison, and at the end.
	 *
	 * @return void
	 */
	public static function check(): void {
		if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			return;
		}

		$started = self::now();
		$plugins = get_plugins();
		$updates = get_site_transient( 'update_plugins' );
		$records = array_intersect_key( self::records(), $plugins );

		// The ones looked at longest ago first (never: -1), then by file.
		$queue = array_map( 'strval', array_keys( $plugins ) );
		usort(
			$queue,
			static function ( string $a, string $b ) use ( $records ): int {
				return [ (int) ( $records[ $a ]['seen_at'] ?? -1 ), $a ] <=> [ (int) ( $records[ $b ]['seen_at'] ?? -1 ), $b ];
			}
		);

		foreach ( $queue as $file ) {
			if ( self::now() - $started >= self::$budget ) {
				break;
			}
			$headers = is_array( $plugins[ $file ] ?? null ) ? $plugins[ $file ] : [];
			$slug    = self::slug( $file, $headers, $updates );
			$version = trim( (string) ( $headers['Version'] ?? '' ) );
			if ( null === $slug || '' === $version ) {
				unset( $records[ $file ] );
				continue;
			}

			$heavy  = false;
			$record = self::check_plugin( $slug, $version, $records[ $file ] ?? null, $heavy );
			if ( null === $record ) {
				// The site blocks requests to wordpress.org: nothing more to do.
				break;
			}
			$records[ $file ] = $record;
			if ( $heavy ) {
				self::save( $records );
			}
		}

		self::save( $records );
	}

	/**
	 * The wordpress.org slug of a plugin, or null when it is not one: a
	 * single-file plugin, a folder name wordpress.org would not use, an
	 * Update URI header that names another update server (as WordPress's own
	 * update check reads it), or an update entry from another update server.
	 *
	 * @param string               $file    The plugin's file, relative to the plugins folder.
	 * @param array<string, mixed> $headers The plugin's headers, as get_plugins() returns them.
	 * @param mixed                $updates The update_plugins site transient.
	 *
	 * @return string|null
	 */
	public static function slug( string $file, array $headers, $updates ): ?string {
		$parts = explode( '/', str_replace( '\\', '/', $file ) );
		if ( 2 !== count( $parts ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9._-]*$/D', $parts[0] ) ) {
			return null;
		}

		$uri = trim( (string) ( $headers['UpdateURI'] ?? '' ) );
		if ( '' !== $uri ) {
			$host = wp_parse_url( false === strpos( $uri, '://' ) ? 'http://' . $uri : $uri, PHP_URL_HOST );
			if ( ! in_array( is_string( $host ) ? strtolower( $host ) : '', [ 'wordpress.org', 'w.org' ], true ) ) {
				return null;
			}
		}

		foreach ( [ 'response', 'no_update' ] as $list ) {
			$items = is_object( $updates ) && isset( $updates->{$list} ) && is_array( $updates->{$list} ) ? $updates->{$list} : [];
			$item  = $items[ $file ] ?? null;
			$id    = is_array( $item ) ? ( $item['id'] ?? null ) : ( is_object( $item ) ? ( $item->id ?? null ) : null );
			if ( is_string( $id ) && '' !== $id && 0 !== strpos( $id, 'w.org/' ) ) {
				return null;
			}
		}

		return $parts[0];
	}

	/**
	 * Check one plugin when its version or folder changed since its last
	 * check, or when a retry is due.
	 *
	 * A record holds the slug, the version it is about, when the plugin was
	 * last looked at (seen_at), the folder's fingerprint at the last
	 * comparison (stamp), when to try again after a failure (retry_at, for
	 * the same version) and the result of the last comparison.
	 *
	 * @param string     $slug    The slug.
	 * @param string     $version The installed version.
	 * @param array|null $record  The plugin's record, if any.
	 * @param bool       $heavy   Set to whether this took a download or a comparison.
	 *
	 * @return array|null The new record, or null when the site blocks the download.
	 */
	private static function check_plugin( string $slug, string $version, ?array $record, bool &$heavy ): ?array {
		$heavy = false;
		$now   = (int) self::now();
		if ( null !== $record && ( $record['version'] ?? null ) !== $version ) {
			$record = null;
		}
		$record = array_merge(
			[
				'version'  => $version,
				'stamp'    => null,
				'retry_at' => 0,
				'result'   => null,
			],
			$record ?? [],
			[
				'slug'    => $slug,
				'seen_at' => $now,
			]
		);

		if ( (int) $record['retry_at'] > $now ) {
			return $record;
		}

		$root = rtrim( (string) WP_PLUGIN_DIR, '/\\' ) . '/' . $slug;
		$walk = self::walk( $root );
		if ( null === $walk ) {
			return self::unknown( $record, null, $now + self::RETRY_UNKNOWN );
		}
		if ( null !== $record['result'] && $walk['stamp'] === $record['stamp'] ) {
			return $record;
		}

		$heavy = true;
		$list  = self::checksums( $slug, $version );
		if ( 'blocked' === $list ) {
			return null;
		}
		if ( 'error' === $list ) {
			// The last result of this version, if any, stays.
			$record['retry_at'] = $now + self::RETRY_ERROR;
			return $record;
		}
		if ( ! is_array( $list ) ) {
			return self::unknown( $record, $walk['stamp'], $now + self::RETRY_UNKNOWN );
		}

		$result = self::compare( $walk['root'], $list, $walk['files'], $walk['skipped'] );
		if ( null === $result ) {
			return self::unknown( $record, $walk['stamp'], $now + self::RETRY_SLOW );
		}

		return array_merge(
			$record,
			[
				'stamp'    => $walk['stamp'],
				'retry_at' => 0,
				'result'   => array_merge( [ 'checked_at' => $now ], $result ),
			]
		);
	}

	/**
	 * A record without a result, tried again at a time.
	 *
	 * @param array       $record   The record.
	 * @param string|null $stamp    The folder's fingerprint.
	 * @param int         $retry_at When to try again.
	 *
	 * @return array
	 */
	private static function unknown( array $record, ?string $stamp, int $retry_at ): array {
		return array_merge(
			$record,
			[
				'stamp'    => $stamp,
				'retry_at' => $retry_at,
				'result'   => null,
			]
		);
	}

	/**
	 * The files of a plugin folder and its fingerprint, without opening any
	 * file: the relative path, size and modification time of each file.
	 * A link to a file inside the folder is read as that file; any other
	 * link (out of the folder, or to a folder, which could loop) is skipped:
	 * neither checked nor counted, nor anything under it. A folder that
	 * cannot be read is skipped too.
	 *
	 * @param string $root The plugin folder.
	 *
	 * @return array{root: string, files: array<string, true>, skipped: array<string, true>, stamp: string}|null Null when it is no folder or holds too many files.
	 */
	public static function walk( string $root ): ?array {
		$real = realpath( $root );
		if ( false === $real || ! is_dir( $real ) ) {
			return null;
		}

		$files   = [];
		$skipped = [];
		$lines   = [];
		$stack   = [ [ $real, '' ] ];
		$count   = 0;
		while ( [] !== $stack ) {
			list( $dir, $prefix ) = array_pop( $stack );
			$handle               = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A folder may be unreadable; it is skipped.
			if ( false === $handle ) {
				continue;
			}
			// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- The usual readdir() loop.
			while ( false !== ( $name = readdir( $handle ) ) ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				if ( ++$count > self::MAX_FILES ) {
					closedir( $handle );
					return null;
				}
				$path = $dir . '/' . $name;
				$rel  = $prefix . $name;
				if ( is_link( $path ) ) {
					$target = realpath( $path );
					if ( false === $target || is_dir( $target ) || 0 !== strpos( $target, $real . DIRECTORY_SEPARATOR ) ) {
						$skipped[ $rel ] = true;
						continue;
					}
				} elseif ( is_dir( $path ) ) {
					$stack[] = [ $path, $rel . '/' ];
					continue;
				}
				if ( ! is_file( $path ) ) {
					continue;
				}
				$stat          = @stat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A file may vanish meanwhile.
				$files[ $rel ] = true;
				$lines[]       = $rel . '|' . ( false === $stat ? '' : $stat['size'] . '|' . $stat['mtime'] );
			}
			closedir( $handle );
		}
		sort( $lines );

		return [
			'root'    => $real,
			'files'   => $files,
			'skipped' => $skipped,
			'stamp'   => sha1( implode( "\n", $lines ) ),
		];
	}

	/**
	 * Compare the files on disk with a checksum list.
	 *
	 * @param string                  $root    The plugin folder, resolved.
	 * @param array<string, string[]> $list    The checksums by relative path (MD5 or SHA-256, by length).
	 * @param array<string, true>     $files   The files on disk.
	 * @param array<string, true>     $skipped The paths skipped on disk (links walk() does not follow).
	 *
	 * @return array{changed: int, missing: int, added: int, changed_paths: string[]}|null Null when it took too long.
	 */
	public static function compare( string $root, array $list, array $files, array $skipped ): ?array {
		$started = self::now();
		$changed = [];
		$missing = 0;
		foreach ( $list as $rel => $hashes ) {
			if ( self::now() - $started > self::$plugin_limit ) {
				return null;
			}
			$rel = (string) $rel;
			if ( isset( $skipped[ $rel ] ) ) {
				continue;
			}
			if ( ! isset( $files[ $rel ] ) ) {
				if ( ! self::under( $rel, $skipped ) ) {
					++$missing;
				}
				continue;
			}
			if ( in_array( strtolower( $rel ), self::SOFT_FILES, true ) ) {
				continue;
			}
			$path = $root . '/' . $rel;
			$algo = 32 === strlen( $hashes[0] ) ? 'md5' : 'sha256';
			$hash = is_readable( $path ) ? @hash_file( $algo, $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An unreadable file is skipped.
			if ( false === $hash || in_array( $hash, $hashes, true ) ) {
				continue;
			}
			$changed[] = $rel;
		}
		sort( $changed, SORT_STRING );

		return [
			'changed'       => count( $changed ),
			'missing'       => $missing,
			'added'         => count( array_diff_key( $files, $list ) ),
			'changed_paths' => array_slice( $changed, 0, self::PATHS_KEPT ),
		];
	}

	/**
	 * Whether a path is inside a skipped folder (a link to a folder).
	 *
	 * @param string              $rel     The relative path.
	 * @param array<string, true> $skipped The skipped paths.
	 *
	 * @return bool
	 */
	private static function under( string $rel, array $skipped ): bool {
		if ( [] === $skipped ) {
			return false;
		}
		$prefix = '';
		foreach ( array_slice( explode( '/', $rel ), 0, -1 ) as $part ) {
			$prefix .= $part;
			if ( isset( $skipped[ $prefix ] ) ) {
				return true;
			}
			$prefix .= '/';
		}

		return false;
	}

	/**
	 * The checksum list of a plugin version, from the cache or from
	 * wordpress.org: per relative path the MD5 checksums it may have (or the
	 * SHA-256 ones when it lists no MD5). 'missing' when wordpress.org has no
	 * list or it cannot be read, 'error' when it could not be fetched,
	 * 'blocked' when the site blocks the request.
	 *
	 * @param string $slug    The slug.
	 * @param string $version The version.
	 *
	 * @return array<string, string[]>|string
	 */
	public static function checksums( string $slug, string $version ) {
		$key    = self::cache_key( $slug, $version );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && [] !== $cached ) {
			return $cached;
		}

		$url = sprintf( self::URL, rawurlencode( $slug ), rawurlencode( $version ) );
		if ( self::blocked( $url ) ) {
			return 'blocked';
		}
		$response = wp_remote_get(
			$url,
			[
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES,
				// Nothing about the site: the slug and version are in the URL.
				'user-agent'          => 'Scanfully/' . ( defined( 'SCANFULLY_VERSION' ) ? SCANFULLY_VERSION : '' ),
			]
		);
		if ( is_wp_error( $response ) ) {
			return 'error';
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $code ) {
			return 'missing';
		}
		if ( 200 !== $code ) {
			return 'error';
		}

		$list = self::parse( (string) wp_remote_retrieve_body( $response ) );
		if ( null === $list ) {
			return 'missing';
		}
		set_transient( $key, $list, self::CACHE_TTL );

		return $list;
	}

	/**
	 * A checksum list as wordpress.org publishes it, made compact: per path
	 * its MD5 checksums, or its SHA-256 ones without an MD5; each may be one
	 * text or a list of them. Null when it is no list, holds a path that
	 * leaves the folder, or is too large.
	 *
	 * @param string $body The response body.
	 *
	 * @return array<string, string[]>|null
	 */
	public static function parse( string $body ): ?array {
		$data  = json_decode( $body, true );
		$files = is_array( $data ) && isset( $data['files'] ) && is_array( $data['files'] ) ? $data['files'] : null;
		if ( null === $files || [] === $files || count( $files ) > self::MAX_FILES ) {
			return null;
		}

		$list = [];
		foreach ( $files as $path => $sums ) {
			$path = (string) $path;
			if ( '' === $path || '/' === $path[0] || false !== strpos( $path, '\\' ) || false !== strpos( $path, "\0" ) || in_array( '..', explode( '/', $path ), true ) ) {
				return null;
			}
			$hashes = [];
			$algos  = [
				'md5'    => 32,
				'sha256' => 64,
			];
			foreach ( $algos as $algo => $length ) {
				foreach ( is_array( $sums ) ? (array) ( $sums[ $algo ] ?? [] ) : [] as $hash ) {
					if ( is_string( $hash ) && strlen( $hash ) === $length && ctype_xdigit( $hash ) ) {
						$hashes[] = strtolower( $hash );
					}
				}
				if ( [] !== $hashes ) {
					break;
				}
			}
			if ( [] !== $hashes ) {
				$list[ $path ] = $hashes;
			}
		}

		return [] === $list ? null : $list;
	}

	/**
	 * Whether the site blocks a request, as WordPress's HTTP API decides it
	 * (WP_HTTP_BLOCK_EXTERNAL and WP_ACCESSIBLE_HOSTS).
	 *
	 * @param string $url The URL.
	 *
	 * @return bool
	 */
	private static function blocked( string $url ): bool {
		if ( ! function_exists( '_wp_http_get_object' ) ) {
			return false;
		}
		$http = _wp_http_get_object();

		return is_object( $http ) && method_exists( $http, 'block_request' ) && (bool) $http->block_request( $url );
	}

	/**
	 * Remove the results, the kept checksum lists and the job.
	 *
	 * @return void
	 */
	public static function clear(): void {
		foreach ( self::records() as $record ) {
			if ( is_array( $record ) && isset( $record['slug'], $record['version'] ) ) {
				delete_transient( self::cache_key( (string) $record['slug'], (string) $record['version'] ) );
			}
		}
		delete_site_option( self::OPTION );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::ACTION, [], 'scanfully' );
		}
	}

	/**
	 * The plugin was deactivated: on a single site, for a whole network or
	 * on a network's main site (which runs the checks), the results go.
	 *
	 * @param bool $network_wide Whether it was deactivated for the whole network.
	 *
	 * @return void
	 */
	public static function deactivated( $network_wide = false ): void {
		if ( is_multisite() && ! $network_wide && ! is_main_site() ) {
			return;
		}
		self::clear();
	}

	/**
	 * The records, by plugin file.
	 *
	 * @return array<string, array>
	 */
	private static function records(): array {
		$records = get_site_option( self::OPTION, [] );

		return is_array( $records ) ? $records : [];
	}

	/**
	 * Save the records.
	 *
	 * @param array<string, array> $records The records.
	 *
	 * @return void
	 */
	private static function save( array $records ): void {
		update_site_option( self::OPTION, $records );
	}

	/**
	 * The transient that keeps a version's checksum list.
	 *
	 * @param string $slug    The slug.
	 * @param string $version The version.
	 *
	 * @return string
	 */
	private static function cache_key( string $slug, string $version ): string {
		return self::CACHE_PREFIX . md5( $slug . '|' . $version );
	}

	/**
	 * The time, as a float of seconds.
	 *
	 * @return float
	 */
	private static function now(): float {
		return null === self::$clock ? microtime( true ) : (float) call_user_func( self::$clock );
	}
}
