<?php
/**
 * The Manage updates class file.
 *
 * @package Scanfully
 */

namespace Scanfully\Manage;

use Scanfully\Main;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A JobFailed message is never printed: it is posted to the API as JSON, cleaned by Failure::clean(), and HTML escaping would garble it.

/**
 * The four update actions of Scanfully Manage: a plugin, a theme, WordPress
 * itself and the translations, each through WordPress's own upgrader, so
 * premium plugins update wherever WordPress's update check knows them.
 *
 * Each action refreshes WordPress's update data first, finds the version
 * asked for among what WordPress offers (the newest when none is named; for
 * WordPress, same_line is the newest release of the installed major.minor),
 * never guesses a package URL, runs the upgrader with a silent skin, and
 * answers the versions before and after, the post-action inventory, the
 * ids of the activity events the update caused and the upgrader's log. A
 * failure throws JobFailed with one of the API's error classes and what is
 * known at that point.
 *
 * A version already installed is not an error: the job's goal holds, and the
 * result says nothing changed. An older version than the installed one is
 * never installed, whether the job asks for it or WordPress offers it: the
 * job fails as not_available. Versions compare as releases, so 5.2 is 5.2.0.
 *
 * The Scanfully plugin updates itself the same way, with what OwnUpdate
 * adds: never through a symbolic link, with every class of the plugin
 * loaded before the upgrader replaces its files, and with the site checked
 * before and after, so a new version that stops with a PHP error is rolled
 * back. UpdateGuard covers PHP stopping halfway.
 */
final class Updates extends Action {

	/**
	 * For tests: WordPress's version file. wp-includes/version.php when null.
	 *
	 * @var string|null
	 */
	public static $version_file = null;

	/**
	 * Update a plugin, by its slug (the folder, or the file name of a
	 * single-file plugin), to target_version or the newest version offered.
	 *
	 * @param array    $params The job's parameters: slug, target_version.
	 * @param callable $beat   Sends a heartbeat when one is due.
	 * @param JobRun   $run    The run.
	 *
	 * @return array The result.
	 * @throws JobFailed When the update did not happen.
	 */
	public static function plugin( array $params, callable $beat, JobRun $run ): array {
		unset( $beat );
		$started = microtime( true );
		$slug    = self::param( $params, 'slug', '/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/', true );
		$target  = self::param( $params, 'target_version', '/^[0-9A-Za-z][0-9A-Za-z.+_-]{0,63}$/', false );
		self::prepare();

		$file = self::plugin_file( $slug );
		if ( null === $file ) {
			throw new JobFailed( 'not_available', sprintf( 'The plugin "%s" is not installed on the site.', $slug ) );
		}
		$own = Main::is_own_plugin( $file );
		if ( $own ) {
			OwnUpdate::check( $file );
		}
		$previous = self::plugin_version( $file );
		$current  = self::against_installed( $target, $previous, false, $run, $started, 'the plugin' );
		if ( null !== $current ) {
			return $current;
		}

		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache( true );
		}
		wp_update_plugins();
		$offer   = self::offer( get_site_transient( 'update_plugins' ), $file );
		$offered = (string) ( $offer['new_version'] ?? '' );
		self::check_offer( $offer, $target, $previous, $run, $started, 'the plugin' );
		if ( null === $offer || '' === $offered ) {
			// Scanfully queues an update only when one was offered: none now
			// means it went, or WordPress's update check could not be reached.
			throw new JobFailed( 'not_available', sprintf( 'WordPress offers no newer version of the plugin than %s right now, or its update check could not be reached.', $previous ), self::partial( $previous, $previous, [], $run, $started ) );
		}
		$current = self::against_installed( $offered, $previous, true, $run, $started, 'the plugin' );
		if ( null !== $current ) {
			return $current;
		}

		// The upgrader switches an active plugin off for the update outside
		// of WP-Cron and does not switch it on again (WordPress's update
		// screen does that from the browser): Scanfully does, right after
		// the upgrade, when the files are known to be complete. Never from
		// the shutdown handler: after a fatal nothing is known about them.
		$active  = is_plugin_active( $file );
		$network = $active && is_multisite() && is_plugin_active_for_network( $file );

