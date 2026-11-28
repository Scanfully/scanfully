<?php
/**
 * The Manage rollbacks class file.
 *
 * @package Scanfully
 */

namespace Scanfully\Manage;

use Scanfully\Events\Controller as Events;
use Scanfully\Main;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A JobFailed message is never printed: it is posted to the API as JSON, cleaned by Failure::clean(), and HTML escaping would garble it.

/**
 * The two rollback actions of Scanfully Manage: put an older version of an
 * installed plugin or theme in place of it, in the same folder, so its
 * settings stay and a plugin that was switched on is switched on again.
 * Updates never go to an older version by themselves (Updates); this is the
 * deliberate action that does.
 *
 * The job names the version to put in place (version) and the version the
 * site had when the rollback was planned (expected): a site at another
 * version by now changes nothing and fails as not_available, and so does a
 * version that is not older than the installed one. A site at the version
 * asked for already has nothing to do. The package comes from wordpress.org
 * (WordPressOrg: the exact version, never trunk, over HTTPS only), from a
 * ZIP uploaded to Scanfully (Package: pinned by its SHA-256, and its one
 * folder must be the installed folder) or from an encrypted backup the site
 * kept when a Manage change replaced that version (Backups: decrypted to a
 * temporary ZIP and checked against its SHA-256). A rollback keeps no
 * backup of the newer version it replaces: rollbacks only go to older
 * versions, so no job could put it back; a backup it read goes once it
 * succeeded.
 *
 * The replace runs as WordPress runs an update, with its temporary backup
 * (PluginRollbackUpgrader, ThemeRollbackUpgrader), so the update event names
 * the lower version and carries the job id. When the replace fails and the
 * files are gone, the backup goes back at once. While the files of a plugin
 * or theme the site loads are replaced, the site shows WordPress's
 * maintenance page (Maintenance), so a request that starts meanwhile never
 * loads a half-replaced folder; it is off again before the site check. A
 * plugin that is switched on, or a theme the site uses (itself or as the
 * parent of its theme), is checked on the site's home page before and after,
 * as the Scanfully plugin checks its own update (OwnUpdate): when the older
 * version stops the site with a PHP error where the site loaded before, the
 * version before goes back, again behind the maintenance page, and the job
 * fails as fatal. That move goes through no upgrader, so no update event
 * names it: once the version before is back on disk, the rollback reports
 * the return itself, as an update event from the version that stopped the
 * site to the version back in place, marked restored
 * (Events\Controller::plugin_restored(), theme_restored()), so the activity
 * log does not leave the site at the older version. When it could not be
 * put back, nothing more is reported: the job's failure says so.
 *
 * Old code must not stay on the site longer than WordPress itself keeps it:
 * once the check passed or the version before is back, WordPress's temporary
 * copy of the replaced version is deleted at once, not when the request
 * ends, and what the run unpacked in wp-content/upgrade goes too. A copy
 * that a rollback killed before it could clean up left behind is removed by
 * the next rollback (put back instead when the plugin or theme is gone).
 *
 * With auto_update_off, the plugin or theme is taken off WordPress's list of
 * automatic updates (the auto_update_plugins or auto_update_themes site
 * option), so WordPress does not update it again by itself; filters and
 * constants that force automatic updates are never touched.
 *
 * Needs WordPress 6.3 or later (the temporary backup): the runner offers and
 * runs the two actions only there.
 */
final class Rollbacks extends Action {

	/**
	 * Where the older version comes from.
	 */
	public const SOURCES = [ 'wordpress.org', 'upload', 'backup' ];

	/**
	 * The site option of WordPress's temporary copies a rollback made and
	 * did not remove yet, each as plugins/<folder> or themes/<stylesheet>.
	 */
	public const PENDING_OPTION = 'scanfully_manage_rollback_backups';

	/**
	 * What an upload id looks like.
	 */
	private const UPLOAD_ID = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

	/**
	 * What a SHA-256 looks like, as lowercase hex.
	 */
	private const SHA256 = '/^[0-9a-f]{64}$/';

