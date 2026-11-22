<?php
/**
 * The Manage deletes class file.
 *
 * @package Scanfully
 */

namespace Scanfully\Manage;

use Scanfully\Main;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A JobFailed message is never printed: it is posted to the API as JSON, cleaned by Failure::clean(), and HTML escaping would garble it.

/**
 * The two delete actions of Scanfully Manage: a plugin and a theme, through
 * WordPress's own delete_plugins() and delete_theme(), so a plugin's
 * uninstall code runs and its translations go with it, as in WordPress's
 * admin.
 *
 * Only what is not in use is deleted, checked on the site when the job
 * runs (Scanfully checked it when the job was queued, and the site may have
 * changed since): a plugin that is switched on is refused as plugin_active,
 * a theme the site uses, or the parent of the theme it uses, as
 * theme_in_use. delete_plugins() removes a plugin's whole folder, so every
 * plugin in that folder counts: one that is switched on, on this site, for
 * the network or on any site of the network, refuses the delete. The
 * Scanfully plugin itself is never deleted by a job, nor a folder that holds
 * it. Software that is not on the site fails as not_installed.
 */
final class Deletes extends Action {

	/**
	 * Delete a plugin that is switched off, by its slug.
	 *
	 * @param array    $params The job's parameters: slug.
	 * @param callable $beat   Sends a heartbeat when one is due.
	 * @param JobRun   $run    The run.
	 *
	 * @return array The result.
	 * @throws JobFailed When the plugin is still there afterwards, or may not be deleted.
	 */
	public static function plugin( array $params, callable $beat, JobRun $run ): array {
		$started = microtime( true );
		$slug    = self::param( $params, 'slug', self::SLUG, true );
		self::prepare();

		$extra = [ 'slug' => $slug ];
		$file  = self::plugin_file( $slug );
		if ( null === $file ) {
			throw new JobFailed( 'not_installed', sprintf( 'The plugin "%s" is not installed on the site: Scanfully deleted nothing.', $slug ), self::partial( '', '', [], $run, $started, $extra ) );
		}
		$removed = self::removed_with( $file );
		foreach ( $removed as $one ) {
			if ( Main::is_own_plugin( $one ) ) {
				throw new JobFailed( 'not_supported', 'Scanfully never deletes its own plugin through a job: that would end Scanfully Manage on the site. Delete it in WordPress.' );
			}
		}
		$version = self::plugin_version( $file );
		$twin    = self::same_slug_elsewhere( $slug, $file );
		if ( null !== $twin ) {
			throw new JobFailed( 'not_supported', sprintf( 'Two plugins on the site have the slug "%1$s" (%2$s and %3$s), so Scanfully cannot tell which one to delete and deleted neither. Delete it in WordPress.', $slug, $file, $twin ), self::partial( $version, $version, [], $run, $started, $extra ) );
		}
		if ( is_plugin_active( $file ) || ( is_multisite() && is_plugin_active_for_network( $file ) ) ) {
			throw new JobFailed( 'plugin_active', 'The plugin is switched on, so Scanfully did not delete it. Switch it off first.', self::partial( $version, $version, [], $run, $started, $extra ) );
		}
		$neighbour = self::active_neighbour( $file, $removed );
		if ( null !== $neighbour ) {
			throw new JobFailed( 'plugin_active', sprintf( 'The plugin\'s folder also holds %s, which is switched on, and deleting the plugin removes the whole folder, so Scanfully did not delete it. Switch that plugin off first.', $neighbour ), self::partial( $version, $version, [], $run, $started, $extra ) );
		}
		$elsewhere = self::network_site_using(
			static function ( array $site ) use ( $file ): bool {
				foreach ( $site['active_plugins'] as $active ) {
					if ( self::removes( $file, $active ) ) {
						return true;
					}
				}
				return false;
			},
			$beat
		);
		if ( null !== $elsewhere ) {
			/* translators: %s: the address of a site of the network. */
			throw new JobFailed( 'plugin_active', sprintf( 'The plugin is switched on on %s, a site of the network, so Scanfully did not delete it. Switch it off there first.', $elsewhere ), self::partial( $version, $version, [], $run, $started, $extra ) );
		}
		self::connect_filesystem( 'delete' );

		try {
			$result = delete_plugins( [ $file ] );
		} catch ( \Throwable $e ) {
			$after = self::plugin_version( $file );
			throw new JobFailed(
				'fatal',
				'A PHP error stopped the delete (the plugin\'s uninstall code runs first): ' . $e->getMessage() . ( '' === $after ? '' : ' The plugin\'s files are still there.' ),
				self::partial( $version, $after, [], $run, $started, $extra )
			);
		}

		$folder = '.' === dirname( $file ) ? WP_PLUGIN_DIR . '/' . $file : WP_PLUGIN_DIR . '/' . dirname( $file );

		return self::deleted( $result, $folder, $version, 'plugin', $run, $started, $extra );
	}

