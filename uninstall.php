<?php
/**
 * Uninstall cleanup.
 *
 * Runs when the plugin is deleted from the Plugins screen. Revokes the site's
 * API tokens (and on a multisite network the network connection's), unless
 * this is a copy of the site, then removes everything the plugin stored:
 * options and transients (including the API tokens and the WooCheckout probe
 * secret), Scanfully's Action Scheduler jobs, the WooCheckout probe user, and
 * the encrypted backups of plugins and themes with their key.
 *
 * The plugin itself is not loaded during uninstall, so this file only uses
 * WordPress functions and literal names instead of the plugin's classes.
 *
 * @package Scanfully
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove Scanfully's data from the current site.
 *
 * @return void
 */
function scanfully_uninstall_site(): void {
	scanfully_uninstall_revoke_tokens();
	scanfully_uninstall_probe_user();
	scanfully_uninstall_scheduled_actions();
	scanfully_uninstall_options();
}

/**
 * Ask the API to revoke the site's tokens before they are deleted below, so a
 * copy of them stops working too. Mirrors Connect\Controller::revoke_tokens():
 * best effort with a short timeout, and never blocks the uninstall.
 *
 * A copy of the site (a staging copy, a restored backup) revokes nothing: its
 * tokens are the original site's, whose connection keeps working. As
 * Connect\Address::moved(), the address the site was connected from is
 * compared with the home option.
 *
 * @return void
 */
function scanfully_uninstall_revoke_tokens(): void {
	if ( scanfully_uninstall_moved( (string) get_option( 'scanfully_connect_address', '' ), (string) get_option( 'home', '' ) ) ) {
		return;
	}
	scanfully_uninstall_revoke(
		(string) get_option( 'scanfully_connect_site_id', '' ),
		(string) get_option( 'scanfully_connect_access_token', '' ),
		(string) get_option( 'scanfully_connect_refresh_token', '' )
	);
}

/**
 * Whether a connection's site runs at another address than the one it was
 * connected from, as Connect\Address::moved() decides it without the plugin's
 * classes: the stored SHA-256 of the address (before 2.0 the address itself,
 * already normalized) against that of the home option, in the same form. No
 * stored address (a connection from before addresses were stored) is the
 * site itself.
 *
 * @param string $stored The connection's stored address.
 * @param string $home   The home option as stored.
 *
 * @return bool
 */
function scanfully_uninstall_moved( string $stored, string $home ): bool {
	if ( '' === $stored ) {
		return false;
	}
	$stored_hash = 1 === preg_match( '/^[0-9a-f]{64}$/D', $stored ) ? $stored : hash( 'sha256', $stored );

	return ! hash_equals( $stored_hash, hash( 'sha256', scanfully_uninstall_normalize_address( $home ) ) );
}

/**
 * An address in the form the plugin stores (Connect\Address::normalize()):
 * host, port when there is one, and path, lowercased, without the scheme and
 * without a trailing slash.
 *
 * @param string $url The address.
 *
 * @return string The normalized address, or '' when it has no host.
 */
function scanfully_uninstall_normalize_address( string $url ): string {
	$parts = wp_parse_url( trim( $url ) );
	if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || '' === $parts['host'] ) {
		return '';
	}
	$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
	$path = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';

	return strtolower( $parts['host'] . $port . $path );
}

/**
 * Ask the API to revoke a connection's tokens: a site's own, or a network's.
 *
 * The API refuses an access token that expired, while the refresh token
 * would keep working there: when the revoke is not confirmed, the refresh
 * token is revoked at the OAuth server instead (RFC 7009), which ends the
 * connection too. The tokens are deleted afterwards whatever the outcome.
 *
 * @param string $site_id       The connection's Scanfully site id.
 * @param string $access_token  Its access token.
 * @param string $refresh_token Its refresh token.
 *
 * @return void
 */
function scanfully_uninstall_revoke( string $site_id, string $access_token, string $refresh_token ): void {
	$api_url = (string) apply_filters( 'scanfully_api_url', 'https://api.scanfully.com/v1' );

	if ( '' !== $site_id && '' !== $access_token ) {
		// Say the plugin was deleted, and by whom, so the site's owner learns
		// why it stopped reporting.
		$resp = wp_remote_post(
			$api_url . '/sites/' . rawurlencode( $site_id ) . '/connect/revoke',
			[
				'headers'     => [
					'Authorization' => sprintf( 'Bearer %s', $access_token ),
					'Content-Type'  => 'application/json',
				],
				'body'        => wp_json_encode(
					[
						'reason' => 'uninstalled',
						'by'     => scanfully_uninstall_user_name(),
					]
				),
				'timeout'     => 5,
				'blocking'    => true,
				'httpversion' => '1.0',
				'sslverify'   => (bool) apply_filters( 'scanfully_sslverify', true ),
			]
		);
		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( $code >= 200 && $code < 300 ) {
			return;
		}
	}

	if ( '' === $refresh_token ) {
		return;
	}
	// The same request the plugin's OAuth class sends to revoke a token.
	wp_remote_post(
		scanfully_uninstall_oauth_url( $api_url ) . '/oauth/revoke',
		[
			'headers'     => [ 'Content-Type' => 'application/x-www-form-urlencoded' ],
			'body'        => [
				'token'           => $refresh_token,
				'token_type_hint' => 'refresh_token',
				'client_id'       => 'wordpress-plugin',
			],
			'timeout'     => 5,
			'blocking'    => true,
			'httpversion' => '1.0',
			'sslverify'   => (bool) apply_filters( 'scanfully_sslverify', true ),
		]
	);
}

