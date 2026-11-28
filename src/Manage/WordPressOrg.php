<?php
/**
 * The Manage wordpress.org lookup class file.
 *
 * @package Scanfully
 */

namespace Scanfully\Manage;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A JobFailed message is never printed: it is posted to the API as JSON, cleaned by Failure::clean(), and HTML escaping would garble it.

/**
 * The package of a plugin or theme version on wordpress.org, for the actions
 * that put one in place (installs and rollbacks): WordPress's own
 * plugins_api() or themes_api() names it, never a URL from the job. The
 * version is looked up by its exact key in wordpress.org's version list,
 * trunk is never taken, and the download must be on wordpress.org and over
 * HTTPS, whatever a plugin hooking those functions answers.
 */
final class WordPressOrg {

	/**
	 * The package of a plugin or theme on wordpress.org, for the version
	 * asked for or the newest.
	 *
	 * @param string $kind    plugin or theme.
	 * @param string $slug    The slug.
	 * @param string $version The version asked for, or '' for the newest.
	 *
	 * @return array{package: string, version: string}
	 * @throws JobFailed When wordpress.org has no such software or version, or cannot be reached, or names a download Scanfully does not take.
	 */
	public static function package( string $kind, string $slug, string $version ): array {
		$args = [
			'slug'   => $slug,
			'fields' => [
				'versions'          => true,
				'sections'          => false,
				'description'       => false,
				'short_description' => false,
				'reviews'           => false,
				'banners'           => false,
				'icons'             => false,
				'screenshots'       => false,
				'tags'              => false,
				'contributors'      => false,
				'ratings'           => false,
				'downloaded'        => false,
				'active_installs'   => false,
			],
		];
		if ( 'plugin' === $kind ) {
			if ( ! function_exists( 'plugins_api' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
			}
			$info = plugins_api( 'plugin_information', $args );
		} else {
			if ( ! function_exists( 'themes_api' ) ) {
				require_once ABSPATH . 'wp-admin/includes/theme.php';
			}
			$info = themes_api( 'theme_information', $args );
		}
		if ( is_wp_error( $info ) ) {
			$message = $info->get_error_message();
			$class   = Failure::class_of( (string) $info->get_error_code(), $message );
			if ( 'timeout' !== $class ) {
				$class = false !== stripos( $message, 'not found' ) ? 'not_available' : 'package';
			}
			throw new JobFailed( $class, sprintf( 'wordpress.org gave no package for the %s "%s": %s', $kind, $slug, Failure::clean( $message ) ) );
		}
		$info     = is_object( $info ) ? get_object_vars( $info ) : ( is_array( $info ) ? $info : [] );
		$latest   = (string) ( $info['version'] ?? '' );
		$versions = isset( $info['versions'] ) && ( is_array( $info['versions'] ) || is_object( $info['versions'] ) ) ? (array) $info['versions'] : [];

		$wanted  = '' === $version ? $latest : $version;
		$package = '';
		if ( 'trunk' !== $wanted && '' !== $wanted ) {
			$package = $wanted === $latest ? (string) ( $info['download_link'] ?? '' ) : (string) ( $versions[ $wanted ] ?? '' );
		}
		if ( '' === $package || 1 !== preg_match( '#^https?://#i', $package ) ) {
			throw new JobFailed(
				'not_available',
				'' === $version
					? sprintf( 'wordpress.org offers no download of the %s "%s".', $kind, $slug )
					: sprintf( 'wordpress.org offers no version %s of the %s "%s".', $version, $kind, $slug )
			);
		}
		// A plugin hooking plugins_api() or themes_api() must not turn a
		// wordpress.org download into a download from elsewhere.
		$host = self::host( $package );
		if ( 'wordpress.org' !== $host && ! self::ends_with( $host, '.wordpress.org' ) ) {
			throw new JobFailed( 'package', sprintf( 'WordPress named a download of the %s "%s" on %s instead of wordpress.org, so Scanfully did not install it (a plugin on the site may change where installs come from).', $kind, $slug, '' === $host ? 'an unknown host' : $host ) );
		}
		// WordPress asks wordpress.org over plain HTTP when HTTPS fails, and
		// its download signature check lets an unsigned package through: only
		// a download over HTTPS proves the package is wordpress.org's.
		if ( 1 !== preg_match( '#^https://#i', $package ) ) {
			throw new JobFailed( 'package', sprintf( 'WordPress named a download of the %s "%s" over plain HTTP instead of HTTPS, so Scanfully did not install it (the site may not reach wordpress.org over HTTPS).', $kind, $slug ) );
		}

		return [
			'package' => $package,
			'version' => $wanted,
		];
	}

	/**
	 * The host of a URL, for a result's source.
	 *
	 * @param string $url The URL.
	 *
	 * @return string
	 */
	public static function host( string $url ): string {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}

	/**
	 * Whether a string ends with another.
	 *
	 * @param string $haystack The string.
	 * @param string $needle   The end.
	 *
	 * @return bool
	 */
	private static function ends_with( string $haystack, string $needle ): bool {
		return strlen( $haystack ) >= strlen( $needle ) && substr( $haystack, -strlen( $needle ) ) === $needle;
	}
}