	/**
	 * Whether a delete of a plugin file removes another plugin file (or the
	 * file itself): delete_plugins() removes the whole folder of a plugin in
	 * a folder, and only the file of a single-file plugin.
	 *
	 * @param string $file  The plugin file the delete is for, relative to the plugins folder.
	 * @param string $other Another plugin file, relative to the plugins folder.
	 *
	 * @return bool
	 */
	private static function removes( string $file, string $other ): bool {
		$folder = dirname( $file );
		$other  = str_replace( '\\', '/', $other );

		return '.' === $folder ? $other === $file : 0 === strpos( $other, $folder . '/' );
	}

	/**
	 * The plugin files WordPress lists that a delete of a plugin file
	 * removes, the file itself first.
	 *
	 * @param string $file The plugin file, relative to the plugins folder.
	 *
	 * @return string[]
	 */
	private static function removed_with( string $file ): array {
		$removed = [ $file ];
		foreach ( array_keys( get_plugins() ) as $other ) {
			$other = (string) $other;
			if ( $other !== $file && self::removes( $file, $other ) ) {
				$removed[] = $other;
			}
		}

		return $removed;
	}

	/**
	 * Another plugin file WordPress lists with the same slug that the delete
	 * would not remove (a single-file plugin and a folder of one name), or
	 * null: then the slug does not say which plugin the job is for.
	 *
	 * @param string $slug The slug.
	 * @param string $file The plugin file the slug found.
	 *
	 * @return string|null
	 */
	private static function same_slug_elsewhere( string $slug, string $file ): ?string {
		foreach ( array_keys( get_plugins() ) as $other ) {
			$other = (string) $other;
			if ( self::plugin_slug( $other ) === $slug && ! self::removes( $file, $other ) ) {
				return $other;
			}
		}

		return null;
	}

	/**
	 * Another plugin file the delete removes that is switched on, on this
	 * site or for the network, or null. The site's own list of active
	 * plugins is read too, for an active file WordPress does not list.
	 *
	 * @param string   $file    The plugin file the delete is for.
	 * @param string[] $removed The plugin files the delete removes.
	 *
	 * @return string|null
	 */
	private static function active_neighbour( string $file, array $removed ): ?string {
		foreach ( $removed as $other ) {
			if ( $other !== $file && ( is_plugin_active( $other ) || ( is_multisite() && is_plugin_active_for_network( $other ) ) ) ) {
				return $other;
			}
		}
		foreach ( (array) get_option( 'active_plugins', [] ) as $active ) {
			if ( is_string( $active ) && $active !== $file && self::removes( $file, $active ) ) {
				return $active;
			}
		}

		return null;
	}

	/**
	 * Delete a theme the site does not use, by its stylesheet.
	 *
	 * @param array    $params The job's parameters: stylesheet.
	 * @param callable $beat   Sends a heartbeat when one is due.
	 * @param JobRun   $run    The run.
	 *
	 * @return array The result.
	 * @throws JobFailed When the theme is still there afterwards, or may not be deleted.
	 */
	public static function theme( array $params, callable $beat, JobRun $run ): array {
		$started    = microtime( true );
		$stylesheet = self::param( $params, 'stylesheet', self::SLUG, true );
		self::prepare();

		$extra   = [ 'stylesheet' => $stylesheet ];
		$version = self::theme_version( $stylesheet );
		$folder  = get_theme_root( $stylesheet ) . '/' . $stylesheet;
		if ( '' === $version && ! is_dir( $folder ) ) {
			throw new JobFailed( 'not_installed', sprintf( 'The theme "%s" is not installed on the site: Scanfully deleted nothing.', $stylesheet ), self::partial( '', '', [], $run, $started, $extra ) );
		}
		if ( (string) get_option( 'stylesheet' ) === $stylesheet ) {
			throw new JobFailed( 'theme_in_use', 'The site uses the theme, so Scanfully did not delete it. Switch to another theme first.', self::partial( $version, $version, [], $run, $started, $extra ) );
		}
		if ( (string) get_option( 'template' ) === $stylesheet ) {
			throw new JobFailed( 'theme_in_use', 'The theme is the parent of the theme the site uses, so Scanfully did not delete it.', self::partial( $version, $version, [], $run, $started, $extra ) );
		}
		$elsewhere = self::network_site_using(
			static function ( array $site ) use ( $stylesheet ): bool {
				return $site['stylesheet'] === $stylesheet || $site['template'] === $stylesheet;
			},
			$beat
		);
		if ( null !== $elsewhere ) {
			throw new JobFailed( 'theme_in_use', sprintf( '%s, a site of the network, uses the theme or a child of it, so Scanfully did not delete it.', $elsewhere ), self::partial( $version, $version, [], $run, $started, $extra ) );
		}
		self::connect_filesystem( 'delete' );

		try {
			$result = delete_theme( $stylesheet );
		} catch ( \Throwable $e ) {
			throw new JobFailed( 'fatal', 'A PHP error stopped the delete: ' . $e->getMessage(), self::partial( $version, self::theme_version( $stylesheet ), [], $run, $started, $extra ) );
		}

		return self::deleted( $result, $folder, $version, 'theme', $run, $started, $extra );
	}

