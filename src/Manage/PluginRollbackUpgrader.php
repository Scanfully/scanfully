<?php
/**
 * The Manage plugin rollback upgrader class file.
 *
 * @package Scanfully
 */

namespace Scanfully\Manage;

/**
 * WordPress's plugin upgrader with one more method, rollback(): it puts a
 * package of an older version of an installed plugin in place of it, the way
 * upgrade() puts the version WordPress's update check offers. Same folder,
 * same settings, the plugin switched off and on as an update does, and
 * WordPress's temporary backup (since WordPress 6.3), which puts the old
 * folder back when the replace fails. WordPress reports it as an update, so
 * the update event names both versions.
 *
 * WordPress's install() with overwrite_package would also replace the
 * plugin, but keeps no temporary backup, does not switch the plugin off and
 * on, and reports an install: it is never used for this.
 *
 * Only loaded after WordPress's upgrader classes (Action::load()).
 */
final class PluginRollbackUpgrader extends \Plugin_Upgrader {

	use RollbackUpgrade;

	/**
	 * Put a package of an installed plugin in place of it, as upgrade() does
	 * (WordPress 7.1, Plugin_Upgrader::upgrade()) without reading the update
	 * offer: the same filters, the same hook extras with action update and
	 * the temporary backup, plus WordPress's check_package(), which refuses a
	 * package whose Requires PHP or Requires at least the site does not meet,
	 * and the check that the package is this plugin at the version asked for.
	 *
	 * @param string $plugin  The plugin file, relative to the plugins folder.
	 * @param string $package The package: a URL, or a local file.
	 * @param array  $args    clear_update_cache (default true), and version: the version the package must be ('' for any).
	 *
	 * @return bool|\WP_Error True when the package is in place, false or an error otherwise.
	 */
	public function rollback( $plugin, $package, $args = [] ) {
		$parsed_args = wp_parse_args(
			$args,
			[
				'clear_update_cache' => true,
				'version'            => '',
			]
		);

		$this->init();
		$this->upgrade_strings();
		$before = $this->start_rollback( dirname( (string) $plugin ), (string) $parsed_args['version'] );

		add_filter( 'upgrader_pre_install', [ $this, 'deactivate_plugin_before_upgrade' ], 10, 2 );
		add_filter( 'upgrader_pre_install', [ $this, 'active_before' ], 10, 2 );
		add_filter( 'upgrader_clear_destination', [ $this, 'delete_old_plugin' ], 10, 4 );
		add_filter( 'upgrader_post_install', [ $this, 'active_after' ], 10, 2 );
		add_filter( 'upgrader_source_selection', [ $this, 'check_package' ] );
		add_filter( 'upgrader_source_selection', [ $this, 'check_rollback_package' ], PHP_INT_MAX, 2 );
		add_filter( 'upgrader_package_options', [ $this, 'name_rollback_version' ], 100 );
		if ( $parsed_args['clear_update_cache'] ) {
			// Clear cache so wp_update_plugins() knows about the version now in place.
			add_action( 'upgrader_process_complete', 'wp_clean_plugins_cache', 9, 0 );
		}

		$this->run(
			[
				'package'           => $package,
				'destination'       => WP_PLUGIN_DIR,
				'clear_destination' => true,
				'clear_working'     => true,
				'hook_extra'        => [
					'plugin'      => $plugin,
					'type'        => 'plugin',
					'action'      => 'update',
					'temp_backup' => [
						'slug' => dirname( (string) $plugin ),
						'src'  => WP_PLUGIN_DIR,
						'dir'  => 'plugins',
					],
				],
			]
		);

		remove_action( 'upgrader_process_complete', 'wp_clean_plugins_cache', 9 );
		remove_filter( 'upgrader_pre_install', [ $this, 'deactivate_plugin_before_upgrade' ] );
		remove_filter( 'upgrader_pre_install', [ $this, 'active_before' ] );
		remove_filter( 'upgrader_clear_destination', [ $this, 'delete_old_plugin' ] );
		remove_filter( 'upgrader_post_install', [ $this, 'active_after' ] );
		remove_filter( 'upgrader_source_selection', [ $this, 'check_package' ] );
		remove_filter( 'upgrader_source_selection', [ $this, 'check_rollback_package' ], PHP_INT_MAX );
		remove_filter( 'upgrader_package_options', [ $this, 'name_rollback_version' ], 100 );
		$this->end_rollback( $before, (string) $package );

		if ( ! $this->result || is_wp_error( $this->result ) ) {
			return $this->result;
		}

		// Force refresh of plugin update information.
		wp_clean_plugins_cache( $parsed_args['clear_update_cache'] );

		return true;
	}

	/**
	 * The version of the package WordPress's check_package() read.
	 *
	 * @return string
	 */
	protected function rollback_package_version(): string {
		return (string) ( $this->new_plugin_data['Version'] ?? '' );
	}

	/**
	 * What is rolled back, for the messages.
	 *
	 * @return string
	 */
	protected function rollback_kind(): string {
		return 'plugin';
	}
}