	/**
	 * Roll a plugin back, by its slug (its folder), to an older version.
	 *
	 * @param array    $params The job's parameters: slug, version, expected, source, auto_update_off, and for an upload sha256.
	 * @param callable $beat   Sends a heartbeat when one is due.
	 * @param JobRun   $run    The run.
	 *
	 * @return array The result, with slug, source, active and auto_update_turned_off.
	 * @throws JobFailed When the rollback did not happen.
	 */
	public static function plugin( array $params, callable $beat, JobRun $run ): array {
		unset( $beat );
		$started = microtime( true );
		$job     = self::job( $params, 'slug' );
		$slug    = $job['name'];
		self::prepare();

		$extra = [
			'slug'                   => $slug,
			'source'                 => $job['source'],
			'active'                 => false,
			'auto_update_turned_off' => false,
		];
		$file  = self::plugin_file( $slug );
		if ( null === $file ) {
			throw new JobFailed( 'not_installed', sprintf( 'The plugin "%s" is not installed on the site: Scanfully rolled nothing back.', $slug ), self::partial( '', '', [], $run, $started, $extra ) );
		}
		$folder = dirname( $file );
		if ( self::holds_own_plugin( $folder ) ) {
			throw new JobFailed( 'not_supported', 'Scanfully never rolls its own plugin back through a job: an older version could lose the connection to Scanfully. Install the older version in WordPress.' );
		}
		$installed = self::plugin_version( $file );
		if ( '.' === $folder ) {
			throw new JobFailed( 'not_supported', sprintf( 'The plugin is a single file outside a folder (%s): WordPress keeps no backup of such a plugin while it replaces it, so Scanfully does not roll it back.', $file ), self::partial( $installed, $installed, [], $run, $started, $extra ) );
		}
		$active          = is_plugin_active( $file );
		$network         = $active && is_multisite() && is_plugin_active_for_network( $file );
		$extra['active'] = $active;
		$current         = self::against_installed( 'plugin', $installed, $job, $run, $started, $extra, 'auto_update_plugins', $file );
		if ( null !== $current ) {
			return $current;
		}

		$on_disk         = static function () use ( $file ): string {
			return self::plugin_version( $file );
		};
		$package         = self::package( 'plugin', $folder, $job, $installed, $run, $started, $extra );
		$extra['source'] = $package['source'];
		try {
			return self::replace_plugin( $file, $package['package'], $installed, $active, $network, $job, $run, $started, $extra, $on_disk );
		} finally {
			if ( '' !== $package['file'] ) {
				Package::remove( $package['file'] );
			}
		}
	}

	/**
	 * Roll a theme back, by its stylesheet (its folder), to an older version.
	 *
	 * @param array    $params The job's parameters: stylesheet, version, expected, source, auto_update_off, and for an upload sha256.
	 * @param callable $beat   Sends a heartbeat when one is due.
	 * @param JobRun   $run    The run.
	 *
	 * @return array The result, with stylesheet, source, active and auto_update_turned_off.
	 * @throws JobFailed When the rollback did not happen.
	 */
	public static function theme( array $params, callable $beat, JobRun $run ): array {
		unset( $beat );
		$started    = microtime( true );
		$job        = self::job( $params, 'stylesheet' );
		$stylesheet = $job['name'];
		self::prepare();

		$in_use    = self::theme_in_use( $stylesheet );
		$extra     = [
			'stylesheet'             => $stylesheet,
			'source'                 => $job['source'],
			'active'                 => $in_use,
			'auto_update_turned_off' => false,
		];
		$installed = self::theme_version( $stylesheet );
		if ( '' === $installed && ! is_dir( get_theme_root( $stylesheet ) . '/' . $stylesheet ) ) {
			throw new JobFailed( 'not_installed', sprintf( 'The theme "%s" is not installed on the site: Scanfully rolled nothing back.', $stylesheet ), self::partial( '', '', [], $run, $started, $extra ) );
		}
		$current = self::against_installed( 'theme', $installed, $job, $run, $started, $extra, 'auto_update_themes', $stylesheet );
		if ( null !== $current ) {
			return $current;
		}

		$on_disk         = static function () use ( $stylesheet ): string {
			return self::theme_version( $stylesheet );
		};
		$package         = self::package( 'theme', $stylesheet, $job, $installed, $run, $started, $extra );
		$extra['source'] = $package['source'];
		try {
			return self::replace_theme( $stylesheet, $package['package'], $installed, $in_use, $job, $run, $started, $extra, $on_disk );
		} finally {
			if ( '' !== $package['file'] ) {
				Package::remove( $package['file'] );
			}
		}
	}