	/**
	 * On a multisite network, the address of the first other site of the
	 * network for which uses() is true, or null; on a single site always
	 * null. Every site counts, archived, spam and deleted ones too: they can
	 * come back.
	 *
	 * @param callable $uses Whether a site uses the software, given its options (site_options()).
	 * @param callable $beat Sends a heartbeat when one is due.
	 *
	 * @return string|null
	 */
	private static function network_site_using( callable $uses, callable $beat ): ?string {
		if ( ! \Scanfully\Connect\Network::multisite() ) {
			return null;
		}
		$current = get_current_blog_id();
		for ( $offset = 0; ; $offset += 500 ) {
			$sites = get_sites(
				[
					'fields' => 'ids',
					'number' => 500,
					'offset' => $offset,
				]
			);
			foreach ( $sites as $site ) {
				if ( (int) $site !== $current && $uses( self::site_options( (int) $site ) ) ) {
					return (string) get_home_url( (int) $site );
				}
			}
			// A large network takes a while: the job keeps its lease.
			$beat();
			if ( count( $sites ) < 500 ) {
				return null;
			}
		}
	}

	/**
	 * What a delete checks of a site of the network, read straight from its
	 * options table: switching to every site would load each one's options
	 * into memory.
	 *
	 * @param int $site The site id.
	 *
	 * @return array{active_plugins: string[], stylesheet: string, template: string}
	 */
	private static function site_options( int $site ): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Three options of every site of a network, once per delete.
			"SELECT option_name, option_value FROM {$wpdb->get_blog_prefix( $site )}options WHERE option_name IN ('active_plugins', 'stylesheet', 'template')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table prefix of a site id.
			ARRAY_A
		);
		$options = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$options[ (string) $row['option_name'] ] = (string) $row['option_value'];
		}
		$active = isset( $options['active_plugins'] ) ? maybe_unserialize( $options['active_plugins'] ) : [];

		return [
			'active_plugins' => is_array( $active ) ? array_values( array_map( 'strval', $active ) ) : [],
			'stylesheet'     => $options['stylesheet'] ?? '',
			'template'       => $options['template'] ?? '',
		];
	}

	/**
	 * The result of a delete, checked: WordPress reported no error and the
	 * folder is gone.
	 *
	 * @param mixed  $result   What delete_plugins() or delete_theme() answered.
	 * @param string $folder   The software's folder (or a single-file plugin's file).
	 * @param string $previous The version before.
	 * @param string $kind     plugin or theme.
	 * @param JobRun $run      The run.
	 * @param float  $started  When the action started.
	 * @param array  $extra    The slug or stylesheet.
	 *
	 * @return array
	 * @throws JobFailed When the delete did not happen.
	 */
	private static function deleted( $result, string $folder, string $previous, string $kind, JobRun $run, float $started, array $extra ): array {
		clearstatcache( true, $folder );
		$gone = ! file_exists( $folder );
		if ( is_wp_error( $result ) ) {
			$failure = Failure::of( $result );
			throw new JobFailed( $failure['class'], sprintf( 'WordPress did not delete the %s: %s', $kind, $failure['message'] ), self::partial( $previous, $gone ? '' : $previous, [], $run, $started, $extra ) );
		}
		if ( ! $gone ) {
			throw new JobFailed( 'filesystem', sprintf( 'WordPress did not delete the %s: its files are still there.', $kind ), self::partial( $previous, $previous, [], $run, $started, $extra ) );
		}

		return self::partial( $previous, '', [ sprintf( 'WordPress deleted the %s.', $kind ) ], $run, $started, $extra );
	}
}
