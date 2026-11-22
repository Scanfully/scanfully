<?php
/**
 * The Manage rollback upgrade trait file.
 *
 * @package Scanfully
 */

namespace Scanfully\Manage;

/**
 * What the two upgraders that put an older version of an installed plugin or
 * theme in place share (PluginRollbackUpgrader, ThemeRollbackUpgrader): the
 * check that the package is that plugin or theme, before WordPress moves
 * anything, and the clean-up of what the run unpacked.
 *
 * Only used by classes that extend WordPress's upgraders, loaded after them
 * (Action::load()).
 */
trait RollbackUpgrade {

	/**
	 * The folder the package must unpack to, while rollback() runs.
	 *
	 * @var string
	 */
	private string $rollback_folder = '';

	/**
	 * The version the package must be, or '' for any, while rollback() runs.
	 *
	 * @var string
	 */
	private string $rollback_version = '';

	/**
	 * The working folders the run unpacked the package to.
	 *
	 * @var string[]
	 */
	private array $rollback_working = [];

	/**
	 * The version of the package WordPress's check_package() read.
	 *
	 * @return string
	 */
	abstract protected function rollback_package_version(): string;

	/**
	 * What is rolled back, for the messages: plugin or theme.
	 *
	 * @return string
	 */
	abstract protected function rollback_kind(): string;

	/**
	 * Refuse a package that is not the plugin or theme being rolled back:
	 * one that unpacks to another folder (WordPress would put it next to the
	 * installed one, and the installed one would go with the temporary
	 * backup), or that is another version than the one asked for. Hooked to
	 * upgrader_source_selection last, after WordPress's own check_package()
	 * and after any plugin that changes the folder, and before WordPress
	 * moves anything: a package refused here changes nothing on the site.
	 *
	 * @param string|\WP_Error $source        The unpacked package's folder, or an error.
	 * @param string           $remote_source The working folder WordPress unpacked it in.
	 *
	 * @return string|\WP_Error
	 */
	public function check_rollback_package( $source, $remote_source = '' ) {
		if ( is_string( $remote_source ) && '' !== $remote_source ) {
			$this->rollback_working[] = $remote_source;
		}
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$folder = basename( untrailingslashit( (string) $source ) );
		if ( $folder !== $this->rollback_folder ) {
			return new \WP_Error(
				'package_other_folder',
				sprintf( 'The package unpacks to the folder "%1$s", not "%2$s", the folder of the installed %3$s, so WordPress did not put it in place.', $folder, $this->rollback_folder, $this->rollback_kind() )
			);
		}
		$version = $this->rollback_package_version();
		if ( '' !== $this->rollback_version && ! Action::same_version( $version, $this->rollback_version ) ) {
			return new \WP_Error(
				'package_other_version',
				sprintf( 'The package is version %1$s of the %2$s, not %3$s, so WordPress did not put it in place.', '' === $version ? '(none)' : $version, $this->rollback_kind(), $this->rollback_version )
			);
		}

		return $source;
	}

	/**
	 * Name the version the rollback puts in place in the hook extras, where
	 * the plugin's failed update event reads the version an update was
	 * going to (Events\Controller::remember_update_item() reads it from
	 * WordPress's update offer, which names a newer one). Hooked to
	 * upgrader_package_options after that.
	 *
	 * @param mixed $options The upgrader package options.
	 *
	 * @return mixed
	 */
	public function name_rollback_version( $options ) {
		if ( '' !== $this->rollback_version && is_array( $options ) && isset( $options['hook_extra'] ) && is_array( $options['hook_extra'] ) ) {
			$options['hook_extra']['scanfully_new_version'] = $this->rollback_version;
		}

		return $options;
	}