		// The Scanfully plugin updating itself: the rest of this job runs on
		// the classes in memory, never on the new files; the site is checked
		// before the update to compare with after it; and the update guard
		// puts the plugin back when PHP stops halfway.
		$before  = null;
		$guarded = false;
		if ( $own ) {
			foreach ( OwnUpdate::preload() as $problem ) {
				$run->log( $problem );
			}
			$before = OwnUpdate::scrape();
			$run->beat();
			$unguarded = UpdateGuard::arm( $run->id(), $file, $previous, $offered, $network );
			$guarded   = null === $unguarded;
			if ( ! $guarded ) {
				$run->log( sprintf( 'Scanfully updates itself without its update guard: %s.', (string) $unguarded ) );
			}
		}
		$guard_note = $guarded ? ' Scanfully\'s update guard checks the plugin on the site within a few minutes.' : '';

		$skin     = new UpgraderSkin( $run );
		$result   = self::upgrader( 'plugin', $skin )->upgrade( $file );
		$upgraded = true === $result;
		$after    = self::plugin_version( $file );
		$back     = self::restore_plugin( $file, $active, $network, $upgraded, $offered, $previous, $run );
		if ( ! $upgraded ) {
			$failure = self::failure_of( $result, $skin );
			if ( '' === $after ) {
				$failure['message'] .= ' The plugin\'s files are missing after the failed update.';
			}
			if ( null !== $back ) {
				$failure['message'] .= ' ' . $back['message'];
			}
			if ( $guarded && OwnUpdate::intact( $file, $previous, $network ) ) {
				UpdateGuard::release( $run->id() );
			} else {
				$failure['message'] .= $guard_note;
			}
			self::fail( $failure, $previous, $after, $skin, $run, $started );
		}
		if ( null !== $back ) {
			$back['message'] .= $guard_note;
			self::fail( $back, $previous, $after, $skin, $run, $started );
		}
		if ( ! self::same_version( $after, $offered ) ) {
			self::fail( self::wrong_version( $offered, $after ), $previous, $after, $skin, $run, $started );
		}
		if ( $own && null !== $before ) {
			$crash = OwnUpdate::check_after( $before, $file, $previous, $after, $run );
			if ( null !== $crash ) {
				if ( $guarded && $crash['settled'] ) {
					UpdateGuard::release( $run->id() );
				}
				self::fail( $crash, $previous, self::plugin_version( $file ), $skin, $run, $started );
			}
		}
		if ( $guarded ) {
			UpdateGuard::release( $run->id() );
		}