/**
 * The address of Scanfully's OAuth server, as Main::get_oauth_url(): the
 * origin of the API address.
 *
 * @param string $api_url The API address.
 *
 * @return string
 */
function scanfully_uninstall_oauth_url( string $api_url ): string {
	$parts  = wp_parse_url( $api_url );
	$origin = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

	return (string) apply_filters( 'scanfully_oauth_url', $origin );
}

/**
 * The display name of the user who deletes the plugin, safe to send: as
 * Events\Event::safe_display_name(), a name that holds an @ is replaced by
 * the user's first and last name, or left empty, so no email address leaves
 * the site.
 *
 * @return string
 */
function scanfully_uninstall_user_name(): string {
	$user = wp_get_current_user();
	$name = trim( (string) $user->display_name );
	if ( false === strpos( $name, '@' ) ) {
		return $name;
	}
	$name = trim( $user->first_name . ' ' . $user->last_name );

	return false === strpos( $name, '@' ) ? $name : '';
}

/**
 * Delete the WooCheckout probe user, but only when it is still the account the
 * plugin created: a `scanfully_probe` login, an @scanfully.invalid email and
 * only the customer role. Any other account is left alone.
 *
 * @return void
 */
function scanfully_uninstall_probe_user(): void {
	$user_id = (int) get_option( 'scanfully_woocheckout_probe_user_id', 0 );
	if ( $user_id <= 0 ) {
		return;
	}

	$user = get_userdata( $user_id );
	if ( ! $user instanceof WP_User ) {
		return;
	}

	$is_probe_user = ( 'scanfully_probe' === $user->user_login || 0 === strpos( $user->user_login, 'scanfully_probe_' ) )
		&& '@scanfully.invalid' === substr( $user->user_email, -strlen( '@scanfully.invalid' ) )
		&& [ 'customer' ] === array_values( $user->roles );
	if ( ! $is_probe_user ) {
		return;
	}

	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $user_id );
}

/**
 * Delete Scanfully's Action Scheduler jobs and their logs.
 *
 * Action Scheduler isn't loaded during uninstall, so its tables are cleaned
 * directly. Other plugins' jobs are untouched: only the `scanfully` group is
 * removed.
 *
 * @return void
 */
function scanfully_uninstall_scheduled_actions(): void {
	global $wpdb;

	$actions = $wpdb->prefix . 'actionscheduler_actions';
	$groups  = $wpdb->prefix . 'actionscheduler_groups';
	$logs    = $wpdb->prefix . 'actionscheduler_logs';

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Action Scheduler tables have no API during uninstall; table names come from $wpdb->prefix.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $actions ) ) ) !== $actions
		|| $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $groups ) ) ) !== $groups
	) {
		return;
	}

	$group_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT group_id FROM {$groups} WHERE slug = %s", 'scanfully' ) );
	if ( $group_id <= 0 ) {
		return;
	}

	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $logs ) ) ) === $logs ) {
		$wpdb->query(
			$wpdb->prepare(
				"DELETE logs FROM {$logs} logs INNER JOIN {$actions} actions ON actions.action_id = logs.action_id WHERE actions.group_id = %d",
				$group_id
			)
		);
	}
	$wpdb->delete( $actions, [ 'group_id' => $group_id ], [ '%d' ] );
	$wpdb->delete( $groups, [ 'group_id' => $group_id ], [ '%d' ] );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// Action Scheduler 4.1+ caches group ids for ten minutes. Drop the cached id
	// so jobs scheduled after a reinstall create the group again instead of
	// pointing at the deleted row.
	wp_cache_delete( 'scanfully', 'action_scheduler_groups' );
}

/**
 * Delete every Scanfully option and transient. All of them start with
 * `scanfully_`.
 *
 * @return void
 */