	/**
	 * Get ready for a rollback: the folder and version the package must
	 * have, and what wp-content/upgrade holds now.
	 *
	 * @param string $folder  The installed plugin's folder or theme's stylesheet.
	 * @param string $version The version the package must be, or ''.
	 *
	 * @return string[]|null The names in wp-content/upgrade, or null when they cannot be read.
	 */
	private function start_rollback( string $folder, string $version ): ?array {
		$this->rollback_folder  = $folder;
		$this->rollback_version = $version;
		$this->rollback_working = [];

		// WordPress's update messages speak of the update and the latest
		// version; a rollback puts an older one in place.
		$this->strings['downloading_package'] = sprintf( 'Downloading the older version from %s&#8230;', '<span class="code pre">%s</span>' );
		$this->strings['unpack_package']      = 'Unpacking the older version&#8230;';
		$this->strings['installing_package']  = 'Installing the older version&#8230;';
		$this->strings['remove_old']          = sprintf( 'Removing the installed version of the %s&#8230;', $this->rollback_kind() );
		$this->strings['process_success']     = sprintf( 'The older version of the %s is in place.', $this->rollback_kind() );
		$this->strings['process_failed']      = sprintf( 'The rollback of the %s failed.', $this->rollback_kind() );

		return $this->upgrade_entries();
	}

	/**
	 * Remove what the run left in wp-content/upgrade: WordPress clears its
	 * working folder after it put a package in place, but not when it
	 * refused the package, and that folder holds the older version's files,
	 * which must not stay where a browser might reach them. Only what this
	 * run made goes: the working folders the package check saw, and new
	 * entries named after this package. Another update running at the same
	 * time unpacks in the same folder, and its files stay.
	 *
	 * @param string[]|null $before  The names in wp-content/upgrade before the run, or null when unknown.
	 * @param string        $package The package: a URL, or a local file.
	 *
	 * @return void
	 */
	private function end_rollback( ?array $before, string $package ): void {
		global $wp_filesystem;
		if ( ! is_object( $wp_filesystem ) ) {
			return;
		}
		$paths = $this->rollback_working;
		$base  = self::working_name( $package );
		if ( null !== $before && '' !== $base ) {
			$folder = trailingslashit( (string) $wp_filesystem->wp_content_dir() ) . 'upgrade/';
			foreach ( (array) $this->upgrade_entries() as $name ) {
				if ( ! in_array( $name, $before, true ) && ( $name === $base || 0 === strpos( $name, $base . '-' ) ) ) {
					$paths[] = $folder . $name;
				}
			}
		}
		foreach ( array_unique( $paths ) as $path ) {
			if ( $wp_filesystem->exists( $path ) ) {
				$wp_filesystem->delete( $path, true );
			}
		}
	}

	/**
	 * The name WordPress gives a package's working folder in
	 * wp-content/upgrade, before any suffix: the package file's name without
	 * .tmp and .zip (WP_Upgrader::unpack_package()). A download is saved
	 * first under the URL's file name without its extension, followed by a
	 * dash, random letters and, when that name is taken, a number
	 * (wp_tempnam()), so its working folder starts with that name and a dash.
	 *
	 * @param string $package The package: a URL, or a local file.
	 *
	 * @return string
	 */
	private static function working_name( string $package ): string {
		if ( 1 === preg_match( '#^(https?|ftp)://#i', $package ) ) {
			return (string) preg_replace( '/\.[^.]*$/', '', basename( (string) wp_parse_url( $package, PHP_URL_PATH ) ) );
		}

		return basename( basename( $package, '.tmp' ), '.zip' );
	}

	/**
	 * The names in wp-content/upgrade.
	 *
	 * @return string[]|null Null when WordPress's filesystem is not connected.
	 */
	private function upgrade_entries(): ?array {
		global $wp_filesystem;
		if ( ! is_object( $wp_filesystem ) ) {
			return null;
		}
		$list = $wp_filesystem->dirlist( trailingslashit( (string) $wp_filesystem->wp_content_dir() ) . 'upgrade/' );

		return is_array( $list ) ? array_map( 'strval', array_keys( $list ) ) : [];
	}
}