	/**
	 * Replace a plugin with the package, switch it on again when it was on,
	 * check the site, and clean up WordPress's temporary copy.
	 *
	 * @param string   $file      The plugin file.
	 * @param string   $package   The package: a URL, or a local file.
	 * @param string   $installed The version before.
	 * @param bool     $active    Whether it was switched on.
	 * @param bool     $network   Whether it was switched on network-wide.
	 * @param array    $job       The job's parameters, checked.
	 * @param JobRun   $run       The run.
	 * @param float    $started   When the action started.
	 * @param array    $extra     The result fields of a rollback.
	 * @param callable $on_disk   Answers the plugin's version on disk.
	 *
	 * @return array The result.
	 * @throws JobFailed When the rollback did not happen, or was undone.
	 */
	private static function replace_plugin( string $file, string $package, string $installed, bool $active, bool $network, array $job, JobRun $run, float $started, array $extra, callable $on_disk ): array {
		$folder          = dirname( $file );
		$version         = $job['version'];
		$before          = self::ready( 'plugins', $folder, $active, $run );
		$extra['backup'] = Backups::skip_rollback( 'plugin', $folder, $installed, $run, $on_disk );
		$now             = static function () use ( $extra, $file ): array {
			return array_merge( $extra, [ 'active' => is_plugin_active( $file ) ] );
		};

		$skin        = new UpgraderSkin( $run );
		$upgrader    = self::upgrader( 'plugin_rollback', $skin );
		$maintenance = Maintenance::plugin( $file, $run );
		$maintenance->watch( $upgrader );
		try {
			$result   = $upgrader->rollback( $file, $package, [ 'version' => $version ] );
			$replaced = true === $result;
			$note     = $replaced ? '' : self::put_back( 'plugin', 'plugins', $folder, WP_PLUGIN_DIR, $installed, self::plugin_version( $file ), $run );
			$after    = self::plugin_version( $file );
			$back     = self::restore_plugin( $file, $active, $network, $replaced, $version, $installed, $run, 'rollback' );
			// The files are in place, or the version before is back: the
			// site check below needs the real home page.
			$maintenance->end();
			if ( ! $replaced ) {
				$failure = self::failure_of( $result, $skin, 'rollback' );
				if ( '' !== $note ) {
					$failure['message'] .= ' ' . $note;
				}
				if ( '' === $after ) {
					$failure['message'] .= ' The plugin\'s files are missing after the failed rollback.';
				}
				if ( null !== $back ) {
					$failure['message'] .= ' ' . $back['message'];
				}
				self::fail( $failure, $installed, $after, $skin, $run, $started, $now() );
			}
			if ( null !== $back ) {
				self::fail( $back, $installed, $after, $skin, $run, $started, $now() );
			}
			if ( ! self::same_version( $after, $version ) ) {
				self::fail( self::wrong_version( $version, $after, 'rollback' ), $installed, $after, $skin, $run, $started, $now() );
			}
			if ( null !== $before ) {
				$restored = false;
				$crash    = OwnUpdate::check_change(
					$before,
					self::words( 'plugin', $after ),
					$installed,
					$after,
					static function () use ( $folder, $maintenance, &$restored ): ?string {
						$problem  = $maintenance->during(
							static function () use ( $folder ): ?string {
								return TempBackup::restore( 'plugins', $folder, WP_PLUGIN_DIR );
							},
							'the version before was put back'
						);
						$restored = null === $problem;
						return $problem;
					},
					$run
				);
				if ( null !== $crash ) {
					$back = self::restore_plugin( $file, $active, $network, false, $version, $installed, $run, 'rollback' );
					if ( $restored && self::same_version( self::plugin_version( $file ), $installed ) ) {
						Events::plugin_restored( $file, $after );
					}
					self::fail(
						[
							'class'   => 'fatal',
							'message' => $crash['message'] . ( null !== $back ? ' ' . $back['message'] : '' ),
						],
						$installed,
						self::plugin_version( $file ),
						$skin,
						$run,
						$started,
						$now()
					);
				}
			}
			$extra['auto_update_turned_off'] = self::auto_update_off( 'auto_update_plugins', $file, $job['auto_update_off'], 'plugin', $run );
			$extra['active']                 = is_plugin_active( $file );
			// A backup this rollback read is live on disk now.
			Backups::rolled_back( 'plugin', $folder );

			return self::partial( $installed, $after, $skin->messages(), $run, $started, $extra );
		} finally {
			$maintenance->end();
			self::settle( 'plugins', $folder, $run );
		}
	}