function scanfully_uninstall_options(): void {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-off lookup of the plugin's own option names during uninstall.
	$names = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'scanfully_' ) . '%',
			$wpdb->esc_like( '_transient_scanfully_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_scanfully_' ) . '%'
		)
	);

	foreach ( $names as $name ) {
		delete_option( $name );
	}

	// With a persistent object cache, transients live in the cache instead
	// of the options table. Delete the fixed-name ones explicitly; the rest
	// expire on their own within an hour.
	foreach ( [ 'scanfully_connect_state', 'scanfully_refresh_failures', 'scanfully_refresh_error', 'scanfully_sync_last_run', 'scanfully_email_deliverability_run_now_lock' ] as $transient ) {
		delete_transient( $transient );
	}
}

/**
 * Remove Scanfully's must-use plugin, which serves the whole network, when
 * it is Scanfully's (as MustUse\MuPlugin::remove()).
 *
 * @return void
 */
function scanfully_uninstall_mu_plugin(): void {
	$dir  = defined( 'WPMU_PLUGIN_DIR' ) ? (string) WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
	$path = rtrim( $dir, '/\\' ) . '/scanfully-mu.php';
	if ( ! is_file( $path ) ) {
		return;
	}
	$head = @file_get_contents( $path, false, null, 0, 1024 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file that may be unreadable.
	if ( is_string( $head ) && false !== strpos( $head, 'Plugin Name: Scanfully (must-use)' ) ) {
		wp_delete_file( $path );
	}
}

/**
 * Remove the network connection (Network Admin › Settings › Scanfully), kept
 * in the network's options: revoked, then removed with its options. A copy
 * of the whole network revokes nothing: as Connect\Network::moved(), the
 * network's stored address is compared with the main site's home option.
 *
 * @return void
 */
function scanfully_uninstall_network_connection(): void {
	global $wpdb;

	if ( ! scanfully_uninstall_moved( (string) get_site_option( 'scanfully_connect_address', '' ), (string) get_blog_option( get_main_site_id(), 'home', '' ) ) ) {
		scanfully_uninstall_revoke(
			(string) get_site_option( 'scanfully_connect_site_id', '' ),
			(string) get_site_option( 'scanfully_connect_access_token', '' ),
			(string) get_site_option( 'scanfully_connect_refresh_token', '' )
		);
	}

	$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall, once.
		$wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key LIKE %s", get_current_network_id(), $wpdb->esc_like( 'scanfully_connect_' ) . '%' )
	);
	foreach ( $names as $name ) {
		delete_site_option( (string) $name );
	}
}

/**
 * Delete the network options Scanfully Manage keeps outside the connection:
 * the temporary copies a plugin or theme rollback noted for clean-up (as
 * Manage\Rollbacks::PENDING_OPTION), and the results of the plugin file
 * checks (as Health\PluginChecksums::OPTION). On a single site they are
 * options like any other and go with them.
 *
 * @return void
 */
function scanfully_uninstall_network_options(): void {
	delete_site_option( 'scanfully_manage_rollback_backups' );
	delete_site_option( 'scanfully_plugin_checksums' );
}

/**
 * Remove the encrypted backups of plugins and themes Scanfully Manage kept
 * (as Manage\Backups::remove_all()): the folder wp-content/scanfully-backups
 * with everything in it, and the site options of the index and the key. On a
 * multisite network they are the network's, so this runs once.
 *
 * @return void
 */
function scanfully_uninstall_backups(): void {
	delete_site_option( 'scanfully_manage_backups' );
	delete_site_option( 'scanfully_manage_backup_key' );
	if ( defined( 'WP_CONTENT_DIR' ) ) {
		scanfully_uninstall_remove_tree( rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/scanfully-backups' );
	}
}

/**
 * Remove a file, or a folder with everything in it, never following a link.
 *
 * @param string $path The path.
 *
 * @return void
 */
function scanfully_uninstall_remove_tree( string $path ): void {
	if ( is_link( $path ) || is_file( $path ) ) {
		wp_delete_file( $path );
		return;
	}
	if ( ! is_dir( $path ) ) {
		return;
	}
	$names = @scandir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- It may be unreadable.
	foreach ( is_array( $names ) ? $names : [] as $name ) {
		if ( '.' !== $name && '..' !== $name ) {
			scanfully_uninstall_remove_tree( $path . '/' . $name );
		}
	}
	@rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- The plugin's own folder, written by PHP itself; WordPress's filesystem is not loaded during uninstall.
}

scanfully_uninstall_mu_plugin();
scanfully_uninstall_backups();

if ( is_multisite() ) {
	scanfully_uninstall_network_connection();
	scanfully_uninstall_network_options();

	foreach ( get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	) as $scanfully_site_id ) {
		switch_to_blog( (int) $scanfully_site_id );
		scanfully_uninstall_site();
		restore_current_blog();
	}
} else {
	scanfully_uninstall_site();
}