		return self::partial( $previous, $after, $skin->messages(), $run, $started );
	}

	/**
	 * Update a theme, by its stylesheet (folder), to target_version or the
	 * newest version offered.
	 *
	 * @param array    $params The job's parameters: stylesheet, target_version.
	 * @param callable $beat   Sends a heartbeat when one is due.
	 * @param JobRun   $run    The run.
	 *
	 * @return array The result.
	 * @throws JobFailed When the update did not happen.
	 */
	public static function theme( array $params, callable $beat, JobRun $run ): array {
		unset( $beat );
		$started    = microtime( true );
		$stylesheet = self::param( $params, 'stylesheet', '/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}(\/[A-Za-z0-9][A-Za-z0-9._-]{0,199})?$/', true );
		$target     = self::param( $params, 'target_version', '/^[0-9A-Za-z][0-9A-Za-z.+_-]{0,63}$/', false );
		self::prepare();

		$previous = self::theme_version( $stylesheet );
		if ( '' === $previous ) {
			throw new JobFailed( 'not_available', sprintf( 'The theme "%s" is not installed on the site.', $stylesheet ) );
		}
		$current = self::against_installed( $target, $previous, false, $run, $started, 'the theme' );
		if ( null !== $current ) {
			return $current;
		}

		if ( function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache( true );
		}
		wp_update_themes();
		$offer   = self::offer( get_site_transient( 'update_themes' ), $stylesheet );
		$offered = (string) ( $offer['new_version'] ?? '' );
		self::check_offer( $offer, $target, $previous, $run, $started, 'the theme' );
		if ( null === $offer || '' === $offered ) {
			// Scanfully queues an update only when one was offered: none now
			// means it went, or WordPress's update check could not be reached.
			throw new JobFailed( 'not_available', sprintf( 'WordPress offers no newer version of the theme than %s right now, or its update check could not be reached.', $previous ), self::partial( $previous, $previous, [], $run, $started ) );
		}
		$current = self::against_installed( $offered, $previous, true, $run, $started, 'the theme' );
		if ( null !== $current ) {
			return $current;
		}

		$skin   = new UpgraderSkin( $run );
		$result = self::upgrader( 'theme', $skin )->upgrade( $stylesheet );
		$after  = self::theme_version( $stylesheet );
		if ( true !== $result ) {
			$failure = self::failure_of( $result, $skin );
			if ( '' === $after ) {
				$failure['message'] .= ' The theme\'s files are missing after the failed update.';
			}
			self::fail( $failure, $previous, $after, $skin, $run, $started );
		}
		if ( ! self::same_version( $after, $offered ) ) {
			self::fail( self::wrong_version( $offered, $after ), $previous, $after, $skin, $run, $started );
		}

		return self::partial( $previous, $after, $skin->messages(), $run, $started );
	}

	/**
	 * Update WordPress: target latest (the default), same_line (the newest
	 * release of the installed major.minor) or a version WordPress offers.
	 *
	 * @param array    $params The job's parameters: target.
	 * @param callable $beat   Sends a heartbeat when one is due.
	 * @param JobRun   $run    The run.
	 *
	 * @return array The result.
	 * @throws JobFailed When the update did not happen.
	 */
	public static function core( array $params, callable $beat, JobRun $run ): array {
		unset( $beat );
		$started = microtime( true );
		$target  = self::param( $params, 'target', '/^(latest|same_line|[0-9]+\.[0-9]+(\.[0-9]+)?([.+_-][0-9A-Za-z]+)*)$/', false );
		$target  = '' === $target ? 'latest' : $target;
		self::prepare();

		$previous = self::core_version();
		wp_version_check( [], true );
		$offers = get_core_updates( [ 'dismissed' => true ] );
		$offer  = self::core_offer( is_array( $offers ) ? $offers : [], $target, $previous, (string) get_locale() );
		$wanted = null === $offer ? '' : (string) ( $offer->current ?? '' );
		if ( '' === $wanted || self::same_version( $wanted, $previous ) ) {
			if ( self::same_version( $wanted, $previous ) || self::same_version( $target, $previous ) ) {
				return self::partial( $previous, $previous, [ sprintf( 'WordPress is at version %s already: nothing to do.', $previous ) ], $run, $started );
			}
			throw new JobFailed(
				'not_available',
				'same_line' === $target
					? sprintf( 'WordPress offers no newer release of %s than %s.', self::major_minor( $previous ), $previous )
					: ( 'latest' === $target ? 'WordPress offers no update of itself for this site right now.' : sprintf( 'WordPress offers no update to %s for this site.', $target ) ),
				self::partial( $previous, $previous, [], $run, $started )
			);
		}
		if ( self::older_version( $wanted, $previous ) ) {
			throw new JobFailed( 'not_available', sprintf( 'WordPress %s is older than the installed %s: Scanfully does not downgrade WordPress.', $wanted, $previous ), self::partial( $previous, $previous, [], $run, $started ) );
		}

		$skin = new UpgraderSkin( $run );
		// WordPress reports the copy and the database upgrade of a core
		// update only through this filter.
		add_filter( 'update_feedback', [ $skin, 'step_feedback' ] );
		try {
			$result = self::upgrader( 'core', $skin )->upgrade( $offer );
		} finally {
			remove_filter( 'update_feedback', [ $skin, 'step_feedback' ] );
		}
		$after  = self::core_version();
		if ( ! is_string( $result ) || '' === $result ) {
			self::fail( self::failure_of( $result, $skin ), $previous, $after, $skin, $run, $started );
		}
		if ( ! self::same_version( $after, $wanted ) ) {
			self::fail( self::wrong_version( $wanted, $after ), $previous, $after, $skin, $run, $started );
		}

		return self::partial( $previous, $after, $skin->messages(), $run, $started );
	}

	/**
	 * Update every language pack WordPress offers, for WordPress itself, the
	 * plugins and the themes.
	 *
	 * @param array    $params The job's parameters: none.
	 * @param callable $beat   Sends a heartbeat when one is due.
	 * @param JobRun   $run    The run.
	 *
	 * @return array The result, with the packs under translations.
	 * @throws JobFailed When a pack did not update.
	 */
	public static function translations( array $params, callable $beat, JobRun $run ): array {
		unset( $params, $beat );
		$started = microtime( true );
		self::prepare();

		wp_version_check( [], true );
		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache( true );
		}
		wp_update_plugins();
		if ( function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache( true );
		}
		wp_update_themes();
		$updates = wp_get_translation_updates();
		if ( [] === $updates ) {
			return self::partial( '', '', [ 'WordPress offers no translation updates: nothing to do.' ], $run, $started, [ 'translations' => [] ] );
		}

		$skin    = new UpgraderSkin( $run );
		$results = self::upgrader( 'translations', $skin )->bulk_upgrade( $updates, [ 'clear_update_cache' => true ] );
		if ( ! is_array( $results ) ) {
			self::fail( self::failure_of( $results, $skin ), '', '', $skin, $run, $started, [ 'translations' => [] ] );
		}

		$packs   = [];
		$failure = null;
		foreach ( array_values( $updates ) as $i => $update ) {
			$outcome = $results[ $i ] ?? null;
			$ok      = null !== $outcome && false !== $outcome && ! is_wp_error( $outcome );
			$pack    = self::translation_of( $update );
			$pack['updated'] = $ok;
			if ( ! $ok && null === $failure ) {
				$failure = self::failure_of( $outcome, $skin );
			}
			$packs[] = $pack;
		}
		if ( null !== $failure ) {
			$failure['message'] = sprintf( '%d of %d language packs did not update. ', count( array_filter( $packs, static fn( array $p ): bool => ! $p['updated'] ) ), count( $packs ) ) . $failure['message'];
			self::fail( $failure, '', '', $skin, $run, $started, [ 'translations' => $packs ] );
		}

		return self::partial( '', '', $skin->messages(), $run, $started, [ 'translations' => $packs ] );
	}

	/**
	 * A language pack as the result and the inventory list it.
	 *
	 * @param mixed $update A language pack update from wp_get_translation_updates().
	 *
	 * @return array{type: string, slug: string, language: string, version: string}
	 */
	public static function translation_of( $update ): array {
		$update = is_object( $update ) ? (array) $update : ( is_array( $update ) ? $update : [] );

		return [
			'type'     => (string) ( $update['type'] ?? '' ),
			'slug'     => (string) ( $update['slug'] ?? '' ),
			'language' => (string) ( $update['language'] ?? '' ),
			'version'  => (string) ( $update['version'] ?? '' ),
		];
	}

	/**
	 * WordPress's version as its version file says now, so a core update
	 * made in this request shows the new one.
	 *
	 * @return string
	 */
	public static function core_version(): string {
		$version = self::core_version_on_disk();
		if ( null !== $version ) {
			return $version;
		}

		return function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '';
	}

	/**
	 * WordPress's version as its version file says now, or null when the
	 * file cannot be read.
	 *
	 * @return string|null
	 */
	public static function core_version_on_disk(): ?string {
		$file = self::$version_file ?? ( defined( 'ABSPATH' ) ? ABSPATH : '' ) . ( defined( 'WPINC' ) ? WPINC : 'wp-includes' ) . '/version.php';
		if ( is_readable( $file ) ) {
			$source = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
			if ( 1 === preg_match( '/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $source, $match ) ) {
				return $match[1];
			}
		}

		return null;
	}

	/**
	 * The core update to run among WordPress's offers, preferring the site's
	 * language and then en_US.
	 *
	 * @param array  $offers   The offers of get_core_updates().
	 * @param string $target   latest, same_line or a version.
	 * @param string $previous The installed version.
	 * @param string $locale   The site's language.
	 *
	 * @return object|null
	 */
	public static function core_offer( array $offers, string $target, string $previous, string $locale ): ?object {
		$best = null;
		foreach ( $offers as $offer ) {
			if ( ! is_object( $offer ) || ! isset( $offer->current ) || ! in_array( $offer->response ?? '', [ 'upgrade', 'latest', 'autoupdate' ], true ) ) {
				continue;
			}
			$version = (string) $offer->current;
			if ( 'same_line' === $target ) {
				if ( self::major_minor( $version ) !== self::major_minor( $previous ) || version_compare( $version, $previous, '<' ) ) {
					continue;
				}
			} elseif ( 'latest' !== $target && $version !== $target ) {
				continue;
			}
			if ( null === $best || version_compare( $version, (string) $best->current, '>' )
				|| ( $version === (string) $best->current && self::locale_rank( $offer, $locale ) < self::locale_rank( $best, $locale ) ) ) {
				$best = $offer;
			}
		}

		return $best;
	}

	/**
	 * How well an offer's language fits: the site's first, then en_US.
	 *
	 * @param object $offer  The offer.
	 * @param string $locale The site's language.
	 *
	 * @return int
	 */
	private static function locale_rank( object $offer, string $locale ): int {
		$language = (string) ( $offer->locale ?? '' );
		if ( $language === $locale ) {
			return 0;
		}

		return 'en_US' === $language ? 1 : 2;
	}

	/**
	 * The major.minor of a version: 6.9 of 6.9.3.
	 *
	 * @param string $version The version.
	 *
	 * @return string
	 */
	private static function major_minor( string $version ): string {
		return implode( '.', array_slice( explode( '.', $version ), 0, 2 ) );
	}

	/**
	 * The update WordPress offers for a plugin or theme, as an array, or
	 * null when it offers none.
	 *
	 * @param mixed  $transient The update_plugins or update_themes site transient.
	 * @param string $key       The plugin file or theme stylesheet.
	 *
	 * @return array|null
	 */
	private static function offer( $transient, string $key ): ?array {
		if ( ! is_object( $transient ) || ! isset( $transient->response ) || ! is_array( $transient->response ) || ! isset( $transient->response[ $key ] ) ) {
			return null;
		}
		$offer = $transient->response[ $key ];

		return is_object( $offer ) ? get_object_vars( $offer ) : ( is_array( $offer ) ? $offer : null );
	}

	/**
	 * Compare a version to update to, the one the job asks for or the one
	 * WordPress offers, with the installed one, as releases: the installed
	 * release itself changes nothing, and an older one is refused, as
	 * Scanfully never puts an older, possibly vulnerable, version in place of
	 * the one on the site.
	 *
	 * @param string $version  The version asked for or offered, or ''.
	 * @param string $previous The installed version.
	 * @param bool   $offered  Whether WordPress offers it; else the job asks for it.
	 * @param JobRun $run      The run.
	 * @param float  $started  When the action started.
	 * @param string $what     What is updated, for the message.
	 *
	 * @return array|null The result of a job with nothing to do, or null when the version is newer.
	 * @throws JobFailed When the version is older than the installed one.
	 */
	private static function against_installed( string $version, string $previous, bool $offered, JobRun $run, float $started, string $what ): ?array {
		if ( '' === $version ) {
			return null;
		}
		if ( self::same_version( $previous, $version ) ) {
			return self::partial( $previous, $previous, [ sprintf( '%s is at version %s already: nothing to do.', ucfirst( $what ), $previous ) ], $run, $started );
		}
		if ( self::older_version( $version, $previous ) ) {
			throw new JobFailed(
				'not_available',
				$offered
					? sprintf( 'WordPress offers version %1$s of %2$s, older than the installed %3$s: Scanfully never installs an older version.', $version, $what, $previous )
					: sprintf( '%1$s is at version %2$s, newer than %3$s: Scanfully never installs an older version.', ucfirst( $what ), $previous, $version ),
				self::partial( $previous, $previous, [], $run, $started )
			);
		}

		return null;
	}

	/**
	 * Check an offer against the version asked for: an explicit version must
	 * be the one offered, and the offer must come with a package.
	 *
	 * @param array|null $offer    The offer.
	 * @param string     $target   The version asked for, or ''.
	 * @param string     $previous The installed version.
	 * @param JobRun     $run      The run.
	 * @param float      $started  When the action started.
	 * @param string     $what     What is updated, for the message.
	 *
	 * @return void
	 * @throws JobFailed When the version asked for is not offered or has no package.
	 */
	private static function check_offer( ?array $offer, string $target, string $previous, JobRun $run, float $started, string $what ): void {
		$offered = (string) ( $offer['new_version'] ?? '' );
		if ( '' !== $target && ! self::same_version( $offered, $target ) ) {
			throw new JobFailed(
				'not_available',
				'' === $offered
					? sprintf( 'WordPress offers no update of %s to %s.', $what, $target )
					: sprintf( 'WordPress offers %s of %s, not %s.', $offered, $what, $target ),
				self::partial( $previous, $previous, [], $run, $started )
			);
		}
		if ( null !== $offer && '' !== $offered && empty( $offer['package'] ) ) {
			throw new JobFailed(
				'license',
				sprintf( 'WordPress knows version %s of %s but has no download for it: the update needs a license key or a sign-in the site does not have.', $offered, $what ),
				self::partial( $previous, $previous, [], $run, $started )
			);
		}
	}

	/**
	 * Switch a plugin on again when the upgrader switched it off: only when
	 * it was active before, is inactive now, and its files are known to be
	 * complete: the upgrade succeeded and they are the offered version, or
	 * they are the previous version (WordPress's rollback put the old files
	 * back). Returns a problem when the plugin stays off.
	 *
	 * @param string $file     The plugin file.
	 * @param bool   $active   Whether it was active before.
	 * @param bool   $network  Whether it was active network-wide.
	 * @param bool   $upgraded Whether the upgrader answered success.
	 * @param string $offered  The version offered.
	 * @param string $previous The version before.
	 * @param JobRun $run      The run.
	 *
	 * @return array{class: string, message: string}|null
	 */
	private static function restore_plugin( string $file, bool $active, bool $network, bool $upgraded, string $offered, string $previous, JobRun $run ): ?array {
		if ( ! $active || ( $network ? is_plugin_active_for_network( $file ) : is_plugin_active( $file ) ) ) {
			return null;
		}
		$version = self::plugin_version( $file );
		if ( '' === $version ) {
			return [
				'class'   => 'filesystem',
				'message' => 'The plugin\'s files are missing after the update, so it is no longer active.',
			];
		}
		// As releases: an update server may write 5.2 where the files say 5.2.0.
		if ( ! ( ( $upgraded && self::same_version( $version, $offered ) ) || self::same_version( $version, $previous ) ) ) {
			return [
				'class'   => 'package',
				'message' => $upgraded
					? sprintf( 'The plugin was switched off for the update, and its files now say version %s instead of %s, so Scanfully left it switched off.', $version, $offered )
					: sprintf( 'The plugin was switched off for the update and its files say version %s after the failed update, so Scanfully left it switched off.', $version ),
			];
		}
		$result = activate_plugin( $file, '', $network, true );
		if ( is_wp_error( $result ) ) {
			return [
				'class'   => 'other',
				'message' => 'The plugin was switched off for the update and could not be switched on again: ' . $result->get_error_message(),
			];
		}
		$run->log( 'Scanfully switched the plugin on again after the update, as it was active before.' );

		return null;
	}

	/**
	 * The problem of an update WordPress reported done whose files say
	 * another version.
	 *
	 * @param string $wanted The version asked for.
	 * @param string $after  The version now.
	 *
	 * @return array{class: string, message: string}
	 */
	private static function wrong_version( string $wanted, string $after ): array {
		return [
			'class'   => 'package',
			'message' => sprintf( 'WordPress reported the update done, but the files say version %s instead of %s.', '' === $after ? '(none)' : $after, $wanted ),
		];
	}
}