	/**
	 * Replace a theme with the package, check the site when it uses the
	 * theme, and clean up WordPress's temporary copy.
	 *
	 * @param string   $stylesheet The stylesheet.
	 * @param string   $package    The package: a URL, or a local file.
	 * @param string   $installed  The version before.
	 * @param bool     $in_use     Whether the site uses the theme, itself or as the parent of its theme.
	 * @param array    $job        The job's parameters, checked.
	 * @param JobRun   $run        The run.
	 * @param float    $started    When the action started.
	 * @param array    $extra      The result fields of a rollback.
	 * @param callable $on_disk    Answers the theme's version on disk.
	 *
	 * @return array The result.
	 * @throws JobFailed When the rollback did not happen, or was undone.
	 */
	private static function replace_theme( string $stylesheet, string $package, string $installed, bool $in_use, array $job, JobRun $run, float $started, array $extra, callable $on_disk ): array {
		$version         = $job['version'];
		$root            = get_theme_root( $stylesheet );
		$before          = self::ready( 'themes', $stylesheet, $in_use, $run );
		$extra['backup'] = Backups::skip_rollback( 'theme', $stylesheet, $installed, $run, $on_disk );

		$skin        = new UpgraderSkin( $run );
		$upgrader    = self::upgrader( 'theme_rollback', $skin );
		$maintenance = Maintenance::theme( $stylesheet, $run );
		$maintenance->watch( $upgrader );
		try {
			$result   = $upgrader->rollback( $stylesheet, $package, [ 'version' => $version ] );
			$replaced = true === $result;
			$note     = $replaced ? '' : self::put_back( 'theme', 'themes', $stylesheet, $root, $installed, self::theme_version( $stylesheet ), $run );
			$after    = self::theme_version( $stylesheet );
			// The files are in place, or the version before is back: the
			// site check below needs the real home page.
			$maintenance->end();
			if ( ! $replaced ) {
				$failure = self::failure_of( $result, $skin, 'rollback' );
				if ( '' !== $note ) {
					$failure['message'] .= ' ' . $note;
				}
				if ( '' === $after ) {
					$failure['message'] .= ' The theme\'s files are missing after the failed rollback.';
				}
				self::fail( $failure, $installed, $after, $skin, $run, $started, $extra );
			}
			if ( ! self::same_version( $after, $version ) ) {
				self::fail( self::wrong_version( $version, $after, 'rollback' ), $installed, $after, $skin, $run, $started, $extra );
			}
			if ( null !== $before ) {
				$restored = false;
				$crash    = OwnUpdate::check_change(
					$before,
					self::words( 'theme', $after ),
					$installed,
					$after,
					static function () use ( $stylesheet, $root, $maintenance, &$restored ): ?string {
						$problem  = $maintenance->during(
							static function () use ( $stylesheet, $root ): ?string {
								return TempBackup::restore( 'themes', $stylesheet, $root );
							},
							'the version before was put back'
						);
						$restored = null === $problem;
						return $problem;
					},
					$run
				);
				if ( null !== $crash ) {
					if ( $restored && self::same_version( self::theme_version( $stylesheet ), $installed ) ) {
						Events::theme_restored( $stylesheet, $after );
					}
					self::fail(
						[
							'class'   => 'fatal',
							'message' => $crash['message'],
						],
						$installed,
						self::theme_version( $stylesheet ),
						$skin,
						$run,
						$started,
						$extra
					);
				}
			}
			$extra['auto_update_turned_off'] = self::auto_update_off( 'auto_update_themes', $stylesheet, $job['auto_update_off'], 'theme', $run );
			// A backup this rollback read is live on disk now.
			Backups::rolled_back( 'theme', $stylesheet );

			return self::partial( $installed, $after, $skin->messages(), $run, $started, $extra );
		} finally {
			$maintenance->end();
			self::settle( 'themes', $stylesheet, $run );
		}
	}

