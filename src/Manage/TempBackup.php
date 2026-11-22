<?php
/**
 * The Manage temporary backup class file.
 *
 * @package Scanfully
 */

namespace Scanfully\Manage;

/**
 * WordPress's temporary backup of a plugin or theme while its upgrader
 * replaces it (since WordPress 6.3): the upgrader moves the folder to
 * wp-content/upgrade-temp-backup/plugins/<slug> or .../themes/<stylesheet>
 * before it puts the new files in place, puts it back when that fails, and
 * deletes it when the request ends. Until then Scanfully can put it back
 * itself, after a change that left the site broken, or delete it as soon as
 * it is not needed.
 *
 * Every file operation goes through WordPress's filesystem, as the upgrader's
 * own, so it works wherever the upgrader does.
 */
final class TempBackup {

	/**
	 * The folders of the temporary backup, by kind.
	 */
	public const DIRS = [ 'plugins', 'themes' ];

	/**
	 * The backup's folder on this server, for a check without WordPress's
	 * filesystem.
	 *
	 * @param string $dir  plugins or themes.
	 * @param string $slug The plugin folder or theme stylesheet.
	 *
	 * @return string
	 */
	public static function local( string $dir, string $slug ): string {
		return rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/upgrade-temp-backup/' . $dir . '/' . $slug;
	}

	/**
	 * Whether WordPress's backup of a plugin or theme is there.
	 *
	 * @param string $dir  plugins or themes.
	 * @param string $slug The plugin folder or theme stylesheet.
	 *
	 * @return bool
	 */
	public static function exists( string $dir, string $slug ): bool {
		global $wp_filesystem;
		if ( is_object( $wp_filesystem ) ) {
			return (bool) $wp_filesystem->is_dir( self::remote( $dir, $slug ) );
		}
		$local = self::local( $dir, $slug );
		clearstatcache( true, $local );

		return is_dir( $local );
	}

	/**
	 * Put WordPress's backup back in place of the plugin or theme, as
	 * WordPress does when a change fails.
	 *
	 * @param string $dir  plugins or themes.
	 * @param string $slug The plugin folder or theme stylesheet.
	 * @param string $root The folder it belongs in: WP_PLUGIN_DIR, or the theme's root.
	 *
	 * @return string|null What went wrong; null when the backup is back.
	 */
	public static function restore( string $dir, string $slug, string $root ): ?string {
		global $wp_filesystem;
		if ( ! is_object( $wp_filesystem ) || ! function_exists( 'move_dir' ) ) {
			return 'this WordPress version keeps no backup during an update';
		}
		$src  = self::remote( $dir, $slug );
		$dest = trailingslashit( (string) $wp_filesystem->find_folder( $root ) ) . $slug;
		if ( ! $wp_filesystem->is_dir( $src ) ) {
			return 'WordPress\'s backup of it is not there';
		}
		if ( $wp_filesystem->is_dir( $dest ) && ! $wp_filesystem->delete( $dest, true ) ) {
			return 'the files in its place could not be removed';
		}
		$moved = move_dir( $src, $dest, true );
		if ( is_wp_error( $moved ) ) {
			return 'the backup could not be moved back: ' . $moved->get_error_message();
		}
		if ( function_exists( 'wp_opcache_invalidate_directory' ) ) {
			wp_opcache_invalidate_directory( rtrim( $root, '/\\' ) . '/' . $slug );
		}

		return null;
	}

	/**
	 * Delete WordPress's backup of a plugin or theme now, instead of when the
	 * request ends.
	 *
	 * @param string $dir  plugins or themes.
	 * @param string $slug The plugin folder or theme stylesheet.
	 *
	 * @return string|null What went wrong; null when it is gone (or was never there).
	 */
	public static function remove( string $dir, string $slug ): ?string {
		global $wp_filesystem;
		if ( ! is_object( $wp_filesystem ) ) {
			return 'WordPress\'s filesystem is not connected';
		}
		$path = self::remote( $dir, $slug );
		if ( ! $wp_filesystem->exists( $path ) ) {
			return null;
		}
		if ( ! $wp_filesystem->delete( $path, true ) ) {
			return 'it could not be deleted';
		}

		return null;
	}

	/**
	 * The backup's folder as WordPress's filesystem names it.
	 *
	 * @param string $dir  plugins or themes.
	 * @param string $slug The plugin folder or theme stylesheet.
	 *
	 * @return string
	 */
	private static function remote( string $dir, string $slug ): string {
		global $wp_filesystem;

		return trailingslashit( (string) $wp_filesystem->wp_content_dir() ) . 'upgrade-temp-backup/' . $dir . '/' . $slug;
	}
}