	/**
	 * The job's parameters, checked.
	 *
	 * @param array  $params The parameters.
	 * @param string $key    slug or stylesheet.
	 *
	 * @return array{name: string, version: string, expected: string, source: string, sha256: string, auto_update_off: bool}
	 * @throws JobFailed When one is missing or malformed.
	 */
	private static function job( array $params, string $key ): array {
		$name     = self::param( $params, $key, self::SLUG, true );
		$version  = self::param( $params, 'version', self::VERSION, true );
		$expected = self::param( $params, 'expected', self::VERSION, true );
		$source   = $params['source'] ?? null;
		if ( null === $source || '' === $source ) {
			throw new JobFailed( 'other', 'The job has no source.' );
		}
		if ( ! is_string( $source ) || ! in_array( $source, self::SOURCES, true ) ) {
			throw new JobFailed( 'other', 'The job\'s source is not valid.' );
		}
		$sha256 = '';
		if ( 'upload' === $source ) {
			self::param( $params, 'upload_id', self::UPLOAD_ID, false );
			$sha256 = self::param( $params, 'sha256', self::SHA256, true );
		}
		$off = $params['auto_update_off'] ?? false;
		if ( ! is_bool( $off ) ) {
			throw new JobFailed( 'other', 'The job\'s auto_update_off is not valid.' );
		}

		return [
			'name'            => $name,
			'version'         => $version,
			'expected'        => $expected,
			'source'          => $source,
			'sha256'          => $sha256,
			'auto_update_off' => $off,
		];
	}

	/**
	 * Whether a plugin folder holds the Scanfully plugin.
	 *
	 * @param string $folder The plugin folder.
	 *
	 * @return bool
	 */
	private static function holds_own_plugin( string $folder ): bool {
		foreach ( array_keys( get_plugins() ) as $file ) {
			$file = (string) $file;
			if ( dirname( $file ) === $folder && Main::is_own_plugin( $file ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the site uses a theme, itself or as the parent of its theme.
	 *
	 * @param string $stylesheet The stylesheet.
	 *
	 * @return bool
	 */
	private static function theme_in_use( string $stylesheet ): bool {
		return (string) get_option( 'stylesheet' ) === $stylesheet || (string) get_option( 'template' ) === $stylesheet;
	}

	/**
	 * Compare the installed version with the job's: the version asked for
	 * already is nothing to do, a site at another version than planned and a
	 * version that is not older are refused.
	 *
	 * @param string $kind      plugin or theme.
	 * @param string $installed The installed version.
	 * @param array  $job       The job's parameters, checked.
	 * @param JobRun $run       The run.
	 * @param float  $started   When the action started.
	 * @param array  $extra     The result fields of a rollback.
	 * @param string $option    The site option of WordPress's automatic updates of the kind.
	 * @param string $item      The plugin file or the stylesheet, as that option lists it.
	 *
	 * @return array|null The result of a job with nothing to do, or null when the rollback goes ahead.
	 * @throws JobFailed When the rollback may not go ahead.
	 */
	private static function against_installed( string $kind, string $installed, array $job, JobRun $run, float $started, array $extra, string $option, string $item ): ?array {
		if ( self::same_version( $installed, $job['version'] ) ) {
			// The goal holds; a rollback that should stay still keeps
			// WordPress from updating it again by itself.
			$extra['auto_update_turned_off'] = self::auto_update_off( $option, $item, $job['auto_update_off'], $kind, $run );
			return self::partial( $installed, $installed, [ sprintf( 'The %s is at version %s already: nothing to do.', $kind, $installed ) ], $run, $started, $extra );
		}
		if ( ! self::same_version( $installed, $job['expected'] ) ) {
			throw new JobFailed(
				'not_available',
				sprintf( 'The %1$s is at version %2$s now, not %3$s as planned, so Scanfully did not roll it back.', $kind, '' === $installed ? '(none)' : $installed, $job['expected'] ),
				self::partial( $installed, $installed, [], $run, $started, $extra )
			);
		}
		if ( ! self::older_version( $job['version'], $installed ) ) {
			throw new JobFailed(
				'not_available',
				sprintf( 'Version %1$s is not older than the installed %2$s, so Scanfully did not roll the %3$s back: a rollback only puts an older version in place.', $job['version'], $installed, $kind ),
				self::partial( $installed, $installed, [], $run, $started, $extra )
			);
		}

		return null;
	}

	/**
	 * The package of the older version, by the job's source.
	 *
	 * @param string $kind      plugin or theme.
	 * @param string $folder    The installed plugin's folder or theme's stylesheet.
	 * @param array  $job       The job's parameters, checked.
	 * @param string $installed The installed version.
	 * @param JobRun $run       The run.
	 * @param float  $started   When the action started.
	 * @param array  $extra     The result fields of a rollback.
	 *
	 * @return array{package: string, source: string, file: string} The package, the source the result names, and a temporary file to remove afterwards, or ''.
	 * @throws JobFailed When there is no such package.
	 */
	private static function package( string $kind, string $folder, array $job, string $installed, JobRun $run, float $started, array $extra ): array {
		try {
			if ( 'wordpress.org' === $job['source'] ) {
				$offer = WordPressOrg::package( $kind, $folder, $job['version'] );

				return [
					'package' => $offer['package'],
					'source'  => WordPressOrg::host( $offer['package'] ),
					'file'    => '',
				];
			}
			if ( 'upload' === $job['source'] ) {
				$download = Package::fetch( $run, $job['sha256'] );
				if ( $download['folder'] !== $folder ) {
					Package::remove( $download['file'] );
					throw new JobFailed( 'package', sprintf( 'The uploaded ZIP holds the folder "%1$s", not "%2$s", the folder of the installed %3$s: WordPress would install it next to the installed one, so Scanfully did not use it.', $download['folder'], $folder, $kind ) );
				}

				return [
					'package' => $download['file'],
					'source'  => 'upload',
					'file'    => $download['file'],
				];
			}
			// A backup the site kept: the backup stays until the job ends,
			// and its decrypted ZIP goes on every way out.
			$zip = Backups::restore( $kind, $folder, $job['version'], $run );

			return [
				'package' => $zip,
				'source'  => 'backup',
				'file'    => $zip,
			];
		} catch ( JobFailed $e ) {
			throw new JobFailed( $e->error_class(), $e->getMessage(), [] !== $e->result() ? $e->result() : self::partial( $installed, $installed, [], $run, $started, $extra ) );
		}
	}

	/**
	 * Get the site ready for a replace: WordPress's filesystem connected,
	 * the temporary copies an earlier rollback left behind cleaned up, this
	 * one's noted (and cleaned up on every way out, a PHP fatal included),
	 * and the site checked when the software is in use.
	 *
	 * @param string $dir    plugins or themes.
	 * @param string $folder The plugin's folder or theme's stylesheet.
	 * @param bool   $check  Whether to check the site before and after.
	 * @param JobRun $run    The run.
	 *
	 * @return array|null The check before the replace, as OwnUpdate::scrape() answers, or null when none.
	 * @throws JobFailed When WordPress cannot write the files.
	 */
	private static function ready( string $dir, string $folder, bool $check, JobRun $run ): ?array {
		self::connect_filesystem( 'rollback' );
		self::sweep( $run );
		self::remember( $dir, $folder );
		$run->on_exit(
			static function () use ( $dir, $folder ): ?array {
				self::settle( $dir, $folder, null );
				return null;
			}
		);
		if ( ! $check ) {
			return null;
		}
		$before = OwnUpdate::scrape();
		$run->beat();

		return $before;
	}

	/**
	 * The words of the site check after a rollback.
	 *
	 * @param string $kind  plugin or theme.
	 * @param string $after The version now in place.
	 *
	 * @return array{what: string, change: string, version: string, loads: string, unrestored: string}
	 */
	private static function words( string $kind, string $after ): array {
		return [
			'what'       => 'the ' . $kind,
			'change'     => 'rollback',
			'version'    => 'the older version',
			'loads'      => sprintf( 'The site loads with version %1$s of the %2$s.', $after, $kind ),
			'unrestored' => '',
		];
	}

	/**
	 * After a failed replace: put WordPress's temporary copy back at once
	 * when the files are not the version before any more (gone, or partly
	 * replaced). WordPress would do it only when the request ends.
	 *
	 * @param string $kind      plugin or theme.
	 * @param string $dir       plugins or themes.
	 * @param string $folder    The plugin's folder or theme's stylesheet.
	 * @param string $root      The folder it belongs in.
	 * @param string $installed The version before.
	 * @param string $now       The version the files say now.
	 * @param JobRun $run       The run.
	 *
	 * @return string What the failure's message adds, or ''.
	 */
	private static function put_back( string $kind, string $dir, string $folder, string $root, string $installed, string $now, JobRun $run ): string {
		if ( self::same_version( $now, $installed ) ) {
			return '';
		}
		$problem = TempBackup::restore( $dir, $folder, $root );
		if ( null !== $problem ) {
			return sprintf( 'Scanfully could not put version %1$s of the %2$s back (%3$s).', $installed, $kind, $problem );
		}
		$run->log( sprintf( 'Scanfully put version %1$s of the %2$s back from WordPress\'s temporary copy after the failed rollback.', $installed, $kind ) );

		return sprintf( 'Scanfully put version %s back.', $installed );
	}

	/**
	 * Leave no temporary copy of a plugin or theme behind: delete WordPress's
	 * copy when the plugin or theme is in place, or put the copy back when it
	 * is gone. Then forget the copy, once it is settled.
	 *
	 * @param string      $dir    plugins or themes.
	 * @param string      $folder The plugin's folder or theme's stylesheet.
	 * @param JobRun|null $run    The run, for the log; null on the way out.
	 *
	 * @return void
	 */
	private static function settle( string $dir, string $folder, ?JobRun $run ): void {
		$problem = null;
		if ( TempBackup::exists( $dir, $folder ) ) {
			$kind = 'plugins' === $dir ? 'plugin' : 'theme';
			if ( '' !== self::version_on_disk( $dir, $folder ) ) {
				$problem = TempBackup::remove( $dir, $folder );
				$line    = null === $problem
					? sprintf( 'Scanfully deleted WordPress\'s temporary copy of the replaced version of the %s.', $kind )
					: sprintf( 'Scanfully could not delete WordPress\'s temporary copy of the replaced version of the %1$s (%2$s).', $kind, $problem );
			} else {
				$problem = TempBackup::restore( $dir, $folder, 'plugins' === $dir ? WP_PLUGIN_DIR : get_theme_root( $folder ) );
				$line    = null === $problem
					? sprintf( 'The %1$s "%2$s" was missing, so Scanfully put WordPress\'s temporary copy of it back.', $kind, $folder )
					: sprintf( 'The %1$s "%2$s" is missing, and Scanfully could not put WordPress\'s temporary copy of it back (%3$s).', $kind, $folder, $problem );
			}
			if ( null !== $run ) {
				$run->log( $line );
			}
		}
		if ( null === $problem ) {
			self::forget( $dir, $folder );
		}
	}

	/**
	 * The version of a plugin or theme in its folder now, or '' when it is
	 * gone: a theme's style.css, or the first PHP file at the top of a
	 * plugin's folder that names a version.
	 *
	 * @param string $dir    plugins or themes.
	 * @param string $folder The plugin's folder or theme's stylesheet.
	 *
	 * @return string
	 */
	private static function version_on_disk( string $dir, string $folder ): string {
		if ( 'themes' === $dir ) {
			return self::theme_version( $folder );
		}
		$files = glob( WP_PLUGIN_DIR . '/' . $folder . '/*.php' );
		foreach ( is_array( $files ) ? $files : [] as $path ) {
			$version = (string) ( get_file_data( $path, [ 'Version' => 'Version' ] )['Version'] ?? '' );
			if ( '' !== $version ) {
				return $version;
			}
		}

		return '';
	}

	/**
	 * Clean up the temporary copies earlier rollbacks noted and did not
	 * remove: their PHP process was killed before it could.
	 *
	 * @param JobRun $run The run.
	 *
	 * @return void
	 */
	private static function sweep( JobRun $run ): void {
		foreach ( self::pending() as $entry ) {
			$parts = explode( '/', $entry, 2 );
			if ( 2 !== count( $parts ) || ! in_array( $parts[0], TempBackup::DIRS, true ) || 1 !== preg_match( self::SLUG, $parts[1] ) || false !== strpos( $parts[1], '..' ) ) {
				self::forget_entry( $entry );
				continue;
			}
			if ( TempBackup::exists( $parts[0], $parts[1] ) ) {
				$run->log( sprintf( 'An earlier rollback left WordPress\'s temporary copy of the %1$s "%2$s" behind.', 'plugins' === $parts[0] ? 'plugin' : 'theme', $parts[1] ) );
			}
			self::settle( $parts[0], $parts[1], $run );
		}
	}

	/**
	 * Note a temporary copy a rollback is about to make.
	 *
	 * @param string $dir    plugins or themes.
	 * @param string $folder The plugin's folder or theme's stylesheet.
	 *
	 * @return void
	 */
	private static function remember( string $dir, string $folder ): void {
		$pending = self::pending();
		$entry   = $dir . '/' . $folder;
		if ( ! in_array( $entry, $pending, true ) ) {
			$pending[] = $entry;
			update_site_option( self::PENDING_OPTION, $pending );
		}
	}

	/**
	 * Forget a temporary copy that is settled.
	 *
	 * @param string $dir    plugins or themes.
	 * @param string $folder The plugin's folder or theme's stylesheet.
	 *
	 * @return void
	 */
	private static function forget( string $dir, string $folder ): void {
		self::forget_entry( $dir . '/' . $folder );
	}

	/**
	 * Forget an entry of the noted temporary copies.
	 *
	 * @param string $entry The entry.
	 *
	 * @return void
	 */
	private static function forget_entry( string $entry ): void {
		$pending = self::pending();
		if ( ! in_array( $entry, $pending, true ) ) {
			return;
		}
		$pending = array_values( array_diff( $pending, [ $entry ] ) );
		if ( [] === $pending ) {
			delete_site_option( self::PENDING_OPTION );
			return;
		}
		update_site_option( self::PENDING_OPTION, $pending );
	}

	/**
	 * The noted temporary copies.
	 *
	 * @return string[]
	 */
	private static function pending(): array {
		$value = get_site_option( self::PENDING_OPTION, [] );

		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : [];
	}

	/**
	 * Take a plugin or theme off WordPress's list of automatic updates, when
	 * the job asks for it and it is on the list.
	 *
	 * @param string $option auto_update_plugins or auto_update_themes.
	 * @param string $item   The plugin file or the stylesheet.
	 * @param bool   $wanted Whether the job asks for it.
	 * @param string $kind   plugin or theme, for the log.
	 * @param JobRun $run    The run.
	 *
	 * @return bool Whether it was taken off the list.
	 */
	private static function auto_update_off( string $option, string $item, bool $wanted, string $kind, JobRun $run ): bool {
		if ( ! $wanted ) {
			return false;
		}
		$list = get_site_option( $option, [] );
		if ( ! is_array( $list ) || ! in_array( $item, $list, true ) ) {
			return false;
		}
		$kept = array_values(
			array_filter(
				$list,
				static function ( $one ) use ( $item ): bool {
					return $one !== $item;
				}
			)
		);
		if ( ! update_site_option( $option, $kept ) ) {
			$run->log( sprintf( 'Scanfully could not turn WordPress\'s automatic updates off for the %s.', $kind ) );
			return false;
		}
		$run->log( sprintf( 'Scanfully turned WordPress\'s automatic updates off for the %s, so WordPress does not update it again by itself.', $kind ) );

		return true;
	}
}
